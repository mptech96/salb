<?php

use App\Support\ReleaseWriteFence;

require_once __DIR__.'/../sulb-commercial/runtime.php';
require_once __DIR__.'/../sulb-rc/history-native-context.php';
require_once __DIR__.'/schema-compare.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
$stage = 'VERIFY_NATIVE_CONTEXT';
$result = ['commercial_rehearsal' => 'BLOCKED', 'snapshot_restore_rehearsal' => 'BLOCKED', 'production_connected' => false];
try {
    commercialRequire(count($argv) === 9, 'COMMERCIAL_RESTORE_ARGUMENTS_REQUIRED');
    [$script,$socket,$dir,$archive,$keyFile,$manifestFile,$context,$output,$oldRoot] = $argv;
    verifyHistoryNativeContext($context, $socket, $dir);
    $work = dirname($output);
    commercialRequire((bool) preg_match('#^/home/mgye-api-sulb/sulb-history-restore-[a-f0-9]{16}$#D', $work) && realpath($work) === $work && $oldRoot === $work.'/previous-code/backend', 'COMMERCIAL_PRIVATE_RESTORE_SCOPE');
    foreach ([$archive, $keyFile, $manifestFile, $context] as $f) {
        $st = lstat($f);
        commercialRequire(dirname($f) === $work && is_file($f) && ! is_link($f) && $st['uid'] === 0 && $st['nlink'] === 1 && ($st['mode'] & 0077) === 0, 'COMMERCIAL_PRIVATE_RESTORE_FILE_REQUIRED');
    }$key = file_get_contents($keyFile);
    $manifest = commercialPrivate($manifestFile);
    $stage = 'AUTHENTICATE_SNAPSHOT';
    $sourceInventory = updateAuthenticatedInventory($archive, $key, $manifest);
    $meta = commercialPrivate($work.'/backup-metadata.json');
    commercialRequire(($meta['format'] ?? null) === 'SULB_UPDATE_DATABASE_BACKUP_V1' && $meta['application_commit'] === commercialPlan()['application_commit'] && $meta['archive_sha256'] === $manifest['file_sha256'] && $meta['objects_sha256'] === hash_file('sha256', $work.'/schema-objects.enc'), 'UPDATE_BACKUP_BINDING_REQUIRED');
    $stage = 'CREATE_OWNED_CLONE';
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true, PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false];
    $admin = new PDO('mysql:unix_socket='.$socket, 'root', '', $options);
    $owned = 'sulb_ship_test_'.bin2hex(random_bytes(8));
    $admin->exec('CREATE DATABASE '.historyId($owned).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = new PDO('mysql:unix_socket='.$socket.';dbname='.$owned, 'root', '', $options);
    $stage = 'RESTORE_DATABASE_ROWS';
    $proof = historyRestore($db, $owned, $dir, $archive, $key, $manifest);
    commercialRequire($proof['foreign_key_orphans'] === 0, 'COMMERCIAL_RESTORE_ORPHANS');
    $stage = 'RESTORE_SCHEMA_OBJECTS';
    $cipher = file_get_contents($work.'/schema-objects.enc');
    $nonce = substr($cipher, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain = sodium_crypto_secretbox_open(substr($cipher, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
    commercialRequire($plain !== false, 'COMMERCIAL_OBJECTS_AUTHENTICATION_FAILED');
    $objects = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
    foreach ($objects as $o) {
        $sql = preg_replace('/^CREATE\s+DEFINER\s*=\s*`[^`]+`@`[^`]+`\s+/i', 'CREATE ', $o['sql']);
        $sql = str_replace('`sulbprod`.', '`'.$owned.'`.', $sql);
        commercialRequire((bool) preg_match('/^CREATE\s+TRIGGER\s/i', $sql), 'COMMERCIAL_TRIGGER_DDL_SCOPE');
        $db->exec($sql);
    }sodium_memzero($key);
    $stage = 'CHECK_RESTORED_SCHEMA_AND_ROWS';
    $before = commercialMetadata($db);
    commercialBefore($before);
    $rows = commercialRowProof($db, $before);
    $restoredInventory = historyInventory($db);
    $schemaComparison = updateSchemaComparison($sourceInventory, $restoredInventory, updateCollationCharsets($db));
    $schemaComparison['original_inventory_hash_matches'] = hash_equals($manifest['inventory_sha256'], historyInventoryHash($restoredInventory));
    historyPrivateJson($work.'/schema-comparison.json', $schemaComparison);
    $result['schema_comparison'] = $schemaComparison;
    commercialRequire($schemaComparison['match'], 'COMMERCIAL_RESTORED_SOURCE_SCHEMA_MISMATCH');
    commercialIntegrity($db);
    // The native context is granted to this exact PDO; host production sockets are masked.
    putenv('APP_ENV=testing');
    putenv('APP_KEY=base64:'.base64_encode(random_bytes(32)));
    putenv('APP_CONFIG_CACHE='.$work.'/no-config.php');
    putenv('APP_ROUTES_CACHE='.$work.'/no-routes.php');
    putenv('DB_URL=');
    putenv('DB_CONNECTION=mysql');
    putenv('DB_HOST=127.0.0.1');
    putenv('DB_PORT=1');
    putenv('DB_DATABASE='.$owned);
    putenv('DB_USERNAME=root');
    putenv('DB_PASSWORD=');
    putenv('DB_SOCKET='.$socket);
    putenv('CACHE_STORE=array');
    putenv('SESSION_DRIVER=array');
    putenv('QUEUE_CONNECTION=sync');
    $root = dirname(__DIR__, 2).'/backend';
    $loader = require $root.'/vendor/autoload.php';
    $loader->setPsr4('App\\', [$root.'/app/']);
    foreach ($loader->getClassMap() as $class => $file) {
        if (str_starts_with($class, 'App\\')) {
            $target = $root.'/app/'.substr(str_replace('\\', '/', $class), 4).'.php';
            if (is_file($target)) {
                $loader->addClassMap([$class => $target]);
            }
        }
    }ReleaseWriteFence::permitOwnedQa($db, $context, $socket, $dir, $owned);
    $app = commercialBootstrap($root, $db);
    foreach (commercialPlan()['migrations'] as $r) {
        commercialRequire(hash_file('sha256', dirname(__DIR__, 2).'/'.$r['path']) === $r['sha256'], 'COMMERCIAL_MIGRATION_SOURCE_CHANGED');
    }
    $stage = 'REHEARSE_EXACT_TWO_MIGRATIONS';
    $app->make('migrator')->run(array_map(fn ($r) => dirname(__DIR__, 2).'/'.$r['path'], commercialPlan()['migrations']), ['step' => false]);
    $stage = 'VERIFY_POST_MIGRATION_INTEGRITY';
    $after = commercialMetadata($db);
    commercialAfter($before, $after);
    commercialRequire(commercialRowProof($db, $before) === $rows, 'COMMERCIAL_HISTORICAL_ROWS_CHANGED');
    commercialIntegrity($db);
    commercialRequire(commercialNoNewMeanings($db), 'COMMERCIAL_UNEXPECTED_NEW_DATA');
    historyPrivateJson($work.'/commercial-old-boot-context.json', ['database' => $owned, 'socket' => $socket, 'datadir' => $dir, 'native_context' => $context, 'old_root' => $oldRoot]);
    // Old-code boot runs in a fresh direct PID1 child before synthetic new feature data exists.
    $result = ['commercial_rehearsal' => 'PASS', 'snapshot_restore_rehearsal' => 'PASS', 'application_commit' => commercialPlan()['application_commit'], 'archive_sha256' => $manifest['file_sha256'], 'source_schema_sha256' => $manifest['inventory_sha256'], 'old_columns_and_rows_preserved' => true, 'exact_migration_scope' => true, 'foreign_key_orphans' => 0, 'production_connected' => false, 'migrations' => commercialPlan()['migrations'], 'prepared_receipt_sha256' => $meta['prepared_receipt_sha256'], 'preparation_tool_commit' => $meta['preparation_tool_commit'], 'capture_tool_commit' => $meta['verification_tool_commit'], 'verification_tool_commit' => commercialPrivate($work.'/launch.json')['tool_commit'], 'schema_comparison' => $schemaComparison, 'financial_tests_repeated' => false, 'old_code_boot_after_schema' => 'PENDING'];
} catch (Throwable$e) {
    $result['failure'] = commercialFailureSummary($e, $stage);
    $result['reason'] = preg_match('/^[A-Z0-9_]+$/D', $e->getMessage()) ? $e->getMessage() : 'COMMERCIAL_PRIVATE_RESTORE_FAILURE';
}
if (isset($output)) {
    historyPrivateJson($output, $result);
}echo json_encode($result).PHP_EOL;
exit($result['commercial_rehearsal'] === 'PASS' ? 0 : 78);
