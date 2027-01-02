<?php
/** Current database only. No app build, assets archive, maintenance or production DDL. */
require_once __DIR__.'/inspect.php';
ini_set('display_errors','0'); ini_set('log_errors','0'); umask(0077);
try {
    commercialRequire(count($argv)===4 && PHP_OS_FAMILY==='Linux' && posix_geteuid()===0 && getcwd()==='/home/sulb-release','UPDATE_CAPTURE_CONTEXT_REQUIRED');
    [$script,$work,$backup,$tool]=$argv;
    commercialRequire((bool)preg_match('#^/home/sulb-release-staging/update-[a-f0-9]{16}$#D',$work) && realpath($work)===$work,'UPDATE_PREPARED_PATH_REQUIRED');
    releaseBackupPath($backup);
    commercialRequire($tool===trim((string)shell_exec('git -C /home/sulb-release rev-parse HEAD')),'UPDATE_TOOL_MISMATCH');
    commercialRequire(!file_exists('/run/sulb-release.fence') && !file_exists(COMMERCIAL_BACK.'/storage/framework/down'),'UPDATE_EXISTING_WINDOW_STOP');
    commercialRequire(posix_setrlimit(POSIX_RLIMIT_CORE,0,0),'UPDATE_CORE_DUMPS_NOT_DISABLED');
    $binding=commercialPrivate($work.'/database-binding-'.$tool.'.json');
    $receipt=commercialPrivate($work.'/prepared-private.json');
    commercialRequire($binding['prepared_receipt_sha256']===hash_file('sha256',$work.'/prepared-private.json') && $binding['verification_tool_commit']===$tool && $binding['application_commit']===commercialPlan()['application_commit'],'UPDATE_BUILD_BINDING_CHANGED');
    $db=releaseAdminConnection(); $identity=commercialSource($db);
    $inventory=historyInventory($db); $shape=historyInventoryHash($inventory);
    $review=commercialPrivate($work.'/database-review-private.json');
    commercialRequire($shape===$review['current']['schema_sha256'],'UPDATE_PREPARED_SCHEMA_DRIFT');
    commercialBefore(commercialMetadata($db));
    $q=$db->prepare('SELECT COUNT(*) FROM migrations WHERE migration IN (?,?)');$q->execute(array_column(commercialPlan()['migrations'],'name'));
    commercialRequire((int)$q->fetchColumn()===0,'UPDATE_MIGRATION_ALREADY_PRESENT');
    commercialRequire((int)$db->query('SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()')->fetchColumn()===0 && (int)$db->query('SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()')->fetchColumn()===0,'UPDATE_ROUTINE_EVENT_REVIEW_REQUIRED');
    $objects=[];
    foreach($db->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME')->fetchAll(PDO::FETCH_COLUMN) as $name){$r=$db->query('SHOW CREATE TRIGGER '.historyId($name))->fetch(PDO::FETCH_ASSOC);$objects[]=['name'=>$name,'sql'=>$r['SQL Original Statement']];}
    $keyDir='/home/mgye-api-sulb/sulb-history-keys';
    if(!file_exists($keyDir) && !is_link($keyDir)){commercialRequire(mkdir($keyDir,0700),'UPDATE_KEY_DIRECTORY_CREATE_FAILED');}
    commercialRequire(realpath($keyDir)===$keyDir && fileowner($keyDir)===0 && (fileperms($keyDir)&0077)===0,'UPDATE_PRIVATE_KEY_DIRECTORY_REQUIRED');
    $keyFile=$keyDir.'/'.substr(basename($backup),strlen('sulb-release-backup.')).'.key';
    if(is_file($backup.'/backup-metadata.json')){
        $meta=commercialPrivate($backup.'/backup-metadata.json');$manifest=commercialPrivate($backup.'/manifest-private.json');accountPrivate($keyFile);accountPrivate($backup.'/snapshot.enc');
        commercialRequire(lstat($keyFile)['nlink']===1 && lstat($backup.'/snapshot.enc')['nlink']===1 && $meta['server_uuid']===$identity['uuid'] && $meta['schema_sha256']===$shape && $meta['prepared_receipt_sha256']===$binding['prepared_receipt_sha256'] && $meta['verification_tool_commit']===$tool,'UPDATE_EXISTING_SNAPSHOT_BINDING_REQUIRED');
        $key=file_get_contents($keyFile);historyVerify($backup.'/snapshot.enc',$key,$manifest);
        commercialRequire($meta['objects_sha256']===hash_file('sha256',$backup.'/schema-objects.enc'),'UPDATE_OBJECTS_CHANGED');sodium_memzero($key);
        echo json_encode(['backup_capture'=>'REUSED_AUTHENTICATED','production_rows_written'=>false]).PHP_EOL;exit(0);
    }
    commercialRequire(!file_exists($backup.'/snapshot.enc') && !file_exists($keyFile),'UPDATE_PARTIAL_BACKUP_PRESERVED_REVIEW_REQUIRED');
    $free=(int)disk_free_space($backup);$estimate=array_sum(array_column($inventory,'estimated_bytes'));
    commercialRequire($free>max(8589934592,$estimate*8+4294967296),'UPDATE_DATABASE_BACKUP_HEADROOM_REQUIRED');
    $key=sodium_crypto_secretstream_xchacha20poly1305_keygen();$f=fopen($keyFile,'xb');commercialRequire((bool)$f,'UPDATE_NEW_KEY_REQUIRED');chmod($keyFile,0600);historyWriteAll($f,$key);fflush($f);fsync($f);fclose($f);
    $manifest=historyCapture($db,$backup.'/snapshot.enc',$key,min($estimate*3+536870912,intdiv($free-4294967296,6)),null,['inventory_sha256'=>$shape]);
    historyVerify($backup.'/snapshot.enc',$key,$manifest);
    commercialRequire(historyInventoryHash(historyInventory($db))===$shape && commercialMetadata($db)===$review['metadata'],'UPDATE_SCHEMA_CHANGED_DURING_CAPTURE');
    historyPrivateJson($backup.'/manifest-private.json',$manifest);
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);$cipher=$nonce.sodium_crypto_secretbox(json_encode($objects,JSON_THROW_ON_ERROR),$nonce,$key);
    $f=fopen($backup.'/schema-objects.enc','xb');commercialRequire((bool)$f,'UPDATE_NEW_OBJECTS_FILE_REQUIRED');chmod($backup.'/schema-objects.enc',0600);historyWriteAll($f,$cipher);fflush($f);fsync($f);fclose($f);sodium_memzero($key);
    historyPrivateJson($backup.'/backup-metadata.json',$binding+['format'=>'SULB_UPDATE_DATABASE_BACKUP_V1','created_unix'=>time(),'server_uuid'=>$identity['uuid'],'schema_sha256'=>$shape,'archive_sha256'=>$manifest['file_sha256'],'consistent_snapshot'=>true,'objects_sha256'=>hash_file('sha256',$backup.'/schema-objects.enc'),'production_restore_authorized'=>false,'production_rows_written'=>false]);
    echo json_encode(['backup_capture'=>'PASS','production_rows_written'=>false,'migrations_executed'=>0]).PHP_EOL;
}catch(Throwable $e){echo json_encode(['backup_capture'=>'BLOCKED','reason'=>preg_match('/^[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'UPDATE_PRIVATE_CAPTURE_FAILURE','production_rows_written'=>false]).PHP_EOL;exit(78);}
