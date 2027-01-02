"""Bind an existing prepared build to one encrypted DB snapshot and isolated rehearsal."""
import importlib.util,json,os,re,stat,subprocess,sys,time,uuid
from pathlib import Path
sys.dont_write_bytecode=True
from support import APP,PLAN,ROOT,need,sha,artifact_digest,verify_backend
BASE=Path('/home/mgye-api-sulb')
PREP_TOOL='b51d2901893d6c5525b86d35398607484c89e196'

def private(path,directory=False):
    path=Path(path);s=path.lstat()
    need(not path.is_symlink() and path.resolve()==path and s.st_uid==0 and not s.st_mode&0o077 and (stat.S_ISDIR(s.st_mode) if directory else stat.S_ISREG(s.st_mode) and s.st_nlink==1),'UPDATE_PRIVATE_PATH_REQUIRED')
    return path

def read(path):return json.loads(private(path).read_text())

def save(path,value):
    with Path(path).open('x',encoding='utf-8')as f:os.chmod(path,0o600);json.dump(value,f,indent=2);f.flush();os.fsync(f.fileno())

def vendor_hash(folder):
    values={};folder=Path(folder);private(folder,True)
    lock=json.loads((folder.parent/'composer.lock').read_text());versions={p['name']:p['version'] for p in lock['packages']};allowed=versions|{p['name']:p['version'] for p in lock.get('packages-dev',[])}
    installed=json.loads((folder/'composer/installed.json').read_text());installed=installed['packages'] if isinstance(installed,dict) else installed
    actual={p['name']:p['version'] for p in installed};need(all(actual.get(k)==v for k,v in versions.items()) and all(allowed.get(k)==v for k,v in actual.items()),'UPDATE_VENDOR_LOCK_MISMATCH')
    for root,dirs,files in os.walk(folder,followlinks=False):
        for name in dirs+files:
            p=Path(root)/name;s=p.lstat();need(s.st_uid==0 and not s.st_mode&0o022,'UPDATE_VENDOR_UNPROTECTED')
            if p.is_symlink():need(p.resolve().is_relative_to(folder) and p.resolve().is_file(),'UPDATE_VENDOR_LINK_ESCAPE');values[str(p.relative_to(folder))]='LINK:'+os.readlink(p)
            elif p.is_file():need(s.st_nlink==1 and stat.S_ISREG(s.st_mode),'UPDATE_VENDOR_FILE_KIND');values[str(p.relative_to(folder))]=sha(p)
            else:need(p.is_dir(),'UPDATE_VENDOR_FILE_KIND')
    import hashlib
    return hashlib.sha256(json.dumps(values,sort_keys=True).encode()).hexdigest()

def bind(work,tool):
    need(re.fullmatch(r'/home/sulb-release-staging/update-[a-f0-9]{16}',str(work)) is not None,'UPDATE_PREPARED_PATH_REQUIRED');private(work,True);private(work.parent,True)
    r=read(work/'prepared-private.json');need(r['format']=='SULB_PREPARED_UPDATE_V1' and r['application_commit']==APP and r['tool_commit']==PREP_TOOL and r['production_activation_authorized'] is False and r['production_migrations_executed']==0 and r['backend_prepared'] is True and r['frontend_built'] is True,'UPDATE_EXACT_PREPARED_RECEIPT_REQUIRED')
    front=Path('/home/mgye-sulb/.sulb-update-'+work.name.removeprefix('update-'))
    need(r['backend']==str(work/'backend') and r['frontend']==str(front) and front.resolve()==front and not front.is_symlink(),'UPDATE_CANDIDATE_PATH_MISMATCH')
    verify_backend(work/'backend');need(r['migrations']==PLAN['migrations'],'UPDATE_MIGRATION_SCOPE_CHANGED')
    need(sha(front/'package-lock.json')==r['package_lock_sha256'] and artifact_digest(front/'.next')==r['compiled_artifact_sha256'] and (front/'.next/BUILD_ID').read_text().strip()==r['build_id'],'UPDATE_PREPARED_BUILD_CHANGED')
    need(sha(work/'backend/.env')==r['backend_env']['env_sha256']==sha(BASE/'htdocs/api.sulb.mgye.tech/.env'),'UPDATE_BACKEND_ENV_DRIFT')
    for name,digest in r['frontend_env_sha256'].items():
        need(name in ('.env','.env.local','.env.production','.env.production.local'),'UPDATE_ENV_NAME_REFUSED');need(sha(front/name)==digest==sha(Path('/home/mgye-sulb/htdocs/sulb.mgye.tech')/name),'UPDATE_FRONTEND_ENV_DRIFT')
    for row in PLAN['backend_files']:
        live=BASE/'htdocs/api.sulb.mgye.tech'/row['path'];old=r['backend_env']['previous_hashes'][row['path']]
        need((not live.exists() and not live.is_symlink()) if old is None else sha(live)==old,'UPDATE_LIVE_CODE_DRIFT')
        need(old==row['previous_sha256'],'UPDATE_PREVIOUS_CODE_ROLLBACK_NOT_PROVEN')
    return {'application_commit':APP,'preparation_tool_commit':PREP_TOOL,'verification_tool_commit':tool,'prepared_receipt_sha256':sha(work/'prepared-private.json'),'prepared_backend':str(work/'backend'),'vendor_tree_sha256':vendor_hash(work/'backend/vendor'),'compiled_artifact_sha256':r['compiled_artifact_sha256'],'migrations':PLAN['migrations']}

def verify_proof(proof,meta):
    for key in ('application_commit','prepared_receipt_sha256','preparation_tool_commit','verification_tool_commit','archive_sha256'):
        need(proof.get(key)==meta[key],'UPDATE_REHEARSAL_BINDING_MISMATCH')
    comparison=proof.get('schema_comparison',{})
    need(proof.get('source_schema_sha256')==meta['schema_sha256'] and comparison.get('match') is True and comparison.get('affected_tables')==0 and isinstance(comparison.get('source_canonical_sha256'),str) and re.fullmatch('[a-f0-9]{64}',comparison['source_canonical_sha256']) is not None and comparison['source_canonical_sha256']==comparison.get('restored_canonical_sha256'),'UPDATE_SCHEMA_COMPARISON_PROOF_REQUIRED')
    for key in ('owned_server_stopped','host_production_identities_unchanged','owned_cgroup_removed','old_columns_and_rows_preserved','exact_migration_scope'):
        need(proof.get(key) is True,'UPDATE_REHEARSAL_INCOMPLETE')
    need(proof.get('commercial_rehearsal')=='PASS' and proof.get('snapshot_restore_rehearsal')=='PASS' and proof.get('old_code_boot_after_schema')=='PASS' and proof.get('production_connected') is False and proof.get('foreign_key_orphans')==0 and proof.get('migrations')==PLAN['migrations'],'UPDATE_REHEARSAL_INCOMPLETE')

CAPTURE_TOOL='c74fe60c29804173925ee05810395a427e1e49b2'
CAPTURE_ARCHIVE='4da003bd9887d28844c2b34c19214fdb2146f64f429c5baea4c1fa932854376f'

def existing_backup(work,binding):
    reference=read(work/'database-backup-reference.json');backup=Path(reference['directory'])
    need(re.fullmatch(r'/home/mgye-api-sulb/sulb-release-backup\.[a-f0-9]{16}',str(backup)) is not None,'UPDATE_BACKUP_PATH_REFUSED');private(backup,True)
    meta=read(backup/'backup-metadata.json');manifest=read(backup/'manifest-private.json')
    need(meta.get('format')=='SULB_UPDATE_DATABASE_BACKUP_V1' and meta.get('verification_tool_commit')==CAPTURE_TOOL,'UPDATE_CAPTURE_TOOL_BINDING_REQUIRED')
    need(reference['prepared_receipt_sha256']==binding['prepared_receipt_sha256'],'UPDATE_EXISTING_BACKUP_RECEIPT_MISMATCH')
    for key in ('application_commit','preparation_tool_commit','prepared_receipt_sha256','prepared_backend','vendor_tree_sha256','compiled_artifact_sha256','migrations'):
        need(meta.get(key)==binding[key],'UPDATE_EXISTING_BACKUP_BUILD_MISMATCH')
    need(meta['archive_sha256']==manifest['file_sha256']==CAPTURE_ARCHIVE==sha(private(backup/'snapshot.enc')),'UPDATE_EXISTING_ARCHIVE_MISMATCH')
    need(meta['objects_sha256']==sha(private(backup/'schema-objects.enc')),'UPDATE_EXISTING_OBJECTS_MISMATCH')
    need(meta['schema_sha256']==manifest['inventory_sha256'] and meta['consistent_snapshot'] is True,'UPDATE_EXISTING_SCHEMA_BINDING_MISMATCH')
    review=read(work/'database-review-private.json');need(review['identity']['uuid']==meta['server_uuid'] and review['current']['schema_sha256']==meta['schema_sha256'],'UPDATE_EXISTING_SOURCE_BINDING_MISMATCH')
    private(BASE/'sulb-history-keys'/(backup.name.removeprefix('sulb-release-backup.')+'.key'))
    return backup,meta

def main(args):
    need(sys.platform=='linux' and os.geteuid()==0 and len(args) in (2,3),'UPDATE_LINUX_ROOT_REQUIRED');os.umask(0o077)
    import resource;resource.setrlimit(resource.RLIMIT_CORE,(0,0))
    resume=len(args)==3
    need(not resume or args[2]=='--resume-existing','UPDATE_EXPLICIT_RESUME_REQUIRED')
    work=Path(args[0]);tool=args[1];need(re.fullmatch('[a-f0-9]{40}',tool) is not None,'UPDATE_TOOL_SHA_REQUIRED')
    need(subprocess.check_output(['git','rev-parse','HEAD'],text=True).strip()==tool and not subprocess.check_output(['git','status','--porcelain'],text=True).strip(),'UPDATE_TOOL_OR_WORKTREE_CHANGED')
    binding=bind(work,tool);binding_file=work/('database-binding-'+tool+'.json')
    if binding_file.exists():need(read(binding_file)==binding,'UPDATE_BUILD_BINDING_CHANGED')
    else:save(binding_file,binding)
    # Check the existing reviewed native isolation mapping BEFORE taking a snapshot.
    sys.path.insert(0,str(ROOT/'ops/sulb-rc'));spec=importlib.util.spec_from_file_location('history_stage',ROOT/'ops/sulb-rc/history-stage.py');native=importlib.util.module_from_spec(spec);spec.loader.exec_module(native)
    need(int(next(x.split()[1] for x in Path('/proc/meminfo').read_text().splitlines() if x.startswith('MemAvailable:')))*1024>=3221225472,'UPDATE_RESTORE_MEMORY_HEADROOM')
    subprocess.run(['unshare','--mount','--net','--pid','--fork','/bin/true'],check=True,stdin=subprocess.DEVNULL,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,timeout=15)
    preflight=native.OwnedGroup(work)
    try:preflight.create()
    finally:preflight.cleanup()
    before=native.b.m.process_state();data,sockets,_=native.b.m.production_paths(before[0]);need(data=='/home/mysql','UPDATE_NATIVE_MAPPING_CHANGED');native.exact_socket_plan(before[1],data,sockets,uuid.uuid4().hex)
    if resume:
        backup,meta=existing_backup(work,binding)
    else:
        ref=work/'database-backup-reference.json'
        if ref.exists():backup=Path(read(ref)['directory']);private(backup,True)
        else:
            backup=BASE/('sulb-release-backup.'+uuid.uuid4().hex[:16]);backup.mkdir(mode=0o700);save(ref,{'directory':str(backup),'prepared_receipt_sha256':binding['prepared_receipt_sha256']})
        need(re.fullmatch(r'/home/mgye-api-sulb/sulb-release-backup\.[a-f0-9]{16}',str(backup)) is not None,'UPDATE_BACKUP_PATH_REFUSED')
        proc=subprocess.Popen(['php8.5','-d','memory_limit=512M','-d','display_errors=0','-d','log_errors=0',str(ROOT/'ops/sulb-update/capture.php'),str(work),str(backup),tool],stdin=subprocess.DEVNULL)
        from history_pressure import SourcePressureGuard,host_pressure
        guard=SourcePressureGuard();start=time.monotonic()
        try:
            while proc.poll() is None:
                time.sleep(1);guard.observe(host_pressure());need(time.monotonic()-start<4200,'UPDATE_CAPTURE_TIMEOUT')
                need(__import__('shutil').disk_usage(backup).free>2147483648,'UPDATE_CAPTURE_DISK_PRESSURE')
        except BaseException:
            if proc.poll() is None:
                proc.terminate()
                try:proc.wait(timeout=10)
                except subprocess.TimeoutExpired:proc.kill();proc.wait(timeout=10)
            raise
        need(proc.returncode==0,'UPDATE_DATABASE_CAPTURE_BLOCKED')
        meta=read(backup/'backup-metadata.json')
    proof_path=backup/('prepared-update-rehearsal-'+tool+'.json')
    if not proof_path.exists():need(native.main(['--verify-prepared-update',str(backup)])==0,'UPDATE_ISOLATED_REHEARSAL_BLOCKED')
    expected=meta|{'verification_tool_commit':tool}
    verify_proof(read(proof_path),expected);
    if resume:need(read(proof_path).get('capture_tool_commit')==CAPTURE_TOOL,'UPDATE_CAPTURE_PROOF_BINDING_MISMATCH')
    need(bind(work,tool)==binding,'UPDATE_PREPARED_BUILD_DRIFT')
    result={'database_qualification':'PASS','application_commit':APP,'verification_tool_commit':tool,'backup_capture':'PASS','backup_reused_without_capture':resume,'restored_schema_match':'PASS','isolated_restore':'PASS','migrations_000028_000029':'PASS_ON_CLONE_ONLY','migration_000028_rehearsal':'PASS','migration_000029_rehearsal':'PASS','historical_rows_preserved':True,'foreign_key_orphans':0,'code_rollback_compatibility':'PASS_BEFORE_NEW_FEATURE_WRITES','prepared_directory':str(work),'backup_directory':str(backup),'rehearsal_sha256':sha(proof_path),'production_activation':'NOT_AUTHORIZED','activation_ready':False,'pending':['FINAL_OWNER_APPROVAL','LIVE_WINDOW_WRITE_FENCE_AND_SOURCE_DRIFT_CHECK'],'migrations_executed_on_production':0,'maintenance_changed':False,'services_changed':False}
    target=work/('database-qualification-'+tool+'.json')
    if not target.exists():save(target,result)
    print(json.dumps(result))

if __name__=='__main__':
    try:main(sys.argv[1:])
    except Exception as e:
        reason=str(e) if isinstance(e,RuntimeError) and re.fullmatch('[A-Z0-9_]+',str(e)) else getattr(e,'code','UPDATE_PRIVATE_VERIFICATION_FAILURE')
        print(json.dumps({'database_qualification':'BLOCKED','reason':reason,'production_activation':'NOT_AUTHORIZED','production_rows_written':False}));sys.exit(78)
