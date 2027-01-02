import copy,importlib.util,json,os,sys,tempfile,unittest
from pathlib import Path
from unittest.mock import patch
sys.dont_write_bytecode=True
HERE=Path(__file__).resolve().parent
sys.path.insert(0,str(HERE));sys.path.insert(0,str(HERE.parent/'sulb-rc'))
spec=importlib.util.spec_from_file_location('verify',HERE/'database-verify.py');v=importlib.util.module_from_spec(spec);spec.loader.exec_module(v)
spec=importlib.util.spec_from_file_location('native',HERE.parent/'sulb-rc/history-stage.py');n=importlib.util.module_from_spec(spec);spec.loader.exec_module(n)
class QualificationTests(unittest.TestCase):
    def proof(self):
        meta={k:'a'*64 for k in ('prepared_receipt_sha256','archive_sha256')};meta.update(application_commit=v.APP,preparation_tool_commit=v.PREP_TOOL,verification_tool_commit='b'*40)
        proof=meta|{k:True for k in ('owned_server_stopped','host_production_identities_unchanged','owned_cgroup_removed','old_columns_and_rows_preserved','exact_migration_scope')}
        proof.update(commercial_rehearsal='PASS',snapshot_restore_rehearsal='PASS',old_code_boot_after_schema='PASS',production_connected=False,foreign_key_orphans=0,migrations=v.PLAN['migrations']);return meta,proof
    def test_complete_proof_is_accepted(self):
        m,p=self.proof();v.verify_proof(p,m)
    def test_every_binding_mismatch_is_rejected(self):
        m,p=self.proof()
        for k in m:
            with self.subTest(k=k):
                wrong=p|{k:'different'}
                with self.assertRaises(RuntimeError):v.verify_proof(wrong,m)
    def test_isolation_data_and_old_boot_fail_closed(self):
        m,p=self.proof()
        for k in ('owned_server_stopped','host_production_identities_unchanged','owned_cgroup_removed','old_columns_and_rows_preserved','exact_migration_scope','snapshot_restore_rehearsal','old_code_boot_after_schema','commercial_rehearsal','foreign_key_orphans','production_connected','migrations'):
            with self.subTest(k=k):
                bad=copy.deepcopy(p);bad[k]=True if k=='production_connected' else 1 if k=='foreign_key_orphans' else None
                with self.assertRaises(RuntimeError):v.verify_proof(bad,m)
    def test_two_exact_hashes_are_required(self):
        m,p=self.proof();p['migrations']=copy.deepcopy(p['migrations']);p['migrations'][0]['sha256']='0'*64
        with self.assertRaises(RuntimeError):v.verify_proof(p,m)
    def test_bundle_is_database_only_without_asset_scan(self):
        files=n.prepared_update_files(Path('/private/backup'),Path('/private/key'))
        self.assertEqual(set(files),{'snapshot.enc','manifest-private.json','schema-objects.enc','backup-metadata.json','snapshot.key'})
        self.assertNotIn('backend.assets.enc',files)
    def test_immutable_evidence_cannot_be_overwritten(self):
        with tempfile.TemporaryDirectory()as d:
            p=Path(d)/'proof.json';v.save(p,{'first':True})
            with self.assertRaises(FileExistsError):v.save(p,{'first':False})
            self.assertEqual(json.loads(p.read_text()),{'first':True})
    @unittest.skipUnless(sys.platform=='linux' and os.geteuid()==0,'Linux root permission semantics')
    def test_private_evidence_rejects_symlink_hardlink_and_public_mode(self):
        with tempfile.TemporaryDirectory()as d:
            p=Path(d)/'p';p.write_text('{}');p.chmod(0o600);v.private(p)
            link=Path(d)/'link';os.link(p,link)
            with self.assertRaises(RuntimeError):v.private(p)
            link.unlink();link.symlink_to(p)
            with self.assertRaises(RuntimeError):v.private(link)
            p.chmod(0o644)
            with self.assertRaises(RuntimeError):v.private(p)
    def test_no_production_activation_command_in_entry(self):
        shell=(HERE/'verify-database.sh').read_text();capture=(HERE/'capture.php').read_text()
        for forbidden in ('artisan migrate','systemctl','artisan down','artisan up','--execute','--prepare'):
            self.assertNotIn(forbidden,shell)
        for forbidden in ('ALTER TABLE','CREATE DATABASE','DELETE FROM','UPDATE users','commercialBackup('):self.assertNotIn(forbidden,capture)
    def test_clone_runs_only_pinned_migration_paths_and_preserves_rows(self):
        text=(HERE/'restore.php').read_text()
        for required in ("verifyHistoryNativeContext(","ReleaseWriteFence::permitOwnedQa(","commercialAfter($before, $after)","commercialRowProof($db, $before) === $rows","commercialIntegrity($db)","commercialPlan()['migrations']"):
            self.assertIn(required,text)
        self.assertNotIn('commercialFinancialSmoke',text)
        self.assertNotIn('verifyReleaseAssets',text)
    def test_previous_financial_tests_are_not_rerun(self):
        self.assertNotIn('commercialFinancialSmoke',(HERE/'clone-check.php').read_text())
        self.assertIn("('old-boot',) if s.get('prepared_update')",(HERE.parent/'sulb-rc/history-stage.py').read_text())
if __name__=='__main__':unittest.main()
