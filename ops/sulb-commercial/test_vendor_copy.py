"""Focused copy tests; production source is never mutated by the copier."""
import hashlib
import json
import os
from pathlib import Path
import stat
import tempfile
import types
import unittest
from unittest.mock import patch
from vendor_copy import copy_locked_vendor


class VendorCopyTests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory(prefix='sulb-vendor-copy-')
        self.base=Path(self.tmp.name).resolve();self.src=self.base/'vendor';self.src.mkdir()
        (self.src/'composer').mkdir()
        self.lock=self.base/'composer.lock';self.lock.write_text(json.dumps({'packages':[{'name':'vendor/pkg','version':'1.0'}]}))
        (self.src/'composer/installed.json').write_text(json.dumps({'packages':[{'name':'vendor/pkg','version':'1.0'}]}))
        (self.src/'autoload.php').write_bytes(b'<?php return true;')
        for f in self.src.rglob('*'):
            if f.is_file():f.chmod(0o444)
        self.sha=hashlib.sha256(self.lock.read_bytes()).hexdigest()
        self.original_lstat=Path.lstat
        self.real_fstat=os.fstat
        def windows_fstat(fd):
            s=self.real_fstat(fd)
            if os.name=='nt':
                v={k:getattr(s,k) for k in dir(s) if k.startswith('st_')}
                # Python Windows lstat exposes birth-time as ctime; fd fstat exposes
                # change-time. Normalize only this platform discrepancy in fixtures.
                v['st_ctime_ns']=s.st_birthtime_ns
                return types.SimpleNamespace(**v)
            return s
        self.fd_mock=patch('vendor_copy.os.fstat',windows_fstat);self.fd_mock.start()
        # Windows cannot express POSIX directory modes. Only normalize directories,
        # retaining actual file descriptor identities for every byte-copy assertion.
        original=self.original_lstat
        def lstat(path,*args,**kwargs):
            s=original(path,*args,**kwargs)
            if os.name=='nt' and stat.S_ISDIR(s.st_mode):
                values={k:getattr(s,k) for k in dir(s) if k.startswith('st_')}
                values['st_mode']=s.st_mode & ~0o022
                return types.SimpleNamespace(**values)
            return s
        self.mock=patch.object(Path,'lstat',lstat);self.mock.start()
        if os.name!='nt':
            for f in [self.src,*self.src.rglob('*')]:
                if f.is_dir():f.chmod(0o700)

    def tearDown(self):
        self.mock.stop();self.fd_mock.stop()
        for f in self.base.rglob('*'):
            if f.is_file():f.chmod(0o600)
        self.tmp.cleanup()

    def copy(self):return copy_locked_vendor(self.src,self.base/'copy',self.lock,self.sha,0)

    def test_exact_copy_preserves_source_bytes(self):
        before={str(p.relative_to(self.src)):hashlib.sha256(p.read_bytes()).hexdigest() for p in self.src.rglob('*') if p.is_file()}
        self.assertEqual(len(self.copy()),64)
        after={str(p.relative_to(self.src)):hashlib.sha256(p.read_bytes()).hexdigest() for p in self.src.rglob('*') if p.is_file()}
        self.assertEqual(before,after)
        self.assertEqual(before,{str(p.relative_to(self.base/'copy')):hashlib.sha256(p.read_bytes()).hexdigest() for p in (self.base/'copy').rglob('*') if p.is_file()})

    def test_lock_changed(self):
        self.lock.write_text('{}')
        with self.assertRaisesRegex(RuntimeError,'LOCK_CHANGED'):self.copy()

    def test_installed_version_mismatch(self):
        f=self.src/'composer/installed.json';f.chmod(0o600);f.write_text('{"packages":[]}');f.chmod(0o444)
        with self.assertRaisesRegex(RuntimeError,'INSTALLED_LOCK_MISMATCH'):self.copy()

    def test_writable_file_rejected(self):
        f=self.src/'autoload.php';original=self.original_lstat
        def changed(p,*args,**kwargs):
            s=original(p,*args,**kwargs)
            if p==f:
                v={k:getattr(s,k) for k in dir(s) if k.startswith('st_')};v['st_mode']|=0o020;return types.SimpleNamespace(**v)
            if os.name=='nt' and stat.S_ISDIR(s.st_mode):
                v={k:getattr(s,k) for k in dir(s) if k.startswith('st_')};v['st_mode']&=~0o022;return types.SimpleNamespace(**v)
            return s
        with patch.object(Path,'lstat',changed),self.assertRaisesRegex(RuntimeError,'SOURCE_NOT_PROTECTED'):self.copy()

    def test_hardlink_rejected(self):
        os.link(self.src/'autoload.php',self.base/'retained-link')
        with self.assertRaisesRegex(RuntimeError,'FILE_IDENTITY_REQUIRED'):self.copy()

    def test_fd_identity_change_rejected(self):
        real=os.fstat
        def changed(fd):
            s=real(fd);v={k:getattr(s,k) for k in dir(s) if k.startswith('st_')};v['st_ino']+=1;return types.SimpleNamespace(**v)
        with patch('vendor_copy.os.fstat',changed),self.assertRaisesRegex(RuntimeError,'CHANGED_BEFORE_COPY'):self.copy()

    def test_untrusted_root_owner_rejected(self):
        original=Path.lstat
        def changed(p,*args,**kwargs):
            s=original(p,*args,**kwargs)
            if p==self.src:
                v={k:getattr(s,k) for k in dir(s) if k.startswith('st_')};v['st_uid']=1234;return types.SimpleNamespace(**v)
            return s
        with patch.object(Path,'lstat',changed),self.assertRaisesRegex(RuntimeError,'SOURCE_NOT_PROTECTED'):self.copy()

    def test_multiple_links_on_installed_metadata_rejected(self):
        os.link(self.src/'composer/installed.json',self.base/'retained-installed')
        with self.assertRaisesRegex(RuntimeError,'FILE_IDENTITY_REQUIRED'):self.copy()

    def test_existing_destination_rejected(self):
        (self.base/'copy').mkdir()
        with self.assertRaisesRegex(RuntimeError,'NEW_VENDOR_COPY_REQUIRED'):self.copy()


if __name__=='__main__':unittest.main()
