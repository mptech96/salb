import importlib.util,json,os,pathlib,shutil,subprocess,tempfile,unittest
from unittest.mock import patch
BASE=pathlib.Path(__file__).parent
spec=importlib.util.spec_from_file_location('ui_files',BASE/'frontend-release-files.py');mod=importlib.util.module_from_spec(spec);spec.loader.exec_module(mod)
BASH=shutil.which('bash') or r'C:/Program Files/Git/bin/bash.exe'
class Files(unittest.TestCase):
 def setUp(self):
  self.tmp=tempfile.TemporaryDirectory();self.root=pathlib.Path(self.tmp.name);self.work=self.root/'work';self.live=self.root/'live';self.candidate=self.work/'candidate'
  for p in (self.candidate/'app',self.candidate/'public',self.live/'app',self.live/'public',self.live/'.next'):p.mkdir(parents=True,exist_ok=True)
  for p in (self.candidate,self.live): (p/'app/page.tsx').write_text('fixture');(p/'public/logo.svg').write_text('fixture')
  (self.live/'.next/BUILD_ID').write_text('old');(self.live/'.env.production').write_text('FIXTURE=not-a-secret');(self.live/'.env.production').chmod(0o600)
  self.chown=patch.object(os,'chown',create=True);self.chown.start()
  self.env_patch=patch.object(mod,'private_env_stat',return_value=True) if os.name=='nt' else None
  if self.env_patch:self.env_patch.start()
 def tearDown(self):
  if self.env_patch:self.env_patch.stop()
  self.chown.stop();self.tmp.cleanup()
 def stage(self):mod.stage('', 'pinned-fixture', self.live,self.work,0,0)
 def test_persistent_env_and_uploads_preserved(self):
  (self.live/'public/uploads').mkdir();(self.live/'public/uploads/x.txt').write_text('fixture attachment');self.stage();mod.check(self.work,self.candidate)
  self.assertEqual((self.candidate/'.env.production').read_text(),'FIXTURE=not-a-secret');self.assertEqual((self.candidate/'public/uploads/x.txt').read_text(),'fixture attachment')
 def test_readable_existing_env_is_copied_privately_without_mutating_source(self):
  from types import SimpleNamespace as S
  with patch.object(mod,'private_env_stat',wraps=mod.private_env_stat) if os.name!='nt' else patch.object(mod,'private_env_stat',return_value=True):
   p=self.live/'.env.production';p.chmod(0o644);before=p.read_bytes();before_mode=p.stat().st_mode
   self.stage();self.assertEqual(p.read_bytes(),before);self.assertEqual(p.stat().st_mode,before_mode)
   self.assertEqual((self.candidate/'.env.production').read_bytes(),before)
   if os.name!='nt':self.assertEqual((self.candidate/'.env.production').stat().st_mode&0o777,0o600)
 def test_env_error_is_actionable_without_contents(self):
  with patch.object(mod,'private_env_stat',return_value=False):
   with self.assertRaisesRegex(RuntimeError,r'UI_ENV_SOURCE_UNTRUSTED:\.env.production:mode='):self.stage()
 def test_unknown_file_blocks_before_switch(self):
  (self.live/'unreviewed.php').write_text('fixture')
  with self.assertRaisesRegex(RuntimeError,'UI_UNMANAGED_PATH'):self.stage()
 def test_custom_tracked_asset_blocks(self):
  (self.live/'public/logo.svg').write_text('changed')
  with self.assertRaisesRegex(RuntimeError,'UI_MODIFIED_PUBLIC_ASSET'):self.stage()
 def test_source_drift_blocks(self):
  self.stage();(self.candidate/'app/page.tsx').write_text('changed')
  with self.assertRaisesRegex(RuntimeError,'UI_APPROVED_SOURCE_DRIFT'):mod.check(self.work,self.candidate)
 def test_env_drift_blocks(self):
  self.stage();(self.candidate/'.env.production').write_text('changed')
  with self.assertRaisesRegex(RuntimeError,'CONFIGURATION_OR_FILES_DRIFT'):mod.check(self.work,self.candidate)
 def test_new_public_attachment_blocks_rollback(self):
  self.stage();(self.candidate/'public/new.txt').write_text('new')
  with self.assertRaisesRegex(RuntimeError,'UI_NEW_PUBLIC_FILES'):mod.check(self.work,self.candidate)
 def test_hardlink_rejected(self):
  os.link(self.live/'app/page.tsx',self.live/'app/linked.tsx')
  with self.assertRaisesRegex(RuntimeError,'UI_REGULAR_SINGLE_LINK'):self.stage()
 def test_build_feature_required(self):
  # Real HTTP fixture: served assets must match bytes, and both quick-add labels must exist.
  import http.server,threading
  static=self.candidate/'.next/static';static.mkdir(parents=True);(static/'x.js').write_text('no feature')
  html=self.root/'page.html';html.write_text('<script src="/_next/static/x.js"></script>')
  candidate=self.candidate
  class Handler(http.server.BaseHTTPRequestHandler):
   def do_GET(self):
    data=(candidate/'.next/static/x.js').read_bytes();self.send_response(200);self.end_headers();self.wfile.write(data)
   def log_message(self,*args):pass
  server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler);thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
  try:
   with self.assertRaisesRegex(RuntimeError,'UI_QUICK_ADD_NOT_IN_BUILD'):mod.assets(candidate,html,'http://127.0.0.1:'+str(server.server_port))
   (static/'x.js').write_text('+ إضافة سيارة + إضافة سائق',encoding='utf-8');mod.assets(candidate,html,'http://127.0.0.1:'+str(server.server_port))
  finally:server.shutdown();server.server_close();thread.join()
class PosixPolicy(unittest.TestCase):
 def test_env_modes_fail_closed(self):
  from types import SimpleNamespace as S
  self.assertTrue(mod.private_env_stat(S(st_uid=0,st_gid=1005,st_mode=0o640),1005,1005))
  for mode in (0o600,0o640,0o644):self.assertTrue(mod.private_env_stat(S(st_uid=0,st_gid=99,st_mode=mode),1005,1005))
  for s in [S(st_uid=0,st_gid=1005,st_mode=0o666),S(st_uid=0,st_gid=1005,st_mode=0o660),S(st_uid=99,st_gid=1005,st_mode=0o600)]:self.assertFalse(mod.private_env_stat(s,1005,1005))
class EnvRepair(unittest.TestCase):
 def test_exact_664_repair_keeps_bytes_and_owner(self):
  from types import SimpleNamespace as S
  with tempfile.TemporaryDirectory() as tmp:
   p=pathlib.Path(tmp).resolve()/'.env.production';p.write_bytes(b'fixture-only')
   original=p.stat();before=S(st_mode=0o100664,st_nlink=1,st_uid=0,st_gid=1005,st_dev=original.st_dev,st_ino=original.st_ino)
   after=S(**{**vars(before),'st_mode':0o100644})
   with patch.object(os,'O_NOFOLLOW',getattr(os,'O_NOFOLLOW',0),create=True),patch.object(os,'O_NONBLOCK',getattr(os,'O_NONBLOCK',0),create=True),patch.object(os,'fstat',side_effect=[before,after]),patch.object(os,'fchmod',create=True) as chmod:
    result=mod.repair_env_source(p,1005,1005,mod.digest(p));chmod.assert_called_once();self.assertEqual(chmod.call_args.args[1],0o644)
   self.assertTrue(result['content_unchanged']);self.assertEqual(p.read_bytes(),b'fixture-only')
 def test_foreign_owner_or_group_or_wrong_mode_never_chmod(self):
  from types import SimpleNamespace as S
  with tempfile.TemporaryDirectory() as tmp:
   p=pathlib.Path(tmp).resolve()/'.env.production';p.write_bytes(b'fixture-only')
   for uid,gid,mode,links in [(99,1005,0o100664,1),(0,99,0o100664,1),(0,1005,0o100666,1),(0,1005,0o100664,2)]:
    with patch.object(os,'O_NOFOLLOW',getattr(os,'O_NOFOLLOW',0),create=True),patch.object(os,'O_NONBLOCK',getattr(os,'O_NONBLOCK',0),create=True),patch.object(os,'fstat',return_value=S(st_mode=mode,st_nlink=links,st_uid=uid,st_gid=gid)),patch.object(os,'fchmod',create=True) as chmod:
     with self.assertRaisesRegex(RuntimeError,'UI_ENV_REPAIR_SCOPE_REQUIRED'):mod.repair_env_source(p,1005,1005,mod.digest(p))
     chmod.assert_not_called()
 def test_changed_content_never_chmod(self):
  from types import SimpleNamespace as S
  with tempfile.TemporaryDirectory() as tmp:
   p=pathlib.Path(tmp).resolve()/'.env.production';p.write_bytes(b'fixture-only')
   with patch.object(os,'O_NOFOLLOW',getattr(os,'O_NOFOLLOW',0),create=True),patch.object(os,'O_NONBLOCK',getattr(os,'O_NONBLOCK',0),create=True),patch.object(os,'fstat',return_value=S(st_mode=0o100664,st_nlink=1,st_uid=0,st_gid=1005)),patch.object(os,'fchmod',create=True) as chmod:
    with self.assertRaisesRegex(RuntimeError,'UI_ENV_CONTENT_CHANGED'):mod.repair_env_source(p,1005,1005,'0'*64)
    chmod.assert_not_called()
class Shell(unittest.TestCase):
 def run_shell(self,body):
  source=(BASE/'deploy-frontend-only.sh').resolve().as_posix();return subprocess.run([BASH,'-c',f'source "{source}"\n'+body],capture_output=True,text=True)
 def test_syntax(self):self.assertEqual(subprocess.run([BASH,'-n',str(BASE/'deploy-frontend-only.sh')],capture_output=True).returncode,0)
 def test_shared_service_rejected(self):
  r=self.run_shell('systemctl(){ echo SHOULD_NOT_RUN; }; unit_op stop php8.5-fpm.service');self.assertNotEqual(r.returncode,0);self.assertNotIn('SHOULD_NOT_RUN',r.stdout)
 def test_only_start_stop_frontend_allowed(self):
  r=self.run_shell('systemctl(){ echo "$*"; }; unit_op start sulb-frontend.service; unit_op stop sulb-frontend.service');self.assertEqual(r.returncode,0);self.assertEqual(r.stdout.splitlines(),['start sulb-frontend.service','stop sulb-frontend.service'])
 def test_rollback_restores_exact_previous_tree(self):
  with tempfile.TemporaryDirectory() as tmp:
   root=pathlib.Path(tmp);live=root/'live';work=root/'work';live.mkdir();work.mkdir();(work/'previous').mkdir();(live/'version').write_text('new');(work/'previous/version').write_text('old')
   r=self.run_shell(f'LIVE="{live.as_posix()}"; WORK="{work.as_posix()}"; MOVED=1; NEW_LIVE=1; systemctl(){{ return 0; }}; http_ok(){{ return 0; }}; restore_old; [[ $MOVED == 0 && $NEW_LIVE == 0 ]]')
   self.assertEqual(r.returncode,0,r.stderr);self.assertEqual((live/'version').read_text(),'old');self.assertEqual((work/'failed/version').read_text(),'new')
if __name__=='__main__':unittest.main()
