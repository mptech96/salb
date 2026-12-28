<?php
require __DIR__.'/plan.php';require __DIR__.'/../sulb-rc/history-archive.php';$n=0;
$ok=function($x)use(&$n){if(!$x)throw new RuntimeException('RESET_TEST_'.$n);$n++;};
$reject=function(callable $f,string $code)use($ok){try{$f();$ok(false);}catch(RuntimeException $e){$ok(str_starts_with($e->getMessage(),$code));}};
foreach(['users','companies','branches','subscriptions','subscription_invoices','subscription_payments','roles','permissions','personal_access_tokens']as$t)$ok(resetClasses([$t])[$t]==='PRESERVE');
foreach(['road_waybills','uom_document_snapshots','uom_processing_recipes','vouchers']as$t)$ok(resetClasses([$t])[$t]==='CLEAR_OPERATIONAL');
$reject(fn()=>resetClasses(['unknown_future_table']),'RESET_UNCLASSIFIED_TABLE');
$def=fn($cols)=>['ddl'=>'CREATE TABLE `fixture` ('.implode(',',array_map(fn($c)=>'`'.$c.'` bigint',$cols)).",\n PRIMARY KEY (`id`)\n) ENGINE=InnoDB",'columns'=>array_map(fn($c)=>['COLUMN_NAME'=>$c,'DATA_TYPE'=>'bigint','GENERATION_EXPRESSION'=>'','EXTRA'=>''],$cols)];
$defs=['users'=>$def(['id','company_id']),'companies'=>$def(['id']),'customers'=>$def(['id','company_id']),'sales_invoices'=>$def(['id','customer_id','company_id'])];
$rows=['users'=>[['id'=>'1','company_id'=>'1']],'companies'=>[['id'=>'1']],'customers'=>[['id'=>'7','company_id'=>'1']],'sales_invoices'=>[['id'=>'8','customer_id'=>'7','company_id'=>'1']]];
$fk=[['TABLE_NAME'=>'sales_invoices','CONSTRAINT_NAME'=>'customer','COLUMN_NAME'=>'customer_id','REFERENCED_TABLE_NAME'=>'customers','REFERENCED_COLUMN_NAME'=>'id','REFERENCED_TABLE_SCHEMA'=>'sulbprod']];
$p=resetPlan($defs,$rows,$fk,[],[]);$ok($p['delete_rows']===2);$ok($p['ordered_deletes'][0]['table']==='sales_invoices');$ok($p['ordered_deletes'][1]['table']==='customers');$ok($p['tables']['users']['preserve']===1);$ok($p['deletion_authorized']===false);$ok($p['retention_review_required']===true);
$bad=$fk;$bad[0]['REFERENCED_TABLE_SCHEMA']='another_tenant_database';$reject(fn()=>resetPlan($defs,$rows,$bad,[],[]),'RESET_EXTERNAL_REFERENCE');
$bad=$rows;$bad['sales_invoices'][0]['customer_id']='999';$reject(fn()=>resetPlan($defs,$bad,$fk,[],[]),'RESET_PREEXISTING_FOREIGN_KEY_ORPHAN');
$bad=$defs;$bad['company_settings']=$def(['id','customer_id']);$r=$rows;$r['company_settings']=[['id'=>'1','customer_id'=>'7']];$cross=$fk;$cross[]=['TABLE_NAME'=>'company_settings','CONSTRAINT_NAME'=>'protected','COLUMN_NAME'=>'customer_id','REFERENCED_TABLE_NAME'=>'customers','REFERENCED_COLUMN_NAME'=>'id'];$reject(fn()=>resetPlan($bad,$r,$cross,[],[]),'RESET_PROTECTED_ROW_REFERENCES');
$triggers=[['EVENT_MANIPULATION'=>'DELETE','EVENT_OBJECT_TABLE'=>'sales_invoices','ACTION_STATEMENT'=>"SIGNAL SQLSTATE '45000'",'TRIGGER_NAME'=>'fixture_guard']];$reject(fn()=>resetPlan($defs,$rows,$fk,[],$triggers),'RESET_TRIGGER_GUARD_REQUIRES_REVIEW');
$cycle=$fk;$cycle[]=['TABLE_NAME'=>'customers','CONSTRAINT_NAME'=>'cycle','COLUMN_NAME'=>'id','REFERENCED_TABLE_NAME'=>'sales_invoices','REFERENCED_COLUMN_NAME'=>'customer_id'];$reject(fn()=>resetPlan($defs,$rows,$cycle,[],[]),'RESET_CYCLIC_DELETE');
$digests=resetPreservedDigest($defs,$rows,$p);$ok($digests['users']['rows']===1);$ok($digests['customers']['rows']===0);
$dir='/owned/sulb-shipment-'.str_repeat('a',32);$v=['db'=>'sulb_hist_restore_'.str_repeat('b',16),'d'=>$dir,'offline'=>'1','v'=>'8.4.8'];resetNativeIdentity($v,$dir);$ok(true);foreach(['db'=>'sulbprod','d'=>'/home/mysql','offline'=>'0','v'=>'8.0.0']as$k=>$value){$bad=$v;$bad[$k]=$value;$reject(fn()=>resetNativeIdentity($bad,$dir),'RESET_ONLY_OWNED_OFFLINE_REHEARSAL_ALLOWED');}
$key=sodium_crypto_secretbox_keygen();$file=sys_get_temp_dir().'/sulb-reset-fixture-'.bin2hex(random_bytes(8));try{resetSealJson($file,['fixture'=>'not-production','count'=>4],$key);$ok(resetOpenJson($file,$key)['count']===4);$bytes=file_get_contents($file);$bytes[strlen($bytes)-1]=chr(ord($bytes[strlen($bytes)-1])^1);file_put_contents($file,$bytes);$reject(fn()=>resetOpenJson($file,$key),'RESET_OBJECT_ARCHIVE_AUTHENTICATION');}finally{if(is_file($file))unlink($file);sodium_memzero($key);}
$ok(count(resetBootstrapCodes(dirname(__DIR__,2)))===84);
echo "PASS $n reset classification, FK ordering, protected-row, crypto and isolated-only checks; production_connections=0\n";
