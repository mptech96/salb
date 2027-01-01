<?php

require_once __DIR__.'/inspect.php';
$n = 0;
$ok = function ($x) use (&$n) {
    if (! $x) {
        throw new RuntimeException('UPDATE_BACKUP_TEST_FAILED');
    }$n++;
};
$hash = str_repeat('a', 64);
$current = ['uuid' => 'synthetic-uuid', 'schema_sha256' => $hash, 'tables' => ['synthetic' => ['rows' => 2, 'xor' => 'synthetic', 'sum' => 'synthetic']]];
$manifest = ['file_sha256' => $hash, 'inventory_sha256' => $hash, 'tables' => $current['tables']];
$meta = ['format' => 'SULB_ENCRYPTED_RELEASE_BACKUP_V1', 'server_uuid' => 'synthetic-uuid', 'consistent_snapshot' => true, 'archive_sha256' => $hash];
$proof = ['backup_restore_verification' => 'PASS', 'production_connected' => false, 'owned_server_stopped' => true, 'host_production_identities_unchanged' => true, 'archive_sha256' => $hash];
$ok(updateBackupReasons($manifest, $meta, $proof, $current) === []);
foreach (['server_uuid' => 'different', 'format' => 'UNKNOWN', 'consistent_snapshot' => false, 'archive_sha256' => str_repeat('b', 64)] as $key => $value) {
    $ok(updateBackupReasons($manifest, array_replace($meta, [$key => $value]), $proof, $current) !== []);
}
foreach (['production_connected' => true, 'owned_server_stopped' => false, 'host_production_identities_unchanged' => false, 'backup_restore_verification' => 'PENDING', 'archive_sha256' => str_repeat('b', 64)] as $key => $value) {
    $ok(updateBackupReasons($manifest, $meta, array_replace($proof, [$key => $value]), $current) !== []);
}
$ok(in_array('CURRENT_ROWS_DIFFER', updateBackupReasons($manifest, $meta, $proof, array_replace($current, ['tables' => []])), true));
$ok(in_array('SCHEMA_CHANGED', updateBackupReasons($manifest, $meta, $proof, array_replace($current, ['schema_sha256' => str_repeat('b', 64)])), true));
$ok(updateBackupReasons(array_replace($manifest, ['file_sha256' => null]), array_replace($meta, ['archive_sha256' => null]), array_replace($proof, ['archive_sha256' => null]), $current) !== []);
$ok(in_array('VERIFIED_CURRENT_BACKUP_REQUIRED', updatePendingGates([]), true));
$ok(in_array('CURRENT_SNAPSHOT_TWO_MIGRATION_REHEARSAL_REQUIRED', updatePendingGates([['new_migrations_rehearsed' => false]]), true));
$ok(updatePendingGates([['new_migrations_rehearsed' => true]]) === ['FINAL_OWNER_APPROVAL', 'LIVE_ACTIVATION_PLAN_REVIEW']);
echo json_encode(['backup_reuse_tests' => 'PASS', 'assertions' => $n, 'database_connections' => 0, 'production_changes' => false]).PHP_EOL;
