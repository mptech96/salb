<?php
/** Code-only cutover. Requires a separate real owner decision; never migrates or restores production DB. */
require_once __DIR__.'/clean-prepare.php';
function cleanSwitchDecision(array $d,array $review,string $reviewHash,string $toolCommit):void {
    if(($d['approved']??null)!==true||($d['action']??null)!=='CLEAN_CODE_SWITCH_AND_GUARDED_RELEASE'
        ||($d['tool_commit']??null)!==$toolCommit||($d['source_commit']??null)!==CLEAN_SOURCE_COMMIT
        ||($d['review_sha256']??null)!==$reviewHash||($d['candidate_directory']??null)!==($review['candidate_directory']??null)
        ||empty($d['owner_identity'])||empty($d['decision_reference'])||!is_int($d['recorded_unix']??null)
        ||$d['recorded_unix']>time()||($d['allow_code_only_rollback']??null)!==true||($review['source_commit']??null)!==CLEAN_SOURCE_COMMIT)throw new RuntimeException('CLEAN_EXPLICIT_OWNER_SWITCH_DECISION_REQUIRED');
}
function cleanSwitchSteps(callable $perform):void {
    foreach(['VERIFY_LIVE_SNAPSHOT','PRESERVE_OLD_CODE','QUARANTINE_UNMANAGED','COPY_BACKEND','COPY_FRONTEND','PUBLISH_PACKAGE_CACHE',
        'WAIT_SITE_OPCACHE','RESTART_SULB_FRONTEND','RENEW_LIVE_FENCE','VERIFY_DEPLOYED_CONTENT','VERIFY_FENCED_HTTP','GUARDED_RELEASE']as$step)$perform($step);
}
function cleanUnmanagedPlan(string $live,array $expected):array {
    $plan=array_diff_key(cleanHashes($live),$expected);if(count($plan)>100)throw new RuntimeException('CLEAN_UNMANAGED_SCOPE_REVIEW_REQUIRED');
    foreach($plan as$rel=>$hash){$path=$live.'/'.$rel;clearstatcache(true,$path);$st=lstat($path);
        if(!cleanSourceIncluded($rel)||str_contains($rel,"\0")||preg_match('#(?:^|/)\.\.(?:/|$)#',$rel)||is_link($path)||realpath($path)!==$path||!is_file($path)||$st['nlink']!==1||$st['size']>16777216||!hash_equals($hash,hash_file('sha256',$path)))throw new RuntimeException('CLEAN_UNMANAGED_FILE_REVIEW_REQUIRED');
    }ksort($plan);return $plan;
}
function cleanQuarantineUnmanaged(string $live,string $previous,string $archive,array $plan,array $expected):void {
    if(cleanUnmanagedPlan($live,$expected)!==$plan)throw new RuntimeException('CLEAN_UNMANAGED_REVIEW_DRIFT');
    if(file_exists($archive)||is_link($archive)||!mkdir($archive,0700))throw new RuntimeException('CLEAN_NEW_QUARANTINE_REQUIRED');
    foreach($plan as$rel=>$hash){$path=$live.'/'.$rel;$saved=$previous.'/'.$rel;
        if(is_link($saved)||!is_file($saved)||!hash_equals($hash,hash_file('sha256',$saved)))throw new RuntimeException('CLEAN_PRIOR_FILE_PRESERVATION_REQUIRED');
        $target=$archive.'/'.hash('sha256',$rel).'.retained';$bytes=file_get_contents($path);if(!hash_equals($hash,hash('sha256',$bytes)))throw new RuntimeException('CLEAN_UNMANAGED_REVIEW_DRIFT');
        $f=fopen($target,'xb');if(!$f)throw new RuntimeException('CLEAN_QUARANTINE_COPY_REQUIRED');try{if(!chmod($target,0600)||fwrite($f,$bytes)!==strlen($bytes)||!fflush($f)||!fsync($f))throw new RuntimeException('CLEAN_QUARANTINE_COPY_REQUIRED');}finally{fclose($f);}
        if(cleanUnmanagedPlan($live,$expected)!==$plan||!hash_equals($hash,hash_file('sha256',$target))||!unlink($path))throw new RuntimeException('CLEAN_UNMANAGED_REVIEW_DRIFT');unset($plan[$rel]);
    }
}
function cleanTreeDigest(string $root):string {
    $files=[];$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    foreach($it as$f){$path=$f->getPathname();$relative=substr($path,strlen($root)+1);$s=lstat($path);
        if($s===false||count($files)>300000||(!$f->isLink()&&($s['uid']!==0||($s['mode']&0022)!==0)))throw new RuntimeException('CLEAN_REVIEW_TREE_PROTECTION_REQUIRED');
        if($f->isLink()){if(!str_starts_with(realpath($path)?:'',$root.'/'))throw new RuntimeException('CLEAN_REVIEW_LINK_SCOPE');$content='LINK:'.readlink($path);}
        elseif($f->isFile()){if($s['nlink']!==1)throw new RuntimeException('CLEAN_REVIEW_SINGLE_LINK_REQUIRED');$content=hash_file('sha256',$path);}
        elseif($f->isDir())$content='DIR';else throw new RuntimeException('CLEAN_REVIEW_FILE_TYPE');
        $files[$relative]=[$content,$s['mode']&0777,$s['uid'],$s['gid']];
    }ksort($files);return hash('sha256',json_encode($files,JSON_THROW_ON_ERROR));
}
function cleanGitSourceHashes(string $root,string $commit):array {
    if(!preg_match('/^[a-f0-9]{40}$/D',$commit))throw new RuntimeException('CLEAN_SOURCE_COMMIT_REQUIRED');
    $p=proc_open(['git','-C',$root,'ls-tree','-rz',$commit,'backend','frontend'],[0=>['file',PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('CLEAN_GIT_SOURCE_REQUIRED');$tree=stream_get_contents($pipes[1],1048577);$error=stream_get_contents($pipes[2],65536);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0||strlen($tree)>1048576)throw new RuntimeException('CLEAN_GIT_SOURCE_REQUIRED');unset($error);
    $p=proc_open(['git','-C',$root,'cat-file','--batch'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('CLEAN_GIT_SOURCE_REQUIRED');$out=['backend'=>[],'frontend'=>[]];
    try{foreach(explode("\0",rtrim($tree,"\0"))as$entry){if(!preg_match('#^([0-9]{6}) blob ([a-f0-9]{40})\t(backend|frontend)/(.+)$#sD',$entry,$m))throw new RuntimeException('CLEAN_GIT_SOURCE_ENTRY_REQUIRED');if(!cleanSourceIncluded($m[4]))continue;
            if(!in_array($m[1],['100644','100755'],true))throw new RuntimeException('CLEAN_SOURCE_LINK_REVIEW_REQUIRED');fwrite($pipes[0],$m[2]."\n");fflush($pipes[0]);$header=fgets($pipes[1]);if(!preg_match('/^'.preg_quote($m[2],'/').' blob ([0-9]+)\n$/D',$header?:'',$h)||(int)$h[1]>16777216)throw new RuntimeException('CLEAN_GIT_BLOB_REQUIRED');$size=(int)$h[1];$hash=hash_init('sha256');while($size>0){$chunk=fread($pipes[1],min($size,65536));if($chunk===false||$chunk==='')throw new RuntimeException('CLEAN_GIT_BLOB_TRUNCATED');$size-=strlen($chunk);hash_update($hash,$chunk);}if(fread($pipes[1],1)!=="\n")throw new RuntimeException('CLEAN_GIT_BLOB_TRUNCATED');$out[$m[3]][$m[4]]=hash_final($hash);
        }
    }finally{fclose($pipes[0]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($p);}
    if($status!==0)throw new RuntimeException('CLEAN_GIT_SOURCE_REQUIRED');ksort($out['backend']);ksort($out['frontend']);return $out;
}
function cleanCopyArgs(string $from,string $to,bool $generated=false):array {
    $cmd=['rsync','-a','--chown=0:0','--chmod=Du=rwx,Dgo=rx,Fu=rwX,Fgo=rX'];
    if($generated)$cmd[]='--delete';
    else foreach(['.git/','.env*','storage/','bootstrap/cache/','vendor/','node_modules/','.next*/','next-env.d.ts','tests/','public/storage','public/uploads/','public/.well-known/','.well-known/']as$x)$cmd[]='--exclude='.$x;
    return array_merge($cmd,[$from.'/',$to.'/']);
}
function cleanGeneratedMatches(string $from,string $to,bool $next=false):void {
    $cmd=['rsync','-rlnc','--delete','--out-format=%n'];if($next)$cmd[]='--exclude=/cache/';$cmd[]=$from.'/';$cmd[]=$to.'/';
    $p=proc_open($cmd,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('CLEAN_GENERATED_COMPARISON_FAILED');$out=stream_get_contents($pipes[1],1048577);fclose($pipes[1]);if(proc_close($p)!==0||$out!=='')throw new RuntimeException('CLEAN_GENERATED_CONTENT_DRIFT');
}
function cleanWritableNextCache():void {
    $cache=CLEAN_FRONT.'/.next/cache';if(is_link($cache))throw new RuntimeException('CLEAN_NEXT_CACHE_LINK_FORBIDDEN');if(!is_dir($cache)&&!mkdir($cache,0750))throw new RuntimeException('CLEAN_NEXT_CACHE_REQUIRED');
    $user=posix_getpwnam('mgye-sulb');$paths=[$cache];$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    foreach($it as$f){if($f->isLink())throw new RuntimeException('CLEAN_NEXT_CACHE_LINK_FORBIDDEN');$paths[]=$f->getPathname();}
    foreach($paths as$p)if(!chown($p,$user['uid'])||!chgrp($p,$user['gid'])||!chmod($p,is_dir($p)?0750:0640))throw new RuntimeException('CLEAN_NEXT_CACHE_PERMISSIONS');
}
function cleanLiveSnapshot(PDO $db,array $manifest,string $shape):void {
    $db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES,true);$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    $db->exec("SET SESSION time_zone='+00:00'");$db->exec('SET SESSION max_execution_time=30000');
    $inventory=historyInventory($db);if(historyInventoryHash($inventory)!==$shape||($manifest['inventory_sha256']??null)!==$shape)throw new RuntimeException('CLEAN_SWITCH_SCHEMA_DRIFT');
    $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');$started=microtime(true);$bytes=0;
    try{foreach($inventory as$name=>$table){$stats=historyStatsInit();$last=null;$keys=historyReadKeys($table);$names=array_column($table['columns'],'COLUMN_NAME');$size=128;foreach($table['columns']as$c)if(preg_match('/blob|text|json/i',$c['DATA_TYPE']))$size=1;
            do{[$sql,$params]=historyReadPage($name,$table,$last,$size);$q=$db->prepare($sql);$q->execute($params);$received=0;
                while(($row=$q->fetch(PDO::FETCH_NUM))!==false){$received++;historyStatsAdd($stats,historyRow($row));foreach($row as$v)$bytes+=strlen((string)$v);historySourceThrottle($started,$bytes,524288);if($keys){$last=[];foreach($keys as$key)$last[$key]=$row[array_search($key,$names,true)];}if(microtime(true)-$started>3600)throw new RuntimeException('CLEAN_DRIFT_READ_BUDGET');}$q->closeCursor();
            }while($keys&&$received===$size);
            if(($manifest['tables'][$name]??null)!==historyStatsFinish($stats))throw new RuntimeException('CLEAN_SWITCH_DATA_DRIFT');
        }
    }finally{if(isset($q)){$q->closeCursor();$q=null;}$db->exec('ROLLBACK');$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);}
}
function cleanSwitchCli(array $argv):int {
    ini_set('display_errors','0');ini_set('log_errors','0');umask(0077);$stage='CONTEXT';$work=null;$copied=false;$db=null;
    try{if(PHP_OS_FAMILY!=='Linux'||posix_geteuid()!==0||getcwd()!==CLEAN_BASE||!posix_setrlimit(POSIX_RLIMIT_CORE,0,0)||!in_array($argv[1]??'',['--review','--execute','--rollback-code'],true)||count($argv)!==3)throw new RuntimeException('CLEAN_SWITCH_CONTEXT_REQUIRED');
        $work=$argv[2];if(!preg_match('#^/home/sulb-clean-release\.[a-f0-9]{16}$#D',$work)||is_link($work)||realpath($work)!==$work||fileowner($work)!==0||(fileperms($work)&0022)!==0)throw new RuntimeException('CLEAN_CANDIDATE_ROOT_REQUIRED');
        if(trim((string)shell_exec('git -C /home/sulb-release rev-parse HEAD'))!==CLEAN_SOURCE_COMMIT)throw new RuntimeException('CLEAN_SOURCE_COMMIT_REQUIRED');
        require_once CLEAN_BASE.'/ops/sulb-rc/release-backup.php';require_once CLEAN_BASE.'/ops/sulb-rc/release-fence.php';
        cleanRun([PHP_BINARY,CLEAN_BASE.'/ops/sulb-rc/check-approval.php'],$work.'/switch-operations-private.log');
        accountPrivate($work.'/prepared-private.json');$prepared=json_decode(file_get_contents($work.'/prepared-private.json'),true,512,JSON_THROW_ON_ERROR);
        if(($prepared['clean_preparation']??null)!=='PASS'||($prepared['source_commit']??null)!==CLEAN_SOURCE_COMMIT||($prepared['candidate_directory']??null)!==$work)throw new RuntimeException('CLEAN_PREPARATION_PASS_REQUIRED');
        $backup=$prepared['backup_directory'];releaseBackupPath($backup);foreach(['manifest-private.json','backup-metadata.json','backup-verification.json']as$f)accountPrivate($backup.'/'.$f);
        $manifest=json_decode(file_get_contents($backup.'/manifest-private.json'),true,512,JSON_THROW_ON_ERROR);$meta=json_decode(file_get_contents($backup.'/backup-metadata.json'),true,512,JSON_THROW_ON_ERROR);$restored=json_decode(file_get_contents($backup.'/backup-verification.json'),true,512,JSON_THROW_ON_ERROR);releaseBackupChecks($manifest,$restored,$meta);
        if(($manifest['file_sha256']??null)!==hash_file('sha256',$backup.'/snapshot.enc'))throw new RuntimeException('CLEAN_CURRENT_BACKUP_BYTES_CHANGED');
        if(($meta['format']??null)!=='SULB_POST_DDL_BACKUP_V1'||($meta['source_commit']??null)!==CLEAN_SOURCE_COMMIT||($prepared['current_schema_sha256']??null)!==($meta['schema_sha256']??null))throw new RuntimeException('CLEAN_POST_DDL_BACKUP_REQUIRED');
        $policy=releaseWithReviewedFencePlan(json_decode(file_get_contents(CLEAN_BASE.'/ops/sulb-rc/release.json'),true,512,JSON_THROW_ON_ERROR));
        $tool=trim((string)shell_exec('git -C '.escapeshellarg(dirname(__DIR__,2)).' rev-parse HEAD'));
        if(!preg_match('/^[a-f0-9]{40}$/D',$tool)||trim((string)shell_exec('git -C '.escapeshellarg(dirname(__DIR__,2)).' status --porcelain'))!=='')throw new RuntimeException('CLEAN_REVIEWED_TOOL_CHECKOUT_REQUIRED');
        $expected=cleanGitSourceHashes(CLEAN_BASE,CLEAN_SOURCE_COMMIT);foreach(['backend','frontend']as$side)if($expected[$side]!==cleanHashes($work.'/'.$side))throw new RuntimeException('CLEAN_SEALED_SOURCE_NOT_APPROVED_COMMIT');
        $reviewPath=$work.'/switch-review-'.$tool.'-private.json';$rollbackReview=null;if($argv[1]==='--rollback-code'){accountPrivate($reviewPath);$rollbackReview=json_decode(file_get_contents($reviewPath),true,512,JSON_THROW_ON_ERROR);}
        $review=['source_commit'=>CLEAN_SOURCE_COMMIT,'tool_commit'=>$tool,'candidate_directory'=>$work,'prepared_sha256'=>hash_file('sha256',$work.'/prepared-private.json'),'backup_verification_sha256'=>hash_file('sha256',$backup.'/backup-verification.json'),'backend_tree_sha256'=>cleanTreeDigest($work.'/backend'),'frontend_tree_sha256'=>cleanTreeDigest($work.'/frontend'),'database_restore_authorized'=>false,'production_switch_authorized'=>false,'unmanaged_files'=>$rollbackReview['unmanaged_files']??['backend'=>cleanUnmanagedPlan(CLEAN_BACK,$expected['backend']),'frontend'=>cleanUnmanagedPlan(CLEAN_FRONT,$expected['frontend'])]];
        if($argv[1]==='--review'){if(file_exists($reviewPath)){accountPrivate($reviewPath);if(json_decode(file_get_contents($reviewPath),true,512,JSON_THROW_ON_ERROR)!==$review)throw new RuntimeException('CLEAN_REVIEW_DRIFT');}else historyPrivateJson($reviewPath,$review);echo json_encode(['clean_switch_review'=>'PREPARED_UNSIGNED','review_sha256'=>hash_file('sha256',$reviewPath),'tool_commit'=>$tool,'source_commit'=>CLEAN_SOURCE_COMMIT,'review_path'=>$reviewPath,'unmanaged_counts'=>array_map('count',$review['unmanaged_files']),'production_changed'=>false]).PHP_EOL;return 0;}
        $stage='EXPLICIT_OWNER_DECISION';accountPrivate($reviewPath);$saved=json_decode(file_get_contents($reviewPath),true,512,JSON_THROW_ON_ERROR);if($saved!==$review)throw new RuntimeException('CLEAN_REVIEW_DRIFT');accountPrivate($work.'/switch-approval-private.json');$decision=json_decode(file_get_contents($work.'/switch-approval-private.json'),true,512,JSON_THROW_ON_ERROR);cleanSwitchDecision($decision,$review,hash_file('sha256',$reviewPath),$tool);
        if(is_link('/run/sulb-release.execution.lock'))throw new RuntimeException('CLEAN_EXECUTION_LOCK_REQUIRED');$lock=fopen('/run/sulb-release.execution.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('CLEAN_OTHER_DEPLOYMENT_ACTIVE');
        foreach([CLEAN_BACK,CLEAN_FRONT,CLEAN_BACK.'/vendor',CLEAN_FRONT.'/node_modules',CLEAN_FRONT.'/.next',CLEAN_BACK.'/bootstrap/cache']as$p)if(is_link($p)||!is_dir($p)||realpath($p)!==$p)throw new RuntimeException('CLEAN_LIVE_PATH_SCOPE_REQUIRED');
        foreach(['backend'=>CLEAN_BACK,'frontend'=>CLEAN_FRONT]as$side=>$live)foreach(['.env','.env.local','.env.production','.env.production.local']as$name){$candidate=$work.'/'.$side.'/'.$name;$original=$live.'/'.$name;if(is_file($candidate)&&(!is_file($original)||is_link($original)||hash_file('sha256',$candidate)!==hash_file('sha256',$original)))throw new RuntimeException('CLEAN_LIVE_CONFIGURATION_DRIFT');}
        if(!is_file(CLEAN_BACK.'/storage/framework/down')||!is_dir('/run/sulb-release.fence'))throw new RuntimeException('CLEAN_EXISTING_ISOLATION_REQUIRED');
        if($argv[1]==='--rollback-code'){
            $stage='CODE_ONLY_ROLLBACK';accountPrivate($work.'/previous-code-private.json');$prior=json_decode(file_get_contents($work.'/previous-code-private.json'),true,512,JSON_THROW_ON_ERROR);$old=$work.'/previous-code';
            foreach(['backend','frontend']as$side)if(($prior[$side.'_tree_sha256']??null)!==cleanTreeDigest($old.'/'.$side))throw new RuntimeException('CLEAN_PREVIOUS_CODE_CHANGED');
            $db=releaseAdminConnection();verifyReleaseFence($db,$policy);$db=null;$log=$work.'/code-rollback-private.log';
            foreach(['backend'=>CLEAN_BACK,'frontend'=>CLEAN_FRONT]as$side=>$live){cleanRun(cleanCopyArgs($old.'/'.$side,$live),$log);foreach($side==='backend'?['vendor']:['node_modules','.next']as$dir)cleanRun(cleanCopyArgs($old.'/'.$side.'/'.$dir,$live.'/'.$dir,true),$log);}
            cleanRun([PHP_BINARY,CLEAN_BASE.'/ops/sulb-rc/release-app-control.php','--publish-cache'],$log);publishReleaseSitePhpTimes(CLEAN_BACK);sleep(6);cleanWritableNextCache();cleanRun(['systemctl','restart','sulb-frontend.service'],$log);
            echo json_encode(['code_rollback'=>'COMPLETE','database_restored'=>false,'write_fence'=>'RETAINED','maintenance'=>'RETAINED']).PHP_EOL;return 0;
        }
        if(file_exists($work.'/switch-started-private.json'))throw new RuntimeException('CLEAN_EXISTING_SWITCH_REQUIRES_REVIEW');
        $old=$work.'/previous-code';mkdir($old,0700);$log=$work.'/switch-operations-private.log';
        cleanSwitchSteps(function(string $step)use(&$stage,&$db,&$copied,$work,$backup,$manifest,$meta,$policy,$old,$log,$review,$reviewPath,$expected){$stage=$step;
            if($step==='VERIFY_LIVE_SNAPSHOT'){$db=releaseAdminConnection();verifyReleaseFence($db,$policy);inspectReleaseSiteRuntime($policy);cleanLiveSnapshot($db,$manifest,$meta['schema_sha256']);verifyReleaseFence($db,$policy);$db=null;historyPrivateJson($work.'/switch-started-private.json',['phase'=>'AUTHORIZED_CODE_ONLY_SWITCH','created_unix'=>time(),'review_sha256'=>hash_file('sha256',$reviewPath)]);}
            elseif($step==='PRESERVE_OLD_CODE'){foreach(['backend'=>CLEAN_BACK,'frontend'=>CLEAN_FRONT]as$side=>$live){mkdir($old.'/'.$side,0700);cleanRun(cleanCopyArgs($live,$old.'/'.$side),$log);foreach($side==='backend'?['vendor']:['node_modules','.next']as$dir){mkdir($old.'/'.$side.'/'.$dir,0700);cleanRun(cleanCopyArgs($live.'/'.$dir,$old.'/'.$side.'/'.$dir,true),$log);}}historyPrivateJson($work.'/previous-code-private.json',['backend_tree_sha256'=>cleanTreeDigest($old.'/backend'),'frontend_tree_sha256'=>cleanTreeDigest($old.'/frontend'),'database_backup_not_used_for_code_rollback'=>true]);}
            elseif($step==='QUARANTINE_UNMANAGED'){mkdir($work.'/quarantined-unmanaged',0700);foreach(['backend'=>CLEAN_BACK,'frontend'=>CLEAN_FRONT]as$side=>$live)cleanQuarantineUnmanaged($live,$old.'/'.$side,$work.'/quarantined-unmanaged/'.$side,$review['unmanaged_files'][$side],$expected[$side]);}
            elseif(in_array($step,['COPY_BACKEND','COPY_FRONTEND'],true)){$side=$step==='COPY_BACKEND'?'backend':'frontend';$live=$side==='backend'?CLEAN_BACK:CLEAN_FRONT;$copied=true;cleanRun(cleanCopyArgs($work.'/'.$side,$live),$log);foreach($side==='backend'?['vendor']:['node_modules','.next']as$dir)cleanRun(cleanCopyArgs($work.'/'.$side.'/'.$dir,$live.'/'.$dir,true),$log);if($side==='frontend')cleanWritableNextCache();}
            elseif($step==='PUBLISH_PACKAGE_CACHE'){cleanRun([PHP_BINARY,CLEAN_BASE.'/ops/sulb-rc/release-app-control.php','--publish-cache'],$log);}
            elseif($step==='WAIT_SITE_OPCACHE'){inspectReleaseSiteRuntime($policy);publishReleaseSitePhpTimes(CLEAN_BACK);sleep(6);}
            elseif($step==='RESTART_SULB_FRONTEND'){cleanRun(['systemctl','restart','sulb-frontend.service'],$log);}
            elseif($step==='RENEW_LIVE_FENCE'){cleanRun([PHP_BINARY,CLEAN_BASE.'/ops/sulb-rc/release-fence.php','--prepare-completion','/home/mgye-api-sulb/sulb-release-backup.5e10041ed1ab9325'],$log);}
            elseif($step==='VERIFY_DEPLOYED_CONTENT'){foreach(['backend'=>CLEAN_BACK,'frontend'=>CLEAN_FRONT]as$side=>$live){if(cleanHashes($work.'/'.$side)!==cleanHashes($live))throw new RuntimeException('CLEAN_PUBLISHED_SOURCE_MISMATCH');foreach($side==='backend'?['vendor']:['node_modules','.next']as$dir)cleanGeneratedMatches($work.'/'.$side.'/'.$dir,$live.'/'.$dir,$dir==='.next');}if(file_get_contents($work.'/frontend/.next/BUILD_ID')!==file_get_contents(CLEAN_FRONT.'/.next/BUILD_ID'))throw new RuntimeException('CLEAN_PUBLISHED_BUILD_MISMATCH');}
            elseif($step==='VERIFY_FENCED_HTTP')cleanRun([PHP_BINARY,CLEAN_BASE.'/ops/sulb-rc/release-fence.php','--verify-readiness','/home/mgye-api-sulb/sulb-release-backup.5e10041ed1ab9325'],$log);
            elseif($step==='GUARDED_RELEASE')cleanRun([PHP_BINARY,CLEAN_BASE.'/ops/sulb-rc/release-fence.php','--release','/home/mgye-api-sulb/sulb-release-backup.5e10041ed1ab9325'],$log);
        });
        $result=['clean_switch'=>'COMPLETE','source_commit'=>CLEAN_SOURCE_COMMIT,'tool_commit'=>$tool,'database_schema_or_rows_changed'=>false,'migrations_executed'=>0,'write_fence'=>'RELEASED_BY_OFFICIAL_GUARD','code_rollback_directory'=>$old];historyPrivateJson($work.'/switch-result-private.json',$result);echo json_encode($result,JSON_PRETTY_PRINT).PHP_EOL;return 0;
    }catch(Throwable $e){echo json_encode(['clean_switch'=>'BLOCKED','stage'=>$stage,'reason'=>preg_match('/^[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'CLEAN_PRIVATE_SWITCH_FAILURE','code_copy_started'=>$copied,'automatic_database_restore'=>false,'retain_fence_on_failure'=>true,'candidate_directory'=>$work],JSON_PRETTY_PRINT).PHP_EOL;return 78;}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__)exit(cleanSwitchCli($argv));
