"""Preparation contracts and isolated file-copy tests. Never connects to production."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile
import unittest
sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('support',ROOT/'ops/sulb-update/support.py');m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)


class PrepareTests(unittest.TestCase):
    def test_plan_is_non_mutating_and_pinned(self):
        bash=shutil.which('bash') or 'C:/Program Files/Git/bin/bash.exe'
        p=subprocess.run([bash,str(ROOT/'ops/sulb-update/prepare.sh'),'--plan'],capture_output=True,text=True,check=True)
        self.assertIn(m.APP,p.stdout);self.assertIn('production_activation=NOT_AUTHORIZED',p.stdout)
        self.assertIn('000028,000029_only_after_final_approval',p.stdout)

    def test_preparation_cannot_invoke_old_qualification_or_production_changes(self):
        shell=(ROOT/'ops/sulb-update/prepare.sh').read_text()
        for forbidden in ('--qualify','--execute','artisan down','artisan migrate','systemctl stop','systemctl restart','release-fence.php','production-upgrade.php','migrate:fresh','migrate:reset'):
            self.assertNotIn(forbidden,shell)
        self.assertIn('CURRENT_FRONTEND_ENV_REQUIRED',(ROOT/'ops/sulb-update/support.py').read_text())
        self.assertIn('flock -n 9',shell)

    def test_only_approved_two_migrations_and_app_scope(self):
        self.assertEqual(m.APP,'bbfdacb4a1bdf2d81daa3d50bcdd23235781ec36')
        self.assertEqual(len(m.PLAN['migrations']),2)
        self.assertEqual(len(m.PLAN['backend_files']),28)
        for row in m.PLAN['migrations']:
            blob=subprocess.check_output(['git','-C',str(ROOT),'show',m.APP+':'+row['path']])
            self.assertEqual(hashlib.sha256(blob).hexdigest(),row['sha256'])

    def test_exported_backend_is_accepted_and_changed_migration_is_rejected(self):
        with tempfile.TemporaryDirectory()as d:
            root=Path(d)
            paths=['backend/'+r['path'] for r in m.PLAN['backend_files']]+[r['path'] for r in m.PLAN['migrations']]+['backend/composer.lock']
            for path in paths:
                file=root/Path(path).relative_to('backend');file.parent.mkdir(parents=True,exist_ok=True)
                file.write_bytes(subprocess.check_output(['git','-C',str(ROOT),'show',m.APP+':'+path]))
            m.verify_backend(root)
            (root/Path(m.PLAN['migrations'][0]['path']).relative_to('backend')).write_bytes(b'not the approved migration')
            with self.assertRaisesRegex(RuntimeError,'MIGRATION_HASH_MISMATCH'):m.verify_backend(root)

    def test_compiled_digest_detects_changed_code_but_excludes_runtime_cache(self):
        with tempfile.TemporaryDirectory()as d:
            root=Path(d);(root/'server').mkdir();(root/'cache').mkdir();(root/'server/index.js').write_bytes(b'approved build');(root/'cache/image').write_bytes(b'cache')
            before=m.artifact_digest(root);(root/'cache/image').write_bytes(b'new cache');self.assertEqual(before,m.artifact_digest(root))
            (root/'server/index.js').write_bytes(b'changed executable code');self.assertNotEqual(before,m.artifact_digest(root))

    @unittest.skipUnless(os.name=='posix','Real POSIX ownership/link cases run in Linux CI')
    def test_env_copy_preserves_source_and_uses_private_candidate(self):
        with tempfile.TemporaryDirectory()as d:
            source=Path(d)/'.env';target=Path(d)/'candidate.env';source.write_bytes(b'SYNTHETIC_TEST_VALUE=1\n');source.chmod(0o640)
            before=source.stat();digest=m.env_copy(source,target,os.getuid(),os.getgid());after=source.stat()
            self.assertEqual(source.read_bytes(),target.read_bytes());self.assertEqual(digest,m.sha(source))
            self.assertEqual((before.st_uid,before.st_gid,before.st_mode,before.st_mtime_ns),(after.st_uid,after.st_gid,after.st_mode,after.st_mtime_ns))
            self.assertEqual(stat.S_IMODE(target.stat().st_mode),0o600)

    @unittest.skipUnless(os.name=='posix','Real POSIX ownership/link cases run in Linux CI')
    def test_env_links_and_extra_writes_are_rejected_without_repair(self):
        with tempfile.TemporaryDirectory()as d:
            source=Path(d)/'.env';source.write_bytes(b'SYNTHETIC_ONLY');source.chmod(0o600);target=Path(d)/'target';link=Path(d)/'link';link.symlink_to(source)
            with self.assertRaisesRegex(RuntimeError,'REGULAR_FILE'):m.env_copy(link,target,os.getuid(),os.getgid())
            hard=Path(d)/'hard';os.link(source,hard)
            with self.assertRaisesRegex(RuntimeError,'REGULAR_FILE'):m.env_copy(source,target,os.getuid(),os.getgid())
            hard.unlink();source.chmod(0o666)
            with self.assertRaisesRegex(RuntimeError,'ENV_OWNER'):m.env_copy(source,target,os.getuid(),os.getgid())
            self.assertEqual(stat.S_IMODE(source.stat().st_mode),0o666);self.assertFalse(target.exists())

    @unittest.skipUnless(os.name=='posix','Real POSIX ownership/link cases run in Linux CI')
    def test_existing_destination_not_overwritten(self):
        with tempfile.TemporaryDirectory()as d:
            source=Path(d)/'.env';source.write_bytes(b'new');source.chmod(0o600);target=Path(d)/'target';target.write_bytes(b'previous')
            with self.assertRaises(FileExistsError):m.env_copy(source,target,os.getuid(),os.getgid())
            self.assertEqual(target.read_bytes(),b'previous')


if __name__=='__main__':unittest.main()
