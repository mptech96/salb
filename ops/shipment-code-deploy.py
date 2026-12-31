#!/usr/bin/env python3
"""Explicitly approved code-only shipment/invoice rollout. No SQL mutations or migration entry points."""
import hashlib
import json
import os
from pathlib import Path
try:
    import pwd
except ImportError:  # pure orchestration tests also run on Windows
    pwd = None
import re
import shutil
import signal
import stat
import subprocess
import sys
import time
import uuid

APP = None  # Supplied as the owner's exact approved 40-character application SHA.
BASE = '9a2f691d9d2b5941be36345326d69b48ba8cd89e'  # Current published code, not an arbitrary parent.
BACK = Path('/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech')
FRONT = Path('/home/mgye-sulb/htdocs/sulb.mgye.tech')
NODE = Path('/home/mgye-sulb/.nvm/versions/node/v22.23.2/bin')
UNIT = 'sulb-frontend.service'
PATCH = ['app/Services/ShipmentMutationPolicy.php', 'app/Services/ShipmentService.php', 'app/Http/Controllers/Api/ShipmentController.php', 'app/Services/FinancialAccountService.php', 'app/Services/EnterpriseInvoiceService.php', 'app/Services/Accounting/EnterpriseAccountingPostingService.php', 'app/Services/Accounting/LegacyInvoiceHeaderCost.php', 'app/Services/TaxEngineService.php', 'app/Services/Uom/ShipmentBaseLine.php', 'app/Http/Controllers/Api/PurchaseInvoiceController.php', 'app/Http/Controllers/Api/SalesInvoiceController.php', 'app/Http/Controllers/Api/FinancialSetupController.php']


def require(ok, reason):
    if not ok:
        raise RuntimeError(reason)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def trusted_file(path, owners):
    info = path.lstat()
    require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and info.st_uid in owners,
            'UNTRUSTED_FILE:' + path.name)
    require(not info.st_mode & 0o022, 'WRITABLE_FILE:' + path.name)


def safe_env(path, uid):
    """Only revoke excess write/read access on a proven owned regular environment file."""
    info = path.lstat()
    require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and info.st_uid in (0, uid),
            'ENV_IDENTITY_REQUIRED:' + path.name)
    require(info.st_mode & 0o777 in (0o600, 0o640, 0o644, 0o660, 0o664),
            'ENV_MODE_REVIEW_REQUIRED:' + path.name)
    before = digest(path)
    os.chmod(path, 0o600 if info.st_uid == uid else 0o640)
    if info.st_uid == 0:
        os.chown(path, 0, pwd.getpwuid(uid).pw_gid)
    require(digest(path) == before, 'ENV_CONTENT_CHANGED')
    return before


def activate(steps):
    """All readiness must precede unmaintenance; callers implement code-only recovery."""
    for name in ('maintenance', 'backend', 'frontend', 'readiness', 'release', 'public_http'):
        steps(name)


PHP_CHECK = r"""<?php
ini_set('display_errors','0');
try {
$root=$argv[1];$mode=$argv[2];chdir($root);$loader=require $root.'/vendor/autoload.php';
if($loader->isClassMapAuthoritative())throw new RuntimeException('AUTHORITATIVE_AUTOLOAD_REQUIRES_REVIEW');
$loader->setPsr4('App\\',[$root.'/app/']);
if($mode!=='baseline'){
 foreach(json_decode($argv[3],true,512,JSON_THROW_ON_ERROR)as$name)
  $loader->addClassMap(['App\\'.str_replace('/','\\',$name)=>$root.'/app/'.$name.'.php']);
}

$app=require $root.'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('app.maintenance.driver','file')!=='file')throw new RuntimeException('FILE_MAINTENANCE_REQUIRED');
$c=Illuminate\Support\Facades\DB::connection();$db=$c->getPdo();
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sulbprod')throw new RuntimeException('PRODUCTION_DB_IDENTITY_REQUIRED');
$db->exec('START TRANSACTION READ ONLY');
try {
$tables=Illuminate\Support\Facades\Schema::getTables();$shape=[];
foreach($tables as$t){$n=$t['name'];$shape[$n]=Illuminate\Support\Facades\Schema::getColumnListing($n);}
ksort($shape);$schema=hash('sha256',json_encode($shape,JSON_THROW_ON_ERROR));
foreach(['invoice_shipment_links','purchase_invoice_shipments','purchase_invoice_lines','sales_invoice_lines']as$t)
 if(!in_array('shipment_id',$shape[$t]??[],true))throw new RuntimeException('SCHEMA_MIGRATION_REQUIRED_STOP');
foreach(['company_id','branch_id','user_id','module_name','action_type','record_id','description','created_at','updated_at']as$col)
 if(!in_array($col,$shape['audit_logs']??[],true))throw new RuntimeException('AUDIT_SCHEMA_REQUIRED_STOP');
$mt=config('database.migrations.table','migrations');
if(!is_string($mt)||!preg_match('/^[A-Za-z0-9_]+$/D',$mt))throw new RuntimeException('MIGRATION_METADATA_NAME_REQUIRED');
$history=isset($shape[$mt])?Illuminate\Support\Facades\DB::table($mt)->orderBy($shape[$mt][0])->get()->toJson():'TABLE_ABSENT';
$out=['schema_sha256'=>$schema,'migration_history_sha256'=>hash('sha256',$history),'database'=>'sulbprod'];
if($mode==='candidate'||$mode==='live'){
$p=$app->make(App\Services\ShipmentMutationPolicy::class);
$p->assertMutable((object)['id'=>-1,'company_id'=>-1,'branch_id'=>-1,'status'=>'DRAFT','commercial_status'=>'DRAFT']);
$checked=0;
foreach(['invoice_shipment_links','purchase_invoice_shipments','purchase_invoice_lines','sales_invoice_lines']as$t){
 $ids=Illuminate\Support\Facades\DB::table($t)->whereNotNull('shipment_id')->distinct()->limit(10)->pluck('shipment_id');
 foreach($ids as$id){$s=Illuminate\Support\Facades\DB::table('shipments')->where('id',$id)->first();if(!$s)throw new RuntimeException('ORPHAN_INVOICE_REFERENCE');
  $s->commercial_status='DRAFT';$s->status='DRAFT';foreach(['purchase_invoice_id','sales_invoice_id','journal_entry_id','approved_at','approved_by','invoiced_at','invoiced_by']as$f)$s->$f=null;
  $blocked=false;try{$p->assertUnbilled($s);}catch(RuntimeException$e){if($e->getMessage()!=='الشحنة مرتبطة بفاتورة أو بسجل فوترة؛ لا يمكن تعديلها أو حذفها حتى لو كانت الفاتورة مسودة.')throw $e;$blocked=true;}
  if(!$blocked)throw new RuntimeException('ACTUAL_INVOICE_GUARD_FAILED');$checked++;
 }}
$out['invoice_relationships_checked']=$checked;
foreach(['PUT'=>'update','DELETE'=>'destroy']as$verb=>$method){$found=false;foreach($app['router']->getRoutes()as$route)
 if(in_array($verb,$route->methods(),true)&&$route->getActionName()==='App\\Http\\Controllers\\Api\\ShipmentController@'.$method){
 $mw=$route->gatherMiddleware();if(!in_array('auth:sanctum',$mw,true)||!in_array('route.permission',$mw,true))throw new RuntimeException('API_AUTHORIZATION_BINDING_REQUIRED');$found=true;}
 if(!$found)throw new RuntimeException('SHIPMENT_API_ROUTE_REQUIRED');}
$out['policy_schema_and_api_binding']='PASS';
}
$db->rollBack();echo json_encode($out,JSON_THROW_ON_ERROR);
}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw $e;}
}catch(Throwable$e){fwrite(STDERR,preg_match('/^[A-Z_]+$/D',$e->getMessage())?$e->getMessage():"PRIVATE_BACKEND_CHECK_FAILED");exit(78);}
"""

PHP_RUNTIME = r"""<?php
ini_set('display_errors','0');require $argv[1].'/ops/sulb-rc/release-site-runtime.php';
try{
$pool='/etc/php/8.5/fpm/pool.d/api.sulb.mgye.tech.conf';$sections=parse_ini_file($pool,true,INI_SCANNER_RAW);$site=posix_getpwnam('mgye-api-sulb');$socket=null;
foreach($sections as$v)if(is_array($v)&&isset($v['listen'])){if($socket!==null||($v['user']??'')!=='mgye-api-sulb')throw new RuntimeException('SITE_POOL_IDENTITY_REQUIRED');$socket=$v['listen'];}
foreach(['/home/mgye-api-sulb','/home/mgye-api-sulb/htdocs','/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech','/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech/public']as$d)if(file_exists($d.'/.user.ini')||is_link($d.'/.user.ini'))throw new RuntimeException('DIRECTORY_PHP_OVERRIDE_REVIEW_REQUIRED');
if(!is_string($socket)||!preg_match('#^(?:(?:/run|/var/run)/(?:php|php-fpm)/[A-Za-z0-9_.-]+\.sock|127\.0\.0\.1:[1-9][0-9]{0,4})$#D',$socket))throw new RuntimeException('SITE_LISTENER_REQUIRED');
$facts=releaseSiteFcgi($socket,$argv[2]);if(($facts['uid']??null)!==$site['uid']||($facts['opcache_status_proven']??false)!==true)throw new RuntimeException('SITE_RUNTIME_IDENTITY_REQUIRED');
$wait=releaseSiteCachePolicy($facts);if(($argv[3]??'0')==='1'&&($facts['shipment_binding']??false)!==true)throw new RuntimeException('FPM_SHIPMENT_BINDING_REQUIRED');echo json_encode(['wait'=>$wait,'sapi'=>$facts['sapi']]);
}catch(Throwable$e){fwrite(STDERR,preg_match('/^[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'PRIVATE_SITE_RUNTIME_FAILURE');exit(78);}
"""
PROBE = r"""<?php
ini_set('display_errors','0');header('Content-Type: application/json');
$s=function_exists('opcache_get_status')?opcache_get_status(false):false;
$binding=false;
if(VERIFY_BINDING){require '/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech/vendor/autoload.php';
 $binding=class_exists(App\Services\ShipmentMutationPolicy::class)
 &&(new ReflectionMethod(App\Services\ShipmentService::class,'save'))->getNumberOfParameters()===7
 &&method_exists(App\Services\FinancialAccountService::class,'documentRate')
 &&class_exists(App\Services\Accounting\LegacyInvoiceHeaderCost::class)
 &&(new ReflectionMethod(App\Services\EnterpriseInvoiceService::class,'shipmentLines'))->getNumberOfParameters()===8
 &&method_exists(App\Http\Controllers\Api\ExpenseController::class,'shipmentReference');}
echo json_encode(['shipment_binding'=>$binding,'uid'=>posix_geteuid(),'sapi'=>PHP_SAPI,'php_major'=>PHP_MAJOR_VERSION,'php_minor'=>PHP_MINOR_VERSION,
'opcache_enabled'=>is_array($s)&&($s['opcache_enabled']??false),'opcache_status_proven'=>is_array($s)||!filter_var(ini_get('opcache.enable'),FILTER_VALIDATE_BOOL),
'validate_timestamps'=>filter_var(ini_get('opcache.validate_timestamps'),FILTER_VALIDATE_BOOL),'revalidate_freq'=>(int)ini_get('opcache.revalidate_freq'),
'file_update_protection'=>(int)ini_get('opcache.file_update_protection'),'max_site_cached_timestamp'=>0,
'preload_configured'=>trim((string)ini_get('opcache.preload'))!=='','file_cache_configured'=>trim((string)ini_get('opcache.file_cache'))!=='']);
"""


class Deploy:
    def __init__(self, repo, work):
        self.repo, self.work = Path(repo), Path(work)
        self.source = self.work / 'source'
        self.candidate = FRONT.parent.parent / ('.sulb-shipment-' + self.work.name)
        self.previous = FRONT.parent.parent / '.sulb-code-backups' / self.work.name
        self.stage = 'PREFLIGHT'
        self.patch_started = self.front_saved = self.front_new = self.down = False
        self.journal_since = str(int(time.time()))
        self.log_offsets = {}
        self.maintenance_hash = None
        self.uid = pwd.getpwnam('mgye-sulb').pw_uid
        self.api_uid = pwd.getpwnam('mgye-api-sulb').pw_uid
        self.api_gid = pwd.getpwnam('mgye-api-sulb').pw_gid
        self.secret = uuid.uuid4().hex
        self.log = (self.work / 'operations-private.log').open('ab', buffering=0)
        self.php = shutil.which('php8.5')
        require(self.php, 'PHP_85_REQUIRED')

    def run(self, args, cwd=None, output=False, user=None):
        env = os.environ.copy()
        for k in ('NODE_OPTIONS','SULB_QA_UOM','NEXT_PUBLIC_API_URL','PHP_INI_SCAN_DIR','PHPRC'):
            env.pop(k, None)
        env['PATH'] = str(NODE) + ':/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'
        if user:
            env['HOME'] = pwd.getpwnam(user).pw_dir
            args = ['runuser','-u',user,'--','/usr/bin/env','PATH='+env['PATH'],'HOME='+env['HOME']] + list(args)
        log_offset=self.log.tell()
        result = subprocess.run(list(map(str,args)), cwd=cwd, env=env,
                                stdout=subprocess.PIPE if output else self.log, stderr=self.log)
        if result.returncode != 0:
            if any(str(x) in (str(self.work/'check.php'),str(self.work/'runtime.php')) for x in args):
                with (self.work/'operations-private.log').open('rb')as f:
                    f.seek(log_offset);tail=f.read(16384).decode(errors='replace').strip()
                if re.fullmatch(r'[A-Z][A-Z0-9_]{4,127}',tail):raise RuntimeError(tail)
            raise RuntimeError('COMMAND_FAILED:' + Path(str(args[0])).name)
        return result.stdout.decode().strip() if output else None

    def check(self, root, mode):
        return json.loads(self.run([self.php,self.work/'check.php',root,mode,json.dumps([name.removeprefix('app/').removesuffix('.php') for name in PATCH])], output=True))

    def http(self, url, expected, bypass=False, json_required=False):
        args=['curl','--silent','--show-error','--fail-with-body','--max-time','30',
              '--resolve','sulb.mgye.tech:443:127.0.0.1','--resolve','api.sulb.mgye.tech:443:127.0.0.1',
              '--output',str(self.work/'http-private.body'),'--write-out','%{http_code}']
        if bypass:
            args += ['--cookie',str(self.work/'cookie-private.txt')]
        if expected>=400:args.remove('--fail-with-body')
        code=self.run(args+[url],output=True)
        require(code==str(expected),'HTTP_READINESS_FAILED')
        if expected==401 or json_required:
            require(isinstance(json.loads((self.work/'http-private.body').read_text()),dict),'API_JSON_AUTH_RESPONSE_REQUIRED')

    def backend_hashes(self, root):
        return {name:digest(root/name) if (root/name).is_file() else None for name in PATCH}

    def preflight(self):
        require(os.geteuid()==0,'ROOT_REQUIRED')
        for root in (BACK, FRONT):
            require(root.is_dir() and not root.is_symlink() and root.resolve()==root,'CANONICAL_DOMAIN_DIRECTORY_REQUIRED')
        for parent in (self.repo, BACK.parent, FRONT.parent):
            s=parent.stat();require(s.st_uid in (0,self.uid,self.api_uid) and not s.st_mode&0o002,'UNTRUSTED_DIRECTORY')
        require(not Path('/run/sulb-release.fence').exists() and not Path('/run/sulb-release.fence').is_symlink(),'EXISTING_WRITE_FENCE_STOP')
        require(not (BACK/'storage/framework/down').exists(),'EXISTING_MAINTENANCE_STOP')
        require(self.run(['systemctl','is-active',UNIT],output=True)=='active','FRONTEND_NOT_ACTIVE')
        require(self.run(['systemctl','show',UNIT,'-p','User','--value'],output=True)=='mgye-sulb','SERVICE_USER_MISMATCH')
        require(self.run(['systemctl','show',UNIT,'-p','WorkingDirectory','--value'],output=True)==str(FRONT),'SERVICE_DIRECTORY_MISMATCH')
        start=self.run(['systemctl','show',UNIT,'-p','ExecStart','--value'],output=True)
        require(('npm' in start or 'next' in start) and 'deal.mgye' not in start,'SERVICE_COMMAND_REVIEW_REQUIRED')
        self.run(['systemctl','is-active','php8.5-fpm.service'])  # read only
        require(NODE.joinpath('node').is_file() and NODE.joinpath('npm').exists(),'APPROVED_NODE_REQUIRED')
        require(self.run([self.php,'-r','echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;'],output=True)=='8.5','PHP_VERSION_REQUIRED')
        processes=self.run(['ps','-eo','args'],output=True)
        require(not any(re.search(r'(?:bash|php[0-9.]*) .*?(?:deploy-reviewed-release\.sh|clean-switch\.php|production-upgrade\.php)',line) for line in processes.splitlines()),'EXISTING_DEPLOYMENT_PROCESS_STOP')
        trusted_file(BACK/'.env',(0,self.api_uid))
        self.source.mkdir()
        archive=self.work/'source.tar'
        with archive.open('wb')as f:
            r=subprocess.run(['git','-C',str(self.repo),'archive',APP,'backend','frontend','ops/sulb-rc/release-site-runtime.php'],stdout=f,stderr=self.log)
        require(r.returncode==0,'PINNED_SOURCE_EXPORT_FAILED')
        self.run(['tar','-xf',archive,'-C',self.source])
        self.run(['git','-C',str(self.repo),'merge-base','--is-ancestor',BASE,APP])
        for name in PATCH:
            live=BACK/name
            baseline=subprocess.run(['git','-C',str(self.repo),'show',BASE+':backend/'+name],stdout=subprocess.PIPE,stderr=self.log)
            if baseline.returncode==0:
                trusted_file(live,(0,self.api_uid))
                require(digest(live) in (hashlib.sha256(baseline.stdout).hexdigest(),digest(self.source/'backend'/name)), 'BACKEND_SOURCE_DRIFT:'+name)
            else:
                require(name=='app/Services/Accounting/LegacyInvoiceHeaderCost.php','UNKNOWN_NEW_BACKEND_PATH')
                if live.exists():
                    trusted_file(live,(0,self.api_uid));require(digest(live)==digest(self.source/'backend'/name),'NEW_POLICY_COLLISION')
            require(not live.is_symlink(),'BACKEND_PATCH_SYMLINK')
        for name in ('composer.json','composer.lock'):
            require(digest(BACK/name)==digest(self.source/'backend'/name),'BACKEND_DEPENDENCY_DRIFT')
        # Route/bootstrap changes are not part of the feature; require their approved compatibility.
        for tree in ('routes','bootstrap','config'):
            for src in (self.source/'backend'/tree).rglob('*'):
                if src.is_file() and 'cache' not in src.relative_to(self.source/'backend').parts:
                    require((BACK/src.relative_to(self.source/'backend')).is_file() and digest(src)==digest(BACK/src.relative_to(self.source/'backend')), 'BACKEND_COMPATIBILITY_DRIFT')
        for name in PATCH:self.run([self.php,'-l',self.source/'backend'/name])
        self.work.joinpath('check.php').write_text(PHP_CHECK)
        self.work.joinpath('runtime.php').write_text(PHP_RUNTIME)
        self.baseline=self.check(BACK,'baseline')
        self.http('https://api.sulb.mgye.tech/up',200)
        self.http('https://api.sulb.mgye.tech/api/plans',200,json_required=True)
        self.http('https://sulb.mgye.tech/',200)
        self.cache_wait=self.runtime()

    def runtime(self):
        probe=self.work/'runtime-probe.php';probe.write_text(PROBE.replace('VERIFY_BINDING','true' if self.patch_started else 'false'))
        os.chown(self.work,0,self.api_gid);os.chmod(self.work,0o710)
        os.chown(probe,0,self.api_gid);os.chmod(probe,0o640)
        try:
            value=json.loads(self.run([self.php,self.work/'runtime.php',self.source,probe,'1' if self.patch_started else '0'],output=True))
            return value['wait']
        finally:
            probe.unlink();os.chmod(self.work,0o700)

    def prepare(self):
        self.stage='BUILD_CANDIDATES'
        print('shipment_stage='+self.stage,flush=True)
        require(shutil.disk_usage(FRONT.parent).free>=4*1024**3,'FRONTEND_FREE_SPACE_REQUIRED')
        self.candidate.mkdir(mode=0o700)
        # Preserve non-code assets and settings, then overlay the exact approved Git tree.
        self.run(['rsync','-a','--exclude=.git','--exclude=node_modules','--exclude=.next*',str(FRONT)+'/',str(self.candidate)+'/'])
        self.run(['rsync','-a',str(self.source/'frontend')+'/',str(self.candidate)+'/'])
        for file in self.candidate.glob('.env*'):
            file.unlink()  # environment is recopied exclusively from verified live files
        self.env_hashes={}
        for file in FRONT.glob('.env*'):
            if file.name.endswith(('.example','.sample')):continue
            self.env_hashes[file.name]=safe_env(file,self.uid)
            shutil.copy2(file,self.candidate/file.name)
        require('.env.production' in self.env_hashes or '.env.local' in self.env_hashes,'PRODUCTION_FRONTEND_ENV_REQUIRED')
        self.run(['chown','-R','mgye-sulb:mgye-sulb',self.candidate])
        for name in self.env_hashes:os.chmod(self.candidate/name,0o600)
        self.run([NODE/'npm','ci','--no-audit','--no-fund'],cwd=self.candidate,user='mgye-sulb')
        self.run([NODE/'npm','run','build'],cwd=self.candidate,user='mgye-sulb')
        require((self.candidate/'.next/BUILD_ID').is_file(),'FRONTEND_BUILD_REQUIRED')
        strings=''.join(f.read_text(encoding='utf-8',errors='replace') for f in (self.candidate/'.next/static').rglob('*.js'))
        for label in ('إضافة سيارة','إضافة سائق','تعديل الشحنة','حذف الشحنة'):
            require(label in strings,'COMPILED_ACTION_MISSING')
        require('https://api.sulb.mgye.tech' in strings,'COMPILED_PRODUCTION_API_REQUIRED')
        self.previous.parent.mkdir(mode=0o700,exist_ok=True)
        require(not self.previous.parent.is_symlink() and self.previous.parent.stat().st_uid==0,'PRIVATE_BACKUP_PARENT_REQUIRED')
        os.chmod(self.previous.parent,0o700);self.previous.mkdir(mode=0o700)
        saved=self.previous/'backend-files';saved.mkdir(mode=0o700)
        self.old_hashes=self.backend_hashes(BACK)
        for name in PATCH:
            if self.old_hashes[name] is not None:
                out=saved/name;out.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(BACK/name,out)
        # Read-only boot of candidate with the existing dependencies, configuration and storage.
        cand=self.source/'backend'
        for name in ('vendor','storage'):
            if (cand/name).exists():shutil.rmtree(cand/name)
            (cand/name).symlink_to(BACK/name,target_is_directory=True)
        for file in (BACK/'bootstrap/cache').glob('*.php'):
            shutil.copy2(file,cand/'bootstrap/cache'/file.name)
        shutil.copy2(BACK/'.env',cand/'.env');os.chmod(cand/'.env',0o600)
        value=self.check(cand,'candidate')
        require(value['schema_sha256']==self.baseline['schema_sha256'] and value['migration_history_sha256']==self.baseline['migration_history_sha256'],'PREPARATION_SCHEMA_DRIFT')

    def patch(self, restore=False):
        source=self.previous/'backend-files' if restore else self.source/'backend'
        for name in PATCH:
            dest=BACK/name
            if restore and self.old_hashes[name] is None:
                if dest.exists():dest.unlink()
                continue
            tmp=dest.with_name(dest.name+'.sulb-'+self.work.name)
            require(not tmp.exists() and not tmp.is_symlink(),'PATCH_TEMP_COLLISION')
            shutil.copy2(source/name,tmp)
            os.chown(tmp,0,self.api_gid);os.chmod(tmp,0o644)
            os.utime(tmp,None);os.replace(tmp,dest)

    def steps(self, name):
        self.stage=name.upper()
        print('shipment_stage='+self.stage,flush=True)
        self.work.joinpath('stage.json').write_text(json.dumps({'stage':self.stage,'commit':APP,'previous_code':str(self.previous)})+'\n')
        if name=='maintenance':
            require(self.backend_hashes(BACK)==self.old_hashes,'BACKEND_CHANGED_DURING_BUILD')
            for key,value in self.env_hashes.items():require(digest(FRONT/key)==value,'ENV_CHANGED_DURING_BUILD')
            require(not (BACK/'storage/framework/down').exists() and not Path('/run/sulb-release.fence').exists(),'CONCURRENT_MAINTENANCE_STOP')
            self.journal_since=str(int(time.time()))
            self.log_offsets={str(p):p.stat().st_size for p in (BACK/'storage/logs').glob('*.log') if p.is_file()}
            try:
                self.run([self.php,'artisan','down','--retry=60','--secret='+self.secret],cwd=BACK,user='mgye-api-sulb')
            finally:
                self.down=(BACK/'storage/framework/down').is_file()
            require(self.down,'MAINTENANCE_ACQUISITION_FAILED')
            self.maintenance_hash=digest(BACK/'storage/framework/down')
            # Only a private random bypass cookie permits the pre-release GET checks.
            self.run(['curl','--silent','--show-error','--fail','--max-time','30','--resolve','api.sulb.mgye.tech:443:127.0.0.1','--cookie-jar',self.work/'cookie-private.txt','--output','/dev/null','https://api.sulb.mgye.tech/'+self.secret])
            self.run(['systemctl','stop',UNIT])
            time.sleep(2)  # ensure replacement timestamps differ even on second-granularity caches
        elif name=='backend':
            self.patch_started=True;self.patch();time.sleep(self.cache_wait)
            require(self.backend_hashes(BACK)==self.backend_hashes(self.source/'backend'),'BACKEND_CONTENT_MISMATCH')
        elif name=='frontend':
            FRONT.rename(self.previous/'frontend');self.front_saved=True
            self.candidate.rename(FRONT);self.front_new=True
            self.run(['systemctl','start',UNIT])
        elif name=='readiness':
            self.ready()
        elif name=='release':
            require(not Path('/run/sulb-release.fence').exists() and not Path('/run/sulb-release.fence').is_symlink(),'CONCURRENT_FENCE_STOP')
            self.own_maintenance()
            require(self.backend_hashes(BACK)==self.backend_hashes(self.source/'backend'),'PRE_RELEASE_CODE_DRIFT')
            try:
                self.run([self.php,'artisan','up'],cwd=BACK,user='mgye-api-sulb')
            finally:
                self.down=(BACK/'storage/framework/down').is_file()
        elif name=='public_http':
            self.http('https://api.sulb.mgye.tech/up',200)
            self.http('https://api.sulb.mgye.tech/api/plans',200,json_required=True)
            self.http('https://sulb.mgye.tech/',200)

    def ready(self):
        require(self.run(['systemctl','is-active',UNIT],output=True)=='active','FRONTEND_SERVICE_NOT_READY')
        value=self.check(BACK,'live')
        require(value['schema_sha256']==self.baseline['schema_sha256'] and value['migration_history_sha256']==self.baseline['migration_history_sha256'],'DATABASE_SCHEMA_OR_MIGRATION_DRIFT')
        self.runtime()
        for attempt in range(15):
            try:
                self.http('https://api.sulb.mgye.tech/up',200,bypass=True)
                self.http('https://sulb.mgye.tech/',200)
                self.http('https://api.sulb.mgye.tech/api/plans',200,bypass=True,json_required=True)
                self.http('https://api.sulb.mgye.tech/api/shipments',401,bypass=True)
                journal=self.run(['journalctl','-u',UNIT,'--since','@'+self.journal_since,'--no-pager','-o','cat'],output=True)
                require(not re.search(r'(?i)fatal|uncaught|unhandled|error:',journal),'FRONTEND_RUNTIME_ERROR')
                for p in (BACK/'storage/logs').glob('*.log'):
                    if not p.is_file():continue
                    with p.open('rb')as f:
                        offset=self.log_offsets.get(str(p),0);require(p.stat().st_size>=offset,'RUNTIME_LOG_ROTATED_REVIEW_REQUIRED');f.seek(offset);new=f.read(2*1024*1024+1)
                    require(len(new)<=2*1024*1024,'RUNTIME_LOG_REVIEW_REQUIRED')
                    require(not re.search(rb'\.(?:ERROR|CRITICAL|ALERT|EMERGENCY):',new),'BACKEND_RUNTIME_ERROR')
                self.live_invoice_count=value['invoice_relationships_checked']
                return
            except RuntimeError:
                if attempt==14:raise
                time.sleep(2)

    def own_maintenance(self):
        marker=BACK/'storage/framework/down'
        require(marker.is_file() and not marker.is_symlink() and self.maintenance_hash is not None and digest(marker)==self.maintenance_hash,'MAINTENANCE_OWNERSHIP_CHANGED_STOP')

    def rollback(self):
        if not (BACK/'storage/framework/down').is_file():
            self.run([self.php,'artisan','down','--retry=60','--secret='+self.secret],cwd=BACK,user='mgye-api-sulb')
            self.maintenance_hash=digest(BACK/'storage/framework/down')
        self.down=(BACK/'storage/framework/down').is_file()
        require(self.down,'ROLLBACK_MAINTENANCE_REQUIRED')
        self.own_maintenance()
        self.run(['systemctl','stop',UNIT])
        if self.front_new:
            FRONT.rename(self.previous/'failed-frontend');self.front_new=False
        if self.front_saved:
            (self.previous/'frontend').rename(FRONT);self.front_saved=False
        if self.patch_started:self.patch(restore=True)
        time.sleep(self.cache_wait)
        require(self.backend_hashes(BACK)==self.old_hashes,'ROLLBACK_BACKEND_CONTENT_FAILED')
        self.run(['systemctl','start',UNIT])
        # Do not run new-policy checks on restored old code.
        self.http('https://api.sulb.mgye.tech/up',200,bypass=True)
        self.http('https://sulb.mgye.tech/',200)
        self.own_maintenance()
        self.run([self.php,'artisan','up'],cwd=BACK,user='mgye-api-sulb');self.down=False
        self.http('https://api.sulb.mgye.tech/up',200)

    def execute(self):
        print('shipment_stage=PREFLIGHT',flush=True)
        self.preflight();self.prepare()
        try:activate(self.steps)
        except BaseException:
            if self.down or self.patch_started:
                try:self.rollback();print('code_rollback=PASS')
                except BaseException:
                    print('code_rollback=BLOCKED maintenance='+('RETAINED' if (BACK/'storage/framework/down').exists() else 'UNCONFIRMED'))
                    raise
            raise
        receipt={'commit':APP,'backend':'PASS','frontend':'PASS','frontend_http':200,'api_http':200,
                 'database_check':'READ_ONLY_SCHEMA_AND_POLICY_PASS','migrations_executed':0,
                 'quick_add_and_mutation_actions':'COMPILED_VERIFIED','maintenance':'OFF',
                 'previous_code':str(self.previous),'invoice_guard':'TESTED_AND_LIVE_BINDING_VERIFIED',
                 'live_invoice_relationships_readonly_checked':self.live_invoice_count}
        self.work.joinpath('result.json').write_text(json.dumps(receipt,indent=2)+'\n')
        print(json.dumps(receipt))
        print('backend_deploy=PASS frontend_deploy=PASS frontend_http=200 api_http=200')
        print('database_schema=UNCHANGED migrations_executed=0 compiled_quick_add=VERIFIED compiled_shipment_actions=VERIFIED')
        print('maintenance=OFF shipment_deploy=PASS')


def main():
    global APP
    require(len(sys.argv)==3 and re.fullmatch(r'[0-9a-f]{40}',sys.argv[2]) is not None,'EXPLICIT_APPROVED_APPLICATION_SHA_REQUIRED')
    APP=sys.argv[2]
    require(os.name=='posix' and pwd is not None,'LINUX_REQUIRED')
    require(os.geteuid()==0,'ROOT_REQUIRED')
    import fcntl
    lock=open('/run/sulb-shipment-code-deploy.lock','a')
    fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
    os.umask(0o077)
    work=Path('/home/mgye-api-sulb')/('sulb-shipment-code-'+uuid.uuid4().hex[:16]);work.mkdir(mode=0o700)
    deploy=None
    def interrupted(signum,frame):raise RuntimeError('INTERRUPTED')
    signal.signal(signal.SIGTERM,interrupted)
    try:
        deploy=Deploy(sys.argv[1],work)
        deploy.execute()
    except BaseException as e:
        reason=str(e) if isinstance(e,RuntimeError) else type(e).__name__
        print('shipment_deploy=BLOCKED stage='+(deploy.stage if deploy else 'PREFLIGHT')+' reason='+reason)
        print('private_evidence='+str(work));return 78
    return 0


if __name__=='__main__':
    try:
        sys.exit(main())
    except (RuntimeError, OSError) as error:
        reason=str(error) if isinstance(error,RuntimeError) else type(error).__name__
        print('shipment_deploy=BLOCKED stage=PREFLIGHT reason='+reason)
        sys.exit(78)
