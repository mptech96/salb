<?php
/** Safe upgrade failure projection and read-only inspection of an existing stopped attempt. */
function safeUpgradeFailure(Throwable $error,string $stage): array {
    $message=$error->getMessage();
    $safe=preg_match('/^(?:UPGRADE|RELEASE|TRUSTED|LIVE|DERIVED|CURRENT_BACKUP|HISTORY)_[A-Z0-9_]+$/D',$message);
    return ['upgrade_status'=>'BLOCKED','reason'=>$safe?$message:'UPGRADE_PRIVATE_FAILURE',
        'stage'=>$stage,'exception_class'=>get_class($error),
        'automatic_database_restore'=>false,'retain_write_fence'=>true];
}

function inspectStoppedUpgrade(): int {
    if (PHP_OS_FAMILY!=='Linux' || posix_geteuid()!==0 || getcwd()!=='/home/sulb-release') {
        throw new RuntimeException('UPGRADE_INSPECTION_ROOT_REQUIRED');
    }
    require_once __DIR__.'/release-backup.php';
    require_once __DIR__.'/release-qualification.php';
    require_once __DIR__.'/production-schema-gate.php';
    $release=json_decode(file_get_contents(__DIR__.'/release.json'),true,512,JSON_THROW_ON_ERROR);
    verifyReleaseQualificationBindings($release,dirname(__DIR__,2));
    $dir='/home/mgye-api-sulb/sulb-release-backup.a744a4784d95555a';
    releaseBackupPath($dir);
    $checks=[];
    $check=function(string $name,callable $read)use(&$checks) {
        try {$read();$checks[$name]='PASS';}
        catch (Throwable $error) {$checks[$name]=safeUpgradeFailure($error,$name)['reason'];}
    };
    $read=function(string $file):array {
        accountPrivate($file);
        if(filesize($file)>1048576)throw new RuntimeException('UPGRADE_PRIVATE_JSON_TOO_LARGE');
        return json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    };
    $previous=$read($dir.'/migration-summary.json');
    // Do not infer the original exception from today's expired receipts.
    $original=['reason'=>null,'stage_recorded'=>false,'original_exception_recorded'=>false];
    if (is_string($previous['reason']??null) && preg_match('/^[A-Z][A-Z0-9_]+$/D',$previous['reason'])) {
        $original['reason']=$previous['reason'];
        $original['stage_recorded']=is_string($previous['stage']??null);
        $original['original_exception_recorded']=is_string($previous['exception_class']??null);
    }
    $check('no_ddl_or_copy_markers',function()use($dir) {
        foreach(['ordered-upgrade-events.jsonl','application-copy-started','derived-events-private.jsonl','derived-applied-private.json','postcheck-private.json','release-summary.json']as$name) {
            if(file_exists($dir.'/'.$name)||is_link($dir.'/'.$name))throw new RuntimeException('UPGRADE_PARTIAL_EXECUTION_REVIEW_REQUIRED');
        }
    });
    $check('captured_backup_receipt',function()use($dir,$read,$release) {
        $proof=$read($dir.'/upgrade-authorization.json');
        validateBackupReceiptFiles($dir,$proof,$release,dirname(__DIR__,2));
    });
    $check('trusted_candidate_paths',function() {
        foreach(['backend','ops/sulb-rc']as$relative) {
            $path=dirname(__DIR__,2).'/'.$relative;
            if(is_link($path)||fileowner($path)!==0||(fileperms($path)&0022)!==0)throw new RuntimeException('TRUSTED_CANDIDATE_OWNERSHIP_REQUIRED');
        }
        foreach(['backend/.env','backend/.env.testing','backend/bootstrap/cache/config.php']as$relative) {
            $path=dirname(__DIR__,2).'/'.$relative;
            if(file_exists($path)||is_link($path))throw new RuntimeException('TRUSTED_CANDIDATE_ENV_OR_CACHE_FORBIDDEN');
        }
    });
    $check('live_environment',function()use(&$checks) {
        if(($checks['trusted_candidate_paths']??null)!=='PASS')throw new RuntimeException('TRUSTED_CANDIDATE_OWNERSHIP_REQUIRED');
        require_once dirname(__DIR__,2).'/backend/vendor/autoload.php';
        $file='/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech/.env';
        if(is_link($file)||!is_readable($file))throw new RuntimeException('LIVE_ENV_NOT_READABLE');
        $values=\Dotenv\Dotenv::parse(file_get_contents($file));
        if(($values['APP_ENV']??null)!=='production')throw new RuntimeException('LIVE_PRODUCTION_ENV_REQUIRED');
    });
    $admin=releaseAdminConnection();
    $check('live_account_and_session_fence',fn()=>verifyReleaseFence($admin,$release));
    $check('live_process_receipt',fn()=>verifyReleaseProcessFence($release));
    $check('live_process_drain',function()use($release,$read) {
        $prior=$read('/run/sulb-release.fence/processes.json');
        $current=releaseProcessSnapshot($release,true);
        releaseAssertProcessDrain($prior,$current,'releaseProcess');
    });
    $check('no_active_upgrade_lock',function()use($admin) {
        if($admin->query("SELECT IS_USED_LOCK('sulb-full-release-18')")->fetchColumn()!==null)throw new RuntimeException('UPGRADE_ALREADY_RUNNING');
    });
    $check('current_schema_before_ddl',fn()=>verifyProductionSchemaFingerprint($admin,$release['expected_production_schema_sha256']));
    $check('no_recorded_18_migrations',function()use($admin) {
        $plan=\Sulb\Release\ProductionUpgradeExecutor::plan(dirname(__DIR__,2));
        $names=array_column($plan,'repository_name');
        $stmt=$admin->prepare('SELECT COUNT(*) FROM sulbprod.migrations WHERE migration IN ('.implode(',',array_fill(0,count($names),'?')).')');
        $stmt->execute($names);
        if((int)$stmt->fetchColumn()!==0)throw new RuntimeException('UPGRADE_PARTIAL_EXECUTION_REVIEW_REQUIRED');
    });
    echo json_encode(['stopped_upgrade_inspection'=>'COMPLETE','original_failure'=>$original,
        'current_checks'=>$checks,'original_failure_reconstructed'=>false,
        'laravel_bootstrapped'=>false,'database_rows_written'=>false,'services_changed'=>false,
        'timestamps_changed'=>false,'recovery_execution_allowed'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
    return 0;
}

