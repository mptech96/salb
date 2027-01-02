"""Pinned build support. No production mutation or database connection."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import subprocess
import stat
import sys
import time

sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[2]
PLAN=json.loads((ROOT/'ops/sulb-commercial/release-plan.json').read_text())
APP=PLAN['application_commit']


def need(ok,reason):
    if not ok:raise RuntimeError(reason)


def sha(path):return hashlib.sha256(Path(path).read_bytes()).hexdigest()


def env_copy(source,dest,uid,gid,output_owner=None):
    source=Path(source);dest=Path(dest);s=source.lstat()
    need(stat.S_ISREG(s.st_mode) and not source.is_symlink() and s.st_nlink==1,'ENV_REGULAR_FILE_REQUIRED')
    need(s.st_uid in (0,uid) and not s.st_mode&0o002 and (not s.st_mode&0o020 or s.st_gid in (0,gid)),'ENV_OWNER_REQUIRED')
    identity=lambda v:(v.st_dev,v.st_ino,v.st_mode,v.st_uid,v.st_gid,v.st_nlink,v.st_size,v.st_mtime_ns,v.st_ctime_ns)
    with source.open('rb')as f:
        before=os.fstat(f.fileno());need(identity(before)==identity(s),'ENV_SOURCE_CHANGED');data=f.read()
        need(identity(before)==identity(os.fstat(f.fileno()))==identity(source.lstat()),'ENV_SOURCE_CHANGED')
    fd=os.open(dest,os.O_CREAT|os.O_EXCL|os.O_WRONLY,0o600)
    with os.fdopen(fd,'wb')as out:out.write(data);out.flush();os.fsync(out.fileno())
    if hasattr(os,'chown'):os.chown(dest,*(output_owner or (uid,gid)))
    return hashlib.sha256(data).hexdigest()


def artifact_digest(folder):
    folder=Path(folder);values={}
    for file in folder.rglob('*'):
        relative=file.relative_to(folder)
        if relative.parts[0]=='cache':continue
        if file.is_symlink():values[str(relative)]='LINK:'+os.readlink(file)
        elif file.is_file():values[str(relative)]=sha(file)
    need(bool(values),'EMPTY_BUILD_ARTIFACT')
    return hashlib.sha256(json.dumps(values,sort_keys=True).encode()).hexdigest()


def verify_backend(root):
    root=Path(root)
    for row in PLAN['backend_files']:
        need(sha(root/row['path'])==row['sha256'],'APPROVED_BACKEND_HASH_MISMATCH')
    for row in PLAN['migrations']:
        need(sha(root/Path(row['path']).relative_to('backend'))==row['sha256'],'EXACT_MIGRATION_HASH_MISMATCH')
    need(sha(root/'composer.lock')==PLAN['composer_lock_sha256'],'LOCK_MISMATCH')


def main(args):
    mode=args[0]
    if mode=='backend-files':
        print('\n'.join(r['path'] for r in PLAN['backend_files']));return
    if mode=='backend':
        import pwd
        work,live=map(Path,args[1:]);user=pwd.getpwnam('mgye-api-sulb');verify_backend(work/'backend')
        need(sha(live/'composer.lock')==PLAN['composer_lock_sha256'],'PRODUCTION_VENDOR_LOCK_MISMATCH')
        spec=importlib.util.spec_from_file_location('copy_vendor',ROOT/'ops/sulb-commercial/vendor_copy.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
        vendor_digest=module.copy_locked_vendor(live/'vendor',work/'backend/vendor',live/'composer.lock',PLAN['composer_lock_sha256'],user.pw_uid)
        baseline={}
        for row in PLAN['backend_files']:
            source=live/row['path'];target=work/'previous-backend'/row['path']
            if not source.exists() and not source.is_symlink():
                need(row['previous_sha256'] is None,'PREVIOUS_BACKEND_FILE_MISSING');baseline[row['path']]=None;continue
            parent=source.parent
            while parent!=live:
                need(not parent.is_symlink(),'PRODUCTION_CODE_PARENT_SYMLINK');parent=parent.parent
            target.parent.mkdir(parents=True,exist_ok=True,mode=0o700)
            digest=env_copy(source,target,user.pw_uid,user.pw_gid,(0,0))
            need(digest in (row['previous_sha256'],row['sha256']),'PRODUCTION_BACKEND_CODE_DRIFT');baseline[row['path']]=digest
        envsha=env_copy(live/'.env',work/'backend/.env',user.pw_uid,user.pw_gid,(0,0))
        print(json.dumps({'dependencies':'REUSED_LOCKED_COPY','vendor_sha256':vendor_digest,'env_sha256':envsha,'composer_executed':False,'production_files_changed':False,'previous_backend':str(work/'previous-backend'),'previous_hashes':baseline}))
    elif mode=='frontend-env':
        import pwd
        live,target=map(Path,args[1:]);user=pwd.getpwnam('mgye-sulb');hashes={}
        for name in ('.env','.env.local','.env.production','.env.production.local'):
            if (live/name).exists() or (live/name).is_symlink():
                need(not (target/name).is_symlink(),'CANDIDATE_ENV_SYMLINK_REJECTED')
                if (target/name).exists():(target/name).unlink()
                hashes[name]=env_copy(live/name,target/name,user.pw_uid,user.pw_gid)
        need('.env.production' in hashes or '.env.local' in hashes,'CURRENT_FRONTEND_ENV_REQUIRED')
        print(json.dumps(hashes))
    elif mode=='receipt':
        work,target=map(Path,args[1:3]);app,tool=args[3:];need(app==APP,'PINNED_APP_REQUIRED');verify_backend(work/'backend')
        for line in subprocess.check_output(['git','-C',str(ROOT),'ls-tree','-r',APP,'frontend'],text=True).splitlines():
            head,path=line.split('\t',1);mode,kind,digest=head.split();name=path.removeprefix('frontend/')
            if name.startswith(('.env','docs/','tests/')) or name in ('AGENTS.md','README.md'):continue
            file=target/name;need(mode in ('100644','100755') and file.is_file() and not file.is_symlink(),'FRONTEND_SOURCE_KIND_REQUIRED')
            data=file.read_bytes();need(hashlib.sha1(b'blob '+str(len(data)).encode()+b'\0'+data).hexdigest()==digest,'FRONTEND_SOURCE_BINDING_FAILED')
        build=target/'.next/BUILD_ID';need(build.is_file() and build.stat().st_size>0,'NEXT_BUILD_REQUIRED')
        strings=''.join(p.read_text(errors='replace') for p in (target/'.next/static').rglob('*.js'))
        for label in ('إضافة سيارة','إضافة سائق','تعديل الشحنة','حذف الشحنة','https://api.sulb.mgye.tech'):
            need(label in strings,'COMPILED_FEATURE_OR_API_BINDING_REQUIRED')
        receipt={'format':'SULB_PREPARED_UPDATE_V1','application_commit':app,'tool_commit':tool,'prepared_unix':int(time.time()),'backend':str(work/'backend'),'frontend':str(target),'build_id':build.read_text().strip(),'compiled_artifact_sha256':artifact_digest(target/'.next'),'package_lock_sha256':sha(target/'package-lock.json'),'migrations':PLAN['migrations'],'backend_prepared':True,'frontend_built':True,'production_activation_authorized':False,'production_migrations_executed':0,'production_storage_copied_or_changed':False,'backend_env':json.loads((work/'backend-private.json').read_text()),'frontend_env_sha256':json.loads((work/'frontend-env-private.json').read_text())}
        with (work/'prepared-private.json').open('x',encoding='utf-8')as f:os.chmod(f.name,0o600);json.dump(receipt,f,ensure_ascii=False,indent=2)
    else:raise RuntimeError('PREPARE_MODE_REQUIRED')


if __name__=='__main__':
    try:main(sys.argv[1:])
    except Exception as e:
        print('prepare_support=BLOCKED reason='+ (str(e) if isinstance(e,RuntimeError) else type(e).__name__),file=sys.stderr);raise SystemExit(78)
