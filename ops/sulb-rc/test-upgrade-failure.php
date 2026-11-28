<?php
require_once __DIR__.'/upgrade-failure.php';
$n=0;
foreach(['UPGRADE_BACKUP_WINDOW_REQUIRED','RELEASE_PROCESS_RECEIPT_EXPIRED',
    'TRUSTED_CANDIDATE_ENV_OR_CACHE_FORBIDDEN','LIVE_PRODUCTION_ENV_REQUIRED',
    'DERIVED_SEQUENCE_DRIFT','CURRENT_BACKUP_OLD_MIGRATION_CHANGED','HISTORY_ROW_DIGEST_MISMATCH']as$reason) {
    $v=safeUpgradeFailure(new RuntimeException($reason),'TRUSTED_APPLICATION');
    if($v['reason']!==$reason||$v['stage']!=='TRUSTED_APPLICATION'||$v['retain_write_fence']!==true)throw new RuntimeException('FAILURE_REASON_LOST');
    $n++;
}
foreach(['SQLSTATE[HY000]: private query/password','database secret=example','UPGRADE_PRIVATE message','not available']as$raw) {
    $v=safeUpgradeFailure(new RuntimeException($raw),'UPGRADE_CONTEXT');
    if($v['reason']!=='UPGRADE_PRIVATE_FAILURE'||str_contains(json_encode($v),$raw))throw new RuntimeException('PRIVATE_DIAGNOSTIC_EXPOSED');
    $n++;
}
$entry=file_get_contents(__DIR__.'/production-upgrade.php');
if(!str_contains($entry,"'--inspect-stopped'"))throw new RuntimeException('INSPECTION_ENTRY_REQUIRED');
$helper=file_get_contents(__DIR__.'/upgrade-failure.php');
foreach(['->exec(','trustedReleaseApplication(','historyPrivateJson(','->up(']as$forbidden) {
    if(str_contains($helper,$forbidden))throw new RuntimeException('INSPECTION_MUTATION_FORBIDDEN');
}
$n++;
echo "PASS $n upgrade failure projection and read-only inspection checks; production_connections=0\n";

