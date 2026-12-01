"""Secure only candidate roots; verify already installed locked Backend dependencies."""
import hashlib, json, os, pathlib, stat, subprocess, sys

def fail(reason):
    raise ValueError(reason)

def inspect_roots(root, owner=0):
    root = pathlib.Path(root)
    if root.is_symlink() or root.resolve() != root or root.stat().st_uid != owner or root.stat().st_mode & 0o022:
        fail('CANDIDATE_CHECKOUT_NOT_PROTECTED')
    paths = [root/'backend', root/'ops', root/'ops/sulb-rc']
    for path in paths:
        if path.is_symlink() or not path.is_dir() or path.resolve() != path:
            fail('CANDIDATE_ROOT_LINK_FORBIDDEN')
    # Descendants were checked by the original executor. Recheck before changing any root.
    for base in (root/'backend', root/'ops/sulb-rc'):
        for current, dirs, files in os.walk(base, followlinks=False):
            if pathlib.Path(current) == root/'backend':
                dirs[:] = [name for name in dirs if name not in ('storage','vendor')]
            for name in dirs + files:
                path = pathlib.Path(current)/name
                info = path.lstat()
                if stat.S_ISLNK(info.st_mode) or info.st_uid != owner or info.st_mode & 0o022:
                    fail('CANDIDATE_DESCENDANT_NOT_PROTECTED')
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
    paths=inspect_roots(root)
    locked_vendor(root)
    # Only the three canonical candidate directories. Never recurse into production.
    secure_roots(paths)
    print(json.dumps({'candidate_roots':'SECURED','installed_backend_dependencies':'LOCK_MATCH',
                      'composer_executed':False,'production_paths_changed':False}))

if __name__=='__main__':
    try:main()
    except Exception as error:
        reason=str(error) if isinstance(error,ValueError) else 'CANDIDATE_PRIVATE_CHECK_FAILED'
        print(json.dumps({'candidate_status':'BLOCKED','reason':reason}))
        sys.exit(78)

