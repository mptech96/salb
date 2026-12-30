<?php
require __DIR__.'/../vendor/autoload.php';
if(getenv('APP_ENV')!=='testing'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_PORT')!=='3339'||!preg_match('/^sulb_ship_test_[a-f0-9]{16}$/D',getenv('DB_DATABASE')?:''))exit(2);
$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$actual=Illuminate\Support\Facades\DB::selectOne('SELECT @@datadir AS dir')->dir;
if(rtrim(str_replace('\\','/',$actual),'/')!==rtrim(str_replace('\\','/',getenv('SULB_SHIPMENT_TEST_DIR')?:''),'/'))exit(2);
if(Illuminate\Support\Facades\DB::table('companies')->where('id',1)->value('company_name')!=='Shipment test only')exit(2);
if(($argv[1]??'')==='update'){Illuminate\Support\Facades\DB::beginTransaction();Illuminate\Support\Facades\DB::table('invoice_shipment_links')->count();fwrite(STDOUT,"PREEXISTING_RR_SNAPSHOT\n");}
fwrite(STDOUT,'READY '.Illuminate\Support\Facades\DB::selectOne('SELECT CONNECTION_ID() AS id')->id."\n");fflush(STDOUT);
Illuminate\Support\Facades\DB::connection()->beforeExecuting(static function($sql){if(str_contains(strtolower($sql),'for update')){fwrite(STDOUT,str_contains($sql,'shipments')?"SHIPMENT_ROW_LOCK_ATTEMPT\n":"CHILD_ROW_LOCK_ATTEMPT\n");fflush(STDOUT);}});
try{
 if(($argv[1]??'')==='invoice')$id=app(App\Services\EnterpriseInvoiceService::class)->saveDraft('PURCHASE',['supplier_id'=>1,'shipment_ids'=>[1],'invoice_date'=>'2026-12-01','invoice_number'=>'INV-SYNTHETIC','currency_code'=>'SAR','exchange_rate'=>1],1,1,7);
 elseif(($argv[1]??'')==='delete')app(App\Services\ShipmentService::class)->deleteDraft(1,1,1,7);
 elseif(($argv[1]??'')==='update')app(App\Services\ShipmentService::class)->save(['shipment_type'=>'PURCHASE','branch_id'=>1,'supplier_id'=>1,'shipment_date'=>'2026-12-02','currency_code'=>'SAR','exchange_rate'=>1,'cost_allocation_method'=>'WEIGHT'],1,1,7,1,1);
 else exit(2);
 if(Illuminate\Support\Facades\DB::transactionLevel()>0)Illuminate\Support\Facades\DB::commit();
 fwrite(STDOUT,"SUCCESS\n");
}catch(Throwable $e){if(Illuminate\Support\Facades\DB::transactionLevel()>0)Illuminate\Support\Facades\DB::rollBack();fwrite(STDOUT,'REJECTED '.App\Support\ApiExceptionMessage::for($e)."\n");exit(1);}
