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
            obj.run=run;obj.http=lambda *args,**kwargs:calls.append('http');obj.runtime=lambda **kwargs:calls.append('runtime');obj.renew_cookie=lambda:calls.append('cookie')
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
        self.assertIn("getNumberOfParameters()===6",d.PROBE)
        self.assertIn("getNumberOfParameters()===8",d.PROBE)
        self.assertIn("'documentRate'",d.PROBE)

    def test_patch_whitelist_covers_only_this_functional_backend_diff(self):
        import subprocess
        repo=Path(d.__file__).resolve().parent.parent
        changed=subprocess.check_output(['git','diff','--name-only',d.BASE,d.RECOVERY_APP,'--','backend/app'],cwd=repo,text=True).splitlines()
        new=[] # Historical code-only scope is pinned to its approved application, not newer feature work.
        self.assertEqual(set(d.PATCH),{path.removeprefix('backend/') for path in changed+new})


class StoppedRecoveryTests(unittest.TestCase):
    def fixture(self, temp):
        import subprocess,os
        root=Path(temp);back=root/'api/live';front=root/'web/live';back.mkdir(parents=True);front.mkdir(parents=True)
        old=root/'sulb-shipment-code-79ea8685754f4643';old.mkdir();previous=front.parent.parent/'.sulb-code-backups'/old.name;previous.mkdir(parents=True)
        work=root/'recovery';work.mkdir();obj=object.__new__(d.Deploy)
        obj.recovery=old;obj.work=work;obj.api_uid=1005;obj.uid=1004;obj.recovery_previous=previous
        repo=Path(d.__file__).resolve().parent.parent
        original=subprocess.check_output(['git','show',d.RECOVERY_APP+':ops/shipment-code-deploy.py'],cwd=repo)
        constants={}
        for node in ast.parse(original.decode()).body:
            if isinstance(node,ast.Assign) and isinstance(node.value,ast.Constant):
                for target in node.targets:
                    if isinstance(target,ast.Name):constants[target.id]=node.value.value
        for name,key in [('check.php','PHP_CHECK'),('runtime.php','PHP_RUNTIME')]: (old/name).write_text(constants[key])
        (old/'stage.json').write_text(d.json.dumps({'stage':'READINESS','commit':d.RECOVERY_APP,'previous_code':str(previous)}))
        data={}
        for index,name in enumerate(d.PATCH):
            app=('approved-'+name).encode();base=None if 'LegacyInvoiceHeaderCost' in name else ('base-'+name).encode()
            data[d.RECOVERY_APP,'backend/'+name]=app;data[d.BASE,'backend/'+name]=base
            source=old/'source/backend'/name;source.parent.mkdir(parents=True,exist_ok=True);source.write_bytes(app)
            saved=previous/'backend-files'/name;saved.parent.mkdir(parents=True,exist_ok=True)
            if base is not None:saved.write_bytes(base)
            live=back/name;live.parent.mkdir(parents=True,exist_ok=True)
            value=app if index%2==0 else base
            if value is not None:live.write_bytes(value)
        data[d.RECOVERY_APP,'ops/shipment-code-deploy.py']=original;obj.git_content=lambda commit,name:data.get((commit,name))
        for file in (back/'.env',old/'source/backend/.env'):file.write_text('synthetic-local-environment')
        marker=back/'storage/framework/down';marker.parent.mkdir(parents=True);secret='a'*32;marker.write_text(d.json.dumps({'secret':secret,'status':503}))
        stamp=1;payload={'expires_at':stamp,'mac':d.hmac.new(secret.encode(),str(stamp).encode(),d.hashlib.sha256).hexdigest()}
        cookie=d.base64.b64encode(d.json.dumps(payload).encode()).decode()
        (old/'cookie-private.txt').write_text('#HttpOnly_api.sulb.mgye.tech\tFALSE\t/\tFALSE\t1\tlaravel_maintenance\t'+cookie+'\n')
        # Native Windows fixtures do not simulate POSIX mode bits. Separate guard tests cover them.
        real_stat=Path.stat
        def stat(path,*args,**kwargs):
            if path==previous:return types.SimpleNamespace(st_uid=0,st_mode=0o40700)
            return real_stat(path,*args,**kwargs)
        def trust(path,owners):
            if not path.is_file() or path.is_symlink():raise RuntimeError('TEST_TRUST_FAILURE')
        import contextlib
        stack=contextlib.ExitStack();stack.enter_context(patch.object(d,'APP',d.RECOVERY_APP));stack.enter_context(patch.object(d,'BACK',back));stack.enter_context(patch.object(d,'FRONT',front));stack.enter_context(patch.object(d,'trusted_attempt'));stack.enter_context(patch.object(d,'trusted_file',trust));stack.enter_context(patch.object(Path,'stat',stat));stack.enter_context(patch.object(d,'restrict_qualified_code',side_effect=lambda row,root,owners: self.assertEqual(d.digest(Path(row['path'])),row['sha256'])));stack.enter_context(patch.object(d,'code_identity',side_effect=lambda info:tuple(getattr(info,key) for key in ('st_dev','st_ino','st_uid','st_gid','st_nlink','st_size','st_mode','st_mtime_ns','st_mtime_ns'))))
        return obj,back,front,previous,stack

    def test_classifies_mixed_live_backend_and_keeps_original_evidence(self):
        with tempfile.TemporaryDirectory()as temp:
            obj,back,front,previous,stack=self.fixture(temp)
            before={str(p):d.digest(p) for p in obj.recovery.rglob('*') if p.is_file()}
            with stack:obj.admit_stopped()
            self.assertTrue(obj.down);self.assertEqual(obj.fallback_commit,d.BASE)
            self.assertEqual(before,{str(p):d.digest(p) for p in obj.recovery.rglob('*') if p.is_file()})
            evidence=d.json.loads((obj.work/'stopped-state-private.json').read_text());self.assertIn('TARGET',evidence['backend_files'].values());self.assertIn('PREVIOUS',evidence['backend_files'].values())

    def test_unknown_live_backend_stops_without_editing_maintenance(self):
        with tempfile.TemporaryDirectory()as temp:
            obj,back,front,previous,stack=self.fixture(temp);marker=back/'storage/framework/down';before=d.digest(marker);(back/d.PATCH[0]).write_text('unknown code')
            with stack,self.assertRaisesRegex(RuntimeError,'PERMISSION_BATCH_NOT_QUALIFIED'):obj.admit_stopped()
            self.assertEqual(before,d.digest(marker))

    def test_rejects_changed_original_source_and_stage(self):
        for name in ('stage.json','source/backend/'+d.PATCH[0],'runtime.php','cookie-private.txt'):
            with tempfile.TemporaryDirectory()as temp:
                obj,back,front,previous,stack=self.fixture(temp)
                file=obj.recovery/name
                file.write_text('{}' if name=='stage.json' else 'altered')
                with stack,self.assertRaises((RuntimeError,ValueError)):obj.admit_stopped()
                self.assertTrue((back/'storage/framework/down').exists())

    def test_rejects_mixed_previous_backend_even_if_each_file_is_known(self):
        with tempfile.TemporaryDirectory()as temp:
            obj,back,front,previous,stack=self.fixture(temp)
            (previous/'backend-files'/d.PATCH[0]).write_bytes((obj.recovery/'source/backend'/d.PATCH[0]).read_bytes())
            with stack,self.assertRaisesRegex(RuntimeError,'PERMISSION_BATCH_NOT_QUALIFIED'):obj.admit_stopped()

    def test_frontend_source_check_rejects_changed_file_or_link(self):
        import os
        with tempfile.TemporaryDirectory()as temp:
            root=Path(temp);(root/'app').mkdir();file=root/'app/page.tsx';file.write_text('approved')
            manifest={'app/page.tsx':d.source_blob(file)};owners=(file.stat().st_uid,)
            self.assertTrue(d.frontend_matches(root,manifest,owners));file.write_text('changed')
            self.assertFalse(d.frontend_matches(root,manifest,owners))
            file.write_text('approved');os.link(file,root/'alias.tsx')
            self.assertFalse(d.frontend_matches(root,manifest,owners))

    def test_stopped_prepare_reuses_matching_build_without_npm_or_env_changes(self):
        import shutil
        with tempfile.TemporaryDirectory()as temp:
            obj,back,front,previous,stack=self.fixture(temp)
            def populate(root,text):
                (root/'app').mkdir(parents=True,exist_ok=True);(root/'app/page.tsx').write_text(text)
                (root/'.env.production').write_text('private-preserved');(root/'.next/static').mkdir(parents=True);(root/'.next/BUILD_ID').write_text('build-'+text)
                (root/'.next/static/app.js').write_text('إضافة سيارة إضافة سائق تعديل الشحنة حذف الشحنة حُفظت الفاتورة سعر الصرف https://api.sulb.mgye.tech')
            target=previous/'failed-frontend';populate(target,'approved');populate(front,'base')
            obj.candidate=Path(temp)/'candidate';obj.previous=Path(temp)/'new-backup';obj.own_maintenance=lambda:None
            manifests={d.RECOVERY_APP:{'app/page.tsx':d.source_blob(target/'app/page.tsx')},d.BASE:{'app/page.tsx':d.source_blob(front/'app/page.tsx')}}
            obj.frontend_manifest=lambda commit:manifests[commit];obj.fallback_commit=d.BASE;calls=[]
            def run(args,**kwargs):
                calls.append(args);self.assertEqual(args[0],'rsync');shutil.copytree(Path(args[2]),Path(args[3]),dirs_exist_ok=True)
            obj.run=run;obj.save_previous_and_check_candidate=lambda:obj.previous.mkdir()
            with stack,patch.object(d,'safe_env',side_effect=lambda path,uid:d.digest(path)):
                obj.prepare_stopped()
            self.assertEqual((obj.candidate/'.env.production').read_text(),'private-preserved');self.assertEqual((obj.rollback_front/'app/page.tsx').read_text(),'base');self.assertTrue(calls)

    def test_rollback_failure_preserves_original_readiness_reason(self):
        obj=object.__new__(d.Deploy);obj.down=True;obj.patch_started=True;obj.preflight=lambda:None;obj.prepare=lambda:None
        obj.steps=lambda name:(_ for _ in ()).throw(RuntimeError('FPM_BINDING_FILES_REQUIRED'))
        obj.rollback=lambda:(_ for _ in ()).throw(RuntimeError('HTTP_API_HTTP_STATUS_502'))
        with patch('builtins.print')as output,self.assertRaisesRegex(RuntimeError,'FPM_BINDING_FILES_REQUIRED'):obj.execute()
        self.assertTrue(any('HTTP_API_HTTP_STATUS_502' in str(call) for call in output.call_args_list))

    def test_http_502_is_named_without_exposing_response_body(self):
        obj=object.__new__(d.Deploy);obj.work=Path('private')
        obj.run=lambda *args,**kwargs:(_ for _ in ()).throw(RuntimeError('HTTP_STATUS_502'))
        with self.assertRaisesRegex(RuntimeError,'HTTP_API_HTTP_STATUS_502'):obj.http('https://api.sulb.mgye.tech/up',200)

    def test_runtime_probes_have_unique_paths_nonce_and_exact_file_map(self):
        with tempfile.TemporaryDirectory()as temp:
            obj=object.__new__(d.Deploy);obj.work=Path(temp);obj.source=Path(temp)/'source';obj.api_gid=0;obj.php='php8.5';obj.patch_started=True;obj.backend_hashes=lambda root:{'app/Test.php':'a'*64}
            paths=[]
            def run(args,**kwargs):
                probe=Path(args[3]);program=probe.read_text();paths.append(str(probe));self.assertIn(args[-1],program);self.assertIn('a'*64,program)
                return d.json.dumps({'wait':6,'nonce_verified':True,'binding_checks':{'files':True}})
            obj.run=run
            with patch.object(d.os,'chown',create=True),patch.object(d.os,'chmod'):
                obj.runtime();obj.runtime()
            self.assertNotEqual(paths[0],paths[1]);self.assertTrue(all(not Path(p).exists() for p in paths))

    def test_recovery_is_pinned_and_does_not_modify_application_source(self):
        source=Path(d.__file__).read_text()
        self.assertIn("sys.argv[2]==RECOVERY_APP",source);self.assertIn("--recover-stopped",source)
        self.assertIn('self.renew_cookie()',source);self.assertNotIn('opcache_invalidate(',source);self.assertNotIn('opcache_reset(',source)

    def test_private_file_guard_rejects_wrong_owner_write_bits_and_hardlinks(self):
        for mode,links,uid in ((0o100664,1,0),(0o100600,2,0),(0o100600,1,987),(0o120777,1,0)):
            file=types.SimpleNamespace(name='evidence',lstat=lambda:types.SimpleNamespace(st_mode=mode,st_nlink=links,st_uid=uid))
            with self.assertRaises(RuntimeError):d.trusted_file(file,(0,1004))

    def test_cookie_renewal_is_live_and_preserves_maintenance_and_original_cookie(self):
        with tempfile.TemporaryDirectory()as temp:
            work=Path(temp);obj=object.__new__(d.Deploy);obj.work=work;obj.secret='a'*32;calls=[];obj.own_maintenance=lambda:calls.append('owned')
            old=work/'original-cookie';old.write_text('expired original evidence');attempts=[]
            def run(args,**kwargs):
                attempts.append(args)
                if len(attempts)==1:raise RuntimeError('HTTP_STATUS_502')
                return '302'
            obj.run=run
            with patch.object(d,'cookie_matches',return_value=True),patch.object(d.time,'sleep'):obj.renew_cookie()
            self.assertEqual(len(attempts),2);self.assertEqual(old.read_text(),'expired original evidence');self.assertIn('--cookie-jar',attempts[1]);self.assertNotIn('artisan',attempts[1])

    def test_php_programs_are_syntax_valid_without_executing_runtime_or_database(self):
        import subprocess,shutil
        php=shutil.which('php');self.assertIsNotNone(php)
        for program in (d.PHP_CHECK,d.PHP_RUNTIME,d.PROBE.replace('EXPECTED_FILES','[]').replace('PROBE_NONCE','"nonce"').replace('VERIFY_BINDING','true')):
            with tempfile.TemporaryDirectory()as temp:
                file=Path(temp)/'syntax.php';file.write_text(program,encoding='utf-8')
                result=subprocess.run([php,'-l',str(file)],capture_output=True,text=True);self.assertEqual(result.returncode,0,result.stderr+result.stdout)

    def test_real_php_probe_accepts_six_parameter_app_and_rejects_wrong_hash_or_signature(self):
        import subprocess,json,shutil,io,tarfile
        repo=Path(d.__file__).resolve().parent.parent
        historical=tempfile.TemporaryDirectory();self.addCleanup(historical.cleanup);back=Path(historical.name)/'backend'
        archive=subprocess.check_output(['git','-C',str(repo),'archive',d.RECOVERY_APP,'backend/app'])
        with tarfile.open(fileobj=io.BytesIO(archive))as tar:tar.extractall(historical.name,filter='data')
        expected={name:d.digest(back/name) for name in d.PATCH}
        php=shutil.which('php');self.assertIsNotNone(php)
        for mutation in ('correct','seven_parameters','wrong_hash'):
            files=expected.copy()
            if mutation=='wrong_hash':files[d.PATCH[0]]='0'*64
            program=d.PROBE.replace('/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech',back.as_posix()).replace('VERIFY_BINDING','true').replace('PROBE_NONCE','"test-nonce"').replace('EXPECTED_FILES',"json_decode('"+json.dumps(files)+"',true)")
            if mutation=='seven_parameters':program=program.replace('getNumberOfParameters()===6','getNumberOfParameters()===7')
            loader="$loader=require "+json.dumps((repo/'backend/vendor/autoload.php').as_posix())+";$loader->setPsr4('App\\\\',[$root.'/app/']);foreach($loader->getClassMap()as$c=>$f)if(str_starts_with($c,'App\\\\')){$p=$root.'/app/'.substr(str_replace('\\\\','/',$c),4).'.php';if(is_file($p))$loader->addClassMap([$c=>$p]);}"
            program=program.replace("require $root.'/vendor/autoload.php';",loader)
            program=program.replace('<?php','<?php if(!function_exists("posix_geteuid")){function posix_geteuid(){return 1004;}}',1)
            with tempfile.TemporaryDirectory()as temp:
                file=Path(temp)/'probe.php';file.write_text(program,encoding='utf-8')
                result=subprocess.run([php,str(file)],capture_output=True,text=True);self.assertEqual(result.returncode,0,result.stderr)
                data=json.loads(result.stdout);self.assertEqual(data['shipment_binding'],mutation=='correct')
                if mutation=='seven_parameters':self.assertFalse(data['binding_checks']['shipment_save'])
                if mutation=='wrong_hash':self.assertFalse(data['binding_checks']['files'])


class PermissionRepairTests(unittest.TestCase):
    def posix_model(self,path,mode=0o664,uid=0,links=1):
        import contextlib
        state={'mode':mode,'uid':uid,'gid':33,'links':links,'ctime':10}
        real_lstat=Path.lstat;real_fstat=d.os.fstat
        def metadata(info):
            return types.SimpleNamespace(st_dev=info.st_dev,st_ino=info.st_ino,st_uid=state['uid'],st_gid=state['gid'],st_nlink=state['links'],st_size=info.st_size,st_mode=0o100000|state['mode'],st_mtime_ns=info.st_mtime_ns,st_ctime_ns=state['ctime'])
        def lstat(file,*args,**kwargs):
            info=real_lstat(file,*args,**kwargs)
            return metadata(info) if file==path else info
        def chmod(fd,value):state['mode']=value;state['ctime']+=1
        stack=contextlib.ExitStack();stack.enter_context(patch.object(Path,'lstat',lstat));stack.enter_context(patch.object(d.os,'fstat',side_effect=lambda fd:metadata(real_fstat(fd))));change=stack.enter_context(patch.object(d.os,'fchmod',side_effect=chmod,create=True))
        return state,stack,change

    def test_664_repair_removes_only_write_bits_and_preserves_bytes_owner_and_mtime(self):
        for mode,expected in ((0o664,0o644),(0o666,0o644),(0o660,0o640),(0o644,0o644)):
            with tempfile.TemporaryDirectory()as temp:
                root=Path(temp);file=root/'code.php';file.write_bytes(b'approved synthetic PHP code');before=file.read_bytes();mtime=file.stat().st_mtime_ns
                state,stack,change=self.posix_model(file,mode)
                with stack:
                    row=d.qualified_code_snapshot(file,root,(0,),{d.digest(file)})
                    self.assertEqual(row['normalized_mode'],expected)
                    d.restrict_qualified_code(row,root,(0,))
                    self.assertEqual(state['mode'],expected);self.assertEqual(state['uid'],0);self.assertEqual(state['gid'],33)
                    self.assertEqual(change.call_count,int(mode!=expected))
                self.assertEqual(file.read_bytes(),before);self.assertEqual(file.stat().st_mtime_ns,mtime)

    def test_rejects_unknown_owner_links_special_mode_or_hash_without_chmod(self):
        for mode,uid,links,wronghash in ((0o664,999,1,False),(0o664,0,2,False),(0o775,0,1,False),(0o2664,0,1,False),(0o120777,0,1,False),(0o664,0,1,True)):
            with tempfile.TemporaryDirectory()as temp:
                root=Path(temp);file=root/'code.php';file.write_bytes(b'approved');state,stack,change=self.posix_model(file,mode,uid,links)
                with stack,self.assertRaises(RuntimeError):d.qualified_code_snapshot(file,root,(0,),{'0'*64 if wronghash else d.digest(file)})
                change.assert_not_called();self.assertEqual(state['mode'],mode)

    def test_rejects_race_after_qualification_before_chmod(self):
        for attack in ('content','links','owner'):
            with tempfile.TemporaryDirectory()as temp:
                root=Path(temp);file=root/'code.php';file.write_bytes(b'approved');state,stack,change=self.posix_model(file)
                with stack:
                    row=d.qualified_code_snapshot(file,root,(0,),{d.digest(file)})
                    if attack=='content':file.write_bytes(b'changed')
                    elif attack=='links':state['links']=2
                    else:state['uid']=999
                    with self.assertRaises(RuntimeError):d.restrict_qualified_code(row,root,(0,))
                change.assert_not_called()

    def test_original_strict_file_guard_is_unchanged(self):
        import subprocess
        repo=Path(d.__file__).resolve().parent.parent
        original=subprocess.check_output(['git','show',d.RECOVERY_APP+':ops/shipment-code-deploy.py'],cwd=repo,text=True)
        def guard(source):return ast.dump(next(node for node in ast.parse(source).body if isinstance(node,ast.FunctionDef) and node.name=='trusted_file'))
        self.assertEqual(guard(original),guard(Path(d.__file__).read_text()))

    def test_failed_chmod_stops_with_original_bytes_and_mode(self):
        with tempfile.TemporaryDirectory()as temp:
            root=Path(temp);file=root/'code.php';file.write_bytes(b'approved');state,stack,change=self.posix_model(file)
            with stack:
                row=d.qualified_code_snapshot(file,root,(0,),{d.digest(file)})
                with patch.object(d.os,'fchmod',side_effect=PermissionError('injected'),create=True),self.assertRaises(PermissionError):d.restrict_qualified_code(row,root,(0,))
            self.assertEqual(state['mode'],0o664);self.assertEqual(file.read_bytes(),b'approved')

    def test_all_files_are_checked_before_any_permission_or_copy_change(self):
        fixture=StoppedRecoveryTests()
        with tempfile.TemporaryDirectory()as temp:
            obj,back,front,previous,stack=fixture.fixture(temp)
            (obj.recovery/'source/backend'/d.PATCH[-1]).write_text('unknown late source')
            with stack,patch.object(d,'restrict_qualified_code')as restrict,patch.object(d,'protected_code_copy')as copy,patch('builtins.print'),self.assertRaisesRegex(RuntimeError,'PERMISSION_BATCH_NOT_QUALIFIED'):obj.admit_stopped()
            restrict.assert_not_called();copy.assert_not_called()
            report=d.json.loads((obj.work/'backend-permission-review-private.json').read_text())
            self.assertEqual(len(report['files'])+len(report['errors']),3*len(d.PATCH));self.assertEqual(report['status'],'BLOCKED');self.assertTrue((back/'storage/framework/down').exists())

    def test_protected_previous_copy_supports_rollback_without_mutating_original_evidence(self):
        fixture=StoppedRecoveryTests()
        with tempfile.TemporaryDirectory()as temp:
            obj,back,front,previous,stack=fixture.fixture(temp)
            before={str(file):d.digest(file) for file in obj.recovery.rglob('*') if file.is_file()};saved_before={str(file):d.digest(file) for file in previous.rglob('*') if file.is_file()}
            obj.previous=obj.work/'new-previous';obj.api_gid=0
            with stack,patch('builtins.print'),patch.object(d.os,'chown',create=True):
                obj.admit_stopped();self.assertTrue(obj.rollback_source.is_relative_to(obj.work));obj.old_hashes=obj.backend_hashes(back)
                obj.patch(restore=True)
                self.assertEqual(obj.backend_hashes(back),obj.rollback_hashes)
            self.assertEqual(before,{str(file):d.digest(file) for file in obj.recovery.rglob('*') if file.is_file()})
            self.assertEqual(saved_before,{str(file):d.digest(file) for file in previous.rglob('*') if file.is_file()});self.assertTrue((back/'storage/framework/down').exists())

if __name__=='__main__':unittest.main(verbosity=2)
