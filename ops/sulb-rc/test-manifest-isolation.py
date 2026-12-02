import hashlib,importlib.util,json,os,pathlib,tempfile,unittest
spec=importlib.util.spec_from_file_location('isolation',pathlib.Path(__file__).with_name('manifest-isolation.py'))
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)

@unittest.skipUnless(os.name=='posix','Private inode acceptance requires Linux')
class ManifestIsolation(unittest.TestCase):
    def fixture(self,base):
        old=base/'sulb-release-backup.a744a4784d95555a';old.mkdir(mode=0o700)
        work=base/('sulb-history-restore-'+'a'*16);work.mkdir(mode=0o700)
        data=json.dumps({'synthetic_only':True,'created_unix':42}).encode()
        source=old/'manifest-private.json';source.write_bytes(data);source.chmod(0o600)
        alias=work/'manifest-private.json';os.link(source,alias)
        verified={'backup_restore_verification':'PASS','owned_server_stopped':True,
                  'production_connected':False,'host_production_identities_unchanged':True,'private_work_directory':str(work)}
        proof=old/'backup-verification.json';proof.write_text(json.dumps(verified));proof.chmod(0o600)
        receipt={'approved_commit':'05bc07baf0209fef919f6267011b2c464716fed7','database':'sulbprod',
                 'backup_files_sha256':{'manifest-private.json':hashlib.sha256(data).hexdigest(),
                 'backup-verification.json':hashlib.sha256(proof.read_bytes()).hexdigest()}}
        auth=old/'upgrade-authorization.json';auth.write_text(json.dumps(receipt));auth.chmod(0o600)
        return old,work,data
    def test_proves_both_links_preserves_original_and_derives_one_link(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));source=old/'manifest-private.json'
            before=m.signature(source.stat())
            out=m.inspect_manifest(old,True,os.getuid())
            self.assertTrue(out['all_links_accounted_for']);self.assertFalse(out['original_files_replaced'])
            self.assertEqual(out['verified_alias'],str(work/'manifest-private.json'))
            copy=old/m.COPY
            self.assertEqual(copy.read_bytes(),data);self.assertEqual(copy.stat().st_nlink,1)
            self.assertEqual(m.signature(source.stat()),before);self.assertEqual(source.stat().st_nlink,2)
            self.assertEqual(m.inspect_manifest(old,False,os.getuid())['sha256'],hashlib.sha256(data).hexdigest())
    def test_unknown_third_link_is_rejected_without_copy(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d))
            os.link(old/'manifest-private.json',pathlib.Path(d)/'unreviewed')
            with self.assertRaisesRegex(ValueError,'RECOVERY_UNACCOUNTED_MANIFEST_LINKS'):m.inspect_manifest(old,True,os.getuid())
            self.assertFalse((old/m.COPY).exists())
    def test_wrong_restore_inode_is_rejected(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));alias=work/'manifest-private.json'
            alias.rename(work/'retained-original-alias')
            alias.write_bytes(data);alias.chmod(0o600);os.link(alias,work/'other')
            with self.assertRaisesRegex(ValueError,'RECOVERY_EXPECTED_HARDLINK_NOT_FOUND'):m.inspect_manifest(old,True,os.getuid())
    def test_nonprivate_restore_directory_is_rejected(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));work.chmod(0o755)
            with self.assertRaisesRegex(ValueError,'RECOVERY_ALIAS_DIRECTORY_NOT_PRIVATE'):m.inspect_manifest(old,True,os.getuid())
    def test_nonprivate_inode_is_rejected(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));(old/'manifest-private.json').chmod(0o666)
            with self.assertRaisesRegex(ValueError,'RECOVERY_MANIFEST_FILE_NOT_PRIVATE'):m.inspect_manifest(old,True,os.getuid())
    def test_changed_source_hash_is_rejected(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));(old/'manifest-private.json').write_bytes(b'changed')
            with self.assertRaisesRegex(ValueError,'RECOVERY_MANIFEST_HASH_MISMATCH'):m.inspect_manifest(old,True,os.getuid())
    def test_changed_restore_proof_is_rejected(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));(old/'backup-verification.json').write_text('{}')
            with self.assertRaisesRegex(ValueError,'RECOVERY_RESTORE_PROOF_HASH_MISMATCH'):m.inspect_manifest(old,True,os.getuid())
    def test_changed_copy_is_rejected(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));m.inspect_manifest(old,True,os.getuid())
            (old/m.COPY).write_bytes(b'changed')
            with self.assertRaisesRegex(ValueError,'RECOVERY_MANIFEST_HASH_MISMATCH'):m.inspect_manifest(old,False,os.getuid())
    def test_relinked_copy_is_rejected_by_single_link_guard(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));m.inspect_manifest(old,True,os.getuid())
            os.link(old/m.COPY,work/'copy-alias')
            with self.assertRaisesRegex(ValueError,'RECOVERY_MANIFEST_FILE_NOT_PRIVATE'):m.inspect_manifest(old,False,os.getuid())
    def test_future_restore_copies_json_without_linking_original(self):
        with tempfile.TemporaryDirectory()as d:
            base=pathlib.Path(d);source=base/'new.json';source.write_bytes(b'{"synthetic":true}');source.chmod(0o600)
            target=base/'restore.json'
            m.copy_private_json(source,target,owner=os.getuid())
            self.assertEqual(source.stat().st_nlink,1);self.assertEqual(target.stat().st_nlink,1)
            self.assertEqual(source.read_bytes(),target.read_bytes())
            self.assertNotEqual(source.stat().st_ino,target.stat().st_ino)
    def test_cross_mount_alias_is_rejected(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d));source=old/'manifest-private.json';alias=work/'manifest-private.json'
            with self.assertRaisesRegex(ValueError,'RECOVERY_MANIFEST_BIND_ALIAS_REJECTED'):
                m.prove_alias(source,alias,hashlib.sha256(data).hexdigest(),os.getuid(),lambda p:'one'if p==source else'two')
    def test_isolation_requires_preparation_and_never_fabricates_proof(self):
        with tempfile.TemporaryDirectory()as d:
            old,work,data=self.fixture(pathlib.Path(d))
            with self.assertRaisesRegex(ValueError,'RECOVERY_MANIFEST_ISOLATION_REQUIRED'):m.inspect_manifest(old,False,os.getuid())
            self.assertFalse((old/m.COPY).exists());self.assertFalse((old/m.PROOF).exists())

if __name__=='__main__':unittest.main()

