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
            (root/'backend/composer.lock').write_text(json.dumps({'packages':[{'name':'a/b','version':'v1'}]}))
            data=vendor/'composer/installed.json';data.write_text(json.dumps({'packages':[{'name':'a/b','version':'v1'}]}))
            for current,dirs,files in os.walk(root):
                pathlib.Path(current).chmod(0o755)
                for name in files:(pathlib.Path(current)/name).chmod(0o644)
            m.locked_vendor(root,os.getuid())
            data.write_text(json.dumps({'packages':[{'name':'a/b','version':'v2'}]}))
            with self.assertRaisesRegex(ValueError,'CANDIDATE_LOCKED_VENDOR_MISMATCH'):m.locked_vendor(root,os.getuid())
    def test_fresh_backup_restore_skips_composer_only_in_that_mode(self):
        import ast
        text=pathlib.Path(__file__).with_name('history-stage.py').read_text()
        tree=ast.parse(text)
        guarded=[node for node in ast.walk(tree)if isinstance(node,ast.If)and ast.unparse(node.test)=="mode != '--verify-release-backup'"]
        self.assertEqual(len(guarded),1)
        self.assertIn("'composer'",ast.unparse(guarded[0]))
        self.assertNotIn('vendor/autoload.php',pathlib.Path(__file__).with_name('run-private-backup-check.php').read_text())
if __name__=='__main__':unittest.main()

