"""Runtime bootstrap/error regression tests. No database connection is created."""
import json
from pathlib import Path
import subprocess
import shutil
import tempfile
import unittest
ROOT=Path(__file__).resolve().parents[2]
RUNTIME=ROOT/'ops/sulb-commercial/runtime.php'


def php(body):
    p=subprocess.run([shutil.which('php') or 'php'],input='<?php\n'+body,text=True,capture_output=True,cwd=ROOT)
    if p.returncode:raise AssertionError(p.stderr+p.stdout)
    return json.loads(p.stdout)


class RuntimeRegression(unittest.TestCase):
    def test_original_69e3041_reproduces_undefined_path_helper_before_any_database_access(self):
        source=subprocess.check_output(['git','show','69e30414ea15913bf6aea95ab4c989880b8ad339:ops/sulb-commercial/runtime.php'],cwd=ROOT,text=True)
        source=source.replace('__DIR__',json.dumps(str(RUNTIME.parent).replace('\\','/')))
        with tempfile.TemporaryDirectory() as d:
            old=Path(d)/'original-runtime.php';old.write_text(source,encoding='utf-8')
            result=php('require '+json.dumps(str(old).replace('\\','/'))+'; class NoDatabase extends PDO {public function __construct(){}} try {commercialBackup(new NoDatabase(), "", "/invalid", false);}catch(Throwable $e){echo json_encode([get_class($e),$e->getMessage()]);}')
        self.assertEqual(result,['Error','Call to undefined function releaseBackupPath()'])

    def test_current_runtime_loads_all_backup_and_restore_dependencies(self):
        names=['releaseBackupPath','releaseBackupSourceBytes','historyInventory','historyCapture','historyVerify','captureReleaseAssets','verifyReleaseAssets','releaseAdminConnection','verifyReleaseFence','verifyReleaseProcessFence','commercialBackupProof','commercialBootstrap','commercialFailureSummary']
        result=php('require "ops/sulb-commercial/runtime.php"; echo json_encode(array_map("function_exists",'+json.dumps(names)+'));')
        self.assertEqual(result,[True]*len(names))

    def test_fixed_backup_reaches_unchanged_path_guard_without_database_access(self):
        r=php('require "ops/sulb-commercial/runtime.php"; class NoDatabase extends PDO {public function __construct(){}} try {commercialBackup(new NoDatabase(), "", "/invalid", false);}catch(Throwable $e){echo json_encode([get_class($e),$e->getMessage(),$GLOBALS["commercial_runtime_stage"]]);}')
        self.assertEqual(r,['RuntimeException','RELEASE_PRIVATE_BACKUP_REQUIRED','BACKUP_VALIDATE_SCOPE'])

    def test_sql_failure_records_only_state_and_code_without_sql_or_password(self):
        r=php('require "ops/sulb-commercial/runtime.php"; $e=new PDOException("SELECT secret_customer FROM users password=DO_NOT_LOG"); $e->errorInfo=["42000",1142,"private SQL and email"]; echo json_encode(commercialFailureSummary($e,"BACKUP_INVENTORY"));')
        self.assertEqual(r['reason'],'COMMERCIAL_DATABASE_OPERATION_FAILED');self.assertEqual(r['sqlstate'],'42000');self.assertEqual(r['driver_code'],1142)
        self.assertNotIn('secret_customer',json.dumps(r));self.assertNotIn('DO_NOT_LOG',json.dumps(r));self.assertNotIn('private SQL',json.dumps(r))

    def test_dependency_and_policy_failures_are_distinct(self):
        r=php('require "ops/sulb-commercial/runtime.php"; echo json_encode([commercialFailureSummary(new Error("Call to undefined function missingHelper()"),"BACKUP_VALIDATE_SCOPE"),commercialFailureSummary(new RuntimeException("COMMERCIAL_PRIVATE_KEY_DIRECTORY_REQUIRED"),"BACKUP_CREATE_PRIVATE_KEY")]);')
        self.assertEqual(r[0]['reason'],'COMMERCIAL_RUNTIME_DEPENDENCY_MISSING');self.assertEqual(r[1]['reason'],'COMMERCIAL_PRIVATE_KEY_DIRECTORY_REQUIRED')

    def test_invalid_stage_and_untrusted_evidence_path_rejected(self):
        r=php('require "ops/sulb-commercial/runtime.php"; try{commercialCheckpoint("SQL password=private");}catch(Throwable $e){echo json_encode([$e->getMessage(),commercialPersistFailure("/tmp",[])]);}')
        self.assertEqual(r,['COMMERCIAL_INVALID_DIAGNOSTIC_STAGE',False])

    def test_original_backup_path_predicate_is_preserved_exactly(self):
        old=subprocess.check_output(['git','show','69e30414ea15913bf6aea95ab4c989880b8ad339:ops/sulb-rc/release-backup.php'],cwd=ROOT,text=True)
        function=next(line for line in old.splitlines() if line.startswith('function releaseBackupPath('))
        self.assertIn(function,(ROOT/'ops/sulb-rc/release-backup-path.php').read_text())


if __name__=='__main__':unittest.main()
