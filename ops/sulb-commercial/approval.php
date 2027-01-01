<?php

/** A separate exact-release authorization. Never authorizes the historical eighteen-adapter path. */
function commercialApprovalEntry(string $entry, array $args): bool
{
    if ($entry === '/home/sulb-release/ops/sulb-rc/production-upgrade.php') {
        return ($args[1] ?? null) === '--commercial-two-only' && count($args) === 4;
    }
    if ($entry === '/home/sulb-release/ops/sulb-rc/release-fence.php') {
        return ($args[1] ?? null) === '--acquire' && count($args) === 3;
    }
    if ($entry === '/home/sulb-release/ops/sulb-commercial/runtime.php') {
        return in_array($args[1] ?? null, ['admit', 'save-baseline', 'verify-fence', 'capture-backup', 'verify-backup', 'pre-ddl', 'post-ddl', 'postcheck', 'readiness-receipt', 'rollback-check', 'finalize', 'complete', 'emergency-lock'], true);
    }

    return false;
}
function commercialApprovalFacts(array $owner, array $qualification, string $tool, string $application, int $now): void
{
    if (($owner['migrations'] ?? null) !== ['2026_12_31_000028_add_flexible_shipment_commercial_fields', '2026_12_31_000029_add_shipment_cost_financial_treatment']) {
        throw new RuntimeException('COMMERCIAL_EXACT_OWNER_MIGRATION_SCOPE_REQUIRED');
    }
    if (($owner['explicit_cli_owner_approval'] ?? null) !== true || ($owner['application_commit'] ?? null) !== $application || ($owner['tool_commit'] ?? null) !== $tool || ! is_int($owner['recorded_unix'] ?? null) || $owner['recorded_unix'] > $now || $now - $owner['recorded_unix'] > 86400) {
        throw new RuntimeException('COMMERCIAL_NEW_OWNER_APPROVAL_REQUIRED');
    }
    if (($qualification['format'] ?? null) !== 'SULB_COMMERCIAL_QUALIFICATION_V1' || ($qualification['application_commit'] ?? null) !== $application || ($qualification['tool_commit'] ?? null) !== $tool || ! is_int($qualification['qualified_unix'] ?? null) || $qualification['qualified_unix'] > $now || $now - $qualification['qualified_unix'] > 86400) {
        throw new RuntimeException('COMMERCIAL_CURRENT_QUALIFICATION_REQUIRED');
    }
}
function commercialScopedExecutionApproval(): bool
{
    $work = getenv('SULB_COMMERCIAL_OWNER_WORK');
    if ($work === false || $work === '') {
        return false;
    }
    $entry = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    if (! $entry || ! commercialApprovalEntry($entry, $GLOBALS['argv'] ?? [])) {
        return false;
    }
    if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || posix_geteuid() !== 0 || getcwd() !== '/home/sulb-release' || ! preg_match('#^/home/mgye-api-sulb/sulb-commercial-[a-f0-9]{16}$#D', $work) || realpath($work) !== $work || fileowner($work) !== 0 || (fileperms($work) & 0077) !== 0) {
        throw new RuntimeException('COMMERCIAL_APPROVAL_CONTEXT_REQUIRED');
    }
    $read = static function ($path) {
        $s = lstat($path);
        if (! $s || ! is_file($path) || is_link($path) || $s['uid'] !== 0 || $s['nlink'] !== 1 || ($s['mode'] & 0077) !== 0 || $s['size'] > 16777216) {
            throw new RuntimeException('COMMERCIAL_APPROVAL_PRIVATE_FILE_REQUIRED');
        }

        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    };
    $tool = trim((string) shell_exec('git -C /home/sulb-release rev-parse HEAD'));
    if (! preg_match('/^[a-f0-9]{40}$/D', $tool) || trim((string) shell_exec('git -C /home/sulb-release status --porcelain')) !== '') {
        throw new RuntimeException('COMMERCIAL_CLEAN_TOOL_COMMIT_REQUIRED');
    }
    $plan = json_decode(file_get_contents(__DIR__.'/release-plan.json'), true, 512, JSON_THROW_ON_ERROR);
    $owner = $read($work.'/owner-execution-private.json');
    $q = $read($work.'/admitted-private.json');
    commercialApprovalFacts($owner, $q, $tool, $plan['application_commit'], time());
    if ($plan['application_commit'] !== 'bbfdacb4a1bdf2d81daa3d50bcdd23235781ec36' || array_column($plan['migrations'], 'name') !== ['2026_12_31_000028_add_flexible_shipment_commercial_fields', '2026_12_31_000029_add_shipment_cost_financial_treatment']) {
        throw new RuntimeException('COMMERCIAL_EXACT_APPROVED_SCOPE_REQUIRED');
    }
    if (! isset($q['backup'],$q['rehearsal_sha256']) || ! preg_match('#^/home/mgye-api-sulb/sulb-release-backup\.[a-f0-9]{16}$#D', $q['backup'])) {
        throw new RuntimeException('COMMERCIAL_QUALIFICATION_BACKUP_REQUIRED');
    }$proof = $read($q['backup'].'/commercial-rehearsal.json');
    if (! hash_equals($q['rehearsal_sha256'], hash_file('sha256', $q['backup'].'/commercial-rehearsal.json')) || ($proof['commercial_rehearsal'] ?? null) !== 'PASS' || ($proof['production_connected'] ?? null) !== false || ($proof['owned_server_stopped'] ?? null) !== true || ($proof['host_production_identities_unchanged'] ?? null) !== true || ($proof['financial_smoke'] ?? null) !== 'PASS' || ($proof['old_code_boot_after_schema'] ?? null) !== 'PASS' || ($proof['commercial_tool_commit'] ?? null) !== $tool) {
        throw new RuntimeException('COMMERCIAL_ACTUAL_REHEARSAL_REQUIRED');
    }

    return true;
}
