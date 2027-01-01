import importlib.util,json,os,pathlib,tempfile,unittest
ROOT=pathlib.Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('commercial_deploy',ROOT/'ops/sulb-commercial/deploy.py');d=importlib.util.module_from_spec(spec);spec.loader.exec_module(d)
class OrderingTests(unittest.TestCase):
 def test_success_order_has_exact_two_migration_stage_and_unlock_after_readiness(self):
  seen=[];state={};d.orchestrate(lambda phase:seen.append(phase),state);self.assertEqual(seen,list(d.PHASES));self.assertLess(seen.index('restore'),seen.index('migrations'));self.assertLess(seen.index('pre_ddl'),seen.index('migrations'));self.assertLess(seen.index('readiness'),seen.index('finalize'));self.assertEqual(state['release'],'SUCCESS')
 def test_failure_at_each_stage_never_releases_or_restores_database(self):
  for fail in d.PHASES:
   with self.subTest(fail=fail):
    seen=[];state={}
    def action(phase):
     seen.append(phase)
     if phase==fail:raise RuntimeError('SYNTHETIC_PHASE_FAILURE')
     if phase=='compatible_rollback':return False
    with self.assertRaises(RuntimeError):d.orchestrate(action,state)
    self.assertEqual(state['release'],'BLOCKED');self.assertNotIn('restore_database',seen)
    if fail not in ('finalize','public_http'):self.assertNotIn('finalize',seen)
    if d.PHASES.index(fail)>=d.PHASES.index('migrations') and fail not in ('finalize','public_http'):self.assertIn('compatible_rollback',seen);self.assertNotIn('rollback_code',seen)
    if fail in ('finalize','public_http'):self.assertIn('emergency_fence',seen);self.assertNotIn('rollback_code',seen)
 def test_clean_additive_schema_allows_code_only_rollback_but_retains_fence(self):
  seen=[];state={}
  def action(phase):
   seen.append(phase)
   if phase=='backend':raise RuntimeError('FAIL')
   if phase=='compatible_rollback':return True
  with self.assertRaises(RuntimeError):d.orchestrate(action,state)
  self.assertIn('rollback_code',seen);self.assertIn('retain_fence',seen);self.assertNotIn('finalize',seen)
 def test_rollback_failure_retains_blocked_state_without_unlock(self):
  state={};seen=[]
  def action(phase):
   seen.append(phase)
   if phase in ('backup','rollback_code'):raise RuntimeError('FAIL')
  with self.assertRaises(RuntimeError):d.orchestrate(action,state)
  self.assertEqual(state['rollback'],'BLOCKED');self.assertNotIn('finalize',seen)
 def test_manifest_hashes_match_original_approved_application_and_scope(self):
  import hashlib,subprocess
  for row in d.PLAN['backend_files']+d.PLAN['migrations']:
   name=row['path'] if row in d.PLAN['migrations'] else 'backend/'+row['path'];data=subprocess.check_output(['git','-C',str(ROOT),'show',d.APP+':'+name]);self.assertEqual(hashlib.sha256(data).hexdigest(),row['sha256'])
  self.assertEqual(len(d.MIGRATIONS),2);self.assertEqual(len(d.PLAN['backend_files']),28);self.assertFalse(d.PLAN['production_execution_authorized'])
 def test_execution_requires_both_owner_commit_arguments_before_creating_work(self):
  source=(ROOT/'ops/sulb-commercial/deploy.py').read_text(encoding='utf-8-sig');self.assertIn("a.owner_approved_app==APP and a.owner_approved_tool==tool",source);self.assertLess(source.index('NEW_EXPLICIT_OWNER_EXECUTION_APPROVAL_REQUIRED'),source.index('CommercialDeploy(repo,work'))
 def test_no_composer_no_general_migrate_and_no_shared_service_operations(self):
  source=(ROOT/'ops/sulb-commercial/deploy.py').read_text(encoding='utf-8-sig');self.assertNotIn("'composer'",source);self.assertNotIn("'migrate'",source);self.assertNotIn("'restart'",source);self.assertNotIn('php8.5-fpm.service',source);self.assertIn('commercial-two-only',source)
 def test_existing_code_only_path_still_has_original_new_file_default(self):
  self.assertTrue(d.code.Deploy.allow_new_backend(None,'app/Services/Accounting/LegacyInvoiceHeaderCost.php'));self.assertFalse(d.code.Deploy.allow_new_backend(None,'app/Services/Unreviewed.php'))
if __name__=='__main__':unittest.main()
