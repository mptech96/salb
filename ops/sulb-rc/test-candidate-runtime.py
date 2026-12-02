import importlib.util,json,os,pathlib,stat,tempfile,unittest
spec=importlib.util.spec_from_file_location('candidate',pathlib.Path(__file__).with_name('candidate-runtime.py'))
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)

@unittest.skipUnless(os.name=='posix','POSIX ownership/mode acceptance runs in Linux CI')
class CandidateRoots(unittest.TestCase):
    def fixture(self,root):
        root.chmod(0o755)
        (root/'backend').mkdir(mode=0o775)
        (root/'ops/sulb-rc').mkdir(parents=True,mode=0o775)
        (root/'ops').chmod(0o775)
        (root/'backend').chmod(0o775)
        (root/'ops/sulb-rc').chmod(0o775)
        (root/'backend/a.php').write_text('UNCHANGED')
        (root/'backend/a.php').chmod(0o644)
    def test_only_candidate_directory_write_bits_are_removed(self):
        with tempfile.TemporaryDirectory()as d:
            root=pathlib.Path(d);self.fixture(root)
            paths=m.inspect_roots(root,os.getuid())
            before=(root/'backend/a.php').read_bytes()
            m.secure_roots(paths,os.getuid())
            self.assertTrue(all(not p.stat().st_mode&0o022 for p in paths))
            self.assertEqual((root/'backend/a.php').read_bytes(),before)
            self.assertEqual(len(paths),3)
    def test_nested_writable_file_rejects_before_root_repairs(self):
        with tempfile.TemporaryDirectory()as d:
            root=pathlib.Path(d);self.fixture(root);(root/'backend/a.php').chmod(0o666)
            with self.assertRaisesRegex(ValueError,'CANDIDATE_DESCENDANT_NOT_PROTECTED'):m.inspect_roots(root,os.getuid())
            self.assertTrue((root/'backend').stat().st_mode&0o020)
    def test_pinned_writable_file_is_secured_without_changing_bytes(self):
        import hashlib
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);self.fixture(root)
            path=root/'backend/a.php';path.chmod(0o664)
            digest=hashlib.sha256(path.read_bytes()).hexdigest()
            m.inspect_roots(root,os.getuid(),{'backend/a.php':digest})
            self.assertEqual(stat.S_IMODE(path.stat().st_mode),0o644)
            self.assertEqual(hashlib.sha256(path.read_bytes()).hexdigest(),digest)
    def test_wrong_hash_reports_path_without_repair(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);self.fixture(root)
            path=root/'backend/a.php';path.chmod(0o664)
            with self.assertRaises(m.DescendantFailure) as caught:
                m.inspect_roots(root,os.getuid(),{'backend/a.php':'0'*64})
            self.assertEqual(caught.exception.details['relative_path'],'backend/a.php')
            self.assertEqual(caught.exception.details['protection_failure'],'WRITABLE_FILE_NOT_PINNED')
            self.assertTrue(path.stat().st_mode&0o020)
    def test_hardlinked_descendant_is_never_repaired(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);self.fixture(root)
            os.link(root/'backend/a.php',root/'backend/alias.php')
            with self.assertRaises(m.DescendantFailure) as caught:
                m.inspect_roots(root,os.getuid())
            self.assertEqual(caught.exception.details['protection_failure'],'MULTIPLE_LINKS')
    def test_pinned_directory_is_secured(self):
        import hashlib
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);self.fixture(root)
            nested=root/'backend/nested';nested.mkdir();nested.chmod(0o775)
            path=nested/'b.php';path.write_text('PINNED');path.chmod(0o644)
            m.inspect_roots(root,os.getuid(),{'backend/nested/b.php':hashlib.sha256(path.read_bytes()).hexdigest()})
            self.assertEqual(stat.S_IMODE(nested.stat().st_mode),0o755)
    def test_untracked_bad_file_prevents_all_repairs(self):
        import hashlib
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);self.fixture(root)
            path=root/'backend/a.php';path.chmod(0o664)
            bad=root/'backend/z.log';bad.write_text('UNPROVEN');bad.chmod(0o666)
            with self.assertRaises(m.DescendantFailure):
                m.inspect_roots(root,os.getuid(),{'backend/a.php':hashlib.sha256(path.read_bytes()).hexdigest()})
            self.assertTrue(path.stat().st_mode&0o020)
            self.assertTrue((root/'backend').stat().st_mode&0o020)
    def test_other_owner_is_never_normalized(self):
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);self.fixture(root)
            original=pathlib.Path.lstat
            def info(path,*args,**kwargs):
                value=original(path,*args,**kwargs)
                if path==root/'backend/a.php':
                    fields=list(value);fields[4]=os.getuid()+1
                    return os.stat_result(fields)
                return value
            with patch.object(pathlib.Path,'lstat',info):
                with self.assertRaises(m.DescendantFailure) as caught:
                    m.inspect_roots(root,os.getuid(),{'backend/a.php':'0'*64})
            self.assertEqual(caught.exception.details['protection_failure'],'OWNER_MISMATCH')
    def test_root_link_to_other_domain_is_rejected(self):
        with tempfile.TemporaryDirectory()as d,tempfile.TemporaryDirectory()as other:
            root=pathlib.Path(d);root.chmod(0o755)
            (root/'backend').symlink_to(other,target_is_directory=True)
            (root/'ops/sulb-rc').mkdir(parents=True)
            with self.assertRaisesRegex(ValueError,'CANDIDATE_ROOT_LINK_FORBIDDEN'):m.inspect_roots(root,os.getuid())
    def test_installed_vendor_must_match_locked_non_dev_packages(self):
        with tempfile.TemporaryDirectory()as d:
            root=pathlib.Path(d);vendor=root/'backend/vendor';(vendor/'composer').mkdir(parents=True)
            (vendor/'autoload.php').write_text('SYNTHETIC')
            (vendor/'a/b').mkdir(parents=True)
            (root/'backend/composer.lock').write_text(json.dumps({'packages':[{'name':'a/b','version':'v1'}]}))
            data=vendor/'composer/installed.json';data.write_text(json.dumps({'packages':[{'name':'a/b','version':'v1','install-path':'../a/b'}]}))
            for current,dirs,files in os.walk(root):
                pathlib.Path(current).chmod(0o755)
                for name in files:(pathlib.Path(current)/name).chmod(0o644)
            m.locked_vendor(root,os.getuid())
            data.write_text(json.dumps({'packages':[{'name':'a/b','version':'v2'}]}))
            with self.assertRaises(m.VendorFailure) as caught:m.locked_vendor(root,os.getuid())
            self.assertIn('PACKAGE_VERSION_MISMATCH',[x['protection_failure'] for x in caught.exception.details['issues']])
    def test_fresh_backup_restore_skips_composer_only_in_that_mode(self):
        import ast
        text=pathlib.Path(__file__).with_name('history-stage.py').read_text()
        tree=ast.parse(text)
        guarded=[node for node in ast.walk(tree)if isinstance(node,ast.If)and ast.unparse(node.test)=="mode != '--verify-release-backup'"]
        self.assertEqual(len(guarded),1)
        self.assertIn("'composer'",ast.unparse(guarded[0]))
        self.assertNotIn('vendor/autoload.php',pathlib.Path(__file__).with_name('run-private-backup-check.php').read_text())

@unittest.skipUnless(os.name=='posix','Complete vendor ownership/link tests run in Linux CI')
class VendorReuse(unittest.TestCase):
    def fixture(self,root):
        import copy
        vendor=root/'backend/vendor'
        (root/'audit').mkdir(mode=0o700)
        (vendor/'composer').mkdir(parents=True)
        (vendor/'a/b').mkdir(parents=True)
        (vendor/'autoload.php').write_text('SYNTHETIC AUTOLOAD - NEVER EXECUTED')
        (vendor/'a/b/code.php').write_text('SYNTHETIC PACKAGE - NEVER EXECUTED')
        row={'name':'a/b','version':'v1','type':'library',
             'source':{'type':'git','url':'https://example.invalid/a/b','reference':'a'*40},
             'dist':{'type':'zip','url':'https://example.invalid/a/b.zip','reference':'a'*40,'shasum':''},
             'autoload':{'psr-4':{'A\\B\\':'src/'}}}
        (root/'backend/composer.lock').write_text(json.dumps({'packages':[row]}))
        installed=copy.deepcopy(row);installed['install-path']='../a/b'
        (vendor/'composer/installed.json').write_text(json.dumps({'packages':[installed],'dev':False}))
        for current,dirs,files in os.walk(root):
            pathlib.Path(current).chmod(0o700 if pathlib.Path(current)==root/'audit' else 0o755)
            for name in files:(pathlib.Path(current)/name).chmod(0o644)
        return vendor
    def scan(self,root):
        return m.inspect_vendor(root,os.getuid())[0]
    def reasons(self,report):
        return {x['protection_failure'] for x in report['issues']}
    def approval(self,root):
        r=self.scan(root)
        return {'approved':True,'vendor_tree_sha256':r['vendor_tree_sha256'],
                'composer_lock_sha256':r['composer_lock_sha256'],
                'owner_authorization_reference':'SYNTHETIC TEST APPROVAL'}
    def rewrite(self,vendor,change):
        p=vendor/'composer/installed.json'
        d=json.loads(p.read_text());change(d);p.write_text(json.dumps(d))
    def test_complete_valid_tree_reports_every_file_hash(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);self.fixture(root)
            r=m.locked_vendor(root,os.getuid())
            self.assertEqual(r['issues_count'],0)
            self.assertEqual(r['files_checked'],3)
            self.assertEqual(len(r['vendor_tree_sha256']),64)
            self.assertFalse(r['composer_executed'])
    def test_root_directory_and_file_write_modes_report_exact_paths(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            v.chmod(0o775);(v/'a').chmod(0o775);(v/'a/b/code.php').chmod(0o664)
            with self.assertRaises(m.VendorFailure) as caught:m.locked_vendor(root,os.getuid())
            r=caught.exception.details
            self.assertEqual(r['repair_requirement'],'EXPLICIT_VENDOR_CONTENT_APPROVAL_REQUIRED')
            self.assertEqual(r['issues_count'],3)
            self.assertEqual({x['relative_path'] for x in r['issues']},
                             {'backend/vendor','backend/vendor/a','backend/vendor/a/b/code.php'})
            self.assertTrue(v.stat().st_mode&0o020)
    def test_approved_content_normalizes_all_modes_without_content_or_owner_changes(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            v.chmod(0o775);(v/'a').chmod(0o775);(v/'a/b/code.php').chmod(0o664)
            approval=self.approval(root);before=(v/'a/b/code.php').read_bytes()
            result=m.locked_vendor(root,os.getuid(),approval,audit_root=root/'audit')
            self.assertEqual(result['permission_repairs_count'],3)
            self.assertEqual(result['vendor_tree_sha256'],approval['vendor_tree_sha256'])
            self.assertEqual((v/'a/b/code.php').read_bytes(),before)
            self.assertEqual((v/'a/b/code.php').stat().st_uid,os.getuid())
    def test_old_writable_descriptor_cannot_change_repaired_candidate(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);path=v/'a/b/code.php'
            path.chmod(0o666)
            original=path.read_bytes();oldinode=path.stat().st_ino
            approval=self.approval(root)
            with path.open('r+b') as stale:
                result=m.locked_vendor(root,os.getuid(),approval,audit_root=root/'audit')
                stale.seek(0);stale.write(b'BAD');stale.flush()
            self.assertNotEqual(path.stat().st_ino,oldinode)
            self.assertEqual(path.read_bytes(),original)
            audit=pathlib.Path(result['private_candidate_repair_audit_directory'])
            self.assertEqual((audit/'0.original').read_bytes(),original)
            self.assertEqual(stat.S_IMODE((audit/'0.original').stat().st_mode),0o600)
    def test_file_repair_requires_private_audit_root(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);path=v/'a/b/code.php';path.chmod(0o664)
            approval=self.approval(root)
            with self.assertRaisesRegex(ValueError,'PRIVATE_AUDIT_ROOT_REQUIRED'):
                m.locked_vendor(root,os.getuid(),approval)
            self.assertTrue(path.stat().st_mode&0o020)
    def test_large_writable_tree_is_fully_verified_beyond_output_limit(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            for i in range(110):
                p=v/'a/b'/('extra-'+str(i)+'.php');p.write_text('SYNTHETIC');p.chmod(0o664)
            report=self.scan(root)
            self.assertTrue(report['issues_truncated'])
            self.assertEqual(report['issues_count'],110)
            self.assertTrue(report['repairable_write_permissions_only'])
            result=m.locked_vendor(root,os.getuid(),self.approval(root),audit_root=root/'audit')
            self.assertEqual(result['permission_repairs_count'],110)
            self.assertEqual(result['issues_count'],0)
    def test_modified_content_invalidates_permission_approval(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);v.chmod(0o775)
            approval=self.approval(root)
            (v/'a/b/code.php').write_text('MODIFIED')
            with self.assertRaises(m.VendorFailure):m.locked_vendor(root,os.getuid(),approval,audit_root=root/'audit')
            self.assertTrue(v.stat().st_mode&0o020)
    def test_protected_content_still_rejects_mismatched_accepted_digest(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);approval=self.approval(root)
            (v/'a/b/code.php').write_text('MODIFIED')
            with self.assertRaises(m.VendorFailure) as caught:m.locked_vendor(root,os.getuid(),approval,audit_root=root/'audit')
            self.assertEqual(caught.exception.details['repair_requirement'],'APPROVED_VENDOR_CONTENT_CHANGED')
    def test_missing_explicit_authority_never_repairs(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);v.chmod(0o775)
            approval=self.approval(root);approval['owner_authorization_reference']=''
            with self.assertRaises(m.VendorFailure):m.locked_vendor(root,os.getuid(),approval,audit_root=root/'audit')
            self.assertTrue(v.stat().st_mode&0o020)
    def test_hardlink_to_file_outside_vendor_is_rejected(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            os.link(v/'a/b/code.php',root/'retained.php')
            r=self.scan(root)
            self.assertIn('MULTIPLE_LINKS',self.reasons(r))
            with self.assertRaises(m.VendorFailure):m.locked_vendor(root,os.getuid(),self.approval(root),audit_root=root/'audit')
    def test_internal_file_symlink_is_bound_and_allowed(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            (v/'alias.php').symlink_to('a/b/code.php')
            self.assertEqual(self.scan(root)['issues_count'],0)
    def test_external_broken_cycle_and_directory_links_are_rejected(self):
        for target,reason in [('../../outside.php','LINK_ESCAPE'),('absent','BROKEN_OR_CYCLIC_LINK'),
                              ('alias.php','BROKEN_OR_CYCLIC_LINK'),('a','DIRECTORY_OR_SPECIAL_LINK')]:
            with self.subTest(reason=reason),tempfile.TemporaryDirectory() as d:
                root=pathlib.Path(d);v=self.fixture(root)
                (root/'outside.php').write_text('PRIVATE CONTENT MUST NEVER BE READ')
                (v/'alias.php').symlink_to(target)
                self.assertIn(reason,self.reasons(self.scan(root)))
    def test_vendor_root_symlink_is_never_followed(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            v.rename(root/'retained-vendor')
            v.symlink_to(root/'retained-vendor',target_is_directory=True)
            self.assertIn('VENDOR_ROOT_LINK_OR_TYPE',self.reasons(self.scan(root)))
    def test_special_file_never_blocks_on_open(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            os.mkfifo(v/'pipe')
            self.assertIn('UNSUPPORTED_TYPE',self.reasons(self.scan(root)))
    def test_source_and_dist_reference_tampering_are_detected(self):
        for source in ('source','dist'):
            with self.subTest(source=source),tempfile.TemporaryDirectory() as d:
                root=pathlib.Path(d);v=self.fixture(root)
                self.rewrite(v,lambda doc:doc['packages'][0][source].update(reference='b'*40))
                self.assertIn('PACKAGE_'+source.upper()+'_MISMATCH',self.reasons(self.scan(root)))
    def test_malformed_source_objects_report_metadata_path(self):
        for value in (None,[],123):
            with self.subTest(value=value),tempfile.TemporaryDirectory() as d:
                root=pathlib.Path(d);v=self.fixture(root)
                self.rewrite(v,lambda doc:doc['packages'][0].update(source=value))
                report=self.scan(root)
                source=[x for x in report['issues'] if x['protection_failure']=='PACKAGE_SOURCE_MISMATCH']
                self.assertEqual(source[0]['relative_path'],'backend/vendor/composer/installed.json')
    def test_duplicate_extra_dev_and_missing_packages_reject(self):
        for mode in ('duplicate','extra','missing'):
            with self.subTest(mode=mode),tempfile.TemporaryDirectory() as d:
                root=pathlib.Path(d);v=self.fixture(root)
                def change(doc):
                    if mode=='missing':doc['packages']=[]
                    elif mode=='duplicate':doc['packages'].append(doc['packages'][0])
                    else:
                        extra=dict(doc['packages'][0]);extra['name']='dev/package';doc['packages'].append(extra)
                self.rewrite(v,change)
                r=self.scan(root)
                self.assertTrue(self.reasons(r)&{'PACKAGE_SET_MISMATCH','INSTALLED_METADATA_INVALID_OR_MISSING'})
    def test_package_path_escape_wrong_directory_and_missing_path_reject(self):
        for path in ('../../outside','../composer',None):
            with self.subTest(path=path),tempfile.TemporaryDirectory() as d:
                root=pathlib.Path(d);v=self.fixture(root)
                self.rewrite(v,lambda doc:doc['packages'][0].update({'install-path':path}))
                self.assertTrue(self.reasons(self.scan(root))&{'PACKAGE_INSTALL_PATH_REQUIRED','PACKAGE_INSTALL_PATH_NOT_VERIFIED'})
    def test_missing_autoload_and_invalid_metadata_reject(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            (v/'autoload.php').unlink()
            self.assertIn('AUTOLOAD_REGULAR_FILE_REQUIRED',self.reasons(self.scan(root)))
            (v/'composer/installed.json').write_text('INVALID JSON')
            self.assertIn('INSTALLED_METADATA_INVALID_OR_MISSING',self.reasons(self.scan(root)))
    def test_all_detected_issues_are_scanned_not_just_first_failure(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            (v/'autoload.php').chmod(0o666)
            os.link(v/'a/b/code.php',root/'alias')
            self.rewrite(v,lambda doc:doc['packages'][0].update(version='WRONG'))
            self.assertTrue({'GROUP_OR_OTHER_WRITABLE','MULTIPLE_LINKS','PACKAGE_VERSION_MISMATCH'}<=self.reasons(self.scan(root)))
    def test_mount_boundary_is_rejected(self):
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);inode=v.stat().st_ino
            with patch.object(m,'vendor_mount',lambda fd:'VENDOR' if os.fstat(fd).st_ino==inode else 'BACKEND'):
                self.assertIn('MOUNT_BOUNDARY',self.reasons(self.scan(root)))
    def test_other_owner_is_reported_and_never_repaired(self):
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);target=v/'a/b/code.php';inode=target.stat().st_ino
            originals={name:getattr(os,name) for name in ('stat','lstat','fstat')}
            def wrapper(name):
                def run(*args,**kwargs):
                    value=originals[name](*args,**kwargs)
                    if value.st_ino==inode:
                        data=list(value);data[4]=os.getuid()+1
                        return os.stat_result(data)
                    return value
                return run
            with patch.object(os,'stat',wrapper('stat')),patch.object(os,'lstat',wrapper('lstat')),patch.object(os,'fstat',wrapper('fstat')):
                r=self.scan(root)
                self.assertIn('OWNER_MISMATCH',self.reasons(r))
                with self.assertRaises(m.VendorFailure):m.locked_vendor(root,os.getuid(),self.approval(root),audit_root=root/'audit')
    def test_setuid_file_is_rejected_even_with_digest_approval(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root)
            (v/'a/b/code.php').chmod(0o4644)
            self.assertIn('SPECIAL_MODE_BITS',self.reasons(self.scan(root)))
            with self.assertRaises(m.VendorFailure):m.locked_vendor(root,os.getuid(),self.approval(root),audit_root=root/'audit')
    def test_file_changed_while_scanning_is_rejected(self):
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);path=v/'a/b/code.php'
            original=os.listdir
            def listdir(fd):
                names=original(fd)
                if os.fstat(fd).st_ino==(v/'composer').stat().st_ino:
                    path.write_text('CHANGED AFTER PACKAGE SCAN')
                return names
            with patch.object(os,'listdir',listdir):
                self.assertIn('TREE_CHANGED_AFTER_READ',self.reasons(self.scan(root)))
    def test_complete_diagnostics_are_read_only(self):
        with tempfile.TemporaryDirectory() as d:
            root=pathlib.Path(d);v=self.fixture(root);v.chmod(0o777)
            before={p:vendor_signature_for_test(p) for p in (v,v/'autoload.php',v/'a/b/code.php')}
            self.scan(root)
            self.assertEqual(before,{p:vendor_signature_for_test(p) for p in before})

def vendor_signature_for_test(path):
    info=path.lstat()
    return (info.st_uid,info.st_gid,info.st_mode,info.st_nlink,info.st_size,info.st_mtime_ns,info.st_ctime_ns)

if __name__=='__main__':unittest.main()

