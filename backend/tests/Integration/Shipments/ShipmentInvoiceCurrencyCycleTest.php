<?php
namespace Tests\Integration\Shipments;

use App\Services\EnterpriseInvoiceService;
use App\Services\ShipmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Real MySQL, committed schema and synthetic rows only; never an application database. */
class ShipmentInvoiceCurrencyCycleTest extends \Tests\TestCase
{
    protected function setUp():void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/UomStageAProof.php';
        require_once __DIR__.'/../../Support/UomOperationalLockFixture.php';
        \Tests\Support\UomStageAProof::guard();
        Schema::dropAllTables();
        \Tests\Support\UomOperationalLockFixture::install();
        DB::table('currencies')->insert(['currency_code'=>'USD','currency_name'=>'Synthetic USD','is_active'=>1]);
        DB::table('company_currencies')->insert(['company_id'=>1,'currency_code'=>'USD','is_active'=>1]);
        DB::table('exchange_rates')->insert(['company_id'=>1,'currency_code'=>'USD','rate_to_base'=>'3.77','valid_from'=>'2026-01-01']);
        foreach([[25,'EXPENSE','DEBIT'],[26,'REVENUE','CREDIT'],[27,'ASSET','DEBIT']]as[$id,$type,$side])DB::table('accounts')->insert(['id'=>$id,'company_id'=>1,'account_code'=>'QA-'.$id,'account_name'=>'Synthetic account','account_type'=>$type,'normal_side'=>$side,'allow_posting'=>1,'allow_cost_center'=>0]);
        DB::table('customers')->insert(['id'=>1,'company_id'=>1,'customer_name'=>'Synthetic customer','ledger_account_id'=>27,'scope_all_branches'=>1]);
        DB::table('items')->where('id',1)->update(['item_type'=>'SERVICE','track_inventory'=>0,'purchase_expense_account_id'=>25,'sales_account_id'=>26]);
    }
    protected function tearDown():void {DB::disconnect();parent::tearDown();}
    private function invoice(string $mode='PURCHASE',array $changes=[]):int
    {
        return app(EnterpriseInvoiceService::class)->saveDraft($mode,array_replace(['supplier_id'=>1,'customer_id'=>1,'invoice_date'=>'2026-12-01','currency_code'=>'USD','exchange_rate'=>'3.77','items'=>array_fill(0,3,['item_id'=>1,'quantity'=>1,'price_unit'=>'UNIT','unit_price'=>'100.001','vat_percent'=>0])],$changes),1,1,1);
    }
    public static function modes():array{return [['PURCHASE'],['SALE']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('modes')]
    public function test_line_rounding_and_header_form_one_balanced_postable_document(string $mode):void
    {
        $id=$this->invoice($mode);$table=$mode==='SALE'?'sales_invoices':'purchase_invoices';$fk=$mode==='SALE'?'sales_invoice_id':'purchase_invoice_id';$lineTable=$mode==='SALE'?'sales_invoice_lines':'purchase_invoice_lines';
        $inv=DB::table($table)->where('id',$id)->first();
        self::assertEquals((float)DB::table($lineTable)->where($fk,$id)->sum('base_total_before_vat'),(float)$inv->base_total_before_vat);
        $result=app(EnterpriseInvoiceService::class)->post($mode,1,$id,1,1);
        self::assertGreaterThan(0,$result['journal_entry_id']);
        $lines=DB::table('journal_entry_lines')->where('journal_entry_id',$result['journal_entry_id']);
        self::assertEquals((float)(clone $lines)->sum('debit'),(float)(clone $lines)->sum('credit'));
        self::assertSame('POSTED',DB::table($table)->where('id',$id)->value('document_status'));
    }
    private function readyShipment(string $mode='PURCHASE'):int
    {
        $id=DB::table('shipments')->insertGetId(['company_id'=>1,'branch_id'=>1,'shipment_number'=>'SYNTHETIC-S'.(DB::table('shipments')->count()+1),'shipment_type'=>$mode,'shipment_date'=>'2026-12-01','supplier_id'=>1,'customer_id'=>$mode==='SALE'?1:null,'currency_code'=>'USD','exchange_rate'=>'3.77','commercial_status'=>'READY','status'=>'READY','cost_allocation_method'=>'WEIGHT']);
        DB::table('shipment_items')->insert(['company_id'=>1,'shipment_id'=>$id,'item_id'=>2,'gross_qty_kg'=>10,'accepted_qty_kg'=>10,'qty_kg'=>10,'unit_price_per_kg'=>2,'unit_price'=>2000,'currency_code'=>'USD','exchange_rate'=>'3.77','total_before_vat'=>20,'total_after_vat'=>20,'base_total_before_vat'=>75.4,'base_total_after_vat'=>75.4,'sorting_order'=>1]);return $id;
    }
    public function test_foreign_shipment_cannot_be_silently_reinterpreted_in_base_currency():void
    {
        $sid=$this->readyShipment();
        try{$this->invoice('PURCHASE',['currency_code'=>'SAR','exchange_rate'=>1,'items'=>[],'shipment_ids'=>[$sid]]);self::fail('Currency mismatch accepted');}
        catch(\RuntimeException $e){self::assertStringContainsString('عملة',$e->getMessage());}
        self::assertSame(0,DB::table('purchase_invoices')->count());self::assertSame(0,DB::table('invoice_shipment_links')->count());self::assertSame('READY',DB::table('shipments')->where('id',$sid)->value('commercial_status'));
    }

    public function test_fx_correction_preserves_pricing_identities_and_physical_evidence():void
    {
        $sid=$this->readyShipment();
        DB::table('weighbridge_cards')->insert(['company_id'=>1,'branch_id'=>1,'shipment_id'=>$sid,'opened_at'=>'2026-12-01 08:00:00','card_number'=>'QA-W1','status'=>'CLOSED','net_weight_kg'=>10]);
        $card=(array)DB::table('weighbridge_cards')->first();$line=DB::table('shipment_items')->first();
        foreach([['SAR',1,20],['USD',3.77,75.4]]as[$code,$rate,$base]){
            app(ShipmentService::class)->save(['shipment_type'=>'PURCHASE','shipment_date'=>'2026-12-02','supplier_id'=>1,'currency_code'=>$code,'exchange_rate'=>$rate,'confirm_currency_repricing'=>true],1,1,1,$sid,1);
            $saved=DB::table('shipment_items')->first();self::assertEquals($base,(float)$saved->base_total_before_vat);self::assertSame($line->id,$saved->id);self::assertSame($line->accepted_qty_kg,$saved->accepted_qty_kg);self::assertSame($line->unit_price_per_kg,$saved->unit_price_per_kg);self::assertSame($card,(array)DB::table('weighbridge_cards')->first());
        }
        self::assertSame(0,DB::table('inventory_lots')->count());self::assertSame(0,DB::table('journal_entries')->count());self::assertSame(2,DB::table('audit_logs')->count());
    }
    public function test_priced_currency_change_without_explicit_acceptance_is_atomic():void
    {
        $sid=$this->readyShipment();$before=(array)DB::table('shipments')->first();
        try{app(ShipmentService::class)->save(['shipment_type'=>'PURCHASE','shipment_date'=>'2026-12-02','supplier_id'=>1,'currency_code'=>'SAR','exchange_rate'=>1],1,1,1,$sid,1);self::fail('Confirmation missing');}catch(\RuntimeException $e){self::assertStringContainsString('إقرار',$e->getMessage());}
        self::assertSame($before,(array)DB::table('shipments')->first());self::assertSame(0,DB::table('audit_logs')->count());
    }
    public function test_compatible_batch_links_once_and_rejects_repeated_create_without_orphans():void
    {
        $ids=[$this->readyShipment(),$this->readyShipment()];$id=$this->invoice('PURCHASE',['items'=>[],'shipment_ids'=>$ids]);
        self::assertSame(2,DB::table('purchase_invoice_lines')->where('purchase_invoice_id',$id)->count());self::assertSame(2,DB::table('invoice_shipment_links')->count());
        try{$this->invoice('PURCHASE',['items'=>[],'shipment_ids'=>array_reverse($ids)]);self::fail('Duplicate accepted');}catch(\RuntimeException $e){self::assertStringContainsString('مرتبطة بالفعل',$e->getMessage());}
        self::assertSame(1,DB::table('purchase_invoices')->count());self::assertSame(2,DB::table('invoice_shipment_links')->count());
    }
    public function test_failed_second_shipment_keeps_both_ready_and_rolls_back_all_links():void
    {
        $a=$this->readyShipment();$b=$this->readyShipment();DB::table('shipments')->where('id',$b)->update(['exchange_rate'=>4]);
        try{$this->invoice('PURCHASE',['items'=>[],'shipment_ids'=>[$a,$b]]);self::fail('Different rates accepted');}catch(\RuntimeException $e){self::assertStringContainsString('سعر صرف',$e->getMessage());}
        foreach(['purchase_invoices','purchase_invoice_lines','invoice_shipment_links','journal_entries','stock_movements']as$table)self::assertSame(0,DB::table($table)->count());self::assertSame(2,DB::table('shipments')->where('commercial_status','READY')->count());
    }
    public function test_header_discount_is_allocated_exactly_instead_of_rounding_it_away():void
    {
        $id=$this->invoice('PURCHASE',['discount_amount'=>'0.001']);self::assertEquals(0.001,(float)DB::table('purchase_invoice_lines')->where('purchase_invoice_id',$id)->sum('discount_amount'));
        app(EnterpriseInvoiceService::class)->post('PURCHASE',1,$id,1,1);self::assertSame(1,DB::table('journal_entries')->count());
    }
    public function test_positive_vat_mapping_is_required_and_no_financial_effect_survives_failure():void
    {
        $id=$this->invoice('PURCHASE',['items'=>[['item_id'=>1,'quantity'=>1,'unit_price'=>100,'vat_percent'=>15]]]);
        try{app(EnterpriseInvoiceService::class)->post('PURCHASE',1,$id,1,1);self::fail('Unmapped VAT posted');}catch(\RuntimeException $e){self::assertStringContainsString('ضريبة المدخلات',$e->getMessage());}
        self::assertSame('DRAFT',DB::table('purchase_invoices')->where('id',$id)->value('document_status'));foreach(['journal_entries','stock_movements','inventory_lots']as$table)self::assertSame(0,DB::table($table)->count());
    }
    public function test_preexisting_inconsistent_draft_is_rejected_before_inventory_or_journal():void
    {
        $id=$this->invoice();DB::table('purchase_invoices')->where('id',$id)->decrement('base_total_amount',0.001);
        try{app(EnterpriseInvoiceService::class)->post('PURCHASE',1,$id,1,1);self::fail('Inconsistent draft posted');}catch(\RuntimeException $e){self::assertStringContainsString('أعد حفظها',$e->getMessage());}
        self::assertSame(0,DB::table('journal_entries')->count());self::assertSame(0,DB::table('stock_movements')->count());
    }
    public function test_legacy_stock_purchase_posts_once_with_balanced_inventory_and_gl():void
    {
        $id=$this->invoice('PURCHASE',['items'=>[['item_id'=>2,'qty_kg'=>10,'price_unit'=>'KG','unit_price'=>2,'vat_percent'=>0]]]);$service=app(EnterpriseInvoiceService::class);$first=$service->post('PURCHASE',1,$id,1,1);$again=$service->post('PURCHASE',1,$id,1,1);
        self::assertSame($first['journal_entry_id'],$again['journal_entry_id']);self::assertSame(1,DB::table('inventory_lots')->count());self::assertSame(1,DB::table('stock_movements')->count());self::assertSame(1,DB::table('journal_entries')->count());self::assertEquals(75.4,(float)DB::table('inventory_lots')->value('base_cost'));
    }
    public function test_legacy_header_cost_is_not_lost_by_per_line_rounding():void
    {
        $id=$this->invoice('PURCHASE',['items'=>array_fill(0,3,['item_id'=>2,'qty_kg'=>1,'unit_price'=>1,'price_unit'=>'KG','vat_percent'=>0]),'transport_cost'=>'0.001']);
        app(EnterpriseInvoiceService::class)->post('PURCHASE',1,$id,1,1);
        self::assertEquals((float)DB::table('purchase_invoices')->where('id',$id)->value('base_total_before_vat'),(float)DB::table('inventory_lots')->sum('base_cost'));
    }
    public function test_tax_mapping_report_excludes_zero_and_exempt_and_identifies_each_positive_side():void
    {
        DB::table('tax_codes')->insert([['company_id'=>1,'tax_code'=>'QA0','tax_name'=>'Zero','rate'=>0,'is_active'=>1],['company_id'=>1,'tax_code'=>'QA15','tax_name'=>'Positive','rate'=>15,'is_active'=>1]]);
        $controller=app(\App\Http\Controllers\Api\FinancialSetupController::class);$method=new \ReflectionMethod($controller,'taxMappingIssues');$issues=$method->invoke($controller,1);
        self::assertCount(2,$issues);self::assertSame(['purchase_tax_account_id','sales_tax_account_id'],array_column($issues,'field'));self::assertSame(['QA15','QA15'],array_column($issues,'tax_code'));
    }
    public function test_enabled_currency_and_base_quote_are_enforced_even_for_direct_service_requests():void
    {
        foreach([['EUR',1],['SAR',2],['USD',0],['USD',INF]]as[$currency,$rate]){
            try{$this->invoice('PURCHASE',['currency_code'=>$currency,'exchange_rate'=>$rate]);self::fail('Invalid currency contract accepted');}catch(\RuntimeException $e){self::assertNotEmpty($e->getMessage());}
        }
        self::assertSame(0,DB::table('purchase_invoices')->count());self::assertSame(0,DB::table('purchase_invoice_lines')->count());
    }
    public function test_positive_vat_cannot_use_another_company_account():void
    {
        $tax=DB::table('tax_codes')->insertGetId(['company_id'=>1,'tax_code'=>'QA15','tax_name'=>'Positive','rate'=>15,'purchase_tax_account_id'=>21,'is_active'=>1]);
        $this->expectExceptionMessage('غير صالح');app(\App\Services\TaxEngineService::class)->taxAccount(1,$tax,'PURCHASE');
    }
    public static function taxModes():array{return [['PURCHASE',false],['PURCHASE',true],['SALE',false],['SALE',true]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('taxModes')]
    public function test_foreign_tax_discount_and_party_amounts_post_consistently(string $mode,bool $inclusive):void
    {
        foreach([[28,'LIABILITY','CREDIT'],[29,'ASSET','DEBIT']]as[$id,$type,$side])DB::table('accounts')->insert(['id'=>$id,'company_id'=>1,'account_code'=>'QA-VAT'.$id,'account_name'=>'Synthetic VAT','account_type'=>$type,'normal_side'=>$side,'allow_posting'=>1,'allow_cost_center'=>0]);
        DB::table('accounting_settings')->insert([['company_id'=>1,'setting_key'=>'VAT_INPUT_ACCOUNT','account_id'=>29],['company_id'=>1,'setting_key'=>'VAT_OUTPUT_ACCOUNT','account_id'=>28]]);DB::table('company_settings')->where('company_id',1)->update(['tax_inclusive_prices'=>$inclusive]);
        $id=$this->invoice($mode,['discount_amount'=>'10.001','items'=>array_fill(0,3,['item_id'=>1,'quantity'=>1,'unit_price'=>'100.001','vat_percent'=>15])]);
        $result=app(EnterpriseInvoiceService::class)->post($mode,1,$id,1,1);$table=$mode==='SALE'?'sales_invoices':'purchase_invoices';$inv=DB::table($table)->where('id',$id)->first();
        self::assertEquals(round((float)$inv->total_before_vat+(float)$inv->vat_amount,3),(float)$inv->total_amount);
        $journal=DB::table('journal_entry_lines')->where('journal_entry_id',$result['journal_entry_id']);self::assertEquals((float)(clone $journal)->sum('debit'),(float)(clone $journal)->sum('credit'));
        $party=(clone $journal)->whereNotNull('party_type')->first();self::assertEquals((float)$inv->total_amount,(float)($mode==='SALE'?$party->foreign_debit:$party->foreign_credit));self::assertEquals((float)$inv->base_total_amount,(float)($mode==='SALE'?$party->debit:$party->credit));
    }
    public function test_failure_after_line_insertion_rolls_back_invoice_links_and_number_allocation():void
    {
        $sid=$this->readyShipment();$lineWritten=false;
        DB::connection()->beforeExecuting(static function($sql)use(&$lineWritten){if(str_starts_with(strtolower($sql),'insert into `purchase_invoice_lines`'))$lineWritten=true;if(str_starts_with(strtolower($sql),'insert into `invoice_shipment_links`'))throw new \RuntimeException('SYNTHETIC_LINK_INSERT_FAILURE');});
        try{$this->invoice('PURCHASE',['shipment_ids'=>[$sid],'items'=>[]]);self::fail('Injected write failure ignored');}catch(\RuntimeException $e){self::assertSame('SYNTHETIC_LINK_INSERT_FAILURE',$e->getMessage());}
        self::assertTrue($lineWritten);foreach(['purchase_invoices','purchase_invoice_lines','invoice_shipment_links','document_sequences']as$table)self::assertSame(0,DB::table($table)->count());self::assertSame('READY',DB::table('shipments')->where('id',$sid)->value('commercial_status'));
    }
    public function test_created_invoice_is_visible_in_scoped_controller_list_and_detail_only():void
    {
        $sid=$this->readyShipment();$id=$this->invoice('PURCHASE',['shipment_ids'=>[$sid],'items'=>[]]);$controller=app(\App\Http\Controllers\Api\PurchaseInvoiceController::class);$ctx=app(\App\Services\Accounting\AccountingContext::class);
        $r=\Illuminate\Http\Request::create('/api/purchase-invoices','GET');$r->attributes->add(['tenant_company_id'=>1,'tenant_branch_id'=>1,'authenticated_user_id'=>1,'effective_role_code'=>'BRANCH_MANAGER']);
        self::assertCount(1,$controller->index($r,$ctx)->getData(true)['data']);$detail=$controller->show($r,$id,$ctx)->getData(true)['data'];self::assertSame($sid,(int)$detail['shipments'][0]['shipment_id']);
        $r->attributes->set('tenant_company_id',2);$r->attributes->set('tenant_branch_id',2);self::assertCount(0,$controller->index($r,$ctx)->getData(true)['data']);self::assertSame(404,$controller->show($r,$id,$ctx)->getStatusCode());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('modes')]
    public function test_appending_to_existing_draft_is_atomic_and_retains_its_existing_sources(string $mode):void
    {
        $a=$this->readyShipment($mode);$b=$this->readyShipment($mode);$id=$this->invoice($mode,['items'=>[],'shipment_ids'=>[$a]]);
        $input=['supplier_id'=>1,'customer_id'=>1,'invoice_date'=>'2026-12-01','currency_code'=>'USD','exchange_rate'=>3.77,'items'=>[],'shipment_ids'=>[$a,$b]];
        $service=app(EnterpriseInvoiceService::class);self::assertSame($id,$service->saveDraft($mode,$input,1,1,1,$id));
        $table=$mode==='SALE'?'sales_invoices':'purchase_invoices';$lineTable=$mode==='SALE'?'sales_invoice_lines':'purchase_invoice_lines';
        self::assertSame(1,DB::table($table)->count());self::assertSame(2,DB::table($lineTable)->count());self::assertSame(2,DB::table('invoice_shipment_links')->count());
        $before=serialize([DB::table($table)->get(),DB::table($lineTable)->get(),DB::table('invoice_shipment_links')->get()]);
        $c=$this->readyShipment($mode);DB::table('shipments')->where('id',$c)->update(['exchange_rate'=>4]);$input['shipment_ids'][]=$c;
        try{$service->saveDraft($mode,$input,1,1,1,$id);self::fail('Incompatible append accepted');}catch(\RuntimeException $e){self::assertStringContainsString('سعر صرف',$e->getMessage());}
        self::assertSame($before,serialize([DB::table($table)->get(),DB::table($lineTable)->get(),DB::table('invoice_shipment_links')->get()]));
        self::assertSame('READY',DB::table('shipments')->where('id',$c)->value('commercial_status'));
    }
    public function test_unbilled_party_and_date_correction_preserves_card_and_line_evidence():void
    {
        $sid=$this->readyShipment();DB::table('suppliers')->insert(['id'=>3,'company_id'=>1,'supplier_name'=>'Synthetic correction','scope_all_branches'=>1]);
        DB::table('weighbridge_cards')->insert(['company_id'=>1,'branch_id'=>1,'shipment_id'=>$sid,'opened_at'=>'2026-12-01 08:00:00','card_number'=>'QA-CORRECTION','status'=>'CLOSED','net_weight_kg'=>10]);
        $card=(array)DB::table('weighbridge_cards')->first();$line=(array)DB::table('shipment_items')->first();$number=DB::table('shipments')->where('id',$sid)->value('shipment_number');
        app(ShipmentService::class)->save(['shipment_type'=>'PURCHASE','shipment_date'=>'2026-12-02','supplier_id'=>3,'currency_code'=>'USD','exchange_rate'=>3.77,'notes'=>'Header correction only'],1,1,1,$sid,1);
        $saved=DB::table('shipments')->where('id',$sid)->first();self::assertSame(3,(int)$saved->supplier_id);self::assertSame('2026-12-02',$saved->shipment_date);self::assertSame($number,$saved->shipment_number);
        self::assertSame($card,(array)DB::table('weighbridge_cards')->first());self::assertSame($line,(array)DB::table('shipment_items')->first());self::assertSame(1,DB::table('audit_logs')->count());
    }
}
