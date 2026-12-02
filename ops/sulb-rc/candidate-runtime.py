"""Secure only candidate roots; verify already installed locked Backend dependencies."""
import hashlib, json, os, pathlib, stat, subprocess, sys

def fail(reason):
    raise ValueError(reason)

class DescendantFailure(ValueError):
    def __init__(self, root, path, info, cause):
        super().__init__('CANDIDATE_DESCENDANT_NOT_PROTECTED')
        self.details = {'relative_path': path.relative_to(root).as_posix(),
                        'protection_failure': cause, 'mode': oct(stat.S_IMODE(info.st_mode))}

def inspect_roots(root, owner=0, trusted=None, repaired=None):
    trusted = trusted or {}
    repairs = []
    directories = {parent for name in trusted for parent in pathlib.PurePosixPath(name).parents}

    root = pathlib.Path(root)
    if root.is_symlink() or root.resolve() != root or root.stat().st_uid != owner or root.stat().st_mode & 0o022:
        fail('CANDIDATE_CHECKOUT_NOT_PROTECTED')
    paths = [root/'backend', root/'ops', root/'ops/sulb-rc']
    for path in paths:
        if path.is_symlink() or not path.is_dir() or path.resolve() != path:
            fail('CANDIDATE_ROOT_LINK_FORBIDDEN')
        if path.stat().st_uid != owner:
            raise DescendantFailure(root,path,path.stat(),'OWNER_MISMATCH')
    # Descendants were checked by the original executor. Recheck before changing any root.
    for base in (root/'backend', root/'ops/sulb-rc'):
        for current, dirs, files in os.walk(base, followlinks=False, onerror=lambda error: fail('CANDIDATE_WALK_UNREADABLE')):
            dirs.sort(); files.sort()
            if pathlib.Path(current) == root/'backend':
                dirs[:] = [name for name in dirs if name not in ('storage','vendor')]
            for name in dirs + files:
                path = pathlib.Path(current)/name
                info = path.lstat()
                rel = path.relative_to(root).as_posix()
                cause = ('SYMLINK' if stat.S_ISLNK(info.st_mode) else
                         'OWNER_MISMATCH' if info.st_uid != owner else
                         'UNSUPPORTED_TYPE' if not (stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode)) else
                         'MULTIPLE_LINKS' if stat.S_ISREG(info.st_mode) and info.st_nlink != 1 else None)
                if cause:
                    raise DescendantFailure(root, path, info, cause)
                if info.st_mode & 0o022:
                    if stat.S_ISREG(info.st_mode):
                        if rel not in trusted or hashlib.sha256(path.read_bytes()).hexdigest() != trusted[rel]:
                            raise DescendantFailure(root, path, info, 'WRITABLE_FILE_NOT_PINNED')
                    elif pathlib.PurePosixPath(rel) not in directories:
                        raise DescendantFailure(root, path, info, 'WRITABLE_DIRECTORY_NOT_PINNED')
                    repairs.append((path, info, trusted.get(rel)))
    # Seal parents first after full preflight; never follow a replaceable ancestor.
    secure_roots(paths,owner)
    repairs.sort(key=lambda row:(not stat.S_ISDIR(row[1].st_mode),len(row[0].parts)))
    for path, before, digest in repairs:
        flags = os.O_RDONLY | os.O_NOFOLLOW
        if stat.S_ISDIR(before.st_mode):
            flags |= os.O_DIRECTORY
        parentfd=os.open(root,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW)
        try:
            for component in path.relative_to(root).parts[:-1]:
                childfd=os.open(component,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW,dir_fd=parentfd)
                os.close(parentfd);parentfd=childfd
                parentinfo=os.fstat(parentfd)
                if parentinfo.st_uid!=owner or parentinfo.st_mode&0o022:
                    fail('CANDIDATE_PARENT_NOT_PROTECTED')
            fd=os.open(path.name,flags,dir_fd=parentfd)
        finally:
            os.close(parentfd)
        try:
            current = os.fstat(fd)
            if (current.st_dev,current.st_ino,current.st_uid,current.st_mode,current.st_nlink) != (
                    before.st_dev,before.st_ino,before.st_uid,before.st_mode,before.st_nlink):
                raise DescendantFailure(root,path,current,'CHANGED_DURING_REPAIR')
            if digest is not None:
                with os.fdopen(os.dup(fd),'rb') as stream:
                    if hashlib.sha256(stream.read()).hexdigest() != digest:
                        raise DescendantFailure(root,path,current,'CONTENT_CHANGED_DURING_REPAIR')
            os.fchmod(fd,stat.S_IMODE(current.st_mode)&~0o022)
            if digest is not None:
                os.lseek(fd,0,os.SEEK_SET)
                with os.fdopen(os.dup(fd),'rb') as stream:
                    if hashlib.sha256(stream.read()).hexdigest()!=digest:
                        raise DescendantFailure(root,path,os.fstat(fd),'CONTENT_CHANGED_DURING_REPAIR')
            after=path.lstat()
            if (after.st_dev,after.st_ino)!=(current.st_dev,current.st_ino):
                raise DescendantFailure(root,path,after,'PATH_CHANGED_DURING_REPAIR')
            if repaired is not None: repaired.append(path.relative_to(root).as_posix())
        finally:
            os.close(fd)
    return paths

def secure_roots(paths, owner=0):
    for path in paths:
        info=path.stat()
        os.chown(path,owner,-1,follow_symlinks=False)
        os.chmod(path,stat.S_IMODE(info.st_mode)&~0o022,follow_symlinks=False)
    for path in paths:
        if path.stat().st_uid!=owner or path.stat().st_mode&0o022:
            fail('CANDIDATE_ROOT_REPAIR_FAILED')

def locked_vendor(root, owner=0):
    root=pathlib.Path(root)
    vendor=root/'backend/vendor'
    if vendor.is_symlink() or not vendor.is_dir() or vendor.resolve()!=vendor:
        fail('CANDIDATE_INSTALLED_VENDOR_REQUIRED')
    for current,dirs,files in os.walk(vendor,followlinks=False):
        for path in [pathlib.Path(current)]+[pathlib.Path(current)/n for n in dirs+files]:
            info=path.lstat()
            if stat.S_ISLNK(info.st_mode):
                if not path.resolve().is_relative_to(vendor):
                    fail('CANDIDATE_VENDOR_LINK_ESCAPE')
            elif info.st_uid!=owner or info.st_mode & 0o022:
                fail('CANDIDATE_VENDOR_NOT_PROTECTED')
    lock=json.loads((root/'backend/composer.lock').read_text())
    installed=json.loads((vendor/'composer/installed.json').read_text())
    packages=installed['packages'] if isinstance(installed,dict) else installed
    expected={p['name']:p['version'] for p in lock['packages']}
    actual={p['name']:p['version'] for p in packages}
    if actual!=expected or not (vendor/'autoload.php').is_file():
        fail('CANDIDATE_LOCKED_VENDOR_MISMATCH')

def main():
    if sys.platform!='linux' or os.geteuid()!=0 or pathlib.Path.cwd()!=pathlib.Path('/home/sulb-release'):
        fail('CANDIDATE_ROOT_CONTEXT_REQUIRED')
    root=pathlib.Path('/home/sulb-release')
    head=subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip()
    if head!=os.environ.get('SULB_APPROVED_COMMIT') or subprocess.check_output(['git','status','--porcelain']):
        fail('CANDIDATE_PINNED_CLEAN_COMMIT_REQUIRED')
    if subprocess.check_output(['git','diff','--name-only','05bc07baf0209fef919f6267011b2c464716fed7','HEAD','--','backend','frontend']):
        fail('CANDIDATE_APPLICATION_CHANGED_REBUILD_REQUIRED')
    scope_file=root/'ops/sulb-rc/full-release-scope.json'
    release=json.loads((root/'ops/sulb-rc/release.json').read_text())
    if release.get('deployment_authorized') is not True or release.get('release_decision')!='GO':
        fail('CANDIDATE_OWNER_AUTHORIZATION_REQUIRED')
    if hashlib.sha256(scope_file.read_bytes()).hexdigest()!=release['final_closure']['scope_sha256']:
        fail('CANDIDATE_SCOPE_CHANGED')
    for row in json.loads(scope_file.read_text())['application_files']:
        path=root/row['path']
        if path.is_symlink() or path.stat().st_nlink!=1 or hashlib.sha256(path.read_bytes()).hexdigest()!=row['sha256_git_blob']:
            fail('CANDIDATE_SOURCE_CHANGED')
    trusted={}
    for entry in subprocess.check_output(['git','ls-tree','-r','-z','HEAD','--','backend','ops/sulb-rc']).split(b'\0'):
        if not entry: continue
        meta,name=entry.split(b'\t',1)
        mode,kind,oid=meta.split()
        if mode not in (b'100644',b'100755') or kind!=b'blob': continue
        trusted[name.decode('utf-8')]=hashlib.sha256(
            subprocess.check_output(['git','cat-file','blob',oid.decode('ascii')])).hexdigest()
    repaired=[]
    paths=inspect_roots(root,trusted=trusted,repaired=repaired)
    locked_vendor(root)
    # Only the three canonical candidate directories. Never recurse into production.
    secure_roots(paths)
    print(json.dumps({'candidate_roots':'SECURED','installed_backend_dependencies':'LOCK_MATCH',
                      'composer_executed':False,'production_paths_changed':False,
                      'permission_repairs_count':len(repaired),'permission_repairs':repaired[:20]}))

if __name__=='__main__':
    try:main()
    except Exception as error:
        reason=str(error) if isinstance(error,ValueError) else 'CANDIDATE_PRIVATE_CHECK_FAILED'
        details=error.details if isinstance(error,DescendantFailure) else {}
        print(json.dumps({'candidate_status':'BLOCKED','reason':reason,**details}))
        sys.exit(78)

