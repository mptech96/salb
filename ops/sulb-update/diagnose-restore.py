"""Read stopped rehearsal evidence and authenticate the existing archive. No DB connection."""
import hashlib,json,os,re,stat,subprocess,sys
from pathlib import Path
sys.dont_write_bytecode=True
APP='bbfdacb4a1bdf2d81daa3d50bcdd23235781ec36'
ROOT=Path(__file__).resolve().parents[2]

def need(ok,code):
    if not ok:raise RuntimeError(code)

def private(path,directory=False):
    p=Path(path);s=p.lstat()
    need(not p.is_symlink() and p.resolve()==p and s.st_uid==0 and not s.st_mode&0o077 and (stat.S_ISDIR(s.st_mode) if directory else stat.S_ISREG(s.st_mode) and s.st_nlink==1),'DIAGNOSTIC_PRIVATE_EVIDENCE_REQUIRED')
    return p

def read(path):
    p=private(path);need(p.stat().st_size<=16777216,'DIAGNOSTIC_JSON_SIZE_LIMIT');return json.loads(p.read_text())

def safe(value):
    if not isinstance(value,dict):return {}
    out={}
    for k in ('reason','stage','phase','commercial_rehearsal','snapshot_restore_rehearsal','old_code_boot_after_schema','history_status'):
        if isinstance(value.get(k),str) and re.fullmatch('[A-Z][A-Z0-9_]{0,127}',value[k]):out[k]=value[k]
    for k in ('production_connected','owned_server_stopped','owned_cgroup_removed','host_production_identities_unchanged'):
        if type(value.get(k)) is bool:out[k]=value[k]
    if isinstance(value.get('failure'),dict):out['failure']=safe(value['failure'])
    if value.get('exception_type') in ('CheckBlocked','PDOException','Error','RuntimeException','CalledProcessError','TimeoutExpired'):out['exception_type']=value['exception_type']
    if type(value.get('source_line')) is int:out['source_line']=value['source_line']
    if type(value.get('driver_code')) is int:out['driver_code']=value['driver_code']
    if isinstance(value.get('sqlstate'),str) and re.fullmatch('[A-Z0-9]{5}',value['sqlstate']):out['sqlstate']=value['sqlstate']
    if value.get('source_file') in ('restore.php','clone-check.php','history-archive.php','schema-contract.php','history-native-context.php','native-rehearsal-context.php','ReleaseWriteFence.php'):out['source_file']=value['source_file']
    return out

def file_hash(path):
    with Path(path).open('rb')as f:return hashlib.file_digest(f,'sha256').hexdigest()

def log_summary(path):
    p=private(path);size=p.stat().st_size
    with p.open('rb')as f:f.seek(max(0,size-1048576));raw=f.read(1048576)
    text=raw.decode(errors='replace');rows=[]
    for line in text.splitlines():
        try:
            j=json.loads(line);filtered=safe(j)
            if filtered:rows.append(filtered)
        except (ValueError,TypeError):pass
    return {'bytes':size,'sha256':file_hash(p),'safe_results':rows[-8:],'sqlstates':sorted(set(re.findall(r'SQLSTATE\[([A-Z0-9]{5})\]',text))),'mysql_error_ids':sorted(set(re.findall(r'\bMY-\d{6}\b',text))),'known_categories':[k for k in ('Allowed memory size','Permission denied','No such file or directory','Could not open input file','Undefined constant','Call to undefined function') if k in text]}

def main(args):
    need(sys.platform=='linux' and os.geteuid()==0 and len(args)==2,'DIAGNOSTIC_LINUX_ROOT_ARGUMENTS_REQUIRED')
    import resource;resource.setrlimit(resource.RLIMIT_CORE,(0,0))
    work,restore=map(Path,args)
    need(re.fullmatch(r'/home/sulb-release-staging/update-[a-f0-9]{16}',str(work)) is not None and re.fullmatch(r'/home/mgye-api-sulb/sulb-history-restore-[a-f0-9]{16}',str(restore)) is not None,'DIAGNOSTIC_SCOPE_REQUIRED')
    private(work,True);private(restore,True)
    receipt=read(work/'prepared-private.json');reference=read(work/'database-backup-reference.json');backup=Path(reference['directory'])
    need(re.fullmatch(r'/home/mgye-api-sulb/sulb-release-backup\.[a-f0-9]{16}',str(backup)) is not None,'DIAGNOSTIC_BACKUP_SCOPE_REQUIRED');private(backup,True)
    meta=read(backup/'backup-metadata.json');manifest=read(backup/'manifest-private.json')
    receipt_hash=hashlib.sha256(private(work/'prepared-private.json').read_bytes()).hexdigest()
    need(receipt['application_commit']==meta['application_commit']==APP and meta['prepared_receipt_sha256']==reference['prepared_receipt_sha256']==receipt_hash,'DIAGNOSTIC_BUILD_BINDING_MISMATCH')
    need(hashlib.sha256(private(backup/'backup-metadata.json').read_bytes()).digest()==hashlib.sha256(private(restore/'backup-metadata.json').read_bytes()).digest(),'DIAGNOSTIC_RESTORE_BACKUP_MISMATCH')
    result={'diagnostic':'READ_ONLY','database_connections':0,'backup_capture_repeated':False,'rehearsal_repeated':False,'production_activation':'NOT_AUTHORIZED','application_commit':APP,'capture_tool_commit':meta['verification_tool_commit'],'evidence':{},'logs':{}}
    for name in ('launch.json','history-result.json','child-summary.json','safe-summary.json'):
        p=restore/name
        if p.exists():
            value=read(p)
            result['evidence'][name]=safe(value)
            if name=='launch.json':
                result['restore_entry']='ops/sulb-update/restore.php' if value.get('prepared_update') is True else 'UNEXPECTED_MODE'
                result['following_entry']='ops/sulb-update/clone-check.php old-boot' if value.get('prepared_update') is True else 'UNEXPECTED_MODE'
        else:result['evidence'][name]={'present':False}
    for name in ('restore-private.log','commercial-old-boot-private.log','namespace-private.log'):
        p=restore/name
        result['logs'][name]=log_summary(p) if p.exists() else {'present':False}
    key=Path('/home/mgye-api-sulb/sulb-history-keys')/(backup.name.removeprefix('sulb-release-backup.')+'.key')
    for p in (key,backup/'snapshot.enc',backup/'manifest-private.json',backup/'schema-objects.enc'):private(p)
    # Authenticate with existing reviewed streaming crypto; no PDO or application bootstrap.
    code=r'''require $argv[1]; try {$key=file_get_contents($argv[2]);$m=json_decode(file_get_contents($argv[4]),true,512,JSON_THROW_ON_ERROR);historyVerify($argv[3],$key,$m);$cipher=file_get_contents($argv[5]);$plain=sodium_crypto_secretbox_open(substr($cipher,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($cipher,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$key);if($plain===false)throw new RuntimeException('OBJECTS_AUTHENTICATION_FAILED');sodium_memzero($key);sodium_memzero($plain);echo json_encode(['snapshot_authentication'=>'PASS','schema_objects_authentication'=>'PASS']);}catch(Throwable $e){echo json_encode(['snapshot_authentication'=>'BLOCKED','reason'=>preg_match('/^[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'PRIVATE_CRYPTO_FAILURE']);exit(78);}'''
    proc=subprocess.run(['php8.5','-d','display_errors=0','-d','log_errors=0','-r',code,str(ROOT/'ops/sulb-rc/history-archive.php'),str(key),str(backup/'snapshot.enc'),str(backup/'manifest-private.json'),str(backup/'schema-objects.enc')],capture_output=True,text=True,timeout=4200)
    verified=json.loads(proc.stdout)
    need(hashlib.sha256((backup/'schema-objects.enc').read_bytes()).hexdigest()==meta['objects_sha256'] and manifest['file_sha256']==meta['archive_sha256'],'DIAGNOSTIC_BACKUP_METADATA_MISMATCH')
    result['backup']=verified|{'archive_sha256':manifest['file_sha256'],'table_count':len(manifest['tables']),'preserved':True,'reuse_for_new_rehearsal':'ELIGIBLE_IF_AUTHENTICATION_PASS_BUILD_BOUND; LIVE_PRODUCTION_DRIFT_NOT_ASSESSED'}
    print(json.dumps(result,indent=2));return 0 if proc.returncode==0 else 78
if __name__=='__main__':
    try:sys.exit(main(sys.argv[1:]))
    except Exception as e:
        print(json.dumps({'diagnostic':'BLOCKED','reason':str(e) if isinstance(e,RuntimeError) and re.fullmatch('[A-Z0-9_]+',str(e)) else 'PRIVATE_DIAGNOSTIC_FAILURE','database_connections':0,'production_activation':'NOT_AUTHORIZED'}));sys.exit(78)
