<?php
/** Preparation only: never copies to production, migrates, changes accounts or releases a fence. */
const CLEAN_SOURCE_COMMIT='9d799a03eccfc05b70581fc61aa92f2cca05464e';
const CLEAN_BASE='/home/sulb-release';
const CLEAN_BACK='/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech';
const CLEAN_FRONT='/home/mgye-sulb/htdocs/sulb.mgye.tech';
function cleanRootToolEnvironment():array {return ['PATH'=>'/usr/sbin:/usr/bin:/sbin:/bin','LANG'=>'C.UTF-8'];}
function cleanPreparationPolicy(string $mode,string $commit,bool $fenced,bool $maintenance):void {
    if($mode!=='--prepare')throw new RuntimeException('CLEAN_PREPARATION_ONLY');
    if($commit!==CLEAN_SOURCE_COMMIT)throw new RuntimeException('CLEAN_SOURCE_COMMIT_REQUIRED');
    if(!$fenced||!$maintenance)throw new RuntimeException('CLEAN_EXISTING_ISOLATION_REQUIRED');
}
function cleanRun(array $cmd,string $log,?string $cwd=null):void {
    // All output remains private. No shell interpolation, secrets in argv or production service commands.
    $p=proc_open(array_merge(['/usr/bin/timeout','--kill-after=30','3600'],$cmd),
        [0=>['file','/dev/null','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,$cwd,
        cleanRootToolEnvironment());
    if(!is_resource($p)||proc_close($p)!==0)throw new RuntimeException('CLEAN_PRIVATE_COMMAND_FAILED');
}
function cleanSourceIncluded(string $rel):bool {
    return !preg_match('#^(?:vendor|node_modules|\.next|storage|tests|bootstrap/cache)/#',$rel)
        &&!preg_match('#^(?:public/(?:storage|uploads|\.well-known)|\.well-known)(?:/|$)#',$rel)
        &&!preg_match('#(?:^|/)\.env[^/]*$#',$rel)&&$rel!=='next-env.d.ts';
}
function cleanHashes(string $root):array {
    $out=[];$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
    foreach($it as$f){$rel=str_replace('\\','/',substr($f->getPathname(),strlen($root)+1));
        if(!cleanSourceIncluded($rel))continue;
        if($f->isLink())throw new RuntimeException('CLEAN_SOURCE_LINK_REVIEW_REQUIRED');
        if($f->isFile())$out[$rel]=hash_file('sha256',$f->getPathname());
    }ksort($out);return $out;
}
function cleanEnvSourcePolicy(array $s,int $uid,int $gid,bool $exclusiveGroup):void {
    if(($s['nlink']??0)!==1||!in_array($s['uid']??-1,[0,$uid],true)||(($s['mode']??0)&0002)!==0
        ||((($s['mode']??0)&0020)!==0&&(($s['gid']??-1)!==$gid||!$exclusiveGroup)))throw new RuntimeException('CLEAN_PRIVATE_ENV_SOURCE_REQUIRED');
}
function cleanExclusiveSiteGroup(int $uid,int $gid):bool {
    $g=posix_getgrgid($gid);if(!$g)return false;
    foreach($g['members']as$name){$u=posix_getpwnam($name);if(!$u||!in_array($u['uid'],[0,$uid],true))return false;}
    foreach(file('/etc/passwd',FILE_IGNORE_NEW_LINES)as$line){$parts=explode(':',$line);if(count($parts)>=4&&(int)$parts[3]===$gid&&!in_array((int)$parts[2],[0,$uid],true))return false;}return true;
}
function cleanEnvCopy(string $source,string $target,int $uid,int $gid):bool {
    if(!file_exists($source))return false;$st=lstat($source);
    if(is_link($source)||!is_file($source)||realpath($source)!==$source||$st['size']>1048576)throw new RuntimeException('CLEAN_PRIVATE_ENV_SOURCE_REQUIRED');
    cleanEnvSourcePolicy($st,$uid,$gid,cleanExclusiveSiteGroup($uid,$gid));$bytes=file_get_contents($source);clearstatcache(true,$source);$after=lstat($source);
    foreach(['dev','ino','uid','gid','mode','nlink','size']as$key)if($st[$key]!==$after[$key])throw new RuntimeException('CLEAN_ENV_SOURCE_CHANGED');
    if(!hash_equals(hash('sha256',$bytes),hash_file('sha256',$source)))throw new RuntimeException('CLEAN_ENV_SOURCE_CHANGED');
    if(file_exists($target)||is_link($target)){$t=lstat($target);if(is_link($target)||!is_file($target)||$t['nlink']!==1||($t['mode']&0077)!==0||!in_array($t['uid'],[0,$uid],true)||!hash_equals(hash('sha256',$bytes),hash_file('sha256',$target)))throw new RuntimeException('CLEAN_EXISTING_PRIVATE_ENV_MISMATCH');return true;}
    $f=fopen($target,'xb');if(!$f)throw new RuntimeException('CLEAN_NEW_ENV_TARGET_REQUIRED');try{if(!chmod($target,0600)||fwrite($f,$bytes)!==strlen($bytes)||!fflush($f)||!fsync($f))throw new RuntimeException('CLEAN_PRIVATE_ENV_COPY_FAILED');}finally{fclose($f);}
    if(!chown($target,$uid)||!chgrp($target,$gid))throw new RuntimeException('CLEAN_PRIVATE_ENV_COPY_FAILED');return true;
}
function cleanSeal(string $root,int $gid):void {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    foreach($it as$f){$p=$f->getPathname();if($f->isLink()){$resolved=realpath($p);if($resolved===false||!str_starts_with($resolved,$root.'/'))throw new RuntimeException('CLEAN_EXTERNAL_BUILD_LINK');continue;}
        $st=lstat($p);if($st['nlink']!==1&&$f->isFile())throw new RuntimeException('CLEAN_BUILD_HARDLINK');
        $secret=str_starts_with(basename($p),'.env')&&!str_ends_with($p,'.example');
        if(!chown($p,0)||!chgrp($p,$secret?$gid:0)||!chmod($p,$f->isDir()?0755:($secret?0640:(($st['mode']&0111)?0755:0644))))throw new RuntimeException('CLEAN_BUILD_PROTECTION_FAILED');
    }chown($root,0);chgrp($root,0);chmod($root,0755);
}
function cleanFrontendProbe(array $runWeb,string $node,string $front,string $log):void {
    $port=random_int(20000,45000);$socket=@stream_socket_server('tcp://127.0.0.1:'.$port,$errno,$error);
    if(!$socket)throw new RuntimeException('CLEAN_PRIVATE_PROBE_PORT_REQUIRED');fclose($socket);
    $p=proc_open(array_merge(['/usr/bin/timeout','--kill-after=5','120'],$runWeb,[$node.'/node',$front.'/node_modules/next/dist/bin/next','start','--hostname','127.0.0.1','--port',(string)$port]),
        [0=>['file','/dev/null','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,$front,cleanRootToolEnvironment());
    if(!is_resource($p))throw new RuntimeException('CLEAN_PRIVATE_FRONTEND_START_FAILED');
    try{$until=time()+60;$ctx=stream_context_create(['http'=>['timeout'=>2,'ignore_errors'=>true]]);$html=false;
        while(time()<$until){$html=@file_get_contents('http://127.0.0.1:'.$port.'/login',false,$ctx);if($html!==false&&str_contains($http_response_header[0]??'',' 200 '))break;if(!proc_get_status($p)['running'])break;sleep(1);}
        if($html===false||!str_contains($http_response_header[0]??'',' 200 ')||!preg_match('#(?:src|href)="(/_next/static/[A-Za-z0-9_./%-]+)(?:\?[^"<>]*)?"#',$html,$m))throw new RuntimeException('CLEAN_PRIVATE_FRONTEND_HTTP_FAILED');
        $relative=rawurldecode(substr($m[1],strlen('/_next/')));$file=$front.'/.next/'.$relative;
        if(str_contains($relative,'..')||!is_file($file)||!str_starts_with(realpath($file),$front.'/.next/'))throw new RuntimeException('CLEAN_PRIVATE_FRONTEND_ASSET_SCOPE');
        $asset=@file_get_contents('http://127.0.0.1:'.$port.$m[1],false,$ctx);
        if($asset===false||!hash_equals(hash_file('sha256',$file),hash('sha256',$asset)))throw new RuntimeException('CLEAN_PRIVATE_FRONTEND_ASSET_FAILED');
    }finally{if(proc_get_status($p)['running'])proc_terminate($p);proc_close($p);}
}
function cleanPrepareCli(array $argv):int {
    ini_set('display_errors','0');ini_set('log_errors','0');ini_set('memory_limit','256M');umask(0077);
    $stage='CONTEXT';$work=null;$db=null;$lock=null;
    try{
        if(count($argv)!==2||PHP_OS_FAMILY!=='Linux'||posix_geteuid()!==0||!posix_setrlimit(POSIX_RLIMIT_CORE,0,0)||getcwd()!==CLEAN_BASE)throw new RuntimeException('CLEAN_ROOT_CONTEXT_REQUIRED');
        $head=trim((string)shell_exec('git -C /home/sulb-release rev-parse HEAD'));
        cleanPreparationPolicy($argv[1],$head,is_dir('/run/sulb-release.fence'),is_file(CLEAN_BACK.'/storage/framework/down'));
        if(trim((string)shell_exec('git -C /home/sulb-release status --porcelain'))!=='')throw new RuntimeException('CLEAN_CHECKOUT_CHANGED');
        if(is_link('/run/sulb-release.execution.lock'))throw new RuntimeException('CLEAN_EXECUTION_LOCK_REQUIRED');
        $lock=fopen('/run/sulb-release.execution.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('CLEAN_OTHER_DEPLOYMENT_ACTIVE');
        require_once CLEAN_BASE.'/ops/sulb-rc/release-backup.php';require_once CLEAN_BASE.'/ops/sulb-rc/release-fence.php';require_once CLEAN_BASE.'/ops/sulb-rc/production-derived.php';require_once CLEAN_BASE.'/ops/sulb-rc/production-upgrade-runtime.php';
        cleanRun([PHP_BINARY,CLEAN_BASE.'/ops/sulb-rc/check-approval.php'],'/dev/null');
        $policy=releaseWithReviewedFencePlan(json_decode(file_get_contents(CLEAN_BASE.'/ops/sulb-rc/release.json'),true,512,JSON_THROW_ON_ERROR));
        $stage='LIVE_DATABASE_READ_ONLY';$db=releaseAdminConnection();verifyReleaseFence($db,$policy);
        $plan=\Sulb\Release\ProductionUpgradeExecutor::plan(CLEAN_BASE);
        $q=$db->prepare('SELECT COUNT(*) FROM migrations WHERE migration IN ('.implode(',',array_fill(0,18,'?')).')');$q->execute(array_column($plan,'repository_name'));if((int)$q->fetchColumn()!==18)throw new RuntimeException('CLEAN_COMPLETED_18_REQUIRED');$q=null;
        $runtime=inspectReleaseSiteRuntime($policy);$before=releaseProcessSnapshot($policy,true);$until=time()+180;
        while(true){try{verifyReleaseFence($db,$policy);releaseAssertProcessDrain($before,releaseProcessSnapshot($policy),'releaseProcess');break;}catch(RuntimeException $e){if(time()>=$until||!in_array($e->getMessage(),['RELEASE_OLD_PHP_WRITER_STILL_ALIVE','RELEASE_UNREGISTERED_LIVE_CLI_WRITER'],true))throw $e;sleep(1);}}
        $inventory=historyInventory($db);$shape=historyInventoryHash($inventory);$estimated=array_sum(array_column($inventory,'estimated_bytes'));
        $free=(int)disk_free_space('/home');if($free<max(17179869184,$estimated*8+8589934592))throw new RuntimeException('CLEAN_DISK_HEADROOM_REQUIRED');
        $token=bin2hex(random_bytes(8));$work='/home/sulb-clean-release.'.$token;$backup='/home/mgye-api-sulb/sulb-release-backup.'.$token;
        if(!mkdir($work,0711)||!mkdir($backup,0700))throw new RuntimeException('CLEAN_NEW_PRIVATE_DIRECTORIES_REQUIRED');chmod($work,0711);
        historyPrivateJson($work.'/preparation-private.json',['source_commit'=>$head,'backup_directory'=>$backup,'schema_sha256'=>$shape,'phase'=>'PREPARATION_ONLY','production_switch_authorized'=>false]);
        $stage='POST_DDL_ENCRYPTED_BACKUP';$keys='/home/mgye-api-sulb/sulb-history-keys';
        if(is_link($keys)||!is_dir($keys)||fileowner($keys)!==0||(fileperms($keys)&0077)!==0)throw new RuntimeException('CLEAN_PRIVATE_KEYS_REQUIRED');
        $key=sodium_crypto_secretstream_xchacha20poly1305_keygen();$f=fopen($keys.'/'.$token.'.key','xb');if(!$f)throw new RuntimeException('CLEAN_NEW_KEY_REQUIRED');chmod($keys.'/'.$token.'.key',0600);historyWriteAll($f,$key);fflush($f);fsync($f);fclose($f);
        // The sole administrative connection is used for SELECT in a read-only snapshot, never application writes.
        $db->exec('SET SESSION TRANSACTION READ ONLY');
        $manifest=historyCapture($db,$backup.'/snapshot.enc',$key,min($estimated*3+536870912,intdiv($free-4294967296,6)),null,['inventory_sha256'=>$shape]);historyVerify($backup.'/snapshot.enc',$key,$manifest);
        historyPrivateJson($backup.'/manifest-private.json',$manifest);historyPrivateJson($backup.'/source-inventory.json',$inventory);verifyReleaseFence($db,$policy);$db=null;
        foreach(['backend'=>CLEAN_BACK,'frontend'=>CLEAN_FRONT]as$name=>$path){captureReleaseAssets($path,$backup.'/'.$name.'.assets.enc',$key,$backup.'/assets-private.log');verifyReleaseAssets($backup.'/'.$name.'.assets.enc',$key,$backup.'/assets-private.log');}sodium_memzero($key);
        historyPrivateJson($backup.'/backup-metadata.json',['format'=>'SULB_POST_DDL_BACKUP_V1','consistent_snapshot'=>true,'schema_sha256'=>$shape,'code_archives_verified'=>true,'archive_sha256'=>$manifest['file_sha256'],'source_commit'=>$head,'created_unix'=>time(),'production_restore_authorized'=>false]);
        $stage='ISOLATED_RESTORE';cleanRun(['python3',CLEAN_BASE.'/ops/sulb-rc/history-stage.py','--verify-release-backup',$backup],$work.'/restore-private.log',CLEAN_BASE);
        accountPrivate($backup.'/backup-verification.json');$proof=json_decode(file_get_contents($backup.'/backup-verification.json'),true,512,JSON_THROW_ON_ERROR);
        releaseBackupChecks($manifest,$proof,['consistent_snapshot'=>true,'code_archives_verified'=>true]);
        $stage='EXPORT_APPROVED_SOURCE';$archive=$work.'/source.tar';$pipes=[];$p=proc_open(['git','-C',CLEAN_BASE,'archive',$head,'backend','frontend'],[0=>['file','/dev/null','r'],1=>['file',$archive,'x'],2=>['file',$work.'/export-private.log','a']],$pipes);if(!is_resource($p)||proc_close($p)!==0)throw new RuntimeException('CLEAN_SOURCE_EXPORT_FAILED');
        cleanRun(['tar','-xf',$archive,'-C',$work],$work.'/export-private.log');
        $back=$work.'/backend';$front=$work.'/frontend';$hashes=['backend'=>cleanHashes($back),'frontend'=>cleanHashes($front)];
        $api=posix_getpwnam('mgye-api-sulb');$web=posix_getpwnam('mgye-sulb');if(!$api||!$web)throw new RuntimeException('CLEAN_SITE_USERS_REQUIRED');
        foreach([[$back,$api],[$front,$web]]as[$path,$user])cleanRun(['chown','-R','--no-dereference',$user['uid'].':'.$user['gid'],$path],$work.'/build-private.log');
        // Git exports respect the private umask; grant traversal/read only within these new code trees.
        foreach([$back,$front]as$path){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);foreach($it as$f)if(!$f->isLink())chmod($f->getPathname(),$f->isDir()?0755:((fileperms($f->getPathname())&0111)?0755:0644));chmod($path,0755);}
        foreach([['.composer',$api],['.npm',$web]]as[$name,$user]){mkdir($work.'/'.$name,0700);chown($work.'/'.$name,$user['uid']);chgrp($work.'/'.$name,$user['gid']);}
        $runApi=['runuser','-u','mgye-api-sulb','--','env','-i','HOME='.$api['dir'],'PATH=/usr/bin:/bin','COMPOSER_HOME='.$work.'/.composer','COMPOSER_CACHE_DIR='.$work.'/.composer/cache'];
        $stage='BACKEND_LOCKED_BUILD';cleanRun(array_merge($runApi,[PHP_BINARY,'/usr/local/bin/composer','install','--no-dev','--no-interaction','--prefer-dist','--optimize-autoloader','--no-scripts','--no-plugins']),$work.'/backend-build-private.log',$back);
        cleanRun(array_merge($runApi,[PHP_BINARY,'/usr/local/bin/composer','check-platform-reqs','--no-dev']),$work.'/backend-build-private.log',$back);
        $stage='PRIVATE_CONFIGURATION';if(!cleanEnvCopy(CLEAN_BACK.'/.env',$back.'/.env',$api['uid'],$api['gid']))throw new RuntimeException('CLEAN_BACKEND_ENV_REQUIRED');
        $envCount=0;foreach(['.env','.env.local','.env.production','.env.production.local']as$name)if(cleanEnvCopy(CLEAN_FRONT.'/'.$name,$front.'/'.$name,$web['uid'],$web['gid']))$envCount++;
        if(!$envCount)throw new RuntimeException('CLEAN_FRONTEND_ENV_REVIEW_REQUIRED');
        $node='/home/mgye-sulb/.nvm/versions/node/v22.23.2/bin';$runWeb=['runuser','-u','mgye-sulb','--','env','-i','HOME='.$web['dir'],'PATH='.$node.':/usr/bin:/bin','npm_config_cache='.$work.'/.npm','NEXT_TELEMETRY_DISABLED=1'];
        $stage='FRONTEND_LOCKED_BUILD';cleanRun(array_merge($runWeb,[$node.'/npm','ci','--include=dev','--no-audit','--no-fund']),$work.'/frontend-build-private.log',$front);cleanRun(array_merge($runWeb,[$node.'/npm','run','build']),$work.'/frontend-build-private.log',$front);
        $stage='PRIVATE_FRONTEND_HTTP';cleanFrontendProbe($runWeb,$node,$front,$work.'/frontend-probe-private.log');
        $stage='CANDIDATE_CONTENT_VERIFICATION';if($hashes['backend']!==cleanHashes($back)||$hashes['frontend']!==cleanHashes($front))throw new RuntimeException('CLEAN_SOURCE_CHANGED_DURING_BUILD');
        if(!is_file($front.'/.next/BUILD_ID'))throw new RuntimeException('CLEAN_FRONTEND_BUILD_REQUIRED');
        cleanSeal($back,$api['gid']);cleanSeal($front,$web['gid']);
        $db=releaseAdminConnection();verifyReleaseFence($db,$policy);if(historyInventoryHash(historyInventory($db))!==$shape)throw new RuntimeException('CLEAN_SCHEMA_CHANGED_DURING_PREPARATION');$db=null;
        $result=['clean_preparation'=>'PASS','source_commit'=>$head,'candidate_directory'=>$work,'backup_directory'=>$backup,'backup_restore'=>'PASS','current_schema_sha256'=>$shape,'backend_locked_build'=>'PASS','frontend_locked_build'=>'PASS','private_frontend_http_and_asset'=>'PASS','live_api_fenced'=>true,'write_fence'=>'RETAINED','production_switched'=>false,'production_database_rows_written'=>false,'production_switch_authorized'=>false,'next_step'=>'REVIEW_CANDIDATE_AND_APPROVE_CODE_ONLY_SWITCH'];
        historyPrivateJson($work.'/prepared-private.json',$result);echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;return 0;
    }catch(Throwable $e){$r=['clean_preparation'=>'BLOCKED','stage'=>$stage,'reason'=>preg_match('/^[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'CLEAN_PRIVATE_PREPARATION_FAILURE','candidate_directory'=>$work,'write_fence'=>'RETAINED','production_switched'=>false];if($work&&is_dir($work)&&!file_exists($work.'/blocked-private.json'))historyPrivateJson($work.'/blocked-private.json',$r);echo json_encode($r,JSON_PRETTY_PRINT).PHP_EOL;return 78;}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__)exit(cleanPrepareCli($argv));
