"""Stopped-attempt diagnostics and root-error preservation. No database/network use."""
import importlib.util,json,sys,tempfile,unittest
from pathlib import Path
sys.dont_write_bytecode=True
HERE=Path(__file__).resolve().parent
sys.path.insert(0,str(HERE.parent/'sulb-rc'))
def load(name,file):
    s=importlib.util.spec_from_file_location(name,file);m=importlib.util.module_from_spec(s);s.loader.exec_module(m);return m
d=load('diagnostic',HERE/'diagnose-restore.py');h=load('stage',HERE.parent/'sulb-rc/history-stage.py')
class Diagnostics(unittest.TestCase):
    def test_restore_failure_is_not_overwritten_by_old_boot_failure(self):
        with tempfile.TemporaryDirectory()as tmp:
            p=Path(tmp)/'history-result.json';p.write_text(json.dumps({'snapshot_restore_rehearsal':'BLOCKED','commercial_rehearsal':'BLOCKED','reason':'HISTORY_FILE_INTEGRITY_FAILED'}))
            with self.assertRaises(h.CheckBlocked)as error:h.require_prepared_restore_pass(tmp)
            self.assertEqual(error.exception.code,'HISTORY_FILE_INTEGRITY_FAILED')
    def test_complete_restore_can_proceed_to_old_boot(self):
        with tempfile.TemporaryDirectory()as tmp:
            p=Path(tmp)/'history-result.json';p.write_text(json.dumps({'snapshot_restore_rehearsal':'PASS','commercial_rehearsal':'PASS'}));self.assertEqual(h.require_prepared_restore_pass(tmp)['snapshot_restore_rehearsal'],'PASS')
    def test_missing_or_sensitive_failure_does_not_escape(self):
        with tempfile.TemporaryDirectory()as tmp:
            p=Path(tmp)/'history-result.json';p.write_text(json.dumps({'reason':'SQL secret customer alice token=example'}))
            with self.assertRaises(h.CheckBlocked)as error:h.require_prepared_restore_pass(tmp)
            self.assertEqual(error.exception.code,'UPDATE_PRIVATE_RESTORE_FAILED')
    def test_diagnostics_only_exports_whitelisted_fields(self):
        raw={'reason':'HISTORY_FILE_INTEGRITY_FAILED','stage':'RESTORE_DATABASE_ROWS','sql':'SELECT private','password':'secret','customer':'name','argv':['token'],'failure':{'sqlstate':'23000','driver_code':1452,'source_line':43,'source_file':'history-archive.php','message':'sensitive SQL'}}
        result=d.safe(raw);self.assertEqual(result['failure']['driver_code'],1452)
        for secret in ('secret','SELECT','customer','message','token'):self.assertNotIn(secret,json.dumps(result))
    def test_invalid_codes_and_file_names_not_exported(self):
        self.assertEqual(d.safe({'reason':'password=abc','source_file':'customer-name.php','sqlstate':'23000 private','driver_code':'secret'}),{})
    def test_clone_stage_is_distinct_and_restore_does_not_start_new_financial_tests(self):
        text=(HERE.parent/'sulb-rc/history-stage.py').read_text();self.assertIn("result['stage']='PREVIOUS_CODE_READ_COMPATIBILITY'",text);self.assertIn("if s.get('prepared_update'):require_prepared_restore_pass(work)",text)
    def test_safe_error_summary_added_before_any_retry(self):
        text=(HERE/'restore.php').read_text();self.assertIn('commercialFailureSummary($e, $stage)',text);self.assertNotIn('migrate:fresh',text)
if __name__=='__main__':unittest.main()
