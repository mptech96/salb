"""Read-only source validation and byte copies for the existing locked Backend vendor."""
import hashlib,json,os,shutil,stat
from pathlib import Path


def copy_locked_vendor(source,destination,lock,expected_lock,uid):
    def need(ok,code):
        if not ok:raise RuntimeError(code)
    identity=lambda v:(v.st_dev,v.st_ino,v.st_uid,v.st_gid,v.st_mode,v.st_nlink,v.st_size,v.st_mtime_ns,v.st_ctime_ns)
    source=Path(source);destination=Path(destination)
    need(source.is_dir() and not source.is_symlink() and source.resolve()==source,'COMMERCIAL_VENDOR_CANONICAL_REQUIRED')
    root_stat=source.lstat()
    need(root_stat.st_uid==0 and not stat.S_IMODE(root_stat.st_mode)&0o022,'COMMERCIAL_VENDOR_SOURCE_NOT_PROTECTED')
    need(hashlib.sha256(Path(lock).read_bytes()).hexdigest()==expected_lock,'COMMERCIAL_VENDOR_LOCK_CHANGED')
    locked=json.loads(Path(lock).read_text());versions={p['name']:p['version']for p in locked['packages']};all_versions=versions|{p['name']:p['version']for p in locked.get('packages-dev',[])}
    installed=json.loads((source/'composer/installed.json').read_text());installed=installed['packages']if isinstance(installed,dict)else installed
    actual={p['name']:p['version']for p in installed}
    need(all(actual.get(n)==v for n,v in versions.items()) and all(all_versions.get(n)==v for n,v in actual.items()),'COMMERCIAL_VENDOR_INSTALLED_LOCK_MISMATCH')
    need(not destination.exists(),'COMMERCIAL_NEW_VENDOR_COPY_REQUIRED');destination.mkdir(mode=0o700,parents=True)
    hashes={}
    for root,dirs,files in os.walk(source,followlinks=False):
        root=Path(root)
        for name in dirs+files:
            src=root/name;relative=src.relative_to(source);dest=destination/relative;s=src.lstat()
            need(s.st_uid==0 and not stat.S_IMODE(s.st_mode)&0o022,'COMMERCIAL_VENDOR_SOURCE_NOT_PROTECTED')
            if src.is_symlink():
                target=src.resolve();need(target.is_relative_to(source) and target.is_file(),'COMMERCIAL_VENDOR_LINK_ESCAPE');dest.parent.mkdir(parents=True,exist_ok=True);dest.symlink_to(os.readlink(src));hashes[str(relative)]='LINK:'+os.readlink(src);continue
            if src.is_dir():dest.mkdir(mode=0o700,exist_ok=True);continue
            need(stat.S_ISREG(s.st_mode) and s.st_nlink==1,'COMMERCIAL_VENDOR_FILE_IDENTITY_REQUIRED');dest.parent.mkdir(parents=True,exist_ok=True)
            with open(src,'rb')as f,open(dest,'xb')as out:
                before=os.fstat(f.fileno());need(identity(before)==identity(s),'COMMERCIAL_VENDOR_CHANGED_BEFORE_COPY');shutil.copyfileobj(f,out);after=os.fstat(f.fileno())
            need(identity(before)==identity(after)==identity(src.stat()),'COMMERCIAL_VENDOR_CHANGED_DURING_COPY');dest.chmod(0o600);hashes[str(relative)]=hashlib.sha256(dest.read_bytes()).hexdigest()
    return hashlib.sha256(json.dumps(hashes,sort_keys=True).encode()).hexdigest()
