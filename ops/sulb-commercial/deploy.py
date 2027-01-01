#!/usr/bin/env python3
"""Exact two-migration commercial release. Plan is read-only; execute requires new owner approval.
Existing code-only deployer retains its defaults. No general migration/SQL/restore interface.
"""
import argparse
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time
import uuid

sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('shipment_code',ROOT/'ops/shipment-code-deploy.py')
code=importlib.util.module_from_spec(spec);spec.loader.exec_module(code)
PLAN=json.loads(Path(__file__).with_name('release-plan.json').read_text())
APP=PLAN['application_commit']
MIGRATIONS=tuple(row['name'] for row in PLAN['migrations'])
PHASES=('prepare','fence','backup','restore','pre_ddl','migrations','backend','frontend','readiness','finalize','public_http')


def require(ok,reason):
    if not ok: raise RuntimeError(reason)


def orchestrate(action, state):
    """Once fenced, every failure retains isolation. DDL marker precedes the first DDL.
    Code-only rollback is allowed only before DDL or with an explicit clean-new-data proof.
    No error path invokes a database restore, down migration, unlock or maintenance removal.
    """
    try:
        for phase in PHASES:
            state['stage']=phase
            if phase=='fence': state['fence_may_be_active']=True
            if phase=='migrations': state['ddl_may_have_started']=True
            if phase=='finalize': state['finalization_may_have_started']=True
            action(phase)
    except BaseException:
        if state.get('finalization_may_have_started'):
            try:action('emergency_fence')
            except BaseException:state['emergency_fence']='BLOCKED'
        if state.get('fence_may_be_active') and not state.get('finalization_may_have_started'):
            try:
                action('retain_fence')
                if not state.get('ddl_may_have_started') or action('compatible_rollback') is True:
                    action('rollback_code')
            except BaseException:
                state['rollback']='BLOCKED'
        state['release']='BLOCKED'
        raise
    state['release']='SUCCESS'


def exact_source(repo):
    remote=subprocess.check_output(['git','-C',str(repo),'remote','get-url','origin'],text=True).strip()
    require(remote.rstrip('/').removesuffix('.git')=='https://github.com/mptech96/salb','OFFICIAL_REPOSITORY_REQUIRED')
    require(subprocess.check_output(['git','-C',str(repo),'status','--porcelain'],text=True).strip()=='','CLEAN_TOOL_CHECKOUT_REQUIRED')
    for row in PLAN['backend_files']+PLAN['migrations']:
        name=row['path'] if row in PLAN['migrations'] else 'backend/'+row['path']
        blob=subprocess.check_output(['git','-C',str(repo),'show',APP+':'+name])
        require(hashlib.sha256(blob).hexdigest()==row['sha256'],'PINNED_APPLICATION_FILE_CHANGED')
    actual=subprocess.check_output(['git','-C',str(repo),'diff','--name-only',PLAN['previous_application_commit'],APP,'--','backend/app','backend/routes','backend/config','backend/bootstrap'],text=True).splitlines()
    require(set(actual)=={'backend/'+r['path'] for r in PLAN['backend_files']},'BACKEND_SCOPE_INCOMPLETE')
    require([r['name'] for r in PLAN['migrations']]==list(MIGRATIONS) and len(MIGRATIONS)==2,'EXACT_TWO_MIGRATIONS_REQUIRED')
    return subprocess.check_output(['git','-C',str(repo),'rev-parse','HEAD'],text=True).strip()


class CommercialDeploy(code.Deploy):
    def __init__(self,repo,work,qualification,tool):
        code.APP=APP;code.BASE=PLAN['previous_application_commit']
        code.PATCH=[r['path'] for r in PLAN['backend_files']]
        # Narrow target contract; the historical deployer keeps its eight-parameter binding.
        code.PROBE=code.PROBE.replace("'shipmentLines'))->getNumberOfParameters()===8","'shipmentLines'))->getNumberOfParameters()===9")
        super().__init__(repo,work)
        os.environ['SULB_COMMERCIAL_OWNER_WORK']=str(work)
        self.qualification=qualification;self.tool=tool;self.state={};self.backup=Path('/home/mgye-api-sulb')/('sulb-release-backup.'+uuid.uuid4().hex[:16]);self.backup.mkdir(mode=0o700)

    def runtime(self,binding=None):
        before=set(self.work.glob('runtime-binding-*.json'))
        wait=super().runtime(binding)
        added=set(self.work.glob('runtime-binding-*.json'))-before
        require(len(added)==1,'COMMERCIAL_EXACT_FPM_PROOF_REQUIRED')
        if self.patch_started:self.target_runtime_proof=added.pop()
        return wait

    def allow_new_backend(self,name):
        return any(r['path']==name and r['previous_sha256'] is None for r in PLAN['backend_files'])

    def worker(self,mode,*args):
        return json.loads(self.run([self.php,self.repo/'ops/sulb-commercial/runtime.php',mode,self.work,*args],output=True))

    def execute(self):
        # Plan/qualification content and hashes are checked again before a maintenance change.
        self.preflight()
        self.worker('admit',self.qualification,self.tool)
        try:orchestrate(self.action,self.state)
        finally:
            self.work.joinpath('execution-private.json').write_text(json.dumps(self.state,indent=2)+'\n')
        print('commercial_deploy=SUCCESS backend_deploy=PASS frontend_deploy=PASS migrations_executed=2')

    def action(self,phase):
        self.stage=phase.upper();print('commercial_stage='+self.stage,flush=True)
        self.work.joinpath('phase-private.json').write_text(json.dumps({'stage':phase,'application_commit':APP,'tool_commit':self.tool,'backup':str(self.backup),'state':self.state})+'\n')
        if phase=='prepare':
            self.prepare()
            self.worker('save-baseline',self.backup)
        elif phase=='fence':
            require(self.backend_hashes(code.BACK)==self.old_hashes,'COMMERCIAL_BACKEND_CHANGED_DURING_BUILD')
            for name,sha in self.env_hashes.items():require(code.digest(code.FRONT/name)==sha,'COMMERCIAL_ENV_CHANGED_DURING_BUILD')
            self.journal_since=str(int(time.time()))
            self.log_offsets={str(p):p.stat().st_size for p in (code.BACK/'storage/logs').glob('*.log') if p.is_file()}
            self.run([self.php,self.repo/'ops/sulb-rc/release-fence.php','--acquire',self.backup],cwd=self.repo)
            self.down=True;self.maintenance_hash=code.digest(code.BACK/'storage/framework/down')
            self.worker('verify-fence',self.backup)
        elif phase=='backup':self.worker('capture-backup',self.backup)
        elif phase=='restore':
            self.run(['python3',self.repo/'ops/sulb-rc/history-stage.py','--verify-commercial-backup',self.backup],cwd=self.repo)
            self.worker('verify-backup',self.backup)
        elif phase=='pre_ddl':self.worker('pre-ddl',self.backup)
        elif phase=='migrations':
            # Trusted existing entry retains the database fence's exact entry/hash checks.
            self.run([self.php,self.repo/'ops/sulb-rc/production-upgrade.php','--commercial-two-only',self.work,self.backup],cwd=self.repo)
            self.worker('post-ddl',self.backup)
        elif phase=='backend':
            self.patch_started=True;self.patch()
            # Only file caches, never cache:clear (which may write via the application DB).
            for command in ('config:clear','route:clear','view:clear'):
                self.run([self.php,'artisan',command],cwd=code.BACK,user='mgye-api-sulb')
            time.sleep(self.cache_wait)
            require(self.backend_hashes(code.BACK)==self.backend_hashes(self.source/'backend'),'BACKEND_BINDING_FAILED')
            self.runtime()
        elif phase=='frontend':self.steps('frontend')
        elif phase=='readiness':
            self.worker('postcheck',self.backup)
            self.runtime();self.http('https://sulb.mgye.tech/',200)
            self.http('https://api.sulb.mgye.tech/api/test',503,json_required=True)
            payload=json.loads((self.work/'http-private.body').read_text())
            require(payload.get('message')=='SULB_RELEASE_WRITE_FENCE','FENCED_API_RESPONSE_REQUIRED')
            require(self.run(['systemctl','is-active',code.UNIT],output=True)=='active','FRONTEND_NOT_READY')
            journal=self.run(['journalctl','-u',code.UNIT,'--since','@'+self.journal_since,'--no-pager','-o','cat'],output=True)
            require(not re.search(r'(?i)fatal|uncaught|unhandled|error:',journal),'COMMERCIAL_FRONTEND_RUNTIME_ERROR')
            for path in (code.BACK/'storage/logs').glob('*.log'):
                if not path.is_file():continue
                offset=self.log_offsets.get(str(path),0);require(path.stat().st_size>=offset,'COMMERCIAL_LOG_ROTATION_REVIEW')
                with path.open('rb')as log:log.seek(offset);tail=log.read(2097153)
                require(len(tail)<=2097152 and not re.search(rb'\.(?:ERROR|CRITICAL|ALERT|EMERGENCY):',tail),'COMMERCIAL_BACKEND_RUNTIME_ERROR')
            require(code.frontend_matches(code.FRONT,self.frontend_manifest(APP),(0,self.uid)),'COMMERCIAL_FRONTEND_SOURCE_BINDING_REQUIRED')
            facts={'application_commit':APP,'tool_commit':self.tool,'frontend_http':200,'api_fenced_http':503,'fence_message':'SULB_RELEASE_WRITE_FENCE','frontend_service':'active','logs_pass':True,'frontend_source_matches':True,'runtime_file':self.target_runtime_proof.name,'runtime_sha256':code.digest(self.target_runtime_proof)}
            self.work.joinpath('http-and-runtime-private.json').write_text(json.dumps(facts,indent=2)+'\n')
            self.worker('readiness-receipt',self.backup)
        elif phase=='finalize':self.worker('finalize',self.backup)
        elif phase=='public_http':
            self.http('https://api.sulb.mgye.tech/up',200)
            self.http('https://api.sulb.mgye.tech/api/plans',200,json_required=True)
            self.http('https://sulb.mgye.tech/',200)
            self.worker('complete',self.backup)
        elif phase=='emergency_fence':
            # Fail closed immediately even when a later credential/approval check is unavailable.
            marker=Path('/run/sulb-release.fence')
            if not marker.exists():marker.mkdir(mode=0o700)
            require(not marker.is_symlink() and marker.stat().st_uid==0,'COMMERCIAL_EMERGENCY_FENCE_OWNERSHIP')
            down=code.BACK/'storage/framework/down';saved=self.backup/'maintenance-before-finalization.json'
            if not down.exists() and saved.is_file():
                tmp=down.with_name('commercial-emergency-'+uuid.uuid4().hex)
                shutil.copy2(saved,tmp);os.chown(tmp,0,self.api_gid);os.chmod(tmp,0o640);os.replace(tmp,down)
            self.worker('emergency-lock',self.backup)
        elif phase=='retain_fence':self.worker('verify-fence',self.backup)
        elif phase=='compatible_rollback':return self.worker('rollback-check',self.backup).get('previous_code_compatible') is True
        elif phase=='rollback_code':
            # Preserve fence/maintenance; never call historical rollback(), which releases maintenance.
            self.run(['systemctl','stop',code.UNIT])
            if self.front_new:code.FRONT.rename(self.previous/'failed-frontend');self.front_new=False
            if self.front_saved:(self.previous/'frontend').rename(code.FRONT);self.front_saved=False
            if self.patch_started:self.patch(restore=True)
            self.run(['systemctl','start',code.UNIT])
            self.worker('verify-fence',self.backup)
        else:raise RuntimeError('UNKNOWN_COMMERCIAL_PHASE')


def main():
    p=argparse.ArgumentParser();p.add_argument('mode',choices=['--plan','--inspect','--qualify','--execute']);p.add_argument('--repo',default='/home/sulb-release');p.add_argument('--qualification');p.add_argument('--owner-approved-app');p.add_argument('--owner-approved-tool')
    # Positional modes intentionally begin with --; avoid interpreting as generic argparse flags.
    args=sys.argv[1:];require(args and args[0] in ('--plan','--inspect','--qualify','--execute'),'EXPLICIT_COMMERCIAL_MODE_REQUIRED');mode=args.pop(0)
    opts=argparse.ArgumentParser();opts.add_argument('--repo',default='/home/sulb-release');opts.add_argument('--qualification');opts.add_argument('--owner-approved-app');opts.add_argument('--owner-approved-tool');a=opts.parse_args(args)
    if mode=='--plan':
        print(json.dumps({'application_commit':APP,'backend_files':len(PLAN['backend_files']),'migrations':list(MIGRATIONS),'production_changes':False,'deployment_authorized':False},indent=2));return 0
    require(sys.platform=='linux' and os.geteuid()==0,'LINUX_ROOT_REQUIRED');os.umask(0o077)
    repo=Path(a.repo);require(repo.resolve()==Path('/home/sulb-release'),'CANONICAL_RELEASE_ROOT_REQUIRED');tool=exact_source(repo)
    if mode=='--execute':
        require(a.owner_approved_app==APP and a.owner_approved_tool==tool,'NEW_EXPLICIT_OWNER_EXECUTION_APPROVAL_REQUIRED')
        require(a.qualification is not None,'EXACT_QUALIFICATION_REQUIRED')
    import fcntl
    with open('/run/sulb-commercial-deploy.lock','a')as lock:
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        work=Path('/home/mgye-api-sulb')/('sulb-commercial-'+uuid.uuid4().hex[:16]);work.mkdir(mode=0o700)
        if mode in ('--inspect','--qualify'):
            php=shutil.which('php8.5');require(php,'PHP_85_REQUIRED')
            return subprocess.run([php,str(repo/'ops/sulb-commercial/runtime.php'),mode[2:],str(work),tool],cwd=repo).returncode
        d=CommercialDeploy(repo,work,Path(a.qualification),tool)
        d.work.joinpath('owner-execution-private.json').write_text(json.dumps({'application_commit':APP,'tool_commit':tool,'explicit_cli_owner_approval':True,'recorded_unix':int(time.time()),'migrations':list(MIGRATIONS)})+'\n')
        d.execute();return 0


if __name__=='__main__':
    try:sys.exit(main())
    except Exception as e:
        reason=str(e) if isinstance(e,RuntimeError) and re.fullmatch('[A-Z0-9_:./-]+',str(e)) else type(e).__name__
        print('commercial_deploy=BLOCKED reason='+reason+' no_automatic_database_restore=true');sys.exit(78)
