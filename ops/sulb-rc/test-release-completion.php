<?php
require_once __DIR__.'/release-completion.php';
require_once __DIR__.'/release-site-runtime.php';
require_once __DIR__.'/production-derived.php';
require_once __DIR__.'/production-upgrade-runtime.php';
$n=0;
$ok=function(bool $v)use(&$n){if(!$v)throw new RuntimeException('COMPLETION_ACCEPTANCE_FAILED_'.$n);$n++;};
$reject=function(callable $f,string $code)use($ok){try{$f();$ok(false);}catch(RuntimeException $e){$ok($e->getMessage()===$code);}};
$source='e5880a90a060277ea0bf68ef447d4c8081aad6a8';$head=str_repeat('a',40);$hash=str_repeat('b',64);
$backup='/home/mgye-api-sulb/sulb-release-backup.5e10041ed1ab9325';
$post=['release_postcheck'=>'PASS','approved_commit'=>$source,'write_fence_release_authorized'=>true,'original_lot_gl_unchanged'=>true,'idempotency'=>'PASS'];
$r=['deployment_authorized'=>true,'release_decision'=>'GO','post_ddl_completion'=>['authorized'=>true,'source_commit'=>$source,'backup_directory'=>$backup,'postcheck_sha256'=>$hash]];
$git=fn(array $a)=>$a[0]==='diff'?"ops/sulb-rc/release-completion.php\0ops/sulb-rc/release.json\0":'';
releaseCompletionBinding($r,$backup,$post,$hash,$head,$git);$ok(true);
foreach(['authorized','deployment','decision']as$case){$bad=$r;if($case==='authorized')$bad['post_ddl_completion']['authorized']=false;if($case==='deployment')$bad['deployment_authorized']=false;if($case==='decision')$bad['release_decision']='NO-GO';$reject(fn()=>releaseCompletionBinding($bad,$backup,$post,$hash,$head,$git),'RELEASE_COMPLETION_OWNER_AUTHORIZATION_REQUIRED');}
foreach(['approved_commit','release_postcheck','original_lot_gl_unchanged','write_fence_release_authorized','idempotency']as$key){$bad=$post;$bad[$key]=null;$reject(fn()=>releaseCompletionBinding($r,$backup,$bad,$hash,$head,$git),'RELEASE_COMPLETION_ORIGINAL_POSTCHECK_REQUIRED');}
$reject(fn()=>releaseCompletionBinding($r,$backup,$post,str_repeat('0',64),$head,$git),'RELEASE_COMPLETION_ORIGINAL_POSTCHECK_REQUIRED');
$reject(fn()=>releaseCompletionBinding($r,$backup.'x',$post,$hash,$head,$git),'RELEASE_COMPLETION_ORIGINAL_POSTCHECK_REQUIRED');
foreach(['backend/routes/api.php','frontend/app/page.tsx','ops/sulb-rc/production-upgrade/catalog.json','ops/sulb-rc/release-site-runtime.php']as$path){$g=fn(array $a)=>$a[0]==='diff'?$path."\0":'';$reject(fn()=>releaseCompletionBinding($r,$backup,$post,$hash,$head,$g),'RELEASE_COMPLETION_PAYLOAD_CHANGED');}
$dirty=fn(array $a)=>$a[0]==='status'?' M backend/app.php':$git($a);
$reject(fn()=>releaseCompletionBinding($r,$backup,$post,$hash,$head,$dirty),'RELEASE_COMPLETION_DIRTY_CHECKOUT');
$cmd=releaseReadinessHttpCommand('https://api.sulb.mgye.tech/up',true);
$ok(end($cmd)==='https://api.sulb.mgye.tech/api/test'&&!in_array('-k',$cmd,true)&&!in_array('--insecure',$cmd,true));
$reject(fn()=>releaseReadinessHttpCommand('https://attacker.invalid/',true),'RELEASE_HTTP_PROBE_SCOPE_REQUIRED');
$good=fn($url,$backend)=>$backend?['status'=>503,'message'=>'SULB_RELEASE_WRITE_FENCE']:['status'=>200];
$ok(verifyReleaseHttpReadiness($good)['backend_http']==='FENCED_503');
foreach([['status'=>503,'message'=>null],['status'=>200,'message'=>'SULB_RELEASE_WRITE_FENCE'],['status'=>503,'message'=>'Maintenance']]as$bad){$reject(fn()=>verifyReleaseHttpReadiness(fn($u,$b)=>$b?$bad:['status'=>200]),'RELEASE_FENCED_HTTP_READINESS_FAILED');}
$reject(fn()=>verifyReleaseHttpReadiness(fn($u,$b)=>$b?$good($u,true):['status'=>503]),'RELEASE_FENCED_HTTP_READINESS_FAILED');
$plan=\Sulb\Release\ProductionUpgradeExecutor::plan(dirname(__DIR__,2));$rows=[];
foreach($plan as$m){$rows[]=['state'=>'START','step'=>$m['step'],'source_sha256'=>$m['source_sha256'],'adapter_sha256'=>$m['adapter_sha256']];$rows[]=['state'=>'DONE','step'=>$m['step']];}
verifyCompletedUpgradeJournal($rows,$plan);$ok(true);
$bad=$rows;$bad[35]['state']='FAILED_RETAIN_WRITE_FENCE';$reject(fn()=>verifyCompletedUpgradeJournal($bad,$plan),'DERIVED_RESUME_JOURNAL_MISMATCH');
$proof=['operational_readiness'=>'PASS','approved_commit'=>$head,'postcheck_sha256'=>$hash,'backend_http'=>'FENCED_503','frontend_http'=>200,'created_unix'=>time()-301];
$reject(fn()=>requireReleaseOperationalProof($proof,$head,$hash),'RELEASE_OPERATIONAL_READINESS_REQUIRED');
$live=['approved_commit'=>$head,'postcheck_sha256'=>$hash,'live_account_session_and_process_fence'=>'PASS','site_runtime'=>'PASS','ddl_permitted'=>false,'created_unix'=>time()];
requireReleaseCompletionLiveProof($live,$head,$hash);$ok(true);
foreach(['created_unix'=>time()-301,'ddl_permitted'=>true,'site_runtime'=>'BLOCKED','postcheck_sha256'=>str_repeat('0',64)]as$key=>$value){$bad=$live;$bad[$key]=$value;$reject(fn()=>requireReleaseCompletionLiveProof($bad,$head,$hash),'RELEASE_COMPLETION_LIVE_PROOF_REQUIRED');}
echo "PASS $n focused completion checks; database_connections=0; production_changes=false\n";
