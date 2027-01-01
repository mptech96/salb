<?php

/** Read-only production/backup assessment, not an activation or backup capture entry. */
require_once __DIR__.'/../sulb-commercial/runtime.php';
function updateBackupReasons(array $manifest, array $meta, array $proof, array $current): array
{
    $reasons = [];
    if (! in_array($meta['format'] ?? null, ['SULB_ENCRYPTED_RELEASE_BACKUP_V1', 'SULB_COMMERCIAL_BACKUP_V1'], true)) {
        $reasons[] = 'BACKUP_FORMAT_NOT_REVIEWED';
    }
    if (($meta['server_uuid'] ?? null) !== $current['uuid']) {
        $reasons[] = 'SOURCE_IDENTITY_MISMATCH';
    }
    if (($manifest['inventory_sha256'] ?? null) !== $current['schema_sha256']) {
        $reasons[] = 'SCHEMA_CHANGED';
    }
    if (($manifest['tables'] ?? null) !== $current['tables']) {
        $reasons[] = 'CURRENT_ROWS_DIFFER';
    }
    if (! preg_match('/^[a-f0-9]{64}$/D', $manifest['file_sha256'] ?? '') || ($meta['consistent_snapshot'] ?? false) !== true || ($meta['archive_sha256'] ?? null) !== ($manifest['file_sha256'] ?? null)) {
        $reasons[] = 'SNAPSHOT_METADATA_MISMATCH';
    }
    $pass = ($proof['backup_restore_verification'] ?? null) === 'PASS' || ($proof['commercial_rehearsal'] ?? null) === 'PASS';
    if (! $pass || ($proof['production_connected'] ?? null) !== false || ($proof['owned_server_stopped'] ?? null) !== true || ($proof['host_production_identities_unchanged'] ?? null) !== true || ($proof['archive_sha256'] ?? null) !== ($manifest['file_sha256'] ?? null)) {
        $reasons[] = 'ISOLATED_RESTORE_PROOF_REQUIRED';
    }

    return $reasons;
}
function updatePendingGates(array $matching): array
{
    $pending = ['FINAL_OWNER_APPROVAL', 'LIVE_ACTIVATION_PLAN_REVIEW'];
    if (! $matching) {
        $pending[] = 'VERIFIED_CURRENT_BACKUP_REQUIRED';
    }
    if (! array_filter($matching, fn ($r) => ($r['new_migrations_rehearsed'] ?? false) === true)) {
        $pending[] = 'CURRENT_SNAPSHOT_TWO_MIGRATION_REHEARSAL_REQUIRED';
    }

    return $pending;
}
function updateCurrentRows(PDO $db, array $inventory): array
{
    $out = [];
    $buffered = $db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        foreach ($inventory as $name => $table) {
            $q = $db->query('SELECT '.historySelectColumns($table['columns']).' FROM '.historyId($name));
            $stats = historyStatsInit();
            while (($row = $q->fetch(PDO::FETCH_NUM)) !== false) {
                historyStatsAdd($stats, historyRow($row));
            }$q->closeCursor();
            $out[$name] = historyStatsFinish($stats);
        }
    } finally {
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
    }

    return $out;
}
function updateInspect(array $argv): int
{
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    umask(0077);
    try {
        if (PHP_OS_FAMILY !== 'Linux' || posix_geteuid() !== 0 || getcwd() !== '/home/sulb-release' || count($argv) !== 3) {
            throw new RuntimeException('UPDATE_READONLY_CONTEXT_REQUIRED');
        }
        [$script,$work,$tool] = $argv;
        if (! preg_match('#^/home/sulb-release-staging/update-[a-f0-9]{16}$#D', $work) || realpath($work) !== $work || is_link($work) || fileowner($work) !== 0 || (fileperms($work) & 0077)) {
            throw new RuntimeException('UPDATE_PRIVATE_WORK_REQUIRED');
        }
        if ($tool !== trim((string) shell_exec('git -C /home/sulb-release rev-parse HEAD'))) {
            throw new RuntimeException('UPDATE_TOOL_MISMATCH');
        }
        if (file_exists('/run/sulb-release.fence') || file_exists(COMMERCIAL_BACK.'/storage/framework/down')) {
            throw new RuntimeException('UPDATE_EXISTING_WINDOW_STOP');
        }
        if (! posix_setrlimit(POSIX_RLIMIT_CORE, 0, 0)) {
            throw new RuntimeException('UPDATE_PRIVATE_PROCESS_REQUIRED');
        }
        $db = releaseAdminConnection();
        $identity = commercialSource($db);
        $db->exec("SET SESSION time_zone='+00:00'");
        $db->exec('START TRANSACTION READ ONLY');
        $metadata = commercialMetadata($db);
        $names = array_column(commercialPlan()['migrations'], 'name');
        $query = $db->prepare('SELECT migration FROM migrations WHERE migration IN (?,?) ORDER BY migration');
        $query->execute($names);
        $applied = $query->fetchAll(PDO::FETCH_COLUMN);
        if ($applied !== []) {
            throw new RuntimeException(count($applied) === 1 ? 'UPDATE_PARTIAL_MIGRATION_STATE' : 'UPDATE_TARGET_SCHEMA_REVIEW_REQUIRED_NO_REPLAY');
        }
        commercialBefore($metadata);
        $integrity = commercialIntegrity($db);
        $inventory = historyInventory($db);
        $current = ['uuid' => $identity['uuid'], 'schema_sha256' => historyInventoryHash($inventory), 'tables' => updateCurrentRows($db, $inventory)];
        if (historyInventoryHash(historyInventory($db)) !== $current['schema_sha256']) {
            throw new RuntimeException('UPDATE_SCHEMA_CHANGED_DURING_REVIEW');
        }
        $db->rollBack();
        $candidates = [];
        $valid = [];
        $dirs = glob('/home/mgye-api-sulb/sulb-release-backup.*', GLOB_ONLYDIR);
        sort($dirs, SORT_STRING);
        if (count($dirs) > 256) {
            throw new RuntimeException('UPDATE_BACKUP_REVIEW_SCOPE_REQUIRED');
        }
        foreach ($dirs as $dir) {
            $row = ['directory' => $dir];
            try {
                releaseBackupPath($dir);
                if (! is_file($dir.'/manifest-private.json') || ! is_file($dir.'/backup-metadata.json')) {
                    $row['reasons'] = ['INCOMPLETE_BACKUP'];
                    $candidates[] = $row;

                    continue;
                }
                $manifest = commercialPrivate($dir.'/manifest-private.json');
                $meta = commercialPrivate($dir.'/backup-metadata.json');
                $proofFile = is_file($dir.'/commercial-rehearsal.json') ? $dir.'/commercial-rehearsal.json' : $dir.'/backup-verification.json';
                if (! is_file($proofFile)) {
                    $row['reasons'] = ['ISOLATED_RESTORE_PROOF_REQUIRED'];
                    $candidates[] = $row;

                    continue;
                }
                $proof = commercialPrivate($proofFile);
                $row['reasons'] = updateBackupReasons($manifest, $meta, $proof, $current);
                if ($row['reasons'] !== []) {
                    $candidates[] = $row;

                    continue;
                }
                $keyFile = '/home/mgye-api-sulb/sulb-history-keys/'.substr(basename($dir), strlen('sulb-release-backup.')).'.key';
                accountPrivate($keyFile);
                accountPrivate($dir.'/snapshot.enc');
                if (lstat($keyFile)['nlink'] !== 1 || lstat($dir.'/snapshot.enc')['nlink'] !== 1) {
                    throw new RuntimeException('UPDATE_BACKUP_LINK_REJECTED');
                }
                $key = file_get_contents($keyFile);
                try {
                    historyVerify($dir.'/snapshot.enc', $key, $manifest);
                } finally {
                    sodium_memzero($key);
                }
                $row['snapshot_integrity'] = 'PASS';
                $row['new_migrations_rehearsed'] = ($proof['commercial_rehearsal'] ?? null) === 'PASS' && ($proof['application_commit'] ?? null) === commercialPlan()['application_commit'];
                $valid[] = $row;
                $candidates[] = $row;
            } catch (Throwable $e) {
                $row['reasons'] = [preg_match('/^[A-Z][A-Z0-9_]{4,127}$/D', $e->getMessage()) ? $e->getMessage() : 'BACKUP_NOT_VERIFIED'];
                $candidates[] = $row;
            }
        }
        $evidence = ['application_commit' => commercialPlan()['application_commit'], 'tool_commit' => $tool, 'reviewed_unix' => time(), 'identity' => $identity, 'metadata' => $metadata, 'current' => $current, 'integrity' => $integrity, 'backup_candidates' => $candidates, 'matching_backups' => $valid, 'migrations_applied' => $applied, 'production_rows_written' => false, 'production_activation_authorized' => false];
        historyPrivateJson($work.'/database-review-private.json', $evidence);
        $status = $valid ? 'VERIFIED_EXISTING_SNAPSHOT_MATCHES_CURRENT_ROWS' : 'NO_VERIFIED_CURRENT_MATCH';
        echo json_encode(['readonly_database_review' => 'PASS', 'backup_status' => $status, 'matching_backups' => count($valid), 'private_evidence' => $work.'/database-review-private.json', 'production_rows_written' => false, 'production_migrations_executed' => 0, 'activation_ready' => false, 'pending_gates' => updatePendingGates($valid), 'reason' => 'LIVE_WINDOW_AND_FINAL_OWNER_APPROVAL_PENDING']).PHP_EOL;

        return 0;
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }echo json_encode(['readonly_database_review' => 'BLOCKED', 'reason' => preg_match('/^[A-Z][A-Z0-9_]{4,127}$/D', $e->getMessage()) ? $e->getMessage() : 'UPDATE_PRIVATE_READONLY_REVIEW_FAILED', 'database_rows_written' => false, 'activation_authorized' => false]).PHP_EOL;

        return 78;
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(updateInspect($argv));
}
