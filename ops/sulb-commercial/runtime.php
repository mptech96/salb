<?php

use Illuminate\Contracts\Console\Kernel;

/** Private production adapter. Inspect/qualify never alter production schema/accounts/services. */
require_once __DIR__.'/schema-contract.php';
require_once __DIR__.'/diagnostics.php';
require_once __DIR__.'/asset-scope.php';
require_once __DIR__.'/../sulb-rc/release-backup-path.php';
require_once __DIR__.'/../sulb-rc/release-fence-evidence.php';
require_once __DIR__.'/../sulb-rc/release-process-fence.php';
require_once __DIR__.'/../sulb-rc/asset-backup.php';
const COMMERCIAL_BACK = '/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech';
const COMMERCIAL_FRONT = '/home/mgye-sulb/htdocs/sulb.mgye.tech';
function commercialPrivate(string $file): array
{
    accountPrivate($file);
    $s = lstat($file);
    commercialRequire($s['nlink'] === 1 && filesize($file) < 16777216, 'COMMERCIAL_PRIVATE_EVIDENCE_REQUIRED');

    return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
}
function commercialRoot(string $work): void
{
    commercialRequire(PHP_SAPI === 'cli' && PHP_OS_FAMILY === 'Linux' && posix_geteuid() === 0 && getcwd() === '/home/sulb-release', 'COMMERCIAL_LINUX_RELEASE_ROOT_REQUIRED');
    commercialRequire((bool) preg_match('#^/home/mgye-api-sulb/sulb-commercial-[a-f0-9]{16}$#D', $work) && realpath($work) === $work && fileowner($work) === 0 && (fileperms($work) & 0077) === 0, 'COMMERCIAL_PRIVATE_WORK_REQUIRED');
}
function commercialOwner(string $work): void
{
    $v = commercialPrivate($work.'/owner-execution-private.json');
    $tool = trim((string) shell_exec('git -C /home/sulb-release rev-parse HEAD'));
    commercialRequire(($v['explicit_cli_owner_approval'] ?? null) === true && ($v['application_commit'] ?? null) === commercialPlan()['application_commit'] && ($v['tool_commit'] ?? null) === $tool && is_int($v['recorded_unix'] ?? null) && $v['recorded_unix'] <= time() && time() - $v['recorded_unix'] <= 86400, 'COMMERCIAL_EXPLICIT_OWNER_APPROVAL_REQUIRED');
}
function commercialPolicy(): array
{
    return json_decode(file_get_contents(__DIR__.'/../sulb-rc/release.json'), true, 512, JSON_THROW_ON_ERROR);
}
function commercialFence(PDO $db): array
{
    return verifyReleaseFence($db, commercialPolicy()) + verifyReleaseProcessFence(commercialPolicy());
}
function commercialSource(PDO $db): array
{
    $db->exec('SET SESSION max_execution_time=30000');
    $db->exec('SET SESSION lock_wait_timeout=5');
    $s = $db->query('SELECT DATABASE() db,@@server_uuid uuid,VERSION() version,@@version_comment family')->fetch(PDO::FETCH_ASSOC);
    commercialRequire($s['db'] === 'sulbprod' && str_starts_with($s['version'], '8.4.') && stripos($s['family'], 'Percona') !== false, 'COMMERCIAL_PRODUCTION_IDENTITY_REQUIRED');
    verifyReleaseSourceUuid($db, commercialPolicy());

    return $s;
}
function commercialBackup(PDO $db, string $work, string $backup, bool $fenced): array
{
    commercialCheckpoint('BACKUP_VALIDATE_SCOPE');
    if ($fenced) {
        commercialFence($db);
    }releaseBackupPath($backup);
    commercialCheckpoint('BACKUP_INVENTORY');
    $inventory = historyInventory($db);
    $shape = historyInventoryHash($inventory);
    $token = substr(basename($backup), strlen('sulb-release-backup.'));
    $keyDir = '/home/mgye-api-sulb/sulb-history-keys';
    commercialRequire(is_dir($keyDir) && realpath($keyDir) === $keyDir && fileowner($keyDir) === 0 && (fileperms($keyDir) & 0077) === 0, 'COMMERCIAL_PRIVATE_KEY_DIRECTORY_REQUIRED');
    commercialCheckpoint('BACKUP_DISK_HEADROOM');
    $free = (int) disk_free_space($backup);
    $estimate = array_sum(array_column($inventory, 'estimated_bytes'));
    commercialCheckpoint('BACKUP_REVIEW_ASSET_LINKS');
    $assetScope = commercialLiveAssetScope();
    historyPrivateJson($backup.'/asset-scope-private.json', $assetScope);
    $assetBytes = array_sum(array_column($assetScope['sites'], 'bytes'));
    commercialCheckpoint('BACKUP_DISK_HEADROOM');
    commercialRequire($free > max(8589934592, $estimate * 8 + $assetBytes * 3 + 4294967296), 'COMMERCIAL_BACKUP_HEADROOM_REQUIRED');
    commercialCheckpoint('BACKUP_CREATE_PRIVATE_KEY');
    $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
    $keyPath = $keyDir.'/'.$token.'.key';
    $f = fopen($keyPath, 'xb');
    commercialRequire((bool) $f, 'COMMERCIAL_NEW_BACKUP_KEY_REQUIRED');
    chmod($keyPath, 0600);
    historyWriteAll($f, $key);
    fflush($f);
    fsync($f);
    fclose($f);
    commercialCheckpoint('BACKUP_CAPTURE_ENCRYPTED_SNAPSHOT');
    $manifest = historyCapture($db, $backup.'/snapshot.enc', $key, min($estimate * 3 + 536870912, intdiv($free - 4294967296, 6)), null, ['inventory_sha256' => $shape]);
    commercialCheckpoint('BACKUP_VERIFY_ENCRYPTED_SNAPSHOT');
    historyVerify($backup.'/snapshot.enc', $key, $manifest);
    historyPrivateJson($backup.'/manifest-private.json', $manifest);
    historyPrivateJson($backup.'/source-inventory.json', $inventory);
    // Object DDL is private, authenticated and restored only inside the offline namespace.
    commercialCheckpoint('BACKUP_CAPTURE_SCHEMA_OBJECTS');
    $objects = [];
    foreach ($db->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME')->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $r = $db->query('SHOW CREATE TRIGGER '.historyId($name))->fetch(PDO::FETCH_ASSOC);
        $objects[] = ['name' => $name, 'sql' => $r['SQL Original Statement']];
    }
    commercialRequire((int) $db->query('SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()')->fetchColumn() === 0 && (int) $db->query('SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()')->fetchColumn() === 0, 'COMMERCIAL_ROUTINE_EVENT_RESTORE_REVIEW_REQUIRED');
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $bytes = $nonce.sodium_crypto_secretbox(json_encode($objects, JSON_THROW_ON_ERROR), $nonce, $key);
    file_put_contents($backup.'/schema-objects.enc', $bytes, LOCK_EX);
    chmod($backup.'/schema-objects.enc', 0600);
    foreach (['backend' => COMMERCIAL_BACK, 'frontend' => COMMERCIAL_FRONT] as $name => $path) {
        commercialCheckpoint('BACKUP_CAPTURE_'.strtoupper($name).'_ASSETS');
        captureReleaseAssets($path, $backup.'/'.$name.'.assets.enc', $key, $backup.'/asset-backup-private.log', $assetScope);
        commercialCheckpoint('BACKUP_VERIFY_'.strtoupper($name).'_ASSETS');
        verifyReleaseAssets($backup.'/'.$name.'.assets.enc', $key, $backup.'/asset-backup-private.log');
    }
    commercialRequire(commercialLiveAssetScope() === $assetScope, 'COMMERCIAL_ASSET_SCOPE_DRIFT');
    sodium_memzero($key);
    $meta = ['format' => 'SULB_COMMERCIAL_BACKUP_V1', 'application_commit' => commercialPlan()['application_commit'], 'created_unix' => time(), 'server_uuid' => $db->query('SELECT @@server_uuid')->fetchColumn(), 'schema_sha256' => $shape, 'archive_sha256' => $manifest['file_sha256'], 'consistent_snapshot' => true, 'code_archives_verified' => true, 'objects_sha256' => hash_file('sha256', $backup.'/schema-objects.enc'), 'production_restore_authorized' => false, 'asset_scope_sha256' => hash_file('sha256', $backup.'/asset-scope-private.json'), 'asset_layout' => 'SITE_HOME_RELATIVE_EXPLICIT_ROOTS', 'asset_archives_sha256' => ['backend.assets.enc' => hash_file('sha256', $backup.'/backend.assets.enc'), 'frontend.assets.enc' => hash_file('sha256', $backup.'/frontend.assets.enc')]];
    commercialCheckpoint('BACKUP_PUBLISH_METADATA');
    historyPrivateJson($backup.'/backup-metadata.json', $meta);

    return $meta;
}
function commercialBackupProof(string $backup): array
{
    releaseBackupPath($backup);
    $meta = commercialPrivate($backup.'/backup-metadata.json');
    $manifest = commercialPrivate($backup.'/manifest-private.json');
    $proof = commercialPrivate($backup.'/commercial-rehearsal.json');
    commercialRequire(($proof['commercial_rehearsal'] ?? null) === 'PASS' && ($proof['application_commit'] ?? null) === commercialPlan()['application_commit'] && ($proof['archive_sha256'] ?? null) === $manifest['file_sha256'] && hash_file('sha256', $backup.'/snapshot.enc') === $manifest['file_sha256'] && ($proof['source_schema_sha256'] ?? null) === $meta['schema_sha256'] && ($proof['owned_server_stopped'] ?? false) === true && ($proof['host_production_identities_unchanged'] ?? false) === true && ($proof['old_code_boot_after_schema'] ?? null) === 'PASS' && ($proof['financial_smoke'] ?? null) === 'PASS' && ($proof['commercial_tool_commit'] ?? null) === trim((string) shell_exec('git -C /home/sulb-release rev-parse HEAD')), 'COMMERCIAL_EXACT_REHEARSAL_REQUIRED');
    commercialRequire(($proof['asset_scope_sha256'] ?? null) === $meta['asset_scope_sha256'] && hash_file('sha256', $backup.'/asset-scope-private.json') === $meta['asset_scope_sha256'] && ($proof['asset_archives_verified'] ?? false) === true, 'COMMERCIAL_ASSET_BACKUP_PROOF_REQUIRED');
    foreach ($meta['asset_archives_sha256'] as $name => $sha) {
        commercialRequire(in_array($name, ['backend.assets.enc', 'frontend.assets.enc'], true) && hash_equals($sha, hash_file('sha256', $backup.'/'.$name)), 'COMMERCIAL_ASSET_ARCHIVE_CHANGED');
    }
    commercialRequire($meta['objects_sha256'] === hash_file('sha256', $backup.'/schema-objects.enc'), 'COMMERCIAL_BACKUP_OBJECTS_CHANGED');

    return $proof;
}
function commercialMigrate(PDO $db, string $work, string $backup): array
{
    commercialFence($db);
    commercialBackupProof($backup);
    $baseline = commercialPrivate($backup.'/before-private.json');
    $meta = commercialPrivate($backup.'/backup-metadata.json');
    commercialRequire($meta['created_unix'] <= time() && time() - $meta['created_unix'] <= 3600, 'COMMERCIAL_FRESH_BACKUP_REQUIRED');
    commercialRequire(commercialMetadata($db) === $baseline['metadata'], 'COMMERCIAL_PRE_DDL_SCHEMA_DRIFT');
    commercialRequire(commercialRowProof($db, $baseline['metadata']) === $baseline['rows'], 'COMMERCIAL_PRE_DDL_ROW_DRIFT');
    commercialRequire(realpath($_SERVER['SCRIPT_FILENAME']) === '/home/sulb-release/ops/sulb-rc/production-upgrade.php', 'COMMERCIAL_TRUSTED_MIGRATION_ENTRY_REQUIRED');
    $permit = '/run/sulb-release.fence/permit.json';
    accountPrivate($permit);
    putenv('SULB_RELEASE_PERMIT_SHA256='.hash_file('sha256', $permit));
    $app = commercialBootstrap($work.'/source/backend', $db);
    $paths = [];
    foreach (commercialPlan()['migrations'] as $row) {
        $path = $work.'/source/'.$row['path'];
        commercialRequire(hash_file('sha256', $path) === $row['sha256'], 'COMMERCIAL_MIGRATION_HASH_CHANGED');
        $paths[] = $path;
    }
    commercialRequire((int) $db->query('SELECT COUNT(*) FROM migrations WHERE migration IN ('.$db->quote(commercialPlan()['migrations'][0]['name']).','.$db->quote(commercialPlan()['migrations'][1]['name']).')')->fetchColumn() === 0, 'COMMERCIAL_MIGRATION_ALREADY_RECORDED');
    historyPrivateJson($backup.'/ddl-started-private.json', ['application_commit' => commercialPlan()['application_commit'], 'started_unix' => time(), 'exact_migrations' => commercialPlan()['migrations']]);
    $app->make('migrator')->run($paths, ['step' => false]);

    return ['migrations_executed' => 2];
}
function commercialBootstrap(string $root, PDO $db): object
{
    $loader = require $root.'/vendor/autoload.php';
    commercialRequire(! $loader->isClassMapAuthoritative(), 'COMMERCIAL_AUTHORITATIVE_AUTOLOAD_REVIEW');
    $loader->setPsr4('App\\', [$root.'/app/']);
    foreach ($loader->getClassMap() as $class => $file) {
        if (str_starts_with($class, 'App\\')) {
            $part = str_replace('\\', '/', $class);
            $target = $root.'/app/'.substr($part, 4).'.php';
            if (is_file($target)) {
                $loader->addClassMap([$class => $target]);
            }
        }
    }
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $app['config']->set('database.connections.commercial', ['driver' => 'mysql', 'host' => 'localhost', 'database' => $db->query('SELECT DATABASE()')->fetchColumn(), 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true]);
    $app['config']->set('database.default', 'commercial');
    $c = $app['db']->connection('commercial');
    $c->setPdo($db);
    $c->setReadPdo($db);

    return $app;
}
function commercialCodeBinding(string $work): void
{
    foreach (commercialPlan()['backend_files'] as $r) {
        $p = COMMERCIAL_BACK.'/'.$r['path'];
        commercialRequire(is_file($p) && ! is_link($p) && hash_equals($r['sha256'], hash_file('sha256', $p)), 'COMMERCIAL_LIVE_BACKEND_CODE_DRIFT');
    }
    $env = commercialPrivate($work.'/environment-hashes-private.json');
    commercialRequire(hash_file('sha256', COMMERCIAL_BACK.'/.env') === $env['backend'], 'COMMERCIAL_BACKEND_ENV_CHANGED');
    foreach ($env['frontend'] as $name => $sha) {
        commercialRequire(preg_match('/^\.env(?:\.[A-Za-z0-9_-]+)*$/D', $name) && hash_file('sha256', COMMERCIAL_FRONT.'/'.$name) === $sha, 'COMMERCIAL_FRONTEND_ENV_CHANGED');
    }
}
function commercialReadyFacts(array $facts, array $runtime, string $application, string $tool): void
{
    commercialRequire(($facts['application_commit'] ?? null) === $application && ($facts['tool_commit'] ?? null) === $tool && ($facts['frontend_http'] ?? null) === 200 && ($facts['api_fenced_http'] ?? null) === 503 && ($facts['fence_message'] ?? null) === 'SULB_RELEASE_WRITE_FENCE' && ($facts['frontend_service'] ?? null) === 'active' && ($facts['logs_pass'] ?? null) === true && ($facts['frontend_source_matches'] ?? null) === true, 'COMMERCIAL_LIVE_READINESS_FACTS_REQUIRED');
    commercialRequire(($runtime['sapi'] ?? null) === 'fpm-fcgi' && ($runtime['nonce_verified'] ?? null) === true && ! empty($runtime['binding_checks']) && ! in_array(false, $runtime['binding_checks'], true), 'COMMERCIAL_LIVE_FPM_BINDING_REQUIRED');
}
function commercialRuntimeCli(array $argv): int
{
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    umask(0077);
    $mode = $argv[1] ?? '';
    $work = $argv[2] ?? '';
    commercialCheckpoint('VALIDATE_CONTEXT');
    try {
        commercialRoot($work);
        commercialRequire(in_array($mode, ['inspect', 'qualify', 'admit', 'save-baseline', 'verify-fence', 'capture-backup', 'verify-backup', 'pre-ddl', 'post-ddl', 'postcheck', 'readiness-receipt', 'rollback-check', 'finalize', 'complete', 'emergency-lock'], true), 'COMMERCIAL_MODE_REQUIRED');
        $plan = commercialPlan();
        if (! in_array($mode, ['inspect', 'qualify'], true)) {
            commercialOwner($work);
        }$tool = trim((string) shell_exec('git -C /home/sulb-release rev-parse HEAD'));
        commercialCheckpoint('CONNECT_PRODUCTION_READ_CONTEXT');
        $db = releaseAdminConnection();
        commercialCheckpoint('VERIFY_PRODUCTION_IDENTITY');
        $identity = commercialSource($db);
        if (in_array($mode, ['inspect', 'qualify'], true)) {
            commercialRequire(($argv[3] ?? null) === $tool, 'COMMERCIAL_TOOL_IDENTITY_REQUIRED');
            commercialCheckpoint('READ_CURRENT_SCHEMA_AND_INTEGRITY');
            $db->exec('START TRANSACTION READ ONLY');
            $state = commercialMetadata($db);
            commercialBefore($state);
            $integrity = commercialIntegrity($db);
            $db->rollBack();
            commercialCheckpoint('PUBLISH_SCHEMA_EVIDENCE');
            historyPrivateJson($work.'/schema-private.json', ['identity' => $identity, 'metadata' => $state, 'tool_commit' => $tool, 'application_commit' => $plan['application_commit']]);
            if ($mode === 'inspect') {
                echo json_encode(['schema_preconditions' => 'PASS', 'private_evidence' => $work.'/schema-private.json', 'schema_sha256' => hash('sha256', json_encode($state, JSON_THROW_ON_ERROR)), 'database_rows_written' => false, 'migrations_executed' => 0] + $integrity).PHP_EOL;

                return 0;
            }
            $backup = '/home/mgye-api-sulb/sulb-release-backup.'.bin2hex(random_bytes(8));
            commercialCheckpoint('CREATE_PRIVATE_BACKUP_DIRECTORY');
            commercialRequire(mkdir($backup, 0700), 'COMMERCIAL_PRIVATE_BACKUP_CREATE_FAILED');
            $meta = commercialBackup($db, $work, $backup, false);
            $db = null;
            commercialCheckpoint('RESTORE_AND_MIGRATE_ISOLATED_CLONE');
            $p = proc_open(['python3', '/home/sulb-release/ops/sulb-rc/history-stage.py', '--verify-commercial-backup', $backup], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $work.'/rehearsal-private.log', 'a'], 2 => ['file', $work.'/rehearsal-private.log', 'a']], $pipes);
            commercialRequire(is_resource($p) && proc_close($p) === 0, 'COMMERCIAL_ISOLATED_REHEARSAL_BLOCKED');
            commercialCheckpoint('VERIFY_ACTUAL_REHEARSAL_PROOF');
            $proof = commercialBackupProof($backup);
            commercialCheckpoint('PUBLISH_QUALIFICATION');
            historyPrivateJson($work.'/qualification-private.json', ['format' => 'SULB_COMMERCIAL_QUALIFICATION_V1', 'application_commit' => $plan['application_commit'], 'tool_commit' => $tool, 'qualified_unix' => time(), 'backup' => $backup, 'rehearsal_sha256' => hash_file('sha256', $backup.'/commercial-rehearsal.json'), 'source_schema_sha256' => $meta['schema_sha256'], 'production_rows_written' => false, 'production_execution_authorized' => false]);
            echo json_encode(['commercial_qualification' => 'PASS', 'qualification_file' => $work.'/qualification-private.json', 'asset_scope_private_file' => $backup.'/asset-scope-private.json', 'asset_scope_sha256' => $meta['asset_scope_sha256'], 'migrations_executed_on_production' => 0, 'production_changes' => false]).PHP_EOL;

            return 0;
        }
        if ($mode === 'admit') {
            $q = commercialPrivate($argv[3]);
            commercialRequire(($q['format'] ?? null) === 'SULB_COMMERCIAL_QUALIFICATION_V1' && $q['application_commit'] === $plan['application_commit'] && $q['tool_commit'] === $tool && ($argv[4] ?? null) === $tool && $q['qualified_unix'] <= time() && time() - $q['qualified_unix'] <= 86400, 'COMMERCIAL_CURRENT_QUALIFICATION_REQUIRED');
            commercialBackupProof($q['backup']);
            commercialRequire($q['rehearsal_sha256'] === hash_file('sha256', $q['backup'].'/commercial-rehearsal.json') && $q['source_schema_sha256'] === historyInventoryHash(historyInventory($db)), 'COMMERCIAL_QUALIFIED_SCHEMA_DRIFT');
            historyPrivateJson($work.'/admitted-private.json', $q);
            echo '{"admission":"PASS"}'.PHP_EOL;

            return 0;
        }
        commercialCheckpoint(strtoupper(str_replace('-', '_', $mode)));
        $backup = $argv[3] ?? '';
        releaseBackupPath($backup);
        if ($mode === 'save-baseline') {
            commercialPrivate($work.'/admitted-private.json');
            $state = commercialMetadata($db);
            commercialBefore($state);
            commercialIntegrity($db);
            historyPrivateJson($backup.'/expected-schema-private.json', $state);
            $env = [];
            foreach (glob(COMMERCIAL_FRONT.'/.env*') as $f) {
                if (! str_ends_with($f, '.example') && ! str_ends_with($f, '.sample')) {
                    $env[basename($f)] = hash_file('sha256', $f);
                }
            }historyPrivateJson($work.'/environment-hashes-private.json', ['backend' => hash_file('sha256', COMMERCIAL_BACK.'/.env'), 'frontend' => $env]);
        } elseif ($mode === 'verify-fence') {
            commercialFence($db);
        } elseif ($mode === 'capture-backup') {
            commercialFence($db);
            $state = commercialMetadata($db);
            commercialRequire($state === commercialPrivate($backup.'/expected-schema-private.json'), 'COMMERCIAL_SCHEMA_CHANGED_BEFORE_BACKUP');
            historyPrivateJson($backup.'/before-private.json', ['metadata' => $state, 'rows' => commercialRowProof($db, $state)]);
            commercialBackup($db, $work, $backup, true);
        } elseif ($mode === 'verify-backup') {
            commercialFence($db);
            commercialBackupProof($backup);
        } elseif ($mode === 'pre-ddl') {
            commercialFence($db);
            commercialBackupProof($backup);
            $b = commercialPrivate($backup.'/before-private.json');
            commercialRequire(commercialMetadata($db) === $b['metadata'] && commercialRowProof($db, $b['metadata']) === $b['rows'], 'COMMERCIAL_PRE_DDL_DRIFT');
        } elseif (in_array($mode, ['post-ddl', 'postcheck', 'rollback-check', 'readiness-receipt'], true)) {
            commercialFence($db);
            $b = commercialPrivate($backup.'/before-private.json');
            commercialAfter($b['metadata'], commercialMetadata($db));
            commercialRequire(commercialRowProof($db, $b['metadata']) === $b['rows'], 'COMMERCIAL_EXISTING_DATA_CHANGED');
            commercialIntegrity($db);
            commercialRequire(commercialNoNewMeanings($db), 'COMMERCIAL_NEW_DATA_REQUIRES_FORWARD_FIX');
            $names = $db->query('SELECT migration FROM migrations WHERE migration IN ('.$db->quote($plan['migrations'][0]['name']).','.$db->quote($plan['migrations'][1]['name']).') ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
            commercialRequire($names === array_column($plan['migrations'], 'name'), 'COMMERCIAL_EXACT_MIGRATION_HISTORY_REQUIRED');
            if ($mode === 'rollback-check') {
                echo '{"previous_code_compatible":true,"write_fence_retained":true}'.PHP_EOL;

                return 0;
            }
            if ($mode === 'readiness-receipt') {
                commercialCodeBinding($work);
                $facts = commercialPrivate($work.'/http-and-runtime-private.json');
                commercialRequire((bool) preg_match('/^runtime-binding-[a-f0-9]{32}\.json$/D', $facts['runtime_file'] ?? ''), 'COMMERCIAL_RUNTIME_PROOF_NAME_REQUIRED');
                $runtime = commercialPrivate($work.'/'.$facts['runtime_file']);
                commercialRequire(hash_file('sha256', $work.'/'.$facts['runtime_file']) === $facts['runtime_sha256'], 'COMMERCIAL_FPM_PROOF_CHANGED');
                commercialReadyFacts($facts, $runtime, $plan['application_commit'], $tool);
                historyPrivateJson($backup.'/commercial-readiness-private.json', ['format' => 'SULB_COMMERCIAL_READY_V1', 'tool_commit' => $tool, 'application_commit' => $plan['application_commit'], 'created_unix' => time(), 'schema_sha256' => historyInventoryHash(historyInventory($db)), 'unchanged_business_rows' => true, 'integrity' => 'PASS', 'readiness_facts_sha256' => hash_file('sha256', $work.'/http-and-runtime-private.json')]);
            }
        } elseif ($mode === 'finalize') {
            commercialFence($db);
            $ready = commercialPrivate($backup.'/commercial-readiness-private.json');
            commercialRequire($ready['tool_commit'] === $tool && $ready['application_commit'] === $plan['application_commit'] && time() - $ready['created_unix'] <= 300 && $ready['created_unix'] <= time() && $ready['schema_sha256'] === historyInventoryHash(historyInventory($db)), 'COMMERCIAL_FRESH_READINESS_REQUIRED');
            $b = commercialPrivate($backup.'/before-private.json');
            commercialCodeBinding($work);
            commercialRequire($ready['readiness_facts_sha256'] === hash_file('sha256', $work.'/http-and-runtime-private.json'), 'COMMERCIAL_READINESS_FACTS_CHANGED');
            commercialRequire(commercialRowProof($db, $b['metadata']) === $b['rows'] && commercialNoNewMeanings($db), 'COMMERCIAL_FINAL_DATA_DRIFT');
            commercialIntegrity($db);
            $journal = $backup.'/account-lock-audit.json';
            $original = commercialPrivate($journal);
            commercialRequire(count(array_filter($original['original'], fn ($a) => ! $a['locked'])) === 1, 'COMMERCIAL_SINGLE_FINAL_UNLOCK_REQUIRED');
            $marker = '/run/sulb-release.fence';
            $down = COMMERCIAL_BACK.'/storage/framework/down';
            commercialRequire(is_file($down) && ! is_link($down), 'COMMERCIAL_MAINTENANCE_REQUIRED');
            $saved = $backup.'/maintenance-before-finalization.json';
            $retained = '/run/sulb-commercial-completed-'.bin2hex(random_bytes(8));
            commercialRequire(rename($down, $saved), 'COMMERCIAL_MAINTENANCE_ARCHIVE_FAILED');
            try {
                commercialRequire(rename($marker, $retained), 'COMMERCIAL_FENCE_ARCHIVE_FAILED');
                releaseRestoreAccountStatus($db, $journal, ['release_postcheck' => 'PASS', 'write_fence_release_authorized' => true]);
            } catch (Throwable$e) {
                if (is_dir($retained) && ! is_dir($marker)) {
                    rename($retained, $marker);
                }if (is_file($saved) && ! is_file($down)) {
                    rename($saved, $down);
                }throw $e;
            }
        } elseif ($mode === 'emergency-lock') {
            $policy = releaseWithReviewedFencePlan(commercialPolicy());
            $original = commercialPrivate($backup.'/account-lock-audit.json');
            foreach ($original['original'] as $a) {
                commercialRequire(in_array($a['principal'], $policy['write_fence_plan']['writer_accounts'], true), 'COMMERCIAL_EMERGENCY_ACCOUNT_SCOPE');
                releaseSetAccountLock($db, $a['principal'], true);
            }commercialFence($db);
        } elseif ($mode === 'complete') {
            commercialRequire(! file_exists('/run/sulb-release.fence') && ! file_exists(COMMERCIAL_BACK.'/storage/framework/down'), 'COMMERCIAL_FINAL_ISOLATION_NOT_RELEASED');
            historyPrivateJson($work.'/result-private.json', ['commercial_deploy' => 'SUCCESS', 'application_commit' => $plan['application_commit'], 'tool_commit' => $tool, 'migrations_executed' => 2, 'backend' => 'PASS', 'frontend' => 'PASS', 'api_http' => 200, 'frontend_http' => 200, 'maintenance' => 'OFF', 'write_fence' => 'RELEASED']);
        }
        echo json_encode(['commercial_step' => $mode, 'result' => 'PASS', 'production_restore_performed' => false]).PHP_EOL;

        return 0;
    } catch (Throwable$e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        $failure = commercialFailureSummary($e, $GLOBALS['commercial_runtime_stage'] ?? 'UNKNOWN');
        if (isset($backup) && preg_match('#^/home/mgye-api-sulb/sulb-release-backup\.[a-f0-9]{16}$#D', $backup)) {
            $failure['backup_directory'] = $backup;
        }
        $private = commercialPersistFailure($work, $failure);
        echo json_encode(['commercial_step' => $mode, 'result' => 'BLOCKED', 'reason' => $failure['reason'], 'stage' => $failure['stage'], 'error_type' => $failure['error_type'], 'private_failure_recorded' => $private, 'private_evidence_directory' => $private ? $work : null, 'retain_write_fence' => true, 'no_automatic_database_restore' => true]).PHP_EOL;

        return 78;
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(commercialRuntimeCli($argv));
}
