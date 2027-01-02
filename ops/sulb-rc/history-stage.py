"""History readiness now; row capture is blocked until separate release approval."""
import contextlib, hashlib, importlib.util, io, json, os, pathlib, re, shutil, subprocess, sys, time, uuid
from native_isolation_checks import CheckBlocked, exact_socket_plan, exception_evidence
from native_rehearsal_resources import OwnedGroup
from history_pressure import SourcePressureGuard,host_pressure
spec=importlib.util.spec_from_file_location('base',pathlib.Path(__file__).with_name('rehearse-native-schema.py'))
b=importlib.util.module_from_spec(spec);spec.loader.exec_module(b)
_manifest_spec=importlib.util.spec_from_file_location('manifest_isolation',pathlib.Path(__file__).with_name('manifest-isolation.py'))
manifest_isolation=importlib.util.module_from_spec(_manifest_spec);_manifest_spec.loader.exec_module(manifest_isolation)
BASE=pathlib.Path('/home/mgye-api-sulb')

def secure_directory(path,prefix):
    p=pathlib.Path(path)
    if not re.fullmatch(re.escape(str(BASE)+'/'+prefix)+r'[a-f0-9]{16}',str(p)) or p.is_symlink() or p.resolve()!=p or not p.is_dir() or p.stat().st_uid!=0 or p.stat().st_mode&0o077:raise CheckBlocked('HISTORY_PRIVATE_DIRECTORY_REQUIRED')
    return p

def prepared_update_files(original,key):
    # DB-only bundle: never require or traverse application assets/symlinks.
    return {name:original/name for name in ('snapshot.enc','manifest-private.json','schema-objects.enc','backup-metadata.json')} | {'snapshot.key':key}

def disable_core_dumps():
    import resource
    resource.setrlimit(resource.RLIMIT_CORE,(0,0))

def collector(mode,work,group):
    import termios
    # Keep the controlling TTY for hidden input; never pass a password in argv/env.
    fd=os.open('/dev/tty',os.O_RDWR);saved=termios.tcgetattr(fd)
    try:
        cmd=group.wrap(['php','-d','memory_limit=128M','-d','display_errors=0','-d','log_errors=0',str(pathlib.Path(__file__).with_name('history-capture.php')),mode,str(work)])
        with open(work/'collector-private.log','ab') as error:
            if mode!='--capture-approved':
                p=subprocess.run(cmd,stdin=subprocess.DEVNULL,stdout=subprocess.PIPE,stderr=error,env=b.clean_env(work),timeout=180)
                output=p.stdout
            else:
                guard=SourcePressureGuard();guard.observe(host_pressure())
                for _ in range(3):time.sleep(1);guard.observe(host_pressure())
                if guard.peak>70.0:raise CheckBlocked('HISTORY_SOURCE_BASELINE_BUSY')
                proc=subprocess.Popen(cmd,stdin=subprocess.DEVNULL,stdout=subprocess.PIPE,stderr=error,env=b.clean_env(work))
                start=time.monotonic();completed=False
                try:
                    while proc.poll() is None:
                        time.sleep(1);guard.observe(host_pressure())
                        if time.monotonic()-start>3900:raise CheckBlocked('HISTORY_CAPTURE_WALLTIME_LIMIT')
                        if __import__('shutil').disk_usage(work).free<2147483648:raise CheckBlocked('HISTORY_CAPTURE_DISK_PRESSURE')
                    output=proc.stdout.read();p=proc;completed=proc.returncode==0
                except BaseException:
                    if proc.poll() is None:
                        proc.terminate()
                        try:proc.wait(timeout=10)
                        except subprocess.TimeoutExpired:proc.kill();proc.wait(timeout=10)
                    raise
                finally:
                    proof=guard.proof();proof['source_load_qualified_for_this_run']=completed and guard.samples>=3;proof['readiness_sha256']=hashlib.sha256((work/'readiness-private.json').read_bytes()).hexdigest();(work/'load-proof-private.json').write_text(json.dumps(proof));(work/'load-proof-private.json').chmod(0o600)
        result=json.loads(output)
        if mode=='--capture-approved':result['source_load_observation']=proof
        if not isinstance(result,dict):raise CheckBlocked('HISTORY_COLLECTOR_RESULT_INVALID')
        if p.returncode:result['history_status']='BLOCKED'
        return result
    finally:
        termios.tcsetattr(fd,termios.TCSANOW,saved);os.close(fd)

def restore_outcome(result):
    return 'PASS' if result.get('snapshot_restore_rehearsal')=='PASS' and result.get('historical_status','PASS')=='PASS' and result.get('owned_server_stopped') is True else 'BLOCKED'

def require_prepared_restore_pass(work):
    payload=json.loads((pathlib.Path(work)/'history-result.json').read_text())
    if payload.get('snapshot_restore_rehearsal')!='PASS' or payload.get('commercial_rehearsal')!='PASS':
        reason=payload.get('reason','UPDATE_PRIVATE_RESTORE_FAILED')
        if not isinstance(reason,str) or not re.fullmatch('[A-Z][A-Z0-9_]{0,127}',reason):reason='UPDATE_PRIVATE_RESTORE_FAILED'
        raise CheckBlocked(reason)
    return payload

def restore_child(work):
    work=pathlib.Path(work);s=json.loads((work/'launch.json').read_text());server=None
    result={'snapshot_restore_rehearsal':'BLOCKED','stage':'PRIVATE_MOUNTS','production_connected':False,'release_decision':'NO-GO'}
    if s.get('commercial'):result['commercial_tool_commit']=s['tool_commit']
    try:
        if os.getpid()!=1 or os.readlink('/proc/self/ns/net')==s['host_net'] or os.readlink('/proc/self/ns/pid')==s['host_pid']:raise CheckBlocked('HISTORY_PRIVATE_NAMESPACE_REQUIRED')
        if pathlib.Path('/proc/self/cgroup').read_text().strip()!='0::/'+s['cgroup_name']:raise CheckBlocked('HISTORY_OWNED_CGROUP_REQUIRED')
        with contextlib.redirect_stdout(io.StringIO()):b.m.namespace_child(str(work),s['data'],s['sockets'],s['logical'],os.path.dirname(s['socket']))
        for i,path in enumerate(b.LIVE+(['/home/sulb-release-staging','/home/sulb-release'] if s.get('prepared_update') else [])):
            if pathlib.Path(path).is_dir():
                empty=work/('history-hide-'+str(i));empty.mkdir(mode=0o700);b.m.run(['mount','--bind',str(empty),path])
        import pwd
        user=pwd.getpwnam('mysql');os.chmod(s['logical'],0o755);os.chown(os.path.dirname(s['socket']),user.pw_uid,user.pw_gid);os.chmod(os.path.dirname(s['socket']),0o700)
        data=s['logical']+'/sulb-shipment-'+s['token'];pathlib.Path(data).mkdir(mode=0o700);os.chown(data,user.pw_uid,user.pw_gid)
        if os.path.lexists(s['socket']) or os.path.lexists(s['socket']+'.lock'):raise CheckBlocked('HISTORY_PRIVATE_SOCKET_NOT_EMPTY')
        drop=['setpriv','--reuid='+str(user.pw_uid),'--regid='+str(user.pw_gid),'--clear-groups','--bounding-set=-all','--inh-caps=-all','--ambient-caps=-all','--no-new-privs','--']
        args=b.mysql_args(data,s['socket']);result['stage']='INITIALIZE_OWNED_SERVER'
        b.private_command(drop+args+['--initialize-insecure'],work/'initialize-private.log',900,b.clean_env(data))
        result['stage']='START_OWNED_SERVER'
        with open(work/'server-private.log','ab') as log:server=subprocess.Popen(drop+args,stdin=subprocess.DEVNULL,stdout=log,stderr=log,env=b.clean_env(data))
        ready=False
        for _ in range(120):
            if server.poll() is not None:raise CheckBlocked('HISTORY_OWNED_SERVER_EXITED')
            if pathlib.Path(s['socket']).exists():
                if pathlib.Path('/proc/'+str(server.pid)+'/attr/current').read_text().strip()!=s['label']:raise CheckBlocked('HISTORY_APPARMOR_LABEL_CHANGED')
                probe=['php','-d','display_errors=0','-d','log_errors=0','-r','try{new PDO("mysql:unix_socket=".$argv[1],"root","");}catch(Throwable $e){exit(1);}',s['socket']]
                if subprocess.run(probe,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,env=b.clean_env(work),timeout=5).returncode==0:ready=True;break
            time.sleep(1)
        if not ready:raise CheckBlocked('HISTORY_SERVER_READINESS_TIMEOUT')
        ctx={'mode':'NATIVE_HISTORY_RESTORE','production_connected':False,'datadir':data,'socket':s['socket'],'socket_identity':b.identity(s['socket']),'server_pid':server.pid,'host_net':s['host_net'],'host_pid':s['host_pid'],'private_net':os.readlink('/proc/self/ns/net'),'private_pid':os.readlink('/proc/self/ns/pid'),'masking_complete':True,'limits_enforced':True}
        (work/'native-context.json').write_text(json.dumps(ctx));(work/'native-context.json').chmod(0o600)
        result['stage']='AUTHENTICATED_PRIVATE_RESTORE'
        cmd=['php','-d','memory_limit=512M','-d','display_errors=0','-d','log_errors=0',str(work/'source/ops/sulb-rc/run-private-history-restore.php'),s['socket'],data,str(work/'snapshot.enc'),str(work/'snapshot.key'),str(work/'manifest-private.json'),str(work/'native-context.json'),str(work/'history-result.json')]
        if s.get('approved_backfill'):
            cmd=['php','-d','memory_limit=512M','-d','display_errors=0','-d','log_errors=0',str(work/'source/ops/sulb-rc/run-approved-history-backfill.php'),s['socket'],data,str(work/'snapshot.enc'),str(work/'snapshot.key'),str(work/'manifest-private.json'),str(work/'native-context.json'),str(work/'approvals-private.json'),str(work/'history-result.json')]
        if s.get('verify_release_backup'):
            cmd=['php','-d','memory_limit=256M','-d','display_errors=0','-d','log_errors=0',str(work/'source/ops/sulb-rc/run-private-backup-check.php'),s['socket'],data,str(work/'snapshot.enc'),str(work/'snapshot.key'),str(work/'manifest-private.json'),str(work/'native-context.json'),str(work/'history-result.json')]
        if s.get('verify_reset_plan'):cmd[cmd.index(str(work/'source/ops/sulb-rc/run-private-backup-check.php'))]=str(work/'source/ops/sulb-reset/run-private-check.php')
        if s.get('commercial'):
            cmd=['php','-d','memory_limit=512M','-d','display_errors=0','-d','log_errors=0',str(work/'source/ops/sulb-commercial/restore.php'),s['socket'],data,str(work/'snapshot.enc'),str(work/'snapshot.key'),str(work/'manifest-private.json'),str(work/'native-context.json'),str(work/'history-result.json'),str(work/'previous-code/backend')]
        if s.get('prepared_update'):cmd[cmd.index(str(work/'source/ops/sulb-commercial/restore.php'))]=str(work/'source/ops/sulb-update/restore.php')
        try:b.private_command(cmd,work/'restore-private.log',7200,b.clean_env(work))
        except CheckBlocked:
            if not (work/'history-result.json').is_file():raise
        if s.get('prepared_update'):
            result.update(json.loads((work/'history-result.json').read_text()))
            require_prepared_restore_pass(work)
        if s.get('commercial'):
            if s.get('prepared_update'):result['stage']='PREVIOUS_CODE_READ_COMPATIBILITY'
            for action in (('old-boot',) if s.get('prepared_update') else ('old-boot','financial-smoke')):
                b.private_command(['php','-d','memory_limit=512M','-d','display_errors=0','-d','log_errors=0',str(work/('source/ops/sulb-update/clone-check.php' if s.get('prepared_update') else 'source/ops/sulb-commercial/clone-check.php')),action,str(work)],work/('commercial-'+action+'-private.log'),900,b.clean_env(work))
        result.update(json.loads((work/'history-result.json').read_text()));result['stage']='COMPLETE' if result.get('historical_status',result['snapshot_restore_rehearsal'])=='PASS' else 'HISTORICAL_VALIDATION'
    except Exception as e:
        result.update(snapshot_restore_rehearsal='BLOCKED',reason=e.code if isinstance(e,CheckBlocked) else 'HISTORY_NATIVE_RESTORE_FAILED',failure=exception_evidence(result['stage'],e))
    finally:
        if server is not None:
            if server.poll() is None:
                server.terminate()
                try:server.wait(timeout=60)
                except subprocess.TimeoutExpired:server.kill();server.wait(timeout=10);result.update(snapshot_restore_rehearsal='BLOCKED',historical_status='BLOCKED',reason='HISTORY_SERVER_FORCED_STOP')
            result['owned_server_stopped']=server.poll() is not None
        (work/'child-summary.json').write_text(json.dumps(result,indent=2));(work/'child-summary.json').chmod(0o600)
    return 0 if restore_outcome(result)=='PASS' else 78

def main(argv):
    result={'history_status':'BLOCKED','production_rows_extraction_authorized':False,'release_decision':'NO-GO'};group=None;work=None;before=None;identities={}
    try:
        mode=argv[0] if argv else ''
        if mode not in ['--check-readiness','--capture-approved','--restore-approved','--approved-backfill','--verify-release-backup','--verify-reset-plan','--verify-commercial-backup','--verify-prepared-update']:raise CheckBlocked('HISTORY_EXPLICIT_MODE_REQUIRED')
        if mode in ['--verify-release-backup','--verify-reset-plan']:
            policy=json.loads(pathlib.Path(__file__).with_name('release.json').read_text())
            if policy.get('deployment_authorized') is not True or policy.get('release_decision')!='GO':raise CheckBlocked('RELEASE_BACKUP_RESTORE_NOT_AUTHORIZED')
        if mode=='--approved-backfill':
            policy=json.loads(pathlib.Path(__file__).with_name('release.json').read_text())
            for k in ['legacy_allocation_accounting_approval','inventory_account_mapping_approval']:
                if policy.get(k,{}).get('authorized') is not True:raise CheckBlocked('TWO_EXPLICIT_HISTORY_APPROVALS_REQUIRED')
        if mode=='--capture-approved':
            policy=json.loads(pathlib.Path(__file__).with_name('release.json').read_text())
            if policy.get('history_capture',{}).get('production_extraction_authorized') is not True:raise CheckBlocked('HISTORY_EXTRACTION_NOT_AUTHORIZED')
        if sys.platform!='linux' or os.geteuid()!=0:raise CheckBlocked('HISTORY_LINUX_ROOT_REQUIRED')
        os.umask(0o077);disable_core_dumps();result['core_dumps_disabled']=True
        if mode=='--check-readiness':
            if len(argv)!=1:raise CheckBlocked('HISTORY_ARGUMENTS_INVALID')
            work=BASE/('sulb-history-ready-'+uuid.uuid4().hex[:16]);work.mkdir(mode=0o700)
        else:
            if len(argv)!=2:raise CheckBlocked('HISTORY_ARGUMENTS_INVALID')
            original=secure_directory(argv[1],'sulb-release-backup.' if mode in ['--verify-release-backup','--verify-reset-plan','--verify-commercial-backup','--verify-prepared-update'] else ('sulb-history-restore-' if mode=='--approved-backfill' else 'sulb-history-ready-'))
            work=original if mode=='--capture-approved' else BASE/('sulb-history-restore-'+uuid.uuid4().hex[:16])
            if mode in ['--restore-approved','--approved-backfill','--verify-release-backup','--verify-reset-plan','--verify-commercial-backup','--verify-prepared-update']:work.mkdir(mode=0o700)
        group=OwnedGroup(work);group.create()
        if mode in ['--check-readiness','--capture-approved']:
            payload=collector(mode,work,group);result.update(payload)
            expected='history_readiness' if mode=='--check-readiness' else 'history_capture'
            result['history_status']='PASS' if payload.get(expected)=='PASS' and payload.get('history_status')!='BLOCKED' else 'BLOCKED'
            result['production_rows_extraction_authorized']=mode=='--capture-approved'
        else:
            key=original/'snapshot.key' if mode=='--approved-backfill' else BASE/'sulb-history-keys'/(original.name[len('sulb-release-backup.') if mode in ['--verify-release-backup','--verify-reset-plan','--verify-commercial-backup','--verify-prepared-update'] else len('sulb-history-ready-'):]+'.key')
            files={'snapshot.enc':original/'snapshot.enc','manifest-private.json':original/'manifest-private.json','snapshot.key':key}
            if mode in ['--verify-release-backup','--verify-commercial-backup']:
                files.update({name:original/name for name in ['backend.assets.enc','frontend.assets.enc']})
            if mode=='--approved-backfill':
                policy=json.loads(pathlib.Path(__file__).with_name('release.json').read_text())
                for k in ['legacy_allocation_accounting_approval','inventory_account_mapping_approval']:
                    if policy.get(k,{}).get('authorized') is not True:raise CheckBlocked('TWO_EXPLICIT_HISTORY_APPROVALS_REQUIRED')
                packet=policy['legacy_allocation_accounting_approval']['packet_sha256']
                files['approvals-private.json']=original/('approved-history-'+packet+'.json')
                files['authority-private.json']=original/'accounting-authority.json'
            if mode=='--verify-reset-plan':files.update({name:original/name for name in ['schema-objects.enc','reset-plan-private.json']})
            if mode=='--verify-commercial-backup':files.update({name:original/name for name in ['schema-objects.enc','asset-scope-private.json','backup-metadata.json']})
            if mode=='--verify-prepared-update':files=prepared_update_files(original,key)
            for name,path in files.items():
                if path.is_symlink() or not path.is_file() or path.stat().st_uid!=0 or path.stat().st_mode&0o077:raise CheckBlocked('HISTORY_PRIVATE_BUNDLE_FILES_REQUIRED')
                # Immutable authenticated bundles share the private filesystem; no unbounded bulk copy.
                if mode in ('--verify-commercial-backup','--verify-prepared-update'):
                    with open(path,'rb')as src,open(work/name,'xb')as dst:shutil.copyfileobj(src,dst)
                    (work/name).chmod(0o600)
                elif mode in ['--verify-release-backup','--verify-reset-plan'] and name in ['manifest-private.json','reset-plan-private.json']:
                    # Small metadata is copied; encrypted bulk files retain the proven private link strategy.
                    manifest_isolation.copy_private_json(path,work/name)
                else:
                    os.link(path,work/name,follow_symlinks=False)
            if mode not in ('--verify-commercial-backup','--verify-prepared-update'):b.checked_capture(b.CAPTURE) # Historical modes keep their pinned baseline.
            before=b.m.process_state();data,sockets,_=b.m.production_paths(before[0]);identities={p:b.identity(p) for p in [data,'/var/lib','/run']+sockets}
            if data!='/home/mysql':raise CheckBlocked('HISTORY_PROVEN_MAPPING_CHANGED')
            token=uuid.uuid4().hex;plan=exact_socket_plan(before[1],data,sockets,token)
            if int(next(x.split()[1] for x in pathlib.Path('/proc/meminfo').read_text().splitlines() if x.startswith('MemAvailable:')))*1024<3221225472:raise CheckBlocked('HISTORY_RESTORE_MEMORY_HEADROOM')
            (group.path/'memory.max').write_text('805306368')
            if (group.path/'memory.max').read_text().strip()!='805306368':raise CheckBlocked('HISTORY_RESTORE_MEMORY_LIMIT_NOT_ENFORCED')
            group.controls['memory.max']='805306368'
            source=b.archive_source(pathlib.Path(__file__).resolve().parents[2],work,group,include_reset=mode=='--verify-reset-plan',include_commercial=mode in ('--verify-commercial-backup','--verify-prepared-update'),include_update=mode=='--verify-prepared-update')
            if mode=='--verify-reset-plan' and not (source/'ops/sulb-reset/run-private-check.php').is_file():raise CheckBlocked('RESET_REHEARSAL_SOURCE_REQUIRED')
            for name in ['composer-home','composer-cache']:(work/name).mkdir(mode=0o700)
            env=b.clean_env(work);env.update(COMPOSER_ALLOW_SUPERUSER='1',COMPOSER_HOME=str(work/'composer-home'),COMPOSER_CACHE_DIR=str(work/'composer-cache'),COMPOSER_MAX_PARALLEL_HTTP='2',COMPOSER_MAX_PARALLEL_PROCESSES='1')
            # The exact fresh-backup verifier uses PDO/sodium helpers and never bootstraps Laravel.
            if mode not in ['--verify-release-backup','--verify-reset-plan','--verify-commercial-backup','--verify-prepared-update']:
                b.private_command(group.wrap(['composer','--working-dir='+str(source/'backend'),'install','--no-interaction','--prefer-dist','--no-progress','--no-scripts','--no-plugins']),work/'dependencies-private.log',1800,env)
            if mode in ('--verify-commercial-backup','--verify-prepared-update'):
                sys.path.insert(0,str(source/'ops/sulb-commercial'))
                from vendor_copy import copy_locked_vendor
                import pwd
                commercial=json.loads((source/'ops/sulb-commercial/release-plan.json').read_text())
                prepared=json.loads((original/'backup-metadata.json').read_text()) if mode=='--verify-prepared-update' else None
                vendor_root=pathlib.Path(prepared['prepared_backend']) if prepared else pathlib.Path('/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech')
                digest=copy_locked_vendor(vendor_root/'vendor',source/'backend/vendor',vendor_root/'composer.lock',commercial['composer_lock_sha256'],pwd.getpwnam('mgye-api-sulb').pw_uid)
                if prepared and digest!=prepared['vendor_tree_sha256']:raise CheckBlocked('UPDATE_VENDOR_BINDING_CHANGED')
                old=work/'previous-code';old.mkdir(mode=0o700)
                archive=work/'previous-code.tar'
                subprocess.run(['git','-C',str(pathlib.Path(__file__).resolve().parents[2]),'archive','--output='+str(archive),commercial['previous_application_commit'],'backend','ops/sulb-rc'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
                with __import__('tarfile').open(archive)as tar:
                    for member in tar.getmembers():
                        if not (member.isfile() or member.isdir()) or member.name.startswith('/') or '..' in pathlib.PurePosixPath(member.name).parts:raise CheckBlocked('COMMERCIAL_OLD_SOURCE_MEMBER_REFUSED')
                    tar.extractall(old,filter='data')
                shutil.copytree(source/'backend/vendor',old/'backend/vendor',symlinks=True)
                (work/'vendor-copy-private.json').write_text(json.dumps({'tree_sha256':digest,'composer_lock_sha256':commercial['composer_lock_sha256']}));(work/'vendor-copy-private.json').chmod(0o600)
            launch={'data':data,'sockets':sockets,'logical':plan['selected_logical_datadir'],'socket':plan['selected_socket_path'],'token':token,'label':before[1],'host_net':os.readlink('/proc/self/ns/net'),'host_pid':os.readlink('/proc/self/ns/pid'),'cgroup_name':group.path.name,'approved_backfill':mode=='--approved-backfill','verify_release_backup':mode in ['--verify-release-backup','--verify-reset-plan','--verify-commercial-backup','--verify-prepared-update'],'verify_reset_plan':mode=='--verify-reset-plan','commercial':mode in ('--verify-commercial-backup','--verify-prepared-update'),'prepared_update':mode=='--verify-prepared-update','tool_commit':subprocess.check_output(['git','-C',str(pathlib.Path(__file__).resolve().parents[2]),'rev-parse','HEAD'],text=True).strip()}
            (work/'launch.json').write_text(json.dumps(launch));(work/'launch.json').chmod(0o600)
            try:b.private_command(group.wrap(['unshare','--mount','--net','--pid','--fork',sys.executable,str(source/'ops/sulb-rc/history-stage.py'),'--restore-child',str(work)]),work/'namespace-private.log',9000,b.clean_env(work))
            except CheckBlocked:
                if not (work/'child-summary.json').is_file():raise
            result.update(json.loads((work/'child-summary.json').read_text()))
            result['history_status']=restore_outcome(result)
    except Exception as e:result.update(history_status='BLOCKED',reason=e.code if isinstance(e,CheckBlocked) else 'HISTORY_STAGE_FAILED',failure=exception_evidence('HISTORY_STAGE',e))
    finally:
        if group is not None:
            try:
                if group.created:result['memory_events']=(group.path/'memory.events').read_text().strip().splitlines()
                group.cleanup();result['owned_cgroup_removed']=True
            except Exception:result.update(history_status='BLOCKED',reason='HISTORY_OWNED_RESOURCE_CLEANUP_FAILED')
        if before is not None:
            try:
                if b.m.process_state()!=before or any(b.identity(p)!=v for p,v in identities.items()):raise CheckBlocked('HISTORY_HOST_IDENTITY_CHANGED')
                result['host_production_identities_unchanged']=True
            except Exception:result.update(history_status='BLOCKED',reason='HISTORY_HOST_IDENTITY_NOT_CONFIRMED')
        if work is not None:
            result['private_work_directory']=str(work);(work/'safe-summary.json').write_text(json.dumps(result,indent=2));(work/'safe-summary.json').chmod(0o600)
    if mode in ['--verify-release-backup','--verify-reset-plan','--verify-commercial-backup','--verify-prepared-update'] and result.get('history_status')=='PASS':
        try:
            if result.get('host_production_identities_unchanged')is not True or result.get('owned_cgroup_removed')is not True:raise CheckBlocked('BACKUP_CLEANUP_NOT_PROVEN')
            proof=original/('prepared-update-rehearsal-'+result['commercial_tool_commit']+'.json' if mode=='--verify-prepared-update' else 'commercial-rehearsal.json' if mode=='--verify-commercial-backup' else ('reset-rehearsal.json' if mode=='--verify-reset-plan' else 'backup-verification.json'))
            with open(proof,'x',encoding='utf-8')as f:os.chmod(proof,0o600);json.dump(result,f,indent=2);f.flush();os.fsync(f.fileno())
        except Exception:result.update(history_status='BLOCKED',reason='BACKUP_VERIFICATION_PUBLISH_FAILED')
    print(json.dumps(result,indent=2));return 0 if result.get('history_status')=='PASS' else 78

if __name__=='__main__':
    if len(sys.argv)==3 and sys.argv[1]=='--restore-child':sys.exit(restore_child(sys.argv[2]))
    sys.exit(main(sys.argv[1:]))
