"""Prove both private manifest aliases, then derive a byte-identical single-link copy."""
import datetime,hashlib,json,os,pathlib,re,stat,subprocess,sys
BASE=pathlib.Path('/home/mgye-api-sulb')
ATTEMPT=BASE/'sulb-release-backup.a744a4784d95555a'
COPY='manifest-recovery-singlelink-private.json'
PROOF='manifest-hardlink-isolation-private.json'
LIMIT=1048576

def require(ok,reason):
    if not ok:raise ValueError(reason)

def signature(info):
    return (info.st_dev,info.st_ino,info.st_uid,info.st_gid,info.st_mode,info.st_nlink,
            info.st_size,info.st_mtime_ns,info.st_ctime_ns)

def private_directory(path,owner=0):
    path=pathlib.Path(path)
    info=path.lstat()
    require(stat.S_ISDIR(info.st_mode) and path.resolve()==path and info.st_uid==owner
            and not info.st_mode&0o077,'RECOVERY_ALIAS_DIRECTORY_NOT_PRIVATE')

def private_bytes(path,links=1,owner=0):
    path=pathlib.Path(path);before=path.lstat()
    require(stat.S_ISREG(before.st_mode) and before.st_uid==owner and not before.st_mode&0o077
            and before.st_nlink==links and before.st_size<=LIMIT and path.resolve()==path,
            'RECOVERY_MANIFEST_FILE_NOT_PRIVATE')
    fd=os.open(path,os.O_RDONLY|os.O_NOFOLLOW|os.O_CLOEXEC)
    with os.fdopen(fd,'rb')as source:
        require(signature(os.fstat(source.fileno()))==signature(before),'RECOVERY_MANIFEST_CHANGED')
        data=source.read(LIMIT+1)
        require(len(data)<=LIMIT and signature(os.fstat(source.fileno()))==signature(before)
                and signature(path.lstat())==signature(before),'RECOVERY_MANIFEST_CHANGED')
    return data,before

def mount_id(path):
    # Kernel fd metadata distinguishes a real second dentry from a bind-mounted alias.
    fd=os.open(path,os.O_PATH|os.O_NOFOLLOW|os.O_CLOEXEC)
    try:
        text=pathlib.Path('/proc/self/fdinfo',str(fd)).read_text()
        match=re.search(r'^mnt_id:\s*(\d+)$',text,re.MULTILINE)
        require(match is not None,'RECOVERY_MANIFEST_MOUNT_UNPROVEN')
        return match[1]
    finally:os.close(fd)

def prove_alias(source,alias,expected,owner=0,mount_lookup=mount_id):
    source=pathlib.Path(source);alias=pathlib.Path(alias)
    require(source!=alias,'RECOVERY_DISTINCT_ALIAS_REQUIRED')
    private_directory(source.parent,owner);private_directory(alias.parent,owner)
    require(mount_lookup(source)==mount_lookup(alias),'RECOVERY_MANIFEST_BIND_ALIAS_REJECTED')
    require(alias.exists(),'RECOVERY_EXPECTED_HARDLINK_NOT_FOUND')
    require(source.lstat().st_nlink==2 and alias.lstat().st_nlink==2,'RECOVERY_UNACCOUNTED_MANIFEST_LINKS')
    data,info=private_bytes(source,2,owner)
    other,other_info=private_bytes(alias,2,owner)
    require((info.st_dev,info.st_ino)==(other_info.st_dev,other_info.st_ino),
            'RECOVERY_EXPECTED_HARDLINK_NOT_FOUND')
    require(data==other and hashlib.sha256(data).hexdigest()==expected,'RECOVERY_MANIFEST_HASH_MISMATCH')
    # nlink=2 and two distinct dentries in the same mount account for every link.
    return data,{'source_dev':info.st_dev,'source_ino':info.st_ino,'source_nlink':2,
                 'source_sha256':expected,'alias_file':str(alias)}

def copy_private_json(source,target,expected=None,owner=0):
    data,_=private_bytes(source,1,owner)
    digest=hashlib.sha256(data).hexdigest()
    require(expected is None or digest==expected,'RECOVERY_MANIFEST_HASH_MISMATCH')
    publish_bytes(pathlib.Path(target),data,owner)
    result,info=private_bytes(target,1,owner)
    require(result==data and info.st_nlink==1,'RECOVERY_SINGLE_LINK_COPY_FAILED')
    return digest

def publish_bytes(path,data,owner=0):
    private_directory(path.parent,owner)
    parent=os.open(path.parent,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW|os.O_CLOEXEC)
    try:
        info=os.fstat(parent)
        require(info.st_uid==owner and not info.st_mode&0o077,'RECOVERY_ALIAS_DIRECTORY_NOT_PRIVATE')
        fd=os.open(path.name,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW|os.O_CLOEXEC,0o600,dir_fd=parent)
        with os.fdopen(fd,'wb')as output:
            os.fchmod(output.fileno(),0o600)
            output.write(data);output.flush();os.fsync(output.fileno())
        os.fsync(parent)
        after=path.parent.lstat()
        require((after.st_dev,after.st_ino)==(info.st_dev,info.st_ino),'RECOVERY_ALIAS_DIRECTORY_CHANGED')
        private_directory(path.parent,owner)
    finally:os.close(parent)

def inspect_manifest(directory,prepare,owner=0):
    directory=pathlib.Path(directory)
    private_directory(directory,owner)
    receipt_bytes,_=private_bytes(directory/'upgrade-authorization.json',1,owner)
    receipt=json.loads(receipt_bytes)
    require(receipt.get('approved_commit')=='05bc07baf0209fef919f6267011b2c464716fed7'
            and receipt.get('database')=='sulbprod','RECOVERY_PRIOR_RECEIPT_IDENTITY_REQUIRED')
    expected=receipt.get('backup_files_sha256',{}).get('manifest-private.json','')
    require(re.fullmatch('[a-f0-9]{64}',expected) is not None,'RECOVERY_MANIFEST_HASH_REQUIRED')
    source=directory/'manifest-private.json'
    if source.lstat().st_nlink==1:
        data,_=private_bytes(source,1,owner)
        require(hashlib.sha256(data).hexdigest()==expected,'RECOVERY_MANIFEST_HASH_MISMATCH')
        return {'manifest_isolation':'NOT_NEEDED','manifest_file':str(source),'sha256':expected}
    verify_bytes,_=private_bytes(directory/'backup-verification.json',1,owner)
    require(hashlib.sha256(verify_bytes).hexdigest()==receipt.get('backup_files_sha256',{}).get('backup-verification.json'),
            'RECOVERY_RESTORE_PROOF_HASH_MISMATCH')
    verified=json.loads(verify_bytes)
    require(verified.get('backup_restore_verification')=='PASS' and verified.get('owned_server_stopped')is True
            and verified.get('production_connected')is False
            and verified.get('host_production_identities_unchanged')is True,'RECOVERY_PRIOR_RESTORE_PROOF_REQUIRED')
    work=pathlib.Path(verified.get('private_work_directory',''))
    require(re.fullmatch(re.escape(str(directory.parent))+'/sulb-history-restore-[a-f0-9]{16}',str(work))is not None,
            'RECOVERY_RESTORE_ALIAS_PATH_REQUIRED')
    data,facts=prove_alias(source,work/'manifest-private.json',expected,owner)
    copy=directory/COPY;proof=directory/PROOF
    bound=facts|{'format':'SULB_MANIFEST_SINGLE_LINK_V1','source_file':str(source),'copy_file':str(copy),
                 'copy_sha256':expected,'prior_receipt_sha256':hashlib.sha256(receipt_bytes).hexdigest(),
                 'restore_proof_sha256':hashlib.sha256(verify_bytes).hexdigest()}
    exists=lambda p:p.exists()or p.is_symlink()
    if prepare and not exists(copy)and not exists(proof):
        # Technical derivative only. Original paths and bytes are never replaced or unlinked.
        publish_bytes(copy,data,owner)
        checked,_=private_bytes(copy,1,owner)
        require(checked==data,'RECOVERY_SINGLE_LINK_COPY_FAILED')
        record=bound|{'prepared_at_utc':datetime.datetime.now(datetime.timezone.utc).isoformat()}
        publish_bytes(proof,(json.dumps(record,indent=2)+'\n').encode(),owner)
    require(exists(copy)and exists(proof),'RECOVERY_MANIFEST_ISOLATION_REQUIRED')
    copied,_=private_bytes(copy,1,owner);proof_bytes,_=private_bytes(proof,1,owner)
    saved=json.loads(proof_bytes)
    require(all(saved.get(k)==v for k,v in bound.items()),'RECOVERY_MANIFEST_ISOLATION_BINDING_MISMATCH')
    require(copied==data and hashlib.sha256(copied).hexdigest()==expected,'RECOVERY_MANIFEST_HASH_MISMATCH')
    # Recheck the aliases after copying/verification, including link count and permissions.
    again,_=prove_alias(source,work/'manifest-private.json',expected,owner)
    require(again==copied,'RECOVERY_MANIFEST_CHANGED')
    return {'manifest_isolation':'PASS','manifest_file':str(copy),'verified_alias':str(work/'manifest-private.json'),
            'sha256':expected,'all_links_accounted_for':True,'alias_root_private':True,
            'original_files_replaced':False}

def main():
    require(sys.platform=='linux' and os.geteuid()==0 and pathlib.Path.cwd()==pathlib.Path('/home/sulb-release'),
            'RECOVERY_MANIFEST_ROOT_CONTEXT_REQUIRED')
    require(len(sys.argv)==3 and sys.argv[1]in('--prepare','--verify')and pathlib.Path(sys.argv[2])==ATTEMPT,
            'RECOVERY_EXACT_ATTEMPT_REQUIRED')
    root=pathlib.Path('/home/sulb-release')
    require(subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip()==os.environ.get('SULB_APPROVED_COMMIT')
            and not subprocess.check_output(['git','status','--porcelain']),'RECOVERY_PINNED_CLEAN_COMMIT_REQUIRED')
    release=json.loads((root/'ops/sulb-rc/release.json').read_text())
    require(release.get('deployment_authorized')is True and release.get('release_decision')=='GO'
            and release.get('postbackup_recovery',{}).get('authorized')is True,'RECOVERY_OWNER_AUTHORIZATION_REQUIRED')
    print(json.dumps(inspect_manifest(ATTEMPT,sys.argv[1]=='--prepare')))

if __name__=='__main__':
    try:main()
    except Exception as error:
        reason=str(error)if isinstance(error,ValueError)else 'RECOVERY_MANIFEST_PRIVATE_FAILURE'
        print(json.dumps({'manifest_isolation':'BLOCKED','reason':reason,'retain_write_fence':True}))
        sys.exit(78)

