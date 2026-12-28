<?php
/** PREPARATION ONLY. No production DELETE/UPDATE/DDL or service/account changes. */
const RESET_BASE='/home/sulb-release';
const RESET_SOURCE='9d799a03eccfc05b70581fc61aa92f2cca05464e';
function resetPrivateDir(string $p):void {
    if(!preg_match('#^/home/mgye-api-sulb/sulb-reset-review\.[a-f0-9]{16}$#D',$p)||realpath($p)!==$p||is_link($p)||fileowner($p)!==0||(fileperms($p)&0077)!==0)throw new RuntimeException('RESET_PRIVATE_REVIEW_REQUIRED');
}
function resetCli(array $argv):int {
    ini_set('display_errors','0');ini_set('log_errors','0');umask(0077);$stage='CONTEXT';$work=null;$db=null;
    try{
        if(PHP_OS_FAMILY!=='Linux'||posix_geteuid()!==0||getcwd()!==RESET_BASE||!posix_setrlimit(POSIX_RLIMIT_CORE,0,0)||!in_array($argv[1]??'',['--inventory','--backup'],true)||count($argv)!==($argv[1]==='--inventory'?2:3))throw new RuntimeException('RESET_PREPARATION_CONTEXT_REQUIRED');
        if(trim((string)shell_exec('git -C /home/sulb-release rev-parse HEAD'))!==RESET_SOURCE)throw new RuntimeException('RESET_SOURCE_CHANGED');
        require_once RESET_BASE.'/ops/sulb-rc/release-backup.php';
        require_once __DIR__.'/../sulb-rc/clean-prepare.php';
        $stage='READ_ONLY_DATABASE';$db=releaseAdminConnection();$identity=$db->query('SELECT DATABASE() db,@@server_uuid uuid,VERSION() version,@@version_comment distribution')->fetch(PDO::FETCH_ASSOC);
        if($identity['db']!=='sulbprod'||!str_starts_with($identity['version'],'8.4.')||stripos($identity['distribution'],'Percona')===false)throw new RuntimeException('RESET_SOURCE_IDENTITY_REQUIRED');
        $release=json_decode(file_get_contents(RESET_BASE.'/ops/sulb-rc/release.json'),true,512,JSON_THROW_ON_ERROR);verifyReleaseSourceUuid($db,$release);
        $db->exec('SET SESSION TRANSACTION READ ONLY');$db->exec('SET SESSION max_execution_time=30000');
        $inventory=historyInventory($db);$shape=historyInventoryHash($inventory);
        if($argv[1]==='--inventory'){
            $work='/home/mgye-api-sulb/sulb-reset-review.'.bin2hex(random_bytes(8));if(!mkdir($work,0700))throw new RuntimeException('RESET_NEW_REVIEW_REQUIRED');
            $fk=$db->query("SELECT k.CONSTRAINT_NAME,k.TABLE_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,k.ORDINAL_POSITION,r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.TABLE_NAME,k.CONSTRAINT_NAME,k.ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
            $triggers=$db->query('SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME')->fetchAll(PDO::FETCH_ASSOC);
            $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');$counts=[];
            try{foreach($inventory as$table=>$definition)$counts[$table]=(int)$db->query('SELECT COUNT(*) FROM '.historyId($table))->fetchColumn();}finally{$db->exec('ROLLBACK');}
            $private=['format'=>'SULB_RESET_INVENTORY_V1','source_commit'=>RESET_SOURCE,'created_unix'=>time(),'identity'=>$identity,'schema_sha256'=>$shape,'inventory'=>$inventory,'foreign_keys'=>$fk,'triggers'=>$triggers,'counts'=>$counts,'deletion_authorized'=>false];
            historyPrivateJson($work.'/inventory-private.json',$private);
            echo json_encode(['reset_inventory'=>'PASS','review_directory'=>$work,'schema_sha256'=>$shape,'table_count'=>count($inventory),'foreign_key_columns'=>count($fk),'trigger_count'=>count($triggers),'rows_by_table'=>$counts,'production_changed'=>false,'deletion_authorized'=>false],JSON_PRETTY_PRINT).PHP_EOL;return 0;
        }
        $work=$argv[2];resetPrivateDir($work);accountPrivate($work.'/inventory-private.json');$previous=json_decode(file_get_contents($work.'/inventory-private.json'),true,512,JSON_THROW_ON_ERROR);
        if($previous['identity']['uuid']!==$identity['uuid']||$previous['schema_sha256']!==$shape)throw new RuntimeException('RESET_INVENTORY_DRIFT');
        $stage='ENCRYPTED_CURRENT_BACKUP';$estimated=array_sum(array_column($inventory,'estimated_bytes'));$free=(int)disk_free_space('/home');if($free<max(17179869184,$estimated*8+8589934592))throw new RuntimeException('RESET_DISK_HEADROOM_REQUIRED');
        if(file_exists($work.'/backup-started-private.json'))throw new RuntimeException('RESET_EXISTING_BACKUP_REVIEW_REQUIRED');
        $token=bin2hex(random_bytes(8));$backup='/home/mgye-api-sulb/sulb-release-backup.'.$token;$keys='/home/mgye-api-sulb/sulb-history-keys';
        if(is_link($keys)||!is_dir($keys)||fileowner($keys)!==0||(fileperms($keys)&0077)!==0||!mkdir($backup,0700))throw new RuntimeException('RESET_BACKUP_PRIVATE_ROOT_REQUIRED');
        historyPrivateJson($work.'/backup-started-private.json',['backup_directory'=>$backup,'source_schema_sha256'=>$shape,'created_unix'=>time(),'production_restore_authorized'=>false]);
        $key=sodium_crypto_secretstream_xchacha20poly1305_keygen();$f=fopen($keys.'/'.$token.'.key','xb');if(!$f)throw new RuntimeException('RESET_NEW_KEY_REQUIRED');chmod($keys.'/'.$token.'.key',0600);historyWriteAll($f,$key);fflush($f);fsync($f);fclose($f);
        $manifest=historyCapture($db,$backup.'/snapshot.enc',$key,min($estimated*3+536870912,intdiv($free-4294967296,6)),null,['inventory_sha256'=>$shape]);historyVerify($backup.'/snapshot.enc',$key,$manifest);
        historyPrivateJson($backup.'/manifest-private.json',$manifest);historyPrivateJson($backup.'/source-inventory.json',$inventory);$db=null;
        foreach(['backend'=>'/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech','frontend'=>'/home/mgye-sulb/htdocs/sulb.mgye.tech']as$name=>$path){captureReleaseAssets($path,$backup.'/'.$name.'.assets.enc',$key,$backup.'/assets-private.log');verifyReleaseAssets($backup.'/'.$name.'.assets.enc',$key,$backup.'/assets-private.log');}sodium_memzero($key);
        historyPrivateJson($backup.'/backup-metadata.json',['format'=>'SULB_POST_DDL_BACKUP_V1','consistent_snapshot'=>true,'schema_sha256'=>$shape,'code_archives_verified'=>true,'archive_sha256'=>$manifest['file_sha256'],'source_commit'=>RESET_SOURCE,'created_unix'=>time(),'purpose'=>'PRE_RESET_PROTECTED_CAPTURE','production_restore_authorized'=>false]);
        $stage='ACTUAL_ISOLATED_RESTORE';cleanRun(['python3',RESET_BASE.'/ops/sulb-rc/history-stage.py','--verify-release-backup',$backup],$work.'/restore-private.log',RESET_BASE);
        accountPrivate($backup.'/backup-verification.json');$proof=json_decode(file_get_contents($backup.'/backup-verification.json'),true,512,JSON_THROW_ON_ERROR);releaseBackupChecks($manifest,$proof,['consistent_snapshot'=>true,'code_archives_verified'=>true]);
        $result=['reset_backup'=>'PASS','backup_directory'=>$backup,'archive_sha256'=>$manifest['file_sha256'],'current_rows_by_table'=>array_map(fn($s)=>$s['rows'],$manifest['tables']),'actual_isolated_restore'=>'PASS','production_schema_or_rows_written'=>false,'services_changed'=>false,'deletion_authorized'=>false];historyPrivateJson($work.'/backup-private.json',$result);echo json_encode($result,JSON_PRETTY_PRINT).PHP_EOL;return 0;
    }catch(Throwable $e){if($db)try{$db->exec('ROLLBACK');}catch(Throwable){}echo json_encode(['reset_preparation'=>'BLOCKED','stage'=>$stage,'reason'=>preg_match('/^[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'RESET_PRIVATE_PREPARATION_FAILURE','review_directory'=>$work,'production_changed'=>false,'deletion_authorized'=>false]).PHP_EOL;return 78;}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__)exit(resetCli($argv));
