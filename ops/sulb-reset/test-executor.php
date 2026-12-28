<?php
require __DIR__.'/execute-production.php';require_once __DIR__.'/../sulb-rc/history-archive.php';$n=0;
$ok=function($b)use(&$n){if(!$b)throw new RuntimeException('RESET_EXECUTOR_TEST_'.$n);$n++;};
$reject=function(callable $f,string $code)use($ok){try{$f();$ok(false);}catch(RuntimeException $e){$ok(str_starts_with($e->getMessage(),$code));}};
$a=['format'=>'SULB_OWNER_RESET_APPROVAL_V1','owner'=>'ظ…ط­ظ…ط¯ ظ…ط¹ط§ط°','source'=>'EXPLICIT_OWNER_CHAT_APPROVAL','plan_sha256'=>RESET_APPROVED_PLAN_SHA,'delete_rows'=>522,'preserved_rows'=>1142,'experimental_no_real_transactions_attested'=>true,'signature_claimed'=>false];
$ok(strlen(RESET_APPROVED_PLAN_SHA)===64);$ok(str_split(RESET_APPROVED_PLAN_SHA,8)===['6e8d9bcd','c2118914','4e6952b5','6c5e650b','d00baa5a','4e364ba5','83fadfdd','3cb8cd3a']);resetRequireApproval($a,RESET_APPROVED_PLAN_SHA);$ok(true);
foreach(['owner'=>'other','source'=>'UNSIGNED_TEMPLATE','plan_sha256'=>str_repeat('0',64),'delete_rows'=>523,'preserved_rows'=>1141,'experimental_no_real_transactions_attested'=>false,'signature_claimed'=>true]as$k=>$v){$b=$a;$b[$k]=$v;$reject(fn()=>resetRequireApproval($b,RESET_APPROVED_PLAN_SHA),'RESET_EXACT_OWNER_APPROVAL_REQUIRED');}
$reject(fn()=>resetRequireApproval($a,str_repeat('0',64)),'RESET_EXACT_OWNER_APPROVAL_REQUIRED');
$plan=['delete_rows'=>522,'ordered_deletes'=>array_fill(0,522,['table'=>'customers','key'=>['id'=>'fixture']])];$events=[];$count=0;
$begin=function()use(&$events){$events[]='begin';};$remove=function($d)use(&$count){$count++;return 1;};$check=function()use(&$events,&$count){if($count!==522)throw new RuntimeException('FIXTURE_COUNT');$events[]='check';};$commit=function()use(&$events){$events[]='commit';};$rollback=function()use(&$events){$events[]='rollback';};
$ok(resetDeleteTransaction($begin,$remove,$check,$commit,$rollback,$plan)===522);$ok($events===['begin','check','commit']);
$events=[];$count=0;$reject(fn()=>resetDeleteTransaction($begin,fn($d)=>0,$check,$commit,$rollback,$plan),'RESET_DELETE_ROW_COUNT_DRIFT');$ok($events===['begin','rollback']);
$events=[];$count=0;$reject(fn()=>resetDeleteTransaction($begin,$remove,function(){throw new RuntimeException('POSTCHECK_FAILED');},$commit,$rollback,$plan),'POSTCHECK_FAILED');$ok($events===['begin','rollback']);
$events=[];$count=0;$reject(fn()=>resetDeleteTransaction($begin,$remove,$check,function(){throw new RuntimeException('COMMIT_FAILED');},$rollback,$plan),'COMMIT_FAILED');$ok($events===['begin','check','rollback']);
$bad=$plan;$bad['delete_rows']=521;$events=[];$reject(fn()=>resetDeleteTransaction($begin,$remove,$check,$commit,$rollback,$bad),'RESET_EXACT_522_SCOPE_REQUIRED');$ok($events===[]);
$p=['deleted_rows'=>522,'preserved_rows'=>1142,'migrations_executed'=>0,'preserved_bytes_equal'=>true,'foreign_keys_valid'=>true,'operational_tables_empty'=>true,'schema_unchanged'=>true,'objects_unchanged'=>true,'fence_verified'=>true,'processes_drained'=>true,'fenced_http_ready'=>true];resetRequirePostcheck($p);$ok(true);
foreach(array_keys($p)as$k){$b=$p;$b[$k]=is_bool($b[$k])?false:$b[$k]+1;$reject(fn()=>resetRequirePostcheck($b),'RESET_FINAL_');}
$s=file_get_contents(__DIR__.'/execute-production.php');$ok(!str_contains($s,'FOREIGN_KEY_CHECKS=0'));$ok(!str_contains($s,"'queue:restart'"));$ok(!str_contains($s,"'artisan','up'"));$ok(!str_contains($s,"'systemctl'"));$ok(strpos($s,'resetRequirePostcheck($post)')<strpos($s,"\$stage='GUARDED_FINAL_RELEASE'"));
echo "PASS $n focused reset approval, exact-count, transaction rollback, postcheck and release-order assertions; production_connections=0\n";
