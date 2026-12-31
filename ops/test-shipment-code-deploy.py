"""Focused deployment tests: no live commands, credentials or database connections."""
import ast
import importlib.util
from pathlib import Path
import tempfile
import types
import unittest
from unittest.mock import patch

spec=importlib.util.spec_from_file_location('shipment_deploy',Path(__file__).with_name('shipment-code-deploy.py'))
d=importlib.util.module_from_spec(spec);spec.loader.exec_module(d)

class DeploymentTests(unittest.TestCase):
    def test_success_releases_after_readiness(self):
        seen=[];d.activate(seen.append)
        self.assertEqual(seen,['maintenance','backend','frontend','readiness','release','public_http'])

    def test_each_failure_stops_remaining_steps(self):
        for stop in ('maintenance','backend','frontend','readiness'):
            seen=[]
            def operation(name):
                seen.append(name)
                if name==stop:raise RuntimeError('injected')
            with self.assertRaises(RuntimeError):d.activate(operation)
            self.assertNotIn('release',seen)
            self.assertNotIn('public_http',seen)

    def test_patch_and_code_only_restore_preserve_other_files(self):
        with tempfile.TemporaryDirectory()as temp:
            root=Path(temp);back=root/'live';source=root/'source/backend';saved=root/'previous/backend-files'
            for base in (back,source,saved):base.mkdir(parents=True)
            obj=object.__new__(d.Deploy);obj.source=root/'source';obj.previous=root/'previous';obj.work=root/'run';obj.api_gid=0;obj.old_hashes={}
            for i,name in enumerate(d.PATCH):
                for base in (back,source,saved): (base/name).parent.mkdir(parents=True,exist_ok=True)
                (source/name).write_text('approved-'+str(i))
                if i:
                    (back/name).write_text('old-'+str(i));(saved/name).write_text('old-'+str(i))
                    obj.old_hashes[name]=d.digest(back/name)
                else:obj.old_hashes[name]=None
            (back/'.env').write_text('private-retained');(back/'attachment.bin').write_bytes(b'keep')
            with patch.object(d,'BACK',back),patch.object(d.os,'chown',create=True):
                obj.patch()
                for name in d.PATCH:self.assertEqual(d.digest(back/name),d.digest(source/name))
                obj.patch(restore=True)
            self.assertFalse((back/d.PATCH[0]).exists())
            for name in d.PATCH[1:]:self.assertEqual(d.digest(back/name),obj.old_hashes[name])
            self.assertEqual((back/'.env').read_text(),'private-retained')
            self.assertEqual((back/'attachment.bin').read_bytes(),b'keep')

    def test_env_only_restricts_modes_without_changing_bytes(self):
        fake=types.SimpleNamespace(st_mode=0o100664,st_nlink=1,st_uid=123)
        path=types.SimpleNamespace(lstat=lambda:fake,name='.env.production')
        with patch.object(d,'digest',return_value='same'),patch.object(d.os,'chmod')as chmod:
            self.assertEqual(d.safe_env(path,123),'same');chmod.assert_called_once_with(path,0o600)

    def test_env_rejects_links_and_unknown_owner(self):
        for mode,links,uid in ((0o120777,1,123),(0o100664,2,123),(0o100664,1,999),(0o100777,1,123)):
            path=types.SimpleNamespace(lstat=lambda:types.SimpleNamespace(st_mode=mode,st_nlink=links,st_uid=uid),name='.env.production')
            with patch.object(d.os,'chmod')as chmod:
                with self.assertRaises(RuntimeError):d.safe_env(path,123)
                chmod.assert_not_called()

    def test_failed_readiness_invokes_rollback(self):
        obj=object.__new__(d.Deploy);obj.down=True;obj.patch_started=True
        obj.preflight=lambda:None;obj.prepare=lambda:None
        events=[]
        def step(name):
            events.append(name)
            if name=='readiness':raise RuntimeError('probe failure')
        obj.steps=step;obj.rollback=lambda:events.append('rollback')
        with patch('builtins.print'),self.assertRaisesRegex(RuntimeError,'probe failure'):obj.execute()
        self.assertEqual(events[-1],'rollback');self.assertNotIn('release',events)

    def test_failure_before_window_does_not_trigger_service_recovery(self):
        obj=object.__new__(d.Deploy);obj.down=False;obj.patch_started=False
        obj.preflight=lambda:None;obj.prepare=lambda:None
        obj.steps=lambda name:(_ for _ in ()).throw(RuntimeError('before maintenance'))
        obj.rollback=lambda:self.fail('must not touch services')
        with patch('builtins.print'),self.assertRaises(RuntimeError):obj.execute()

    def test_rollback_failure_keeps_maintenance_and_never_calls_up(self):
        with tempfile.TemporaryDirectory()as temp:
            back=Path(temp);(back/'storage/framework').mkdir(parents=True);(back/'storage/framework/down').write_text('owned maintenance')
            obj=object.__new__(d.Deploy);obj.front_new=False;obj.front_saved=False;obj.patch_started=True;obj.down=True;obj.cache_wait=0;obj.old_hashes={'saved':'same'};obj.secret='test';obj.php='php8.5';obj.maintenance_hash=d.digest(back/'storage/framework/down')
            calls=[];obj.patch=lambda restore=False:calls.append(('restore',restore));obj.backend_hashes=lambda root:obj.old_hashes
            def run(args,**kwargs):
                calls.append(args)
                if args==['systemctl','start',d.UNIT]:raise RuntimeError('cannot restart restored code')
            obj.run=run
            with patch.object(d,'BACK',back):
                with self.assertRaises(RuntimeError):obj.rollback()
            self.assertTrue((back/'storage/framework/down').exists())
            self.assertFalse(any(isinstance(x,list)and'up'in x for x in calls))
            self.assertIn(('restore',True),calls)

    def test_successful_rollback_checks_http_before_maintenance_release(self):
        with tempfile.TemporaryDirectory()as temp:
            back=Path(temp);(back/'storage/framework').mkdir(parents=True);(back/'storage/framework/down').write_text('owned maintenance')
            obj=object.__new__(d.Deploy);obj.front_new=False;obj.front_saved=False;obj.patch_started=True;obj.down=True;obj.cache_wait=0;obj.old_hashes={};obj.secret='test';obj.php='php8.5';obj.maintenance_hash=d.digest(back/'storage/framework/down')
            calls=[];obj.patch=lambda restore=False:calls.append('restore');obj.backend_hashes=lambda root:{}
            def run(args,**kwargs):
                calls.append('up'if'up'in args else'unit')
                if'up'in args:(back/'storage/framework/down').unlink()
            obj.run=run;obj.http=lambda *args,**kwargs:calls.append('http')
            with patch.object(d,'BACK',back):obj.rollback()
            self.assertGreater(calls.index('up'),calls.index('http'))
            self.assertFalse(obj.down)
            self.assertFalse((back/'storage/framework/down').exists())

    def test_never_releases_replaced_maintenance(self):
        with tempfile.TemporaryDirectory()as temp:
            back=Path(temp);(back/'storage/framework').mkdir(parents=True);marker=back/'storage/framework/down';marker.write_text('our decision')
            obj=object.__new__(d.Deploy);obj.maintenance_hash=d.digest(marker)
            marker.write_text('another operator maintenance')
            with patch.object(d,'BACK',back):
                with self.assertRaisesRegex(RuntimeError,'MAINTENANCE_OWNERSHIP_CHANGED_STOP'):obj.own_maintenance()
            self.assertTrue(marker.exists())

    def test_no_migration_or_shared_service_mutation_commands(self):
        source=Path(d.__file__).read_text();tree=ast.parse(source)
        for node in ast.walk(tree):
            if isinstance(node,ast.List):
                strings=[x.value for x in node.elts if isinstance(x,ast.Constant) and isinstance(x.value,str)]
                if 'artisan' in strings:self.assertTrue('up'in strings or'down'in strings)
                if 'systemctl'in strings and any(x in strings for x in ('stop','start','restart','reload')):
                    self.assertIn('UNIT',ast.unparse(node));self.assertNotIn('php8.5-fpm',ast.unparse(node))
        self.assertNotIn('opcache_reset(',source)
        self.assertIn("START TRANSACTION READ ONLY",d.PHP_CHECK)
        self.assertIn("$loader->setPsr4('App\\\\'",d.PHP_CHECK)
        self.assertIsNone(d.APP)
        self.assertEqual(d.BASE,'9a2f691d9d2b5941be36345326d69b48ba8cd89e')
        self.assertEqual(len(d.PATCH),12)
        self.assertIn('EXPLICIT_APPROVED_APPLICATION_SHA_REQUIRED',source)
        self.assertIn("'merge-base','--is-ancestor',BASE,APP",source)

    def test_candidate_check_maps_every_patched_class_not_stale_live_classmap(self):
        self.assertIn("json_decode($argv[3]",d.PHP_CHECK)
        for name in d.PATCH:self.assertTrue(name.startswith('app/') and name.endswith('.php'))
        self.assertIn("getNumberOfParameters()===7",d.PROBE)
        self.assertIn("getNumberOfParameters()===8",d.PROBE)
        self.assertIn("'documentRate'",d.PROBE)

    def test_patch_whitelist_covers_only_this_functional_backend_diff(self):
        import subprocess
        repo=Path(d.__file__).resolve().parent.parent
        changed=subprocess.check_output(['git','diff','--name-only',d.BASE,'--','backend/app'],cwd=repo,text=True).splitlines()
        new=subprocess.check_output(['git','ls-files','--others','--exclude-standard','backend/app'],cwd=repo,text=True).splitlines()
        self.assertEqual(set(d.PATCH),{path.removeprefix('backend/') for path in changed+new})

if __name__=='__main__':unittest.main(verbosity=2)
