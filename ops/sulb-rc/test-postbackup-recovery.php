<?php
require_once __DIR__.'/release-postbackup-recovery.php';
$count=0;
function postTest(bool $ok):void{global$count;if(!$ok)throw new RuntimeException('POSTBACKUP_TEST_FAILED_'.($count+1));$count++;}
function postReject(callable $f,string $reason):void{try{$f();postTest(false);}catch(RuntimeException $e){postTest($e->getMessage()===$reason);}}
foreach(['ordered-upgrade-events.jsonl','application-copy-started','derived-events-private.jsonl','derived-applied-private.json','postcheck-private.json','release-summary.json']as$name) {
    postReject(fn()=>postbackupNoDdl([$name]),'RECOVERY_PARTIAL_DDL_OR_COPY_REQUIRES_FORWARD_REPAIR');
    postReject(fn()=>postbackupNoDdl([$name.'.partial']),'RECOVERY_PARTIAL_DDL_OR_COPY_REQUIRES_FORWARD_REPAIR');
}
postbackupNoDdl(['snapshot.enc','backup-verification.json','upgrade-authorization.json','migration-summary.json']);postTest(true);
$sha=str_repeat('a',64);
$proof=['format'=>'SULB_CURRENT_UPGRADE_AUTHORIZATION_V1','database'=>'sulbprod','issuer_entry_sha256'=>$sha,'approved_commit'=>SULB_POSTBACKUP_FROM,'server_uuid'=>'SYNTHETIC','created_unix'=>time()-86400];
$metadata=['format'=>'SULB_ENCRYPTED_RELEASE_BACKUP_V1','approved_commit'=>SULB_POSTBACKUP_FROM,'server_uuid'=>'SYNTHETIC','created_unix'=>time()-86401,'archive_sha256'=>$sha,'consistent_snapshot'=>true,'code_archives_verified'=>true];
$manifest=['file_sha256'=>$sha];
$verified=['backup_restore_verification'=>'PASS','archive_sha256'=>$sha,'production_connected'=>false,'owned_server_stopped'=>true,'host_production_identities_unchanged'=>true,'row_digests_match'=>true,'code_assets_decrypted_verified'=>true,'foreign_key_orphans'=>0];
postbackupAssertRetainedBackup($proof,$metadata,$manifest,$verified,$sha);postTest(true);
foreach(['approved_commit'=>str_repeat('b',40),'server_uuid'=>'WRONG','issuer_entry_sha256'=>str_repeat('c',64),'database'=>'other','created_unix'=>time()+60]as$key=>$value) {
    $bad=$proof;$bad[$key]=$value;
    postReject(fn()=>postbackupAssertRetainedBackup($bad,$metadata,$manifest,$verified,$sha),'RECOVERY_PRIOR_BACKUP_IDENTITY_MISMATCH');
}
foreach(['row_digests_match'=>false,'foreign_key_orphans'=>1,'code_assets_decrypted_verified'=>false]as$key=>$value) {
    $bad=$verified;$bad[$key]=$value;
    postReject(fn()=>postbackupAssertRetainedBackup($proof,$metadata,$manifest,$bad,$sha),'RECOVERY_PRIOR_RESTORE_PROOF_REQUIRED');
}
echo "PASS $count post-backup retention and partial-upgrade rejection checks; production_connections=0\n";

