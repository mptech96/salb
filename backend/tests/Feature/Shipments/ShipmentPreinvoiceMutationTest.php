<?php
namespace Tests\Feature\Shipments;

use App\Http\Controllers\Api\ShipmentController;
use App\Http\Middleware\EnsureRoutePermission;
use App\Services\Accounting\AccountingContext;
use App\Services\ShipmentMutationPolicy;
use App\Services\ShipmentService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Synthetic rows only. No application env or production database may enter this fixture. */
class ShipmentPreinvoiceMutationTest extends \Tests\TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if(DB::connection()->getDriverName()==='mysql'){
            self::assertSame('127.0.0.1',DB::connection()->getConfig('host'));
            self::assertSame('3339',(string)DB::connection()->getConfig('port'));
            self::assertMatchesRegularExpression('/^sulb_ship_test_[a-f0-9]{16}$/D',DB::connection()->getDatabaseName());
        }else{self::assertSame('sqlite',DB::connection()->getDriverName());self::assertSame(':memory:',DB::connection()->getDatabaseName());}
        Schema::dropAllTables();
        // Structural fixture uses committed column names; never loads a snapshot's data.
        $sql=file_get_contents(database_path('schema/mysql-schema.sql'));
        $tables=['currencies','company_currencies','exchange_rates','companies','branches','suppliers','customers','drivers','cars','items','tax_codes','company_settings','entity_addresses','expense_types','financial_accounts','shipments','shipment_items','shipment_costs','weighbridge_cards','shipment_weights','weighbridge_card_item_allocations','invoice_shipment_links','purchase_invoice_shipments','purchase_invoice_lines','sales_invoice_lines','purchase_invoices','sales_invoices','inventory_lots','inventory_operation_lines','sales_line_lot_sources','shipment_adjustments','shipment_cost_distribution','shipment_item_sources','expenses','journal_entries','vouchers','audit_logs'];
        foreach($tables as $table){
            self::assertSame(1,preg_match('/CREATE TABLE `'.preg_quote($table,'/').'` \\((.*?)\\) ENGINE/s',$sql,$match),$table);
            preg_match_all('/^  `([^`]+)` ([^\\r\\n]+)/m',$match[1],$fields,PREG_SET_ORDER);
            Schema::create($table,function(Blueprint $t)use($fields){foreach($fields as $field){
                [$all,$name,$type]=$field;
                if($name==='id'){$t->id();continue;}
                if(preg_match('/^(?:bigint|int|smallint|tinyint)/',$type))$column=$t->unsignedBigInteger($name);
                elseif(str_starts_with($type,'decimal'))$column=$t->decimal($name,24,6);
                elseif(preg_match('/^varchar\\((\\d+)\\)/',$type,$len))$column=$t->string($name,(int)$len[1]);
                else $column=$t->text($name);
                $column->nullable();
            }});
        }
        foreach(['shipment_items','shipment_costs','weighbridge_cards','shipment_weights','weighbridge_card_item_allocations'] as $table)Schema::table($table,fn(Blueprint $t)=>$t->foreign('shipment_id')->references('id')->on('shipments')->restrictOnDelete());
        Schema::table('shipment_weights',fn(Blueprint $t)=>$t->foreign('weighbridge_card_id')->references('id')->on('weighbridge_cards')->restrictOnDelete());
        Schema::table('weighbridge_card_item_allocations',fn(Blueprint $t)=>$t->foreign('shipment_item_id')->references('id')->on('shipment_items')->restrictOnDelete());
        DB::table('companies')->insert([['id'=>1,'company_name'=>'Shipment test only'],['id'=>2,'company_name'=>'Other synthetic tenant']]);
        DB::table('branches')->insert([['id'=>1,'company_id'=>1,'branch_name'=>'Synthetic A','is_active'=>1],['id'=>2,'company_id'=>1,'branch_name'=>'Synthetic B','is_active'=>1],['id'=>3,'company_id'=>2,'branch_name'=>'Other','is_active'=>1]]);
        DB::table('currencies')->insert([['currency_code'=>'SAR','currency_name'=>'Synthetic SAR','is_active'=>1],['currency_code'=>'USD','currency_name'=>'Synthetic USD','is_active'=>1]]);
        DB::table('company_currencies')->insert([['company_id'=>1,'currency_code'=>'SAR','is_active'=>1,'is_base'=>1],['company_id'=>1,'currency_code'=>'USD','is_active'=>1,'is_base'=>0]]);
        DB::table('company_settings')->insert(['company_id'=>1,'base_currency_code'=>'SAR','currency_code'=>'SAR']);
        DB::table('shipments')->insert(['id'=>1,'company_id'=>1,'branch_id'=>1,'shipment_number'=>'SHP-TEST-1','shipment_type'=>'PURCHASE','shipment_date'=>'2026-12-01','commercial_status'=>'DRAFT','status'=>'DRAFT','currency_code'=>'SAR','exchange_rate'=>1,'cost_allocation_method'=>'WEIGHT']);
    }

    protected function payload(array $changes=[]): array
    {return array_replace(['branch_id'=>1,'shipment_type'=>'PURCHASE','shipment_date'=>'2026-12-02','currency_code'=>'SAR','exchange_rate'=>1,'cost_allocation_method'=>'WEIGHT','notes'=>'Synthetic correction'],$changes);}
    protected function card(string $status='CLOSED'): void
    {
        DB::table('weighbridge_cards')->insert(['id'=>1,'company_id'=>1,'branch_id'=>1,'shipment_id'=>1,'card_number'=>'WB-TEST','status'=>$status,'net_weight_kg'=>120,'plate_snapshot'=>'UNCHANGED','party_snapshot'=>'ORIGINAL','linked_at'=>'2026-12-01 10:00:00','linked_by'=>7]);
        DB::table('shipment_weights')->insert(['id'=>1,'company_id'=>1,'branch_id'=>1,'shipment_id'=>1,'weighbridge_card_id'=>1,'weight_kg'=>120,'event_type'=>'LOADED']);
    }
    protected function rejects(callable $work,string $part=''): void
    {try{$work();self::fail('Expected protected rejection');}catch(\RuntimeException $e){self::assertNotEmpty($e->getMessage());if($part!=='')self::assertStringContainsString($part,$e->getMessage());}}
    protected function update(array $changes=[]): int
    {return app(ShipmentService::class)->save($this->payload($changes),1,1,7,1,1);}
    protected function deleteShipment(): void {app(ShipmentService::class)->deleteDraft(1,1,1,7);}
    protected function requestMutation(string $method,array $data=[],int $company=1,int $branch=1,array $permissions=['shipments.prepare','shipments.delete']): \Symfony\Component\HttpFoundation\Response
    {
        $request=Request::create('/api/shipments/1',$method,$data);
        $request->attributes->add(['tenant_company_id'=>$company,'tenant_branch_id'=>$branch,'authenticated_user_id'=>7,'effective_role_code'=>'BRANCH_MANAGER','actual_role_code'=>'BRANCH_MANAGER','permission_codes'=>$permissions]);
        $route=(new Route([$method],'api/shipments/{shipment}',fn()=>null))->name($method==='DELETE'?'shipments.destroy':'shipments.update');
        $request->setRouteResolver(fn()=>$route);$this->app->instance('request',$request);
        return app(EnsureRoutePermission::class)->handle($request,function($r)use($method){$controller=app(ShipmentController::class);return $method==='DELETE'?$controller->destroy($r,1,app(AccountingContext::class),app(ShipmentService::class)):$controller->update($r,1,app(AccountingContext::class),app(ShipmentService::class));});
    }

    public function test_date_update_preserves_identity_and_records_audit(): void
    {self::assertSame(1,$this->update());self::assertSame('2026-12-02',DB::table('shipments')->value('shipment_date'));self::assertSame('SHP-TEST-1',DB::table('shipments')->value('shipment_number'));self::assertSame(1,DB::table('shipments')->count());self::assertSame('UPDATE',DB::table('audit_logs')->value('action_type'));}
    public function test_open_and_closed_card_corrections_leave_physical_evidence_unchanged(): void
    {foreach(['OPEN','CLOSED'] as $status){if(DB::table('weighbridge_cards')->exists()){DB::table('shipment_weights')->delete();DB::table('weighbridge_cards')->delete();}$this->card($status);$before=(array)DB::table('weighbridge_cards')->first();$this->update();self::assertSame($before,(array)DB::table('weighbridge_cards')->first());self::assertEquals(120,DB::table('shipment_weights')->value('weight_kg'));}}
    public function test_physical_ownership_fields_stay_restricted_after_operation_starts(): void
    {$this->card('OPEN');foreach([['shipment_type'=>'SALE'],['cost_allocation_method'=>'MANUAL_COST']]as$change)$this->rejects(fn()=>$this->update($change));$this->rejects(fn()=>app(ShipmentService::class)->save($this->payload(['branch_id'=>2]),1,2,7,1,null));self::assertSame(0,DB::table('audit_logs')->count());}
    public function test_delete_without_cards_removes_only_owned_draft_rows(): void
    {DB::table('shipment_items')->insert(['id'=>1,'company_id'=>1,'shipment_id'=>1,'item_id'=>1]);DB::table('shipment_costs')->insert(['id'=>1,'company_id'=>1,'branch_id'=>1,'shipment_id'=>1,'cost_status'=>'DRAFT']);$this->deleteShipment();self::assertSame(0,DB::table('shipments')->count());self::assertSame(0,DB::table('shipment_items')->count());self::assertSame(0,DB::table('shipment_costs')->count());self::assertSame('DELETE',DB::table('audit_logs')->value('action_type'));$this->rejects(fn()=>$this->deleteShipment());self::assertSame(1,DB::table('audit_logs')->count());}
    public static function cardStates(): array{return [['OPEN'],['CLOSED']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('cardStates')]
    public function test_delete_retains_cards_readings_snapshots_and_other_shipments(string $status): void
    {$this->card($status);DB::table('shipments')->insert(['id'=>2,'company_id'=>1,'branch_id'=>1,'shipment_number'=>'KEEP']);DB::table('weighbridge_cards')->insert(['id'=>2,'company_id'=>1,'branch_id'=>1,'shipment_id'=>2,'card_number'=>'KEEP']);DB::table('shipment_items')->insert(['id'=>1,'company_id'=>1,'shipment_id'=>1,'item_id'=>1]);DB::table('weighbridge_card_item_allocations')->insert(['company_id'=>1,'branch_id'=>1,'shipment_id'=>1,'weighbridge_card_id'=>1,'shipment_item_id'=>1,'item_id'=>1]);$this->deleteShipment();self::assertSame(2,DB::table('weighbridge_cards')->count());self::assertNull(DB::table('weighbridge_cards')->where('id',1)->value('shipment_id'));self::assertSame('UNCHANGED',DB::table('weighbridge_cards')->where('id',1)->value('plate_snapshot'));self::assertNull(DB::table('shipment_weights')->value('shipment_id'));self::assertEquals(120,DB::table('shipment_weights')->value('weight_kg'));self::assertSame(0,DB::table('weighbridge_card_item_allocations')->count());$audit=json_decode(DB::table('audit_logs')->value('description'),true,512,JSON_THROW_ON_ERROR);self::assertEquals(7,$audit['after']['card_links_before_detach'][0]['linked_by']);self::assertSame('2026-12-01 10:00:00',$audit['after']['card_links_before_detach'][0]['linked_at']);self::assertEquals(2,DB::table('weighbridge_cards')->where('id',2)->value('shipment_id'));if(DB::connection()->getDriverName()==='sqlite')self::assertSame([],DB::select('PRAGMA foreign_key_check'));}
    public function test_all_invoice_relations_block_even_drafts_and_spoofed_status(): void
    {foreach(['invoice_shipment_links','purchase_invoice_shipments','purchase_invoice_lines','sales_invoice_lines']as$table){DB::table($table)->insert(['company_id'=>1,'shipment_id'=>1]);$this->rejects(fn()=>$this->update());$this->rejects(fn()=>$this->deleteShipment());DB::table($table)->delete();}DB::table('shipments')->where('id',1)->update(['purchase_invoice_id'=>999]);$this->rejects(fn()=>$this->deleteShipment());self::assertSame(1,DB::table('shipments')->count());}
    public function test_line_only_and_card_only_billing_evidence_is_not_lost(): void
    {$this->card();DB::table('shipment_items')->insert(['id'=>1,'company_id'=>1,'shipment_id'=>1,'item_id'=>1]);DB::table('sales_invoice_lines')->insert(['company_id'=>1,'shipment_item_id'=>1]);$this->rejects(fn()=>$this->update());DB::table('sales_invoice_lines')->delete();DB::table('sales_invoices')->insert(['company_id'=>1,'weighbridge_card_id'=>1,'document_status'=>'DRAFT']);$this->rejects(fn()=>$this->deleteShipment());}
    public function test_posted_cost_inventory_and_unknown_attachment_refs_block(): void
    {DB::table('shipment_costs')->insert(['id'=>1,'company_id'=>1,'shipment_id'=>1,'cost_status'=>'POSTED']);$this->rejects(fn()=>$this->deleteShipment());DB::table('shipment_costs')->delete();DB::table('inventory_lots')->insert(['company_id'=>1,'shipment_id'=>1]);$this->rejects(fn()=>$this->deleteShipment());DB::table('inventory_lots')->delete();Schema::create('synthetic_attachments',fn(Blueprint$t)=>[$t->id(),$t->unsignedBigInteger('shipment_id')]);DB::table('synthetic_attachments')->insert(['shipment_id'=>1]);$this->rejects(fn()=>$this->deleteShipment());self::assertSame(1,DB::table('synthetic_attachments')->count());}
    public function test_unknown_foreign_key_alias_never_cascades(): void
    {Schema::create('synthetic_external',fn(Blueprint$t)=>[$t->id(),$t->unsignedBigInteger('parent_alias'),$t->foreign('parent_alias')->references('id')->on('shipments')->cascadeOnDelete()]);DB::table('synthetic_external')->insert(['parent_alias'=>1]);$this->rejects(fn()=>$this->deleteShipment());self::assertSame(1,DB::table('synthetic_external')->count());}
    public function test_failed_audit_rolls_back_entire_delete(): void
    {$this->card();Schema::drop('audit_logs');try{$this->deleteShipment();self::fail('Audit must be durable');}catch(\Illuminate\Database\QueryException){}self::assertSame(1,DB::table('shipments')->count());self::assertEquals(1,DB::table('weighbridge_cards')->value('shipment_id'));}
    public function test_missing_billing_schema_and_cross_tenant_child_are_fail_closed(): void
    {DB::table('shipment_items')->insert(['company_id'=>2,'shipment_id'=>1]);$this->rejects(fn()=>$this->deleteShipment());DB::table('shipment_items')->delete();Schema::drop('invoice_shipment_links');$this->rejects(fn()=>$this->update());}
    public function test_permissions_and_source_tenant_branch_are_checked_on_actual_controller(): void
    {self::assertSame(403,$this->requestMutation('PUT',$this->payload(),1,1,[])->getStatusCode());self::assertSame(403,$this->requestMutation('DELETE',[],1,1,[])->getStatusCode());self::assertSame(422,$this->requestMutation('PUT',$this->payload(['branch_id'=>2]))->getStatusCode());self::assertSame(422,$this->requestMutation('DELETE',[],2,3)->getStatusCode());self::assertSame(422,$this->requestMutation('DELETE',[],1,2)->getStatusCode());self::assertSame(422,$this->requestMutation('PUT',$this->payload(),2,3)->getStatusCode());self::assertSame(422,$this->requestMutation('PUT',$this->payload(),1,2)->getStatusCode());$detail=app(ShipmentService::class)->details(1,1,1);self::assertTrue($detail['mutation_policy']['can_edit']);$response=$this->requestMutation('PUT',$this->payload());self::assertSame(200,$response->getStatusCode(),$response->getContent());}
    public function test_policy_is_false_for_draft_invoice_and_ready_updates_revalidate(): void
    {DB::table('shipments')->where('id',1)->update(['commercial_status'=>'READY','status'=>'READY','ready_by'=>7]);$this->update();self::assertSame('DRAFT',DB::table('shipments')->value('commercial_status'));self::assertNull(DB::table('shipments')->value('ready_by'));DB::table('invoice_shipment_links')->insert(['company_id'=>1,'shipment_id'=>1]);$policy=app(ShipmentMutationPolicy::class)->forDisplay(DB::table('shipments')->first());self::assertFalse($policy['can_edit']);self::assertFalse($policy['can_delete']);}
    public function test_unstarted_shipment_can_change_branch_type_and_party_without_new_identity(): void
    {
        DB::table('customers')->insert(['id'=>1,'company_id'=>1,'customer_name'=>'Synthetic customer','scope_all_branches'=>1,'is_active'=>1]);
        app(ShipmentService::class)->save($this->payload(['branch_id'=>2,'shipment_type'=>'SALE','customer_id'=>1]),1,2,7,1,null);
        $row=DB::table('shipments')->first();self::assertSame('SHP-TEST-1',$row->shipment_number);self::assertEquals(2,$row->branch_id);self::assertSame('SALE',$row->shipment_type);self::assertEquals(1,$row->customer_id);self::assertSame(1,DB::table('shipments')->count());
    }
    public function test_foreign_branch_default_car_is_rejected(): void
    {DB::table('cars')->insert(['id'=>1,'company_id'=>1,'branch_id'=>2,'plate_number'=>'Synthetic','is_active'=>1]);$this->rejects(fn()=>$this->update(['car_id'=>1]));}
    public function test_billed_draft_controller_rejects_put_and_delete_without_changing_invoice(): void
    {DB::table('purchase_invoices')->insert(['id'=>1,'company_id'=>1,'document_status'=>'DRAFT']);DB::table('invoice_shipment_links')->insert(['company_id'=>1,'shipment_id'=>1,'invoice_type'=>'PURCHASE','invoice_id'=>1]);self::assertSame(422,$this->requestMutation('PUT',$this->payload())->getStatusCode());self::assertSame(422,$this->requestMutation('DELETE')->getStatusCode());self::assertSame('DRAFT',DB::table('purchase_invoices')->value('document_status'));self::assertSame(1,DB::table('invoice_shipment_links')->count());self::assertSame(0,DB::table('audit_logs')->count());}
    public function test_dangling_allocation_to_another_card_prevents_any_delete(): void
    {$this->card();DB::table('weighbridge_cards')->insert(['id'=>2,'company_id'=>1,'branch_id'=>1,'card_number'=>'INDEPENDENT']);DB::table('weighbridge_card_item_allocations')->insert(['company_id'=>1,'shipment_id'=>1,'weighbridge_card_id'=>2]);$this->rejects(fn()=>$this->deleteShipment());self::assertSame(2,DB::table('weighbridge_cards')->count());self::assertSame(1,DB::table('shipments')->count());}

    public function test_shared_or_inconsistent_card_sources_are_not_detached(): void
    {$this->card();DB::table('shipments')->insert(['id'=>2,'company_id'=>1,'branch_id'=>1]);DB::table('shipment_weights')->insert(['company_id'=>1,'branch_id'=>1,'shipment_id'=>2,'weighbridge_card_id'=>1,'weight_kg'=>9]);$this->rejects(fn()=>$this->deleteShipment());self::assertEquals(1,DB::table('weighbridge_cards')->value('shipment_id'));self::assertSame(2,DB::table('shipment_weights')->count());}
    public function test_unknown_cost_state_blocks_without_deleting_it(): void
    {DB::table('shipment_costs')->insert(['id'=>1,'company_id'=>1,'shipment_id'=>1,'cost_status'=>null]);$this->rejects(fn()=>$this->deleteShipment());self::assertSame(1,DB::table('shipment_costs')->count());}

    public function test_existing_preparation_can_change_cost_basis_but_not_card_ownership_fields(): void
    {$this->card();$old=DB::table('shipments')->first();$header=(array)$old;$header['cost_allocation_method']='RELATIVE_VALUE';$policy=app(ShipmentMutationPolicy::class);$policy->assertHeaderChanges($old,$header,true);self::assertSame('WEIGHT',DB::table('shipments')->value('cost_allocation_method'));$this->rejects(fn()=>$policy->assertHeaderChanges($old,$header,false));$header['branch_id']=2;$this->rejects(fn()=>$policy->assertHeaderChanges($old,$header,true));}

    public function test_generic_expense_cannot_create_an_unlocked_protected_shipment_reference(): void
    {
        foreach(['SHIPMENT','SHIPMENT_COST','SHIPMENT_ITEM']as$kind){
            $request=Request::create('/api/expenses','POST',['branch_id'=>1,'expense_type_id'=>1,'expense_date'=>'2026-12-01','scope_type'=>'GENERAL','reference_type'=>$kind,'reference_id'=>1,'amount'=>10,'payment_status'=>'UNPAID']);
            $request->attributes->add(['tenant_company_id'=>1,'tenant_branch_id'=>1,'authenticated_user_id'=>7,'effective_role_code'=>'BRANCH_MANAGER']);$this->app->instance('request',$request);
            $response=app(\App\Http\Controllers\Api\ExpenseController::class)->store($request,app(\App\Services\Accounting\AccountingEngine::class),app(AccountingContext::class),app(\App\Services\FinancialAccountService::class));
            self::assertSame(422,$response->getStatusCode(),$response->getContent());
        }
        self::assertSame(0,DB::table('expenses')->count());
    }

    public function test_internal_or_transfer_party_cannot_escape_tenant_validation(): void
    {DB::table('suppliers')->insert(['id'=>91,'company_id'=>2,'supplier_name'=>'Other tenant','scope_all_branches'=>1,'is_active'=>1]);foreach(['TRANSFER','INTERNAL']as$type)$this->rejects(fn()=>$this->update(['shipment_type'=>$type,'supplier_id'=>91]));self::assertSame('PURCHASE',DB::table('shipments')->value('shipment_type'));}

}
