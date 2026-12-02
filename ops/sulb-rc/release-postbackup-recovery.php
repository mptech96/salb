<?php
/** Fresh-backup continuation of the exact stopped attempt, never a rollback. */
require_once __DIR__.'/release-prebackup-recovery.php';
const SULB_POSTBACKUP_FROM='05bc07baf0209fef919f6267011b2c464716fed7';

function postbackupNoDdl(array $names):void {
    foreach($names as$name)foreach(['ordered-upgrade-events.jsonl','application-copy-started','derived-events-private.jsonl','derived-applied-private.json','postcheck-private.json','release-summary.json']as$blocked) {
        if($name===$blocked||str_starts_with($name,$blocked.'.'))throw new RuntimeException('RECOVERY_PARTIAL_DDL_OR_COPY_REQUIRES_FORWARD_REPAIR');
    }
}

function postbackupAssertRetainedBackup(array $proof,array $meta,array $manifest,array $verified,string $issuer):void {
    releaseBackupChecks($manifest,$verified,$meta);
    if(($verified['row_digests_match']??null)!==true||($verified['code_assets_decrypted_verified']??null)!==true
        ||($verified['foreign_key_orphans']??null)!==0)throw new RuntimeException('RECOVERY_PRIOR_RESTORE_PROOF_REQUIRED');
    if(($proof['format']??null)!=='SULB_CURRENT_UPGRADE_AUTHORIZATION_V1'||($proof['database']??null)!=='sulbprod'
        ||($meta['format']??null)!=='SULB_ENCRYPTED_RELEASE_BACKUP_V1'
        ||($proof['approved_commit']??null)!==SULB_POSTBACKUP_FROM||($meta['approved_commit']??null)!==SULB_POSTBACKUP_FROM
        ||empty($meta['server_uuid'])||($proof['server_uuid']??null)!==$meta['server_uuid']
        ||($meta['archive_sha256']??null)!==($manifest['file_sha256']??null)
        ||($proof['issuer_entry_sha256']??null)!==$issuer
        ||!is_int($proof['created_unix']??null)||$proof['created_unix']<1||$proof['created_unix']>time()
        ||!is_int($meta['created_unix']??null)||$meta['created_unix']<1||$meta['created_unix']>time()) {
        throw new RuntimeException('RECOVERY_PRIOR_BACKUP_IDENTITY_MISMATCH');
    }
}

function postbackupReadManifest(string $dir):array {
    $source=$dir.'/manifest-private.json';
    accountPrivate($source);
    if(lstat($source)['nlink']===1)return recoveryPrivateJson($source);
    $pipes=[];
    $command=['python3',__DIR__.'/manifest-isolation.py','--verify',$dir];
    $p=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('RECOVERY_MANIFEST_VERIFIER_REQUIRED');
    $text=stream_get_contents($pipes[1],8193);fclose($pipes[1]);$status=proc_close($p);
    if(strlen($text)>8192)throw new RuntimeException('RECOVERY_MANIFEST_VERIFIER_SIZE');
    $result=json_decode($text,true,512,JSON_THROW_ON_ERROR);
    if($status!==0||($result['manifest_isolation']??null)!=='PASS') {
        $reason=$result['reason']??'RECOVERY_MANIFEST_ISOLATION_REQUIRED';
        throw new RuntimeException(preg_match('/^RECOVERY_[A-Z0-9_]+$/D',$reason)?$reason:'RECOVERY_MANIFEST_ISOLATION_REQUIRED');
    }
    $file=$dir.'/manifest-recovery-singlelink-private.json';
    if(($result['manifest_file']??null)!==$file||($result['sha256']??null)!==hash_file('sha256',$source)
        ||($result['all_links_accounted_for']??null)!==true)throw new RuntimeException('RECOVERY_MANIFEST_ISOLATION_BINDING_MISMATCH');
    return recoveryPrivateJson($file);
}

function postbackupPriorFiles(string $dir):array {
    $proof=recoveryPrivateJson($dir.'/upgrade-authorization.json');
    $meta=recoveryPrivateJson($dir.'/backup-metadata.json');
    $manifest=postbackupReadManifest($dir);
    $verified=recoveryPrivateJson($dir.'/backup-verification.json');
    // This validates retained evidence only. It cannot issue a current upgrade receipt.
    postbackupAssertRetainedBackup($proof,$meta,$manifest,$verified,hash('sha256',recoveryGit(['show',SULB_POSTBACKUP_FROM.':ops/sulb-rc/release-backup.php'])));
    $hashes=[];
    foreach(SULB_BACKUP_RECEIPT_FILES as$name) {
        accountPrivate($dir.'/'.$name);
        $hashes[$name]=hash_file('sha256',$dir.'/'.$name);
        if(($proof['backup_files_sha256'][$name]??null)!==$hashes[$name])throw new RuntimeException('RECOVERY_PRIOR_BACKUP_CHANGED');
    }
    return ['sha256'=>$hashes,'server_uuid'=>$meta['server_uuid']];
}

function postbackupInspect(string $old,string $head,array $release):array {
    if($old!==SULB_RECOVERY_DIRECTORY)throw new RuntimeException('RECOVERY_EXACT_ATTEMPT_REQUIRED');
    releaseBackupPath($old);
    postbackupNoDdl(scandir($old));
    if(trim(recoveryGit(['status','--porcelain']))!=='')throw new RuntimeException('RECOVERY_CLEAN_COMMIT_REQUIRED');
    recoveryGit(['merge-base','--is-ancestor',SULB_POSTBACKUP_FROM,$head]);
    $allowed=['ops/sulb-rc/release-postbackup-recovery.php','ops/sulb-rc/test-postbackup-recovery.php',
        'ops/sulb-rc/manifest-isolation.py','ops/sulb-rc/test-manifest-isolation.py',
        'ops/sulb-rc/candidate-runtime.py','ops/sulb-rc/test-candidate-runtime.py',
        'ops/sulb-rc/deploy-reviewed-release.sh','ops/sulb-rc/test-deployment-orchestration.py',
        'ops/sulb-rc/release.json','ops/sulb-rc/release-qualification.php','ops/sulb-rc/history-stage.py',
        'ops/sulb-rc/production-upgrade.php','ops/sulb-rc/upgrade-failure.php','ops/sulb-rc/test-upgrade-failure.php',
        '.github/workflows/sulb-production-upgrade-qa.yml','docs/erp-baseline/release-readiness-20261024.md'];
    $changes=array_filter(explode("\0",recoveryGit(['diff','--name-only','-z',SULB_POSTBACKUP_FROM,$head])));
    if(array_diff($changes,$allowed))throw new RuntimeException('RECOVERY_UNREVIEWED_SOURCE_CHANGE');
    $marker='/run/sulb-release.fence';
    if(realpath($marker)!==$marker||is_link($marker)||fileowner($marker)!==0||(fileperms($marker)&0077)!==0)throw new RuntimeException('RECOVERY_ROOT_FENCE_REQUIRED');
    $down='/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech/storage/framework/down';
    if(realpath($down)!==$down||is_link($down)||!is_file($down))throw new RuntimeException('RECOVERY_MAINTENANCE_REQUIRED');
    $permit=recoveryPrivateJson($marker.'/permit.json');
    if(($permit['approved_commit']??null)===SULB_POSTBACKUP_FROM) {
        recoveryAssertPermit($permit,SULB_POSTBACKUP_FROM,recoveryEntries(SULB_POSTBACKUP_FROM));
        $link=recoveryPrivateJson($marker.'/prebackup-recovery.json');
        if(($link['approved_commit']??null)!==SULB_POSTBACKUP_FROM||($link['backup_directory']??null)!==$old
            ||($link['permit_sha256']??null)!==hash_file('sha256',$marker.'/permit.json'))throw new RuntimeException('RECOVERY_PRIOR_CHAIN_REQUIRED');
    } else {
        recoveryAssertPermit($permit,$head,recoveryEntries($head));
        $link=recoveryPrivateJson($marker.'/postbackup-recovery.json');
        if(($link['approved_commit']??null)!==$head||($link['source_directory']??null)!==$old
            ||($link['destination_directory']??null)!==getenv('SULB_CURRENT_BACKUP_DIR')
            ||($link['permit_sha256']??null)!==hash_file('sha256',$marker.'/permit.json'))throw new RuntimeException('RECOVERY_NEW_ATTEMPT_BINDING_REQUIRED');
    }
    $prior=postbackupPriorFiles($old);
    $audit=recoveryPrivateJson($old.'/account-lock-audit.json');
    $states=recoveryPrivateJson($old.'/worker-status-private.json');
    $plan=$release['write_fence_plan'];
    if(($audit['format']??null)!=='RELEASE_ACCOUNT_LOCK_ORIGINAL_V1'||($audit['database']??null)!=='sulbprod'
        ||array_column($audit['original']??[],'principal')!==$plan['writer_accounts']
        ||array_keys($states)!==($plan['writer_units']??[]))throw new RuntimeException('RECOVERY_ORIGINAL_AUDIT_REQUIRED');
    foreach($audit['original']as$row)if(($row['locked']??null)!==false||($row['global_write_or_admin']??null)!==false)throw new RuntimeException('RECOVERY_ORIGINAL_AUDIT_REQUIRED');
    foreach(array_merge($states,['sulb-frontend.service'=>true])as$unit=>$active) {
        if(releaseService($unit,'ActiveState')!=='inactive'||releaseService($unit,'MainPID')!=='0')throw new RuntimeException('RECOVERY_WORKER_NOT_STOPPED');
    }
    $admin=releaseAdminConnection();
    $fence=verifyReleaseFence($admin,$release);
    if($fence['server_uuid']!==$prior['server_uuid'])throw new RuntimeException('RECOVERY_PRIOR_SERVER_CHANGED');
    $current=releaseProcessSnapshot($release,true);
    releaseAssertProcessDrain(recoveryPrivateJson($marker.'/processes.json'),$current,'releaseProcess');
    if($current['workers']||$current['cli_writers'])throw new RuntimeException('RECOVERY_SITE_WRITERS_NOT_DRAINED');
    if($admin->query("SELECT IS_USED_LOCK('sulb-full-release-18')")->fetchColumn()!==null)throw new RuntimeException('UPGRADE_ALREADY_RUNNING');
    verifyProductionSchemaFingerprint($admin,$release['expected_production_schema_sha256']);
    $names=array_column(\Sulb\Release\ProductionUpgradeExecutor::plan(dirname(__DIR__,2)),'repository_name');
    $q=$admin->prepare('SELECT COUNT(*) FROM migrations WHERE migration IN ('.implode(',',array_fill(0,count($names),'?')).')');
    $q->execute($names);
    if((int)$q->fetchColumn()!==0)throw new RuntimeException('RECOVERY_PARTIAL_DDL_OR_COPY_REQUIRES_FORWARD_REPAIR');
    verifyReleaseFence($admin,$release);
    return ['processes'=>$current,'prior_backup_files_sha256'=>$prior['sha256']];
}

function postbackupCli(array $argv):int {
    ini_set('display_errors','0');ini_set('log_errors','0');umask(0077);
    try {
        if(count($argv)!==3||!in_array($argv[1],['--check','--renew','--renew-after-restore'],true)
            ||PHP_OS_FAMILY!=='Linux'||posix_geteuid()!==0||getcwd()!=='/home/sulb-release'
            ||!posix_setrlimit(POSIX_RLIMIT_CORE,0,0))throw new RuntimeException('RECOVERY_EXPLICIT_ROOT_CONTEXT_REQUIRED');
        $lock=fopen('/run/sulb-release.recovery.lock','c');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('RECOVERY_ALREADY_RUNNING');
        require_once __DIR__.'/release-qualification.php';
        $r=json_decode(file_get_contents(__DIR__.'/release.json'),true,512,JSON_THROW_ON_ERROR);
        verifyReleaseQualificationBindings($r,dirname(__DIR__,2));verifyPrivateSiteRuntimeEvidence($r);
        $r=releaseWithReviewedFencePlan($r);
        $head=trim(recoveryGit(['rev-parse','HEAD']));
        if(getenv('SULB_APPROVED_COMMIT')!==$head)throw new RuntimeException('RECOVERY_APPROVED_COMMIT_REQUIRED');
        $proof=postbackupInspect($argv[2],$head,$r);
        if($argv[1]==='--check'){echo json_encode(['postbackup_recovery'=>'CHECKED','live_fence'=>'PASS','no_ddl_or_copy'=>true]).PHP_EOL;return 0;}
        if(($r['postbackup_recovery']['authorized']??false)!==true||($r['postbackup_recovery']['from_commit']??null)!==SULB_POSTBACKUP_FROM||($r['postbackup_recovery']['source_backup_directory']??null)!==$argv[2])throw new RuntimeException('RECOVERY_OWNER_AUTHORIZATION_REQUIRED');
        passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/check-approval.php'),$gate);if($gate!==0)return 78;
        if(readlink('/proc/self/fd/9')!=='/run/sulb-release.execution.lock')throw new RuntimeException('RECOVERY_EXECUTOR_LOCK_REQUIRED');
        $execution=fopen('php://fd/9','r+');if(!$execution||!flock($execution,LOCK_EX|LOCK_NB))throw new RuntimeException('RECOVERY_EXECUTOR_LOCK_REQUIRED');
        $dir=getenv('SULB_CURRENT_BACKUP_DIR')?:'';releaseBackupPath($dir);
        if($dir===$argv[2])throw new RuntimeException('RECOVERY_FRESH_BACKUP_DIRECTORY_REQUIRED');
        postbackupNoDdl(scandir($dir));
        if($argv[1]==='--renew') {
            foreach(SULB_BACKUP_RECEIPT_FILES as$name)if(file_exists($dir.'/'.$name)||is_link($dir.'/'.$name))throw new RuntimeException('RECOVERY_FRESH_BACKUP_ALREADY_STARTED');
            foreach(['account-lock-audit.json','worker-status-private.json']as$name) {
                accountPrivate($argv[2].'/'.$name);
                if(file_exists($dir.'/'.$name)||!copy($argv[2].'/'.$name,$dir.'/'.$name)||!chmod($dir.'/'.$name,0600))throw new RuntimeException('RECOVERY_ORIGINAL_AUDIT_COPY_FAILED');
            }
        } else {
            $meta=recoveryPrivateJson($dir.'/backup-metadata.json');
            $manifest=recoveryPrivateJson($dir.'/manifest-private.json');
            $verified=recoveryPrivateJson($dir.'/backup-verification.json');
            releaseBackupChecks($manifest,$verified,$meta);
            if(($meta['approved_commit']??null)!==$head||!is_int($meta['created_unix']??null)||$meta['created_unix']>time()||time()-$meta['created_unix']>3600)throw new RuntimeException('UPGRADE_BACKUP_WINDOW_REQUIRED');
        }
        foreach(['account-lock-audit.json','worker-status-private.json']as$name) {
            accountPrivate($dir.'/'.$name);
            if(hash_file('sha256',$dir.'/'.$name)!==hash_file('sha256',$argv[2].'/'.$name))throw new RuntimeException('RECOVERY_ORIGINAL_AUDIT_CHANGED');
        }
        $audit=$dir.'/postbackup-renewal-'.bin2hex(random_bytes(8));if(!mkdir($audit,0700))throw new RuntimeException('RECOVERY_AUDIT_CREATE_FAILED');
        $marker='/run/sulb-release.fence';
        foreach(['permit.json','processes.json','prebackup-recovery.json','postbackup-recovery.json']as$name) {
            if(!file_exists($marker.'/'.$name))continue;
            accountPrivate($marker.'/'.$name);
            if(!copy($marker.'/'.$name,$audit.'/'.$name)||!chmod($audit.'/'.$name,0600)
                ||hash_file('sha256',$marker.'/'.$name)!==hash_file('sha256',$audit.'/'.$name))throw new RuntimeException('RECOVERY_AUDIT_RETAIN_FAILED');
        }
        $proof=postbackupInspect($argv[2],$head,$r);
        historyPrivateJson($audit.'/renewed-processes.json',$proof['processes']+['created_unix'=>time()]);
        historyPrivateJson($audit.'/renewed-permit.json',['deployment_authorized'=>true,'database'=>'sulbprod','created_unix'=>time(),'approved_commit'=>$head,'allowed_entry_sha256'=>recoveryEntries($head)]);
        historyPrivateJson($audit.'/renewal.json',['approved_commit'=>$head,'source_directory'=>$argv[2],'destination_directory'=>$dir,
            'permit_sha256'=>hash_file('sha256',$audit.'/renewed-permit.json'),'prior_backup_files_sha256'=>$proof['prior_backup_files_sha256'],'original_files_retained'=>true,'live_verified_at_utc'=>gmdate('c')]);
        foreach(['renewed-processes.json'=>'processes.json','renewal.json'=>'postbackup-recovery.json','renewed-permit.json'=>'permit.json']as$from=>$to) {
            $tmp=$marker.'/.postbackup-'.bin2hex(random_bytes(8));
            if(!copy($audit.'/'.$from,$tmp)||!chmod($tmp,0600)||!rename($tmp,$marker.'/'.$to))throw new RuntimeException('RECOVERY_ATOMIC_PUBLICATION_FAILED');
        }
        verifyReleaseProcessFence($r);
        echo json_encode(['postbackup_recovery'=>'RENEWED','fresh_backup_directory'=>$dir,'prior_evidence_preserved'=>true,'write_fence_retained'=>true]).PHP_EOL;return 0;
    } catch(Throwable $e) {
        $reason=preg_match('/^[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'RECOVERY_PRIVATE_CHECK_FAILED';
        echo json_encode(['postbackup_recovery'=>'BLOCKED','reason'=>$reason,'retain_write_fence'=>true]).PHP_EOL;return 78;
    }
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__)exit(postbackupCli($argv));

