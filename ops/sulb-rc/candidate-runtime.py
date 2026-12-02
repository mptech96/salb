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

class VendorFailure(ValueError):
    def __init__(self, report):
        super().__init__('CANDIDATE_VENDOR_NOT_PROTECTED')
        self.details = report

def vendor_mount(fd):
    for line in pathlib.Path('/proc/self/fdinfo/'+str(fd)).read_text().splitlines():
        if line.startswith('mnt_id:'):
            return line.split(':',1)[1].strip()
    fail('CANDIDATE_VENDOR_MOUNT_UNPROVEN')

def vendor_signature(info):
    return (info.st_dev,info.st_ino,info.st_uid,info.st_gid,info.st_mode,
            info.st_nlink,info.st_size,info.st_mtime_ns,info.st_ctime_ns)

def inspect_vendor(root, owner=0):
    root=pathlib.Path(root)
    vendor=root/'backend/vendor'
    entries={}; issues=[]; saved={}; snapshots={}; file_hashes={}
    def issue(path,cause,info=None):
        row={'relative_path':path.relative_to(root).as_posix(),'protection_failure':cause}
        if info is not None:
            row.update(mode=oct(stat.S_IMODE(info.st_mode)),owner_matches=info.st_uid==owner,
                       owner_uid=info.st_uid,group_gid=info.st_gid,expected_owner_uid=owner,links=info.st_nlink)
        issues.append(row)
    def result():
        payload={'format':'SULB_VENDOR_TREE_V1','composer_lock_sha256':lock_sha,
                 'entries':[entries[k] for k in sorted(entries)]}
        digest=hashlib.sha256(json.dumps(payload,sort_keys=True,separators=(',',':')).encode()).hexdigest()
        return {'vendor_review':'BLOCKED' if issues else 'CHECKED',
                'vendor_tree_sha256':digest,'composer_lock_sha256':lock_sha,
                'files_checked':sum(x['type']=='file' for x in entries.values()),
                'entries_checked':len(entries),'issues_count':len(issues),'issues':issues[:100],
                'issues_truncated':len(issues)>100,
                'repairable_write_permissions_only':bool(issues) and all(x['protection_failure']=='GROUP_OR_OTHER_WRITABLE' for x in issues),
                'composer_executed':False,
                'files_changed':False,'database_connections':0,
                'content_hash_basis':'Observed file bytes; composer.lock does not attest every installed file'}
    lock_path=root/'backend/composer.lock'
    lock_sha=None
    if root.resolve()!=root or (root/'backend').resolve()!=root/'backend':
        issue(vendor,'PARENT_LINK_FORBIDDEN')
        return result(),(snapshots,file_hashes)
    try:
        lock_info=lock_path.lstat()
        if not stat.S_ISREG(lock_info.st_mode) or lock_info.st_uid!=owner or lock_info.st_mode&0o022 or lock_info.st_nlink!=1:
            issue(lock_path,'LOCK_NOT_PROTECTED',lock_info)
            return result(),(snapshots,file_hashes)
        fd=os.open(lock_path,os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK)
        try:
            with os.fdopen(os.dup(fd),'rb') as stream: lock_bytes=stream.read()
            if vendor_signature(lock_info)!=vendor_signature(os.fstat(fd)):
                issue(lock_path,'CHANGED_DURING_READ')
                return result(),(snapshots,file_hashes)
        finally: os.close(fd)
        lock_sha=hashlib.sha256(lock_bytes).hexdigest()
        lock=json.loads(lock_bytes)
    except (OSError,ValueError):
        issue(lock_path,'LOCK_UNREADABLE')
        return result(),(snapshots,file_hashes)
    try:
        info=vendor.lstat()
    except OSError:
        issue(vendor,'VENDOR_MISSING')
        return result(),(snapshots,file_hashes)
    if not stat.S_ISDIR(info.st_mode) or vendor.resolve()!=vendor:
        issue(vendor,'VENDOR_ROOT_LINK_OR_TYPE',info)
        return result(),(snapshots,file_hashes)
    def inspect_entry(path,info,kind):
        rel=path.relative_to(vendor).as_posix()
        if info.st_uid!=owner: issue(path,'OWNER_MISMATCH',info)
        if kind!='link' and info.st_mode&0o022: issue(path,'GROUP_OR_OTHER_WRITABLE',info)
        if kind!='directory' and info.st_nlink!=1: issue(path,'MULTIPLE_LINKS',info)
        if kind!='link' and info.st_mode&0o7000: issue(path,'SPECIAL_MODE_BITS',info)
        row={'path':rel,'type':kind,'uid':info.st_uid,'gid':info.st_gid,
             'mode':stat.S_IMODE(info.st_mode)&~0o022 if kind!='link' else None}
        entries[rel]=row
        snapshots[rel]=info
        return row
    parentfd=os.open(root/'backend',os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW)
    try:
        expected_mount=vendor_mount(parentfd)
        rootfd=os.open('vendor',os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW,dir_fd=parentfd)
    except OSError:
        issue(vendor,'VENDOR_UNREADABLE',info)
        return result(),(snapshots,file_hashes)
    finally: os.close(parentfd)
    def walk(fd,path,before):
        row=inspect_entry(path,before,'directory')
        if vendor_mount(fd)!=expected_mount:
            issue(path,'MOUNT_BOUNDARY',before)
            return
        try:
            names=sorted(os.listdir(fd))
            for name in names:
                child=path/name
                ci=os.stat(name,dir_fd=fd,follow_symlinks=False)
                if len(entries)>=250000:
                    issue(child,'ENTRY_LIMIT')
                    return
                if stat.S_ISLNK(ci.st_mode):
                    r=inspect_entry(child,ci,'link')
                    r['target']=os.readlink(name,dir_fd=fd)
                    try:
                        target=child.resolve(strict=True)
                        if not target.is_relative_to(vendor): issue(child,'LINK_ESCAPE',ci)
                        elif not target.is_file(): issue(child,'DIRECTORY_OR_SPECIAL_LINK',ci)
                        else: r['resolved_target']=target.relative_to(vendor).as_posix()
                    except (OSError,RuntimeError):
                        issue(child,'BROKEN_OR_CYCLIC_LINK',ci)
                elif stat.S_ISDIR(ci.st_mode) or stat.S_ISREG(ci.st_mode):
                    flags=os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK
                    if stat.S_ISDIR(ci.st_mode): flags|=os.O_DIRECTORY
                    childfd=os.open(name,flags,dir_fd=fd)
                    try:
                        if vendor_signature(ci)!=vendor_signature(os.fstat(childfd)):
                            issue(child,'CHANGED_DURING_READ',ci)
                            continue
                        if vendor_mount(childfd)!=expected_mount:
                            issue(child,'MOUNT_BOUNDARY',ci)
                            continue
                        if stat.S_ISDIR(ci.st_mode): walk(childfd,child,ci)
                        else:
                            r=inspect_entry(child,ci,'file')
                            digest=hashlib.sha256()
                            capture=[] if child==vendor/'composer/installed.json' else None
                            with os.fdopen(os.dup(childfd),'rb') as stream:
                                for chunk in iter(lambda:stream.read(1024*1024),b''):
                                    digest.update(chunk)
                                    if capture is not None: capture.append(chunk)
                            r['sha256']=digest.hexdigest()
                            file_hashes[child.relative_to(vendor).as_posix()]=digest.hexdigest()
                            if capture is not None: saved['installed']=b''.join(capture)
                        if vendor_signature(ci)!=vendor_signature(os.fstat(childfd)):
                            issue(child,'CHANGED_DURING_READ',ci)
                    finally: os.close(childfd)
                else:
                    issue(child,'UNSUPPORTED_TYPE',ci)
                if vendor_signature(ci)!=vendor_signature(os.stat(name,dir_fd=fd,follow_symlinks=False)):
                    issue(child,'PATH_CHANGED_DURING_READ',ci)
            if vendor_signature(before)!=vendor_signature(os.fstat(fd)):
                issue(path,'DIRECTORY_CHANGED_DURING_READ',before)
        except OSError:
            issue(path,'TREE_UNREADABLE',before)
    try:
        if vendor_signature(info)!=vendor_signature(os.fstat(rootfd)):
            issue(vendor,'PATH_CHANGED_DURING_READ',info)
        else: walk(rootfd,vendor,info)
    finally: os.close(rootfd)
    for rel,row in list(entries.items()):
        if row['type']=='link' and 'resolved_target' in row:
            if entries.get(row['resolved_target'],{}).get('type')!='file':
                issue(vendor/rel,'LINK_TARGET_NOT_VERIFIED',snapshots[rel])
    metadata=vendor/'composer/installed.json'
    try:
        installed=json.loads(saved['installed'])
        packages=installed['packages'] if isinstance(installed,dict) else installed
        expected=lock['packages']
        if not isinstance(packages,list) or not isinstance(expected,list): raise ValueError()
        def package_map(rows):
            mapped={}
            for row in rows:
                name=row['name']
                if name in mapped: raise ValueError()
                mapped[name]=row
            return mapped
        a=package_map(packages); e=package_map(expected)
        if a.keys()!=e.keys(): issue(metadata,'PACKAGE_SET_MISMATCH')
        for name in a.keys()&e.keys():
            actual=a[name]; expected=e[name]
            if actual.get('version')!=expected.get('version'): issue(metadata,'PACKAGE_VERSION_MISMATCH')
            for field in ('type','require','autoload','bin','provide','replace'):
                if field in expected and actual.get(field)!=expected[field]:
                    issue(metadata,'PACKAGE_METADATA_MISMATCH')
            if expected.get('type','library')!='library':
                issue(metadata,'UNSUPPORTED_PACKAGE_INSTALLER')
            for source in ('source','dist'):
                if source in expected:
                    wanted=expected[source]; observed=actual.get(source)
                    if not isinstance(wanted,dict) or not isinstance(observed,dict):
                        issue(metadata,'PACKAGE_'+source.upper()+'_MISMATCH')
                        continue
                    for key in ('type','url','reference','shasum'):
                        if key in wanted and observed.get(key)!=wanted[key]:
                            issue(metadata,'PACKAGE_'+source.upper()+'_MISMATCH')
            install_path=actual.get('install-path')
            if not isinstance(install_path,str):
                issue(metadata,'PACKAGE_INSTALL_PATH_REQUIRED')
            else:
                target=(metadata.parent/install_path).resolve()
                if target!=vendor/name or entries.get(target.relative_to(vendor).as_posix(),{}).get('type')!='directory':
                    issue(metadata,'PACKAGE_INSTALL_PATH_NOT_VERIFIED')
        if entries.get('autoload.php',{}).get('type')!='file':
            issue(vendor/'autoload.php','AUTOLOAD_REGULAR_FILE_REQUIRED')
    except (ValueError,KeyError,TypeError,OSError,RuntimeError):
        issue(metadata,'INSTALLED_METADATA_INVALID_OR_MISSING')
    # Recheck every inode after the full scan, not just while its bytes were read.
    for rel,before in snapshots.items():
        try:
            if vendor_signature(before)!=vendor_signature((vendor/rel).lstat()):
                issue(vendor/rel,'TREE_CHANGED_AFTER_READ',before)
        except OSError: issue(vendor/rel,'TREE_CHANGED_AFTER_READ',before)
    return result(),(snapshots,file_hashes)

def replace_vendor_file(fd,parentfd,name,before,expected_sha,auditfd,index,relative_path):
    """Disconnect any pre-existing writable FD; retain an immutable private byte copy."""
    import secrets
    backup_name=str(index)+'.original'
    backupfd=os.open(backup_name,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600,dir_fd=auditfd)
    temporary='.sulb-vendor-'+secrets.token_hex(16)
    newfd=None
    try:
        newfd=os.open(temporary,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600,dir_fd=parentfd)
        digest=hashlib.sha256()
        os.lseek(fd,0,os.SEEK_SET)
        while True:
            chunk=os.read(fd,1024*1024)
            if not chunk: break
            digest.update(chunk)
            for output in (backupfd,newfd):
                view=memoryview(chunk)
                while view:
                    written=os.write(output,view)
                    if written<=0: fail('CANDIDATE_VENDOR_COPY_FAILED')
                    view=view[written:]
        if digest.hexdigest()!=expected_sha or vendor_signature(before)!=vendor_signature(os.fstat(fd)):
            fail('CANDIDATE_VENDOR_CHANGED_DURING_COPY')
        os.fsync(backupfd)
        os.fchown(newfd,before.st_uid,before.st_gid)
        os.fchmod(newfd,stat.S_IMODE(before.st_mode)&~0o022)
        os.fsync(newfd)
        # Persist retained bytes and original identity before replacing the candidate inode.
        record={'relative_path':relative_path,'original_sha256':expected_sha,
                'original_uid':before.st_uid,'original_gid':before.st_gid,
                'original_mode':oct(stat.S_IMODE(before.st_mode)),
                'original_device':before.st_dev,'original_inode':before.st_ino,
                'scope':'CANDIDATE_VENDOR_ONLY','production_changed':False}
        recordfd=os.open(str(index)+'.json',os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600,dir_fd=auditfd)
        with os.fdopen(recordfd,'w',encoding='utf-8') as stream:
            json.dump(record,stream);stream.flush();os.fsync(stream.fileno())
        os.fsync(auditfd)
        if vendor_signature(before)!=vendor_signature(os.stat(name,dir_fd=parentfd,follow_symlinks=False)):
            fail('CANDIDATE_VENDOR_CHANGED_BEFORE_REPLACE')
        os.replace(temporary,name,src_dir_fd=parentfd,dst_dir_fd=parentfd)
        os.fsync(parentfd)
    finally:
        os.close(backupfd)
        if newfd is not None: os.close(newfd)
        try: os.unlink(temporary,dir_fd=parentfd)
        except FileNotFoundError: pass

def locked_vendor(root, owner=0, approval=None, audit_root=None):
    report,(snapshots,file_hashes)=inspect_vendor(root,owner)
    issues=report['issues']
    if report['issues_count']:
        # A content digest is an observation, never an automatic trust decision.
        if not report['repairable_write_permissions_only']:
            raise VendorFailure(report)
        if not (isinstance(approval,dict) and approval.get('approved') is True
                and approval.get('vendor_tree_sha256')==report['vendor_tree_sha256']
                and approval.get('composer_lock_sha256')==report['composer_lock_sha256']
                and isinstance(approval.get('owner_authorization_reference'),str)
                and approval['owner_authorization_reference'].strip()):
            report['repair_requirement']='EXPLICIT_VENDOR_CONTENT_APPROVAL_REQUIRED'
            raise VendorFailure(report)
        vendor=pathlib.Path(root)/'backend/vendor'
        # Restrict permissions through no-follow descriptors, parent directories first.
        candidates=[(rel,info) for rel,info in snapshots.items()
                    if not stat.S_ISLNK(info.st_mode) and info.st_mode&0o022]
        candidates.sort(key=lambda x:(not stat.S_ISDIR(x[1].st_mode),len(pathlib.PurePosixPath(x[0]).parts)))
        audit_dir=None
        if any(stat.S_ISREG(info.st_mode) for rel,info in candidates):
            if audit_root is None: fail('CANDIDATE_VENDOR_PRIVATE_AUDIT_ROOT_REQUIRED')
            audit_root=pathlib.Path(audit_root)
            ai=audit_root.lstat()
            if audit_root.resolve()!=audit_root or not stat.S_ISDIR(ai.st_mode) or ai.st_uid!=owner or ai.st_mode&0o077:
                fail('CANDIDATE_VENDOR_PRIVATE_AUDIT_ROOT_REQUIRED')
            import tempfile
            audit_dir=pathlib.Path(tempfile.mkdtemp(prefix='vendor-repair-',dir=audit_root))
            audit_dir.chmod(0o700)
        for index,(rel,before) in enumerate(candidates):
            parentfd=os.open(pathlib.Path(root)/'backend',os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW)
            try:
                parts=('vendor',)+(() if rel=='.' else pathlib.PurePosixPath(rel).parts)
                for component in parts[:-1]:
                    nxt=os.open(component,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW,dir_fd=parentfd)
                    os.close(parentfd);parentfd=nxt
                    pi=os.fstat(parentfd)
                    if pi.st_uid!=owner or pi.st_mode&0o022:
                        fail('CANDIDATE_VENDOR_PARENT_NOT_PROTECTED')
                flags=os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK
                if stat.S_ISDIR(before.st_mode): flags|=os.O_DIRECTORY
                fd=os.open(parts[-1],flags,dir_fd=parentfd)
                try:
                    if vendor_signature(before)!=vendor_signature(os.fstat(fd)):
                        fail('CANDIDATE_VENDOR_CHANGED_BEFORE_REPAIR')
                    if stat.S_ISREG(before.st_mode):
                        auditfd=os.open(audit_dir,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW)
                        try:
                            replace_vendor_file(fd,parentfd,parts[-1],before,file_hashes[rel],auditfd,index,rel)
                        finally: os.close(auditfd)
                    else:
                        os.fchmod(fd,stat.S_IMODE(before.st_mode)&~0o022)
                finally: os.close(fd)
            finally: os.close(parentfd)
        after,_=inspect_vendor(root,owner)
        if after['issues_count'] or after['vendor_tree_sha256']!=report['vendor_tree_sha256']:
            after['repair_requirement']='VENDOR_CHANGED_DURING_REPAIR'
            raise VendorFailure(after)
        after['files_changed']=True
        after['file_contents_changed']=False
        after['ownership_changed']=False
        if audit_dir is not None: after['private_candidate_repair_audit_directory']=str(audit_dir)
        after['permission_repairs_count']=len(candidates)
        return after
    if approval is not None and (approval.get('vendor_tree_sha256')!=report['vendor_tree_sha256']
                                or approval.get('composer_lock_sha256')!=report['composer_lock_sha256']):
        report['repair_requirement']='APPROVED_VENDOR_CONTENT_CHANGED'
        raise VendorFailure(report)
    return report

def main():
    if sys.platform!='linux' or os.geteuid()!=0 or pathlib.Path.cwd()!=pathlib.Path('/home/sulb-release'):
        fail('CANDIDATE_ROOT_CONTEXT_REQUIRED')
    root=pathlib.Path('/home/sulb-release')
    inspect_only=sys.argv[1:]==['--inspect-vendor']
    if sys.argv[1:] and not inspect_only: fail('CANDIDATE_UNKNOWN_MODE')
    head=subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip()
    if head!=os.environ.get('SULB_APPROVED_COMMIT') or subprocess.check_output(['git','status','--porcelain']):
        fail('CANDIDATE_PINNED_CLEAN_COMMIT_REQUIRED')
    if subprocess.check_output(['git','diff','--name-only','05bc07baf0209fef919f6267011b2c464716fed7','HEAD','--','backend','frontend']):
        fail('CANDIDATE_APPLICATION_CHANGED_REBUILD_REQUIRED')
    scope_file=root/'ops/sulb-rc/full-release-scope.json'
    release=json.loads((root/'ops/sulb-rc/release.json').read_text())
    if not inspect_only and (release.get('deployment_authorized') is not True or release.get('release_decision')!='GO'):
        fail('CANDIDATE_OWNER_AUTHORIZATION_REQUIRED')
    if hashlib.sha256(scope_file.read_bytes()).hexdigest()!=release['final_closure']['scope_sha256']:
        fail('CANDIDATE_SCOPE_CHANGED')
    for row in json.loads(scope_file.read_text())['application_files']:
        path=root/row['path']
        if path.is_symlink() or path.stat().st_nlink!=1 or hashlib.sha256(path.read_bytes()).hexdigest()!=row['sha256_git_blob']:
            fail('CANDIDATE_SOURCE_CHANGED')
    if inspect_only:
        report,_=inspect_vendor(root)
        print(json.dumps(report))
        return 78 if report['issues_count'] else 0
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
    vendor_report=locked_vendor(root,approval=release.get("candidate_vendor_content_approval"),
                                audit_root=release["postbackup_recovery"]["source_backup_directory"])
    # Only the three canonical candidate directories. Never recurse into production.
    secure_roots(paths)
    print(json.dumps({'candidate_roots':'SECURED','installed_backend_dependencies':'LOCK_MATCH',
                      'composer_executed':False,'production_paths_changed':False,
                      'vendor_verification':vendor_report,'permission_repairs_count':len(repaired),'permission_repairs':repaired[:20]}))

if __name__=='__main__':
    try:sys.exit(main() or 0)
    except Exception as error:
        reason=str(error) if isinstance(error,ValueError) else 'CANDIDATE_PRIVATE_CHECK_FAILED'
        details=error.details if isinstance(error,(DescendantFailure,VendorFailure)) else {}
        print(json.dumps({'candidate_status':'BLOCKED','reason':reason,**details}))
        sys.exit(78)

