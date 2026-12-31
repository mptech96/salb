<?php
namespace Tests\Integration\Shipments;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Actual invoice service and shipment service, two connections and observed InnoDB lock wait. */
class ShipmentPreinvoiceRaceTest extends \Tests\Feature\Shipments\ShipmentPreinvoiceMutationTest
{
    private function prepareInvoice(): void
    {
        self::assertSame('mysql',DB::connection()->getDriverName());
        DB::table('suppliers')->insert(['id'=>1,'company_id'=>1,'supplier_name'=>'Synthetic supplier','scope_all_branches'=>1,'is_active'=>1]);
        DB::table('items')->insert(['id'=>1,'company_id'=>1,'item_code'=>'SYNTHETIC','item_name'=>'Synthetic stock','item_type'=>'STOCK','track_inventory'=>1,'is_active'=>1,'can_purchase'=>1,'can_sell'=>1]);
        DB::table('shipments')->where('id',1)->update(['supplier_id'=>1,'commercial_status'=>'READY','status'=>'READY']);
        DB::table('shipment_items')->insert(['id'=>1,'company_id'=>1,'shipment_id'=>1,'item_id'=>1,'accepted_qty_kg'=>10,'qty_kg'=>10,'gross_qty_kg'=>10,'sorting_order'=>1,'unit_price_per_kg'=>2,'unit_price'=>2000,'total_before_vat'=>20,'price_unit'=>'KG']);
    }
    private function worker(string $mode): Process
    {
        $child=new Process([PHP_BINARY,base_path('scripts/shipment_preinvoice_race_worker.php'),$mode],base_path());$child->setTimeout(25);$child->start();
        try{
            $deadline=microtime(true)+5;while(!str_contains($child->getOutput(),'READY')&&$child->isRunning()&&microtime(true)<$deadline)usleep(10000);
            self::assertSame(1,preg_match('/READY (\d+)/',$child->getOutput(),$match),$child->getOutput().$child->getErrorOutput());
            $observer=new \PDO('mysql:host=127.0.0.1;port=3339;charset=utf8mb4','root','',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
            $query=$observer->prepare("SELECT COUNT(*) FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t ON t.THREAD_ID=w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID=?");
            $waiting=false;$deadline=microtime(true)+8;
            do{$query->execute([(int)$match[1]]);$waiting=(int)$query->fetchColumn()>0;if($waiting)break;usleep(10000);}while($child->isRunning()&&microtime(true)<$deadline);
            $diagnostic=$observer->query('SELECT STATE,COMMAND FROM information_schema.PROCESSLIST WHERE ID='.(int)$match[1])->fetchAll(\PDO::FETCH_ASSOC);
            self::assertTrue($waiting,'A real InnoDB lock wait is required: '.$child->getOutput().$child->getErrorOutput().' '.json_encode($diagnostic));
            return $child;
        }catch(\Throwable $e){$child->stop(1);throw $e;}
    }
    private function invoice(): int
    {return app(\App\Services\EnterpriseInvoiceService::class)->saveDraft('PURCHASE',['supplier_id'=>1,'shipment_ids'=>[1],'invoice_date'=>'2026-12-01','invoice_number'=>'INV-SYNTHETIC','currency_code'=>'SAR','exchange_rate'=>1],1,1,7);}
    public function test_delete_wins_actual_invoice_waits_then_rejects_without_orphans(): void
    {
        $this->prepareInvoice();$child=null;DB::beginTransaction();
        try{DB::table('shipments')->where('id',1)->lockForUpdate()->first();$child=$this->worker('invoice');$this->deleteShipment();DB::commit();}
        catch(\Throwable $e){DB::rollBack();if($child)$child->stop(1);throw $e;}
        $child->wait();self::assertSame(1,$child->getExitCode(),$child->getOutput().$child->getErrorOutput());self::assertStringContainsString('REJECTED',$child->getOutput());
        foreach(['shipments','shipment_items','purchase_invoices','purchase_invoice_lines','invoice_shipment_links','inventory_lots']as$table)self::assertSame(0,DB::table($table)->count(),$table);
    }
    public function test_invoice_wins_actual_waiting_delete_keeps_draft_and_shipment(): void
    {
        $this->prepareInvoice();$child=null;DB::beginTransaction();
        try{$id=$this->invoice();$child=$this->worker('delete');DB::commit();}
        catch(\Throwable $e){DB::rollBack();if($child)$child->stop(1);throw $e;}
        $child->wait();self::assertSame(1,$child->getExitCode(),$child->getOutput().$child->getErrorOutput());self::assertStringContainsString('REJECTED',$child->getOutput());
        self::assertSame('DRAFT',DB::table('purchase_invoices')->where('id',$id)->value('document_status'));self::assertSame(1,DB::table('shipments')->count());self::assertSame(1,DB::table('invoice_shipment_links')->count());self::assertSame(0,DB::table('audit_logs')->count());
    }
    public function test_invoice_wins_actual_waiting_update_is_also_rejected(): void
    {
        $this->prepareInvoice();$child=null;DB::beginTransaction();
        try{$this->invoice();$child=$this->worker('update');DB::commit();}
        catch(\Throwable $e){DB::rollBack();if($child)$child->stop(1);throw $e;}
        $child->wait();self::assertSame(1,$child->getExitCode(),$child->getOutput().$child->getErrorOutput());self::assertStringContainsString('REJECTED',$child->getOutput());self::assertSame('2026-12-01',DB::table('shipments')->value('shipment_date'));self::assertSame(0,DB::table('audit_logs')->count());
    }
    public function test_first_invoice_wins_waiting_duplicate_reads_current_link_not_old_snapshot():void
    {
        $this->prepareInvoice();$child=null;DB::beginTransaction();
        try{$id=$this->invoice();$child=$this->worker('invoice');DB::commit();}
        catch(\Throwable $e){DB::rollBack();if($child)$child->stop(1);throw $e;}
        $child->wait();self::assertSame(1,$child->getExitCode(),$child->getOutput().$child->getErrorOutput());self::assertStringContainsString('مرتبطة بالفعل',$child->getOutput());
        self::assertSame(1,DB::table('purchase_invoices')->count());self::assertSame(1,DB::table('invoice_shipment_links')->count());self::assertSame($id,(int)DB::table('invoice_shipment_links')->value('invoice_id'));
    }
}
