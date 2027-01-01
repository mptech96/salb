<?php

require_once __DIR__.'/approval.php';
$n = 0;
$names = ['2026_12_31_000028_add_flexible_shipment_commercial_fields', '2026_12_31_000029_add_shipment_cost_financial_treatment'];
$yes = static function ($ok) use (&$n) {
    if (! $ok) {
        throw new RuntimeException('ASSERTION_FAILED');
    }$n++;
};
$no = static function ($fn) use (&$n) {
    try {
        $fn();
        throw new LogicException('UNEXPECTED_APPROVAL');
    } catch (RuntimeException$e) {
        $n++;
    }
};
$owner = ['explicit_cli_owner_approval' => true, 'application_commit' => str_repeat('a', 40), 'tool_commit' => str_repeat('b', 40), 'recorded_unix' => 1000, 'migrations' => $names];
$q = ['format' => 'SULB_COMMERCIAL_QUALIFICATION_V1', 'application_commit' => str_repeat('a', 40), 'tool_commit' => str_repeat('b', 40), 'qualified_unix' => 1000];
commercialApprovalFacts($owner, $q, str_repeat('b', 40), str_repeat('a', 40), 1001);
$n++;
foreach (['application_commit' => 'other', 'tool_commit' => 'other', 'explicit_cli_owner_approval' => false, 'recorded_unix' => 1002, 'migrations' => array_reverse($names)] as $key => $value) {
    $no(fn () => commercialApprovalFacts(array_replace($owner, [$key => $value]), $q, str_repeat('b', 40), str_repeat('a', 40), 1001));
}
$no(fn () => commercialApprovalFacts($owner, $q, str_repeat('b', 40), str_repeat('a', 40), 90000));
$no(fn () => commercialApprovalFacts($owner, array_replace($q, ['tool_commit' => 'other']), str_repeat('b', 40), str_repeat('a', 40), 1001));
$entry = '/home/sulb-release/ops/sulb-rc/production-upgrade.php';
$yes(commercialApprovalEntry($entry, [$entry, '--commercial-two-only', 'work', 'backup']));
foreach (['--execute', '--resume-derived', '--plan'] as $mode) {
    $yes(! commercialApprovalEntry($entry, [$entry, $mode]));
}$yes(! commercialApprovalEntry('/tmp/production-upgrade.php', [$entry, '--commercial-two-only', 'work', 'backup']));
$fence = '/home/sulb-release/ops/sulb-rc/release-fence.php';
$yes(commercialApprovalEntry($fence, [$fence, '--acquire', 'backup']));
$yes(! commercialApprovalEntry($fence, [$fence, '--release', 'backup']));
$yes(! commercialApprovalEntry($fence, [$fence, '--refresh-workers', 'backup']));
require_once __DIR__.'/runtime.php';
$f = ['application_commit' => 'a', 'tool_commit' => 'b', 'frontend_http' => 200, 'api_fenced_http' => 503, 'fence_message' => 'SULB_RELEASE_WRITE_FENCE', 'frontend_service' => 'active', 'logs_pass' => true, 'frontend_source_matches' => true];
$runtime = ['sapi' => 'fpm-fcgi', 'nonce_verified' => true, 'binding_checks' => ['files' => true]];
commercialReadyFacts($f, $runtime, 'a', 'b');
$n++;
foreach (['frontend_http' => 502, 'api_fenced_http' => 200, 'fence_message' => 'HTML maintenance', 'logs_pass' => false, 'frontend_source_matches' => false, 'tool_commit' => 'other'] as $k => $v) {
    $no(fn () => commercialReadyFacts(array_replace($f, [$k => $v]), $runtime, 'a', 'b'));
}
$no(fn () => commercialReadyFacts($f, array_replace($runtime, ['binding_checks' => ['files' => false]]), 'a', 'b'));
echo json_encode(['commercial_approval_tests' => 'PASS', 'assertions' => $n, 'database_connections' => 0, 'production_changes' => false]).PHP_EOL;
