#!/usr/bin/env python3
"""Explicitly approved code-only shipment/invoice rollout. No SQL mutations or migration entry points."""
import hashlib
import base64
import hmac
from urllib.parse import unquote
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

RECOVERY_APP = 'd66c9a8082408ca6b138b5cd793b2ac5a7767476'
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


def code_identity(info):
    return tuple(getattr(info,key) for key in ('st_dev','st_ino','st_uid','st_gid','st_nlink','st_size','st_mode','st_mtime_ns','st_ctime_ns'))


def qualified_code_snapshot(path, root, owners, hashes, missing=False):
    """Inspect only allowlisted PHP code; no permission or content changes."""
    no_symlink_chain(path,root)
    if not path.exists() and not path.is_symlink():
        require(missing,'BACKEND_FILE_MISSING:'+str(path))
        return {'path':str(path),'exists':False,'sha256':None}
    before=path.lstat()
    require(stat.S_ISREG(before.st_mode) and before.st_nlink==1 and before.st_uid in owners,'BACKEND_FILE_IDENTITY_REQUIRED:'+str(path))
    mode=stat.S_IMODE(before.st_mode);normalized=mode&~0o022
    require(normalized in (0o400,0o440,0o444,0o600,0o640,0o644),'BACKEND_FILE_MODE_NOT_REPAIRABLE:'+str(path))
    require(before.st_size<=4*1024*1024,'BACKEND_CODE_SIZE_REQUIRED:'+str(path))
    fd=os.open(path,os.O_RDONLY|getattr(os,'O_NOFOLLOW',0)|getattr(os,'O_NONBLOCK',0))
    with os.fdopen(fd,'rb')as file:
        opened=os.fstat(file.fileno());require(code_identity(opened)==code_identity(before),'BACKEND_FILE_CHANGED_DURING_INSPECTION:'+str(path))
        sha=hashlib.sha256(file.read()).hexdigest()
        require(code_identity(os.fstat(file.fileno()))==code_identity(before) and code_identity(path.lstat())==code_identity(before),'BACKEND_FILE_CHANGED_DURING_INSPECTION:'+str(path))
    require(sha in hashes,'BACKEND_FILE_HASH_NOT_APPROVED:'+str(path))
    return {'path':str(path),'exists':True,'sha256':sha,'uid':before.st_uid,'gid':before.st_gid,'mode':mode,'normalized_mode':normalized,'links':before.st_nlink,'identity':list(code_identity(before))}


def restrict_qualified_code(row, root, owners):
    """Remove only group/other write bits through a checked descriptor; never chown."""
    path=Path(row['path']);no_symlink_chain(path,root)
    fd=os.open(path,os.O_RDONLY|getattr(os,'O_NOFOLLOW',0)|getattr(os,'O_NONBLOCK',0))
    with os.fdopen(fd,'rb')as file:
        before=os.fstat(file.fileno())
        require(list(code_identity(before))==row['identity'] and code_identity(path.lstat())==code_identity(before),'BACKEND_FILE_CHANGED_BEFORE_PERMISSION_REPAIR:'+str(path))
        require(hashlib.sha256(file.read()).hexdigest()==row['sha256'],'BACKEND_CODE_CHANGED_BEFORE_PERMISSION_REPAIR:'+str(path))
        require(row['normalized_mode']==stat.S_IMODE(before.st_mode)&~0o022,'BACKEND_PERMISSION_PLAN_INVALID')
        if row['mode']!=row['normalized_mode']:os.fchmod(file.fileno(),row['normalized_mode'])
        after=os.fstat(file.fileno());file.seek(0)
        require(stat.S_IMODE(after.st_mode)==row['normalized_mode'] and after.st_uid==before.st_uid and after.st_gid==before.st_gid and after.st_nlink==1 and after.st_mtime_ns==before.st_mtime_ns and code_identity(path.lstat())==code_identity(after) and hashlib.sha256(file.read()).hexdigest()==row['sha256'],'BACKEND_PERMISSION_REPAIR_VERIFICATION_FAILED:'+str(path))
    trusted_file(path,owners)  # The original guard is still mandatory.


def protected_code_copy(row, root, dest):
    path=Path(row['path']);no_symlink_chain(path,root)
    require(list(code_identity(path.lstat()))==row['identity'],'BACKEND_EVIDENCE_CHANGED_BEFORE_COPY:'+str(path))
    data=path.read_bytes()
    require(hashlib.sha256(data).hexdigest()==row['sha256'] and list(code_identity(path.lstat()))==row['identity'],'BACKEND_EVIDENCE_CHANGED_BEFORE_COPY:'+str(path))
    dest.parent.mkdir(parents=True,exist_ok=True,mode=0o700)
    with dest.open('xb')as file:
        file.write(data);file.flush();os.fsync(file.fileno())
    os.chmod(dest,0o600)
    trusted_file(dest,(0,))
    require(digest(dest)==row['sha256'] and list(code_identity(path.lstat()))==row['identity'],'BACKEND_EVIDENCE_COPY_FAILED:'+str(path))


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


def no_symlink_chain(file, root):
    require(file.is_relative_to(root) and root.resolve()==root and not root.is_symlink(),'CANONICAL_CODE_ROOT_REQUIRED')
    parent=file.parent
    while parent!=root:
        require(not parent.is_symlink(),'CODE_PARENT_SYMLINK_STOP')
        parent=parent.parent


def trusted_attempt(path):
    require(re.fullmatch(r'/home/mgye-api-sulb/sulb-shipment-code-[a-f0-9]{16}',str(path)) is not None,'STOPPED_ATTEMPT_PATH_REQUIRED')
    require(path.is_dir() and not path.is_symlink() and path.resolve()==path,'CANONICAL_STOPPED_ATTEMPT_REQUIRED')
    info=path.stat();require(info.st_uid==0 and not info.st_mode&0o022,'PRIVATE_STOPPED_ATTEMPT_REQUIRED')


def read_json(path, owners=(0,)):
    trusted_file(path,owners)
    require(path.stat().st_size<=1024*1024,'PRIVATE_JSON_SIZE_REQUIRED')
    return json.loads(path.read_text())


def cookie_matches(cookie_file, secret):
    trusted_file(cookie_file,(0,))
    require(cookie_file.stat().st_size<=32768,'STOPPED_COOKIE_SIZE_REQUIRED')
    for line in cookie_file.read_text().splitlines():
        parts=line.removeprefix('#HttpOnly_').split('\t')
        if len(parts)!=7 or parts[0].lstrip('.')!='api.sulb.mgye.tech' or parts[5]!='laravel_maintenance':continue
        try:
            data=json.loads(base64.b64decode(unquote(parts[6]),validate=True))
            stamp=data['expires_at'];mac=data['mac']
            if isinstance(stamp,int) and isinstance(mac,str) and hmac.compare_digest(hmac.new(secret.encode(),str(stamp).encode(),hashlib.sha256).hexdigest(),mac):return True
        except (ValueError,KeyError,TypeError):pass
    return False  # Historical MAC proves ownership only; fresh cookies come from Laravel.


def source_blob(path):
    data=path.read_bytes()
    return hashlib.sha1(b'blob '+str(len(data)).encode()+b'\0'+data).hexdigest()


def frontend_matches(root, manifest, owners):
    if not root.is_dir() or root.is_symlink() or root.resolve()!=root:return False
    for name,sha in manifest.items():
        file=root/name
        if not file.is_file() or file.is_symlink():return False
        info=file.stat()
        if info.st_uid not in owners or info.st_nlink!=1 or source_blob(file)!=sha:return False
        parent=file.parent
        while parent!=root:
            if parent.is_symlink():return False
            parent=parent.parent
    return True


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
$wait=releaseSiteCachePolicy($facts);if(($facts['nonce']??null)!==($argv[4]??null))throw new RuntimeException('FPM_PROBE_NONCE_REQUIRED');foreach($facts['binding_checks']??[]as$name=>$ok)if($ok!==true)throw new RuntimeException('FPM_BINDING_'.strtoupper($name).'_REQUIRED');if(($facts['shipment_binding']??false)!==true)throw new RuntimeException('FPM_SHIPMENT_BINDING_REQUIRED');echo json_encode(['wait'=>$wait,'sapi'=>$facts['sapi'],'binding_checks'=>$facts['binding_checks'],'nonce_verified'=>true]);
}catch(Throwable$e){fwrite(STDERR,preg_match('/^[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'PRIVATE_SITE_RUNTIME_FAILURE');exit(78);}
"""
PROBE = r"""<?php
ini_set('display_errors','0');header('Content-Type: application/json');
$s=function_exists('opcache_get_status')?opcache_get_status(true):false;$max=0;
$root='/home/mgye-api-sulb/htdocs/api.sulb.mgye.tech';
if(is_array($s))foreach($s['scripts']??[]as$path=>$entry)if(str_starts_with($path,$root.'/'))$max=max($max,(int)($entry['timestamp']??0));
$checks=[];$expected=EXPECTED_FILES;$checks['files']=true;
foreach($expected as$name=>$sha){$file=$root.'/'.$name;if($sha===null){if(file_exists($file)||is_link($file))$checks['files']=false;}elseif(!is_file($file)||is_link($file)||!hash_equals($sha,hash_file('sha256',$file)))$checks['files']=false;}
if(VERIFY_BINDING){require $root.'/vendor/autoload.php';
 $checks['shipment_save']=class_exists(App\Services\ShipmentService::class)&&(new ReflectionMethod(App\Services\ShipmentService::class,'save'))->getNumberOfParameters()===6;
 $checks['money_rate']=method_exists(App\Services\FinancialAccountService::class,'documentRate');
 $checks['legacy_allocator']=class_exists(App\Services\Accounting\LegacyInvoiceHeaderCost::class);
 $checks['invoice_lines']=class_exists(App\Services\EnterpriseInvoiceService::class)&&(new ReflectionMethod(App\Services\EnterpriseInvoiceService::class,'shipmentLines'))->getNumberOfParameters()===8;
 $checks['expense_guard']=method_exists(App\Http\Controllers\Api\ExpenseController::class,'shipmentReference');
 foreach($expected as$name=>$sha)if($sha!==null&&str_starts_with($name,'app/')){$class='App\\'.str_replace('/','\\',substr($name,4,-4));if(!class_exists($class)||realpath((new ReflectionClass($class))->getFileName())!==realpath($root.'/'.$name))$checks['files']=false;}
}
echo json_encode(['nonce'=>PROBE_NONCE,'binding_checks'=>$checks,'shipment_binding'=>!in_array(false,$checks,true),'uid'=>posix_geteuid(),'sapi'=>PHP_SAPI,'php_major'=>PHP_MAJOR_VERSION,'php_minor'=>PHP_MINOR_VERSION,
'opcache_enabled'=>is_array($s)&&($s['opcache_enabled']??false),'opcache_status_proven'=>is_array($s)||!filter_var(ini_get('opcache.enable'),FILTER_VALIDATE_BOOL),
'validate_timestamps'=>filter_var(ini_get('opcache.validate_timestamps'),FILTER_VALIDATE_BOOL),'revalidate_freq'=>(int)ini_get('opcache.revalidate_freq'),
'file_update_protection'=>(int)ini_get('opcache.file_update_protection'),'max_site_cached_timestamp'=>$max,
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
        self.recovery = None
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
            if Path(str(args[0])).name=='curl' and output and re.fullmatch(rb'[0-9]{3}',result.stdout or b''):
                raise RuntimeError('HTTP_STATUS_'+result.stdout.decode())
            if output:
                try:reason=json.loads(result.stdout).get('reason','')
                except (ValueError,AttributeError,TypeError):reason=''
                if isinstance(reason,str) and re.fullmatch(r'[A-Z][A-Z0-9_]{4,127}',reason):raise RuntimeError(reason)
            if any(str(x) in (str(self.work/'check.php'),str(self.work/'runtime.php')) for x in args):
                with (self.work/'operations-private.log').open('rb')as f:
                    f.seek(log_offset);tail=f.read(16384).decode(errors='replace').strip()
                if re.fullmatch(r'[A-Z][A-Z0-9_]{4,127}',tail):raise RuntimeError(tail)
            raise RuntimeError('COMMAND_FAILED:' + Path(str(args[0])).name)
        return result.stdout.decode().strip() if output else None

    def check(self, root, mode):
        return json.loads(self.run([self.php,self.work/'check.php',root,mode,json.dumps([name.removeprefix('app/').removesuffix('.php') for name in PATCH if name.startswith('app/')])], output=True))

    def http(self, url, expected, bypass=False, json_required=False):
        args=['curl','--silent','--show-error','--fail-with-body','--max-time','30',
              '--resolve','sulb.mgye.tech:443:127.0.0.1','--resolve','api.sulb.mgye.tech:443:127.0.0.1',
              '--output',str(self.work/'http-private.body'),'--write-out','%{http_code}']
        if bypass:
            args += ['--cookie',str(self.work/'cookie-private.txt')]
        if expected>=400:args.remove('--fail-with-body')
        try:code=self.run(args+[url],output=True)
        except RuntimeError as error:
            code=str(error) if re.fullmatch(r'HTTP_STATUS_[0-9]{3}',str(error)) else 'TRANSPORT_FAILED'
            raise RuntimeError('HTTP_'+('API' if 'api.sulb.' in url else 'FRONTEND')+'_'+code) from error
        require(code==str(expected),'HTTP_READINESS_FAILED')
        if expected==401 or json_required:
            require(isinstance(json.loads((self.work/'http-private.body').read_text()),dict),'API_JSON_AUTH_RESPONSE_REQUIRED')

    def backend_hashes(self, root):
        return {name:digest(root/name) if (root/name).is_file() else None for name in PATCH}

    def allow_new_backend(self, name):
        return name=='app/Services/Accounting/LegacyInvoiceHeaderCost.php'

    def preflight(self):
        require(os.geteuid()==0,'ROOT_REQUIRED')
        for root in (BACK, FRONT):
            require(root.is_dir() and not root.is_symlink() and root.resolve()==root,'CANONICAL_DOMAIN_DIRECTORY_REQUIRED')
        for parent in (self.repo, BACK.parent, FRONT.parent):
            s=parent.stat();require(s.st_uid in (0,self.uid,self.api_uid) and not s.st_mode&0o002,'UNTRUSTED_DIRECTORY')
        require(not Path('/run/sulb-release.fence').exists() and not Path('/run/sulb-release.fence').is_symlink(),'EXISTING_WRITE_FENCE_STOP')
        if self.recovery:self.admit_stopped()
        else:require(not (BACK/'storage/framework/down').exists(),'EXISTING_MAINTENANCE_STOP')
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
            live=BACK/name;no_symlink_chain(live,BACK)
            baseline=subprocess.run(['git','-C',str(self.repo),'show',BASE+':backend/'+name],stdout=subprocess.PIPE,stderr=self.log)
            if baseline.returncode==0:
                trusted_file(live,(0,self.api_uid))
                require(digest(live) in (hashlib.sha256(baseline.stdout).hexdigest(),digest(self.source/'backend'/name)), 'BACKEND_SOURCE_DRIFT:'+name)
            else:
                require(self.allow_new_backend(name),'UNKNOWN_NEW_BACKEND_PATH')
                if live.exists():
                    trusted_file(live,(0,self.api_uid));require(digest(live)==digest(self.source/'backend'/name),'NEW_POLICY_COLLISION')
            require(not live.is_symlink(),'BACKEND_PATCH_SYMLINK')
        for name in ('composer.json','composer.lock'):
            require(digest(BACK/name)==digest(self.source/'backend'/name),'BACKEND_DEPENDENCY_DRIFT')
        # Route/bootstrap changes are not part of the feature; require their approved compatibility.
        for tree in ('routes','bootstrap','config'):
            for src in (self.source/'backend'/tree).rglob('*'):
                if src.is_file() and 'cache' not in src.relative_to(self.source/'backend').parts and str(src.relative_to(self.source/'backend')).replace(os.sep,'/') not in PATCH:
                    require((BACK/src.relative_to(self.source/'backend')).is_file() and digest(src)==digest(BACK/src.relative_to(self.source/'backend')), 'BACKEND_COMPATIBILITY_DRIFT')
        for name in PATCH:self.run([self.php,'-l',self.source/'backend'/name])
        self.work.joinpath('check.php').write_text(PHP_CHECK)
        self.work.joinpath('runtime.php').write_text(PHP_RUNTIME)
        self.baseline=self.check(BACK,'baseline')
        if not self.recovery:
            self.http('https://api.sulb.mgye.tech/up',200)
            self.http('https://api.sulb.mgye.tech/api/plans',200,json_required=True)
        self.http('https://sulb.mgye.tech/',200)
        self.cache_wait=self.runtime()

    def renew_cookie(self):
        self.own_maintenance()
        for attempt in range(3):
            try:
                code=self.run(['curl','--silent','--show-error','--fail','--max-time','30','--resolve','api.sulb.mgye.tech:443:127.0.0.1','--cookie-jar',self.work/'cookie-private.txt','--output','/dev/null','--write-out','%{http_code}','https://api.sulb.mgye.tech/'+self.secret],output=True)
                require(code=='302' and cookie_matches(self.work/'cookie-private.txt',self.secret),'LIVE_MAINTENANCE_COOKIE_REQUIRED')
                return
            except RuntimeError:
                if attempt==2:raise
                time.sleep(2)

    def failure_diagnostics(self):
        # Only this domain user's logs; never emit lines, tokens or customer data.
        patterns={'upstream_connect_failed':rb'connect\(\) failed','upstream_permission_denied':rb'Permission denied','upstream_closed':rb'upstream prematurely closed','upstream_timeout':rb'upstream timed out','php_fatal':rb'PHP Fatal error|PHP message:.*Fatal','script_not_found':rb'Primary script unknown|Unable to open primary script'}
        facts={}
        for name in ('nginx/error.log','php/error.log'):
            path=Path('/home/mgye-api-sulb/logs')/name
            try:
                trusted_file(path,(0,self.api_uid));require(path.resolve()==path,'DOMAIN_LOG_PATH_REQUIRED')
                with path.open('rb')as f:f.seek(max(0,path.stat().st_size-65536));tail=f.read(65536)
                facts[name]={key:len(re.findall(pattern,tail)) for key,pattern in patterns.items()}
            except (OSError,RuntimeError):facts[name]={'available':False}
        (self.work/'failure-diagnostics-private.json').write_text(json.dumps(facts,indent=2)+'\n')

    def git_content(self, commit, name):
        result=subprocess.run(['git','-C',str(self.repo),'show',commit+':'+name],stdout=subprocess.PIPE,stderr=self.log)
        return result.stdout if result.returncode==0 else None

    def frontend_manifest(self, commit):
        result=self.run(['git','-C',self.repo,'ls-tree','-r',commit,'frontend'],output=True)
        manifest={}
        for line in result.splitlines():
            head,path=line.split('\t',1);mode,kind,sha=head.split();name=path.removeprefix('frontend/')
            if name.startswith(('.env','docs/','tests/')) or name in ('AGENTS.md','README.md'):continue
            require(mode in ('100644','100755') and kind=='blob','UNSUPPORTED_FRONTEND_SOURCE_KIND')
            manifest[name]=sha
        require('package-lock.json' in manifest and 'components/erp/InvoiceMasterPage.tsx' in manifest,'FRONTEND_MANIFEST_REQUIRED')
        return manifest

    def admit_stopped(self):
        old=self.recovery;trusted_attempt(old)
        require(APP==RECOVERY_APP,'PINNED_RECOVERY_APPLICATION_REQUIRED')
        stage=read_json(old/'stage.json')
        previous=FRONT.parent.parent/'.sulb-code-backups'/old.name
        require(stage.get('commit')==APP and stage.get('stage')=='READINESS' and stage.get('previous_code')==str(previous),'STOPPED_STAGE_IDENTITY_REQUIRED')
        require(previous.is_dir() and not previous.is_symlink() and previous.resolve()==previous,'STOPPED_PREVIOUS_DIRECTORY_REQUIRED')
        require(previous.stat().st_uid==0 and not previous.stat().st_mode&0o077,'PRIVATE_PREVIOUS_DIRECTORY_REQUIRED')
        marker=BACK/'storage/framework/down';payload=read_json(marker,(0,self.api_uid))
        secret=payload.get('secret')
        require(isinstance(secret,str) and re.fullmatch(r'[a-f0-9]{32}',secret) is not None and cookie_matches(old/'cookie-private.txt',secret),'STOPPED_MAINTENANCE_OWNERSHIP_REQUIRED')
        self.secret=secret;self.maintenance_hash=digest(marker);self.down=True
        require(not (old/'result.json').exists(),'STOPPED_ATTEMPT_ALREADY_FINISHED')
        # Original evidence must match the approved tool and application; never edit it.
        original=self.git_content(APP,'ops/shipment-code-deploy.py')
        require(original is not None,'ORIGINAL_TOOL_SOURCE_REQUIRED')
        for file in ('check.php','runtime.php'):
            trusted_file(old/file,(0,));constant='PHP_CHECK' if file=='check.php' else 'PHP_RUNTIME'
            tree=__import__('ast').parse(original.decode());value=next(node.value.value for node in tree.body if isinstance(node,__import__('ast').Assign) and any(isinstance(t,__import__('ast').Name) and t.id==constant for t in node.targets))
            require((old/file).read_text()==value,'STOPPED_ORIGINAL_TOOL_EVIDENCE_MISMATCH')
        oldenv=old/'source/backend/.env';trusted_file(oldenv,(0,));trusted_file(BACK/'.env',(0,self.api_uid))
        require(digest(oldenv)==digest(BACK/'.env'),'STOPPED_BACKEND_ENV_CHANGED')
        base={};target={}
        for name in PATCH:
            app_bytes=self.git_content(APP,'backend/'+name);base_bytes=self.git_content(BASE,'backend/'+name)
            require(app_bytes is not None,'PINNED_BACKEND_SOURCE_REQUIRED')
            target[name]=hashlib.sha256(app_bytes).hexdigest();base[name]=hashlib.sha256(base_bytes).hexdigest() if base_bytes is not None else None
        protected_source,protected_previous=self.qualify_stopped_backend(old,previous,target,base)
        fallback={};states={}
        for name in PATCH:
            src=protected_source/name;trusted_file(src,(0,));require(digest(src)==target[name],'STOPPED_SOURCE_CHANGED')
            saved=protected_previous/name
            if saved.exists():trusted_file(saved,(0,));fallback[name]=digest(saved)
            else:fallback[name]=None
            live=BACK/name
            if live.exists():trusted_file(live,(0,self.api_uid));actual=digest(live)
            else:actual=None
            require(actual in (base[name],target[name],fallback[name]),'STOPPED_LIVE_BACKEND_UNKNOWN:'+name)
            states[name]='TARGET' if actual==target[name] else 'PREVIOUS'
        require(fallback==base or fallback==target,'STOPPED_PREVIOUS_BACKEND_NOT_COHERENT')
        self.rollback_source=protected_previous;self.rollback_hashes=fallback
        self.recovery_previous=previous;self.fallback_commit=BASE if fallback==base else APP
        evidence={'application':APP,'backend_files':states,'original_stage_sha256':digest(old/'stage.json'),'maintenance_sha256':self.maintenance_hash,'previous_backend_commit':self.fallback_commit}
        log=old/'operations-private.log'
        if log.is_file():
            trusted_file(log,(0,))
            with log.open('rb')as f:f.seek(max(0,log.stat().st_size-65536));tail=f.read(65536)
            evidence['historical_http_502_seen']=b'returned error: 502' in tail
            evidence['historical_fpm_binding_failure_seen']=b'FPM_SHIPMENT_BINDING_REQUIRED' in tail
        self.work.joinpath('stopped-state-private.json').write_text(json.dumps(evidence,indent=2)+'\n')
        print('stopped_backend_target_files='+str(list(states.values()).count('TARGET'))+' stopped_backend_previous_files='+str(list(states.values()).count('PREVIOUS')),flush=True)

    def qualify_stopped_backend(self, old, previous, target, base):
        rows=[];errors=[]
        roots={'source':old,'previous':previous,'live':BACK}
        for name in PATCH:
            specs=[('source',old/'source/backend'/name,(0,),{target[name]},False),('previous',previous/'backend-files'/name,(0,self.api_uid),{base[name],target[name]},base[name] is None),('live',BACK/name,(0,self.api_uid),{base[name],target[name]},base[name] is None)]
            for role,path,owners,hashes,missing in specs:
                try:
                    row=qualified_code_snapshot(path,roots[role],owners,hashes,missing)
                    row.update({'role':role,'name':name,'content_version':'ABSENT' if not row['exists'] else 'TARGET' if row['sha256']==target[name] else 'PREVIOUS'});rows.append(row)
                except (OSError,RuntimeError)as error:
                    errors.append({'path':str(path),'role':role,'reason':str(error) if isinstance(error,RuntimeError) else type(error).__name__})
        fallback={row['name']:row['sha256'] for row in rows if row['role']=='previous'}
        if len(fallback)==len(PATCH) and fallback not in (base,target):errors.append({'reason':'STOPPED_PREVIOUS_BACKEND_NOT_COHERENT'})
        report={'application':APP,'status':'BLOCKED' if errors else 'QUALIFIED','files':rows,'errors':errors,'original_artifacts_changed':False}
        plan=self.work/'backend-permission-review-private.json';plan.write_text(json.dumps(report,indent=2)+'\n')
        for row in rows:
            if row['exists'] and row['mode']&0o022:
                print('backend_permission_candidate='+json.dumps({**{key:row[key] for key in ('path','role','uid','gid','links','sha256','content_version')},'mode':oct(row['mode'])})+' action='+('REMOVE_WRITE_BITS' if row['role']=='live' else 'PROTECTED_COPY'),flush=True)
        if errors:
            print('backend_permission_errors='+json.dumps(errors),flush=True)
            raise RuntimeError('STOPPED_BACKEND_PERMISSION_BATCH_NOT_QUALIFIED')
        self.own_maintenance()
        # Recheck the entire set before the first chmod or protected copy.
        for row in rows:
            file=Path(row['path']);no_symlink_chain(file,roots[row['role']])
            if row['exists']:require(list(code_identity(file.lstat()))==row['identity'] and digest(file)==row['sha256'],'BACKEND_PERMISSION_BATCH_CHANGED:'+str(file))
            else:require(not file.exists() and not file.is_symlink(),'BACKEND_ABSENT_PATH_CHANGED:'+str(file))
        source=self.work/'qualified-backend/source';saved=self.work/'qualified-backend/previous'
        source.mkdir(parents=True,mode=0o700);saved.mkdir(mode=0o700)
        repaired=0
        for row in rows:
            if not row['exists']:continue
            if row['role']=='live':
                if row['mode']&0o022:
                    restrict_qualified_code(row,BACK,(0,self.api_uid));repaired+=1
                else:trusted_file(Path(row['path']),(0,self.api_uid))
            else:protected_code_copy(row,roots[row['role']],(source if row['role']=='source' else saved)/row['name'])
        report.update({'status':'VERIFIED','live_permissions_restricted':repaired,'original_artifacts_changed':False})
        plan.write_text(json.dumps(report,indent=2)+'\n')
        print('backend_permission_batch=PASS checked='+str(len(rows))+' live_restricted='+str(repaired)+' original_artifacts=PRESERVED',flush=True)
        return source,saved

    def prepare_stopped(self):
        self.own_maintenance()
        target_manifest=self.frontend_manifest(APP);fallback_manifest=self.frontend_manifest(self.fallback_commit)
        roots=[FRONT,self.recovery_previous/'frontend',self.recovery_previous/'failed-frontend',FRONT.parent.parent/('.sulb-shipment-'+self.recovery.name)]
        target_roots=[root for root in roots if frontend_matches(root,target_manifest,(0,self.uid))]
        fallback_roots=[root for root in roots if frontend_matches(root,fallback_manifest,(0,self.uid))]
        require(target_roots,'STOPPED_APPROVED_FRONTEND_ARTIFACT_REQUIRED')
        require(fallback_roots,'STOPPED_PREVIOUS_FRONTEND_REQUIRED')
        require(frontend_matches(FRONT,target_manifest,(0,self.uid)) or frontend_matches(FRONT,self.frontend_manifest(BASE),(0,self.uid)),'STOPPED_LIVE_FRONTEND_UNKNOWN')
        target=target_roots[0];fallback=fallback_roots[0]
        for root in (target,fallback):
            trusted_file(root/'.next/BUILD_ID',(0,self.uid));require((root/'.next/BUILD_ID').stat().st_size>0,'STOPPED_FRONTEND_BUILD_REQUIRED')
        # Compare every production environment file with both preserved code trees.
        self.env_hashes={}
        for file in FRONT.glob('.env*'):
            if file.name.endswith(('.example','.sample')):continue
            self.env_hashes[file.name]=safe_env(file,self.uid)
        require('.env.production' in self.env_hashes or '.env.local' in self.env_hashes,'PRODUCTION_FRONTEND_ENV_REQUIRED')
        for root in (target,fallback):
            names={file.name for file in root.glob('.env*') if not file.name.endswith(('.example','.sample'))}
            require(names==set(self.env_hashes),'STOPPED_FRONTEND_ENV_SET_CHANGED')
            for name,sha in self.env_hashes.items():
                trusted_file(root/name,(0,self.uid));require(digest(root/name)==sha,'STOPPED_FRONTEND_ENV_CHANGED')
        require(shutil.disk_usage(FRONT.parent).free>=2*sum(file.stat().st_size for file in target.rglob('*') if file.is_file() and not file.is_symlink()),'RECOVERY_COPY_SPACE_REQUIRED')
        self.candidate.mkdir(mode=0o700)
        self.run(['rsync','-a',str(target)+'/',str(self.candidate)+'/'])
        require(frontend_matches(self.candidate,target_manifest,(0,self.uid)),'RECOVERY_FRONTEND_COPY_CHANGED')
        strings=''.join(file.read_text(encoding='utf-8',errors='replace') for file in (self.candidate/'.next/static').rglob('*.js'))
        for label in ('إضافة سيارة','إضافة سائق','تعديل الشحنة','حذف الشحنة','حُفظت الفاتورة','سعر الصرف'):
            require(label in strings,'RECOVERY_COMPILED_FEATURE_MISSING')
        require('https://api.sulb.mgye.tech' in strings,'COMPILED_PRODUCTION_API_REQUIRED')
        self.save_previous_and_check_candidate()
        self.rollback_front=self.previous/'recovery-fallback-frontend';self.rollback_front.mkdir(mode=0o700)
        self.run(['rsync','-a',str(fallback)+'/',str(self.rollback_front)+'/'])
        require(frontend_matches(self.rollback_front,fallback_manifest,(0,self.uid)),'RECOVERY_FALLBACK_COPY_CHANGED')
        # No dependency installation, build, migration or old permit refresh occurs here.
        print('stopped_frontend=CLASSIFIED approved_artifact=VERIFIED original_evidence=PRESERVED',flush=True)

    def runtime(self, binding=None):
        verify=self.patch_started if binding is None else binding
        nonce=uuid.uuid4().hex
        expected=self.backend_hashes(self.source/'backend') if verify else self.backend_hashes(BACK)
        probe=self.work/('runtime-probe-'+nonce+'.php')
        program=PROBE.replace('VERIFY_BINDING','true' if verify else 'false').replace('PROBE_NONCE',json.dumps(nonce)).replace('EXPECTED_FILES',"json_decode('"+json.dumps(expected)+"',true,512,JSON_THROW_ON_ERROR)")
        probe.write_text(program)
        os.chown(self.work,0,self.api_gid);os.chmod(self.work,0o710)
        os.chown(probe,0,self.api_gid);os.chmod(probe,0o640)
        try:
            value=json.loads(self.run([self.php,self.work/'runtime.php',self.source,probe,'1' if verify else '0',nonce],output=True))
            (self.work/('runtime-binding-'+nonce+'.json')).write_text(json.dumps(value,indent=2)+'\n')
            return value['wait']
        finally:
            probe.unlink();os.chmod(self.work,0o700)

    def prepare(self):
        self.stage='BUILD_CANDIDATES'
        print('shipment_stage='+self.stage,flush=True)
        if self.recovery:return self.prepare_stopped()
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
        self.save_previous_and_check_candidate()

    def save_previous_and_check_candidate(self):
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
        source=getattr(self,'rollback_source',self.previous/'backend-files') if restore else self.source/'backend'
        restored=getattr(self,'rollback_hashes',self.old_hashes)
        for name in PATCH:
            dest=BACK/name;no_symlink_chain(dest,BACK)
            if restore and restored[name] is None:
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
            if self.recovery:self.own_maintenance()
            else:require(not (BACK/'storage/framework/down').exists() and not Path('/run/sulb-release.fence').exists(),'CONCURRENT_MAINTENANCE_STOP')
            self.journal_since=str(int(time.time()))
            self.log_offsets={str(p):p.stat().st_size for p in (BACK/'storage/logs').glob('*.log') if p.is_file()}
            if not self.recovery:
                try:
                    self.run([self.php,'artisan','down','--retry=60','--secret='+self.secret],cwd=BACK,user='mgye-api-sulb')
                finally:
                    self.down=(BACK/'storage/framework/down').is_file()
            require(self.down,'MAINTENANCE_ACQUISITION_FAILED')
            self.maintenance_hash=digest(BACK/'storage/framework/down')
            if not self.recovery:self.renew_cookie()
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
        self.renew_cookie()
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
            getattr(self,'rollback_front',self.previous/'frontend').rename(FRONT);self.front_saved=False
        if self.patch_started:self.patch(restore=True)
        time.sleep(self.cache_wait)
        require(self.backend_hashes(BACK)==getattr(self,'rollback_hashes',self.old_hashes),'ROLLBACK_BACKEND_CONTENT_FAILED')
        self.run(['systemctl','start',UNIT])
        # Verify restored files/runtime without imposing the target's new methods.
        self.runtime(binding=False)
        self.renew_cookie()
        self.http('https://api.sulb.mgye.tech/up',200,bypass=True)
        self.http('https://sulb.mgye.tech/',200)
        self.own_maintenance()
        self.run([self.php,'artisan','up'],cwd=BACK,user='mgye-api-sulb');self.down=False
        self.http('https://api.sulb.mgye.tech/up',200)

    def execute(self):
        print('shipment_stage=PREFLIGHT',flush=True)
        self.preflight();self.prepare()
        try:activate(self.steps)
        except BaseException as original:
            print('deployment_failure='+str(original) if isinstance(original,RuntimeError) else 'deployment_failure='+type(original).__name__)
            if self.down or self.patch_started:
                try:self.rollback();print('code_rollback=PASS')
                except BaseException as rollback_error:
                    print('code_rollback=BLOCKED maintenance='+('RETAINED' if (BACK/'storage/framework/down').exists() else 'UNCONFIRMED'))
                    print('rollback_failure='+str(rollback_error) if isinstance(rollback_error,RuntimeError) else 'rollback_failure='+type(rollback_error).__name__)
                    raise original from rollback_error
            raise
        receipt={'commit':APP,'backend':'PASS','frontend':'PASS','frontend_http':200,'api_http':200,
                 'database_check':'READ_ONLY_SCHEMA_AND_POLICY_PASS','migrations_executed':0,
                 'quick_add_and_mutation_actions':'COMPILED_VERIFIED','maintenance':'OFF',
                 'backend_file_binding':'PINNED_SHA256_VERIFIED','frontend_source_binding':'PINNED_SOURCE_VERIFIED',
                 'previous_code':str(self.previous),'recovered_attempt':str(self.recovery) if self.recovery else None,'invoice_guard':'TESTED_AND_LIVE_BINDING_VERIFIED',
                 'live_invoice_relationships_readonly_checked':self.live_invoice_count}
        self.work.joinpath('result.json').write_text(json.dumps(receipt,indent=2)+'\n')
        print(json.dumps(receipt))
        print('backend_deploy=PASS frontend_deploy=PASS frontend_http=200 api_http=200')
        print('database_schema=UNCHANGED migrations_executed=0 compiled_quick_add=VERIFIED compiled_shipment_actions=VERIFIED')
        print('backend_file_binding=VERIFIED frontend_source_binding=VERIFIED application_commit='+APP)
        print('maintenance=OFF shipment_deploy=PASS')


def main():
    global APP
    require(len(sys.argv) in (3,5) and re.fullmatch(r'[0-9a-f]{40}',sys.argv[2]) is not None,'EXPLICIT_APPROVED_APPLICATION_SHA_REQUIRED')
    recovery=None
    if len(sys.argv)==5:
        require(sys.argv[3]=='--recover-stopped' and sys.argv[2]==RECOVERY_APP,'PINNED_RECOVERY_APPLICATION_REQUIRED')
        recovery=Path(sys.argv[4]);trusted_attempt(recovery)
    APP=sys.argv[2]
    require(os.name=='posix' and pwd is not None,'LINUX_REQUIRED')
    require(os.geteuid()==0,'ROOT_REQUIRED')
    import fcntl
    lock=open('/run/sulb-shipment-code-deploy.lock','a')
    fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
    os.umask(0o077)
    work=(Path('/home/mgye-api-sulb')/('sulb-shipment-recovery-'+uuid.uuid4().hex[:16])) if recovery else Path('/home/mgye-api-sulb')/('sulb-shipment-code-'+uuid.uuid4().hex[:16]);work.mkdir(mode=0o700)
    deploy=None
    def interrupted(signum,frame):raise RuntimeError('INTERRUPTED')
    signal.signal(signal.SIGTERM,interrupted)
    try:
        deploy=Deploy(sys.argv[1],work)
        deploy.recovery=recovery
        deploy.execute()
    except BaseException as e:
        reason=str(e) if isinstance(e,RuntimeError) else type(e).__name__
        print('shipment_deploy=BLOCKED stage='+(deploy.stage if deploy else 'PREFLIGHT')+' reason='+reason)
        if deploy is not None:
            try:deploy.failure_diagnostics()
            except (OSError,RuntimeError):pass
        print('private_evidence='+str(work));return 78
    return 0


if __name__=='__main__':
    try:
        sys.exit(main())
    except (RuntimeError, OSError) as error:
        reason=str(error) if isinstance(error,RuntimeError) else type(error).__name__
        print('shipment_deploy=BLOCKED stage=PREFLIGHT reason='+reason)
        sys.exit(78)
