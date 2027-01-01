<?php
namespace Tests\Integration\Shipments;
use App\Services\ShipmentService;
use App\Services\ShipmentCostService;
use App\Services\FinancialAccountService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ShipmentCostCurrencyTest extends \Tests\TestCase
{
    protected function setUp():void
    {
        parent::setUp();require_once __DIR__.'/../../Support/UomStageAProof.php';require_once __DIR__.'/../../Support/UomOperationalLockFixture.php';
        \Tests\Support\UomStageAProof::guard();Schema::dropAllTables();\Tests\Support\UomOperationalLockFixture::install();
        DB::table('currencies')->insert(['currency_code'=>'USD','currency_name'=>'QA USD','is_active'=>1]);DB::table('company_currencies')->insert(['company_id'=>1,'currency_code'=>'USD','is_active'=>1]);DB::table('exchange_rates')->insert(['company_id'=>1,'currency_code'=>'USD','rate_to_base'=>'3.75','valid_from'=>'2026-01-01']);
        DB::table('expense_types')->insert(['id'=>1,'company_id'=>1,'type_name'=>'Synthetic transport','type_code'=>'QA','usage_type'=>'SHIPMENT','account_id'=>11,'affects_cost'=>0]);
    }
    protected function tearDown():void{DB::disconnect();parent::tearDown();}
    private function shipment(string $currency='USD'):int{return app(ShipmentService::class)->save(['branch_id'=>1,'shipment_type'=>'PURCHASE','shipment_date'=>'2026-12-01','supplier_id'=>1,'currency_code'=>$currency],1,1,1);}
    private function payload(int $shipment,string $currency='SAR',string $amount='200'):array{return ['company_id'=>1,'branch_id'=>1,'shipment_id'=>$shipment,'expense_type_id'=>1,'expense_date'=>'2026-12-01','original_amount'=>$amount,'currency_code'=>$currency,'payment_status'=>'UNPAID','capitalizable'=>false,'created_by'=>1];}
    public static function matrix():array{return [['SAR','SAR','200','200.000'],['USD','SAR','200','200.000'],['SAR','USD','50','187.500'],['USD','USD','50','187.500']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('matrix')]
    public function test_cost_currency_is_independent_and_converted_once(string $shipmentCurrency,string $currency,string $original,string $expected):void
    {
        $sid=$this->shipment($shipmentCurrency);$id=app(ShipmentCostService::class)->storeDraft($this->payload($sid,$currency,$original));$row=DB::table('shipment_costs')->where('id',$id)->first();self::assertSame($expected,$row->amount);self::assertSame(number_format((float)$original,3,'.',''),$row->foreign_amount);self::assertSame($currency,$row->currency_code);self::assertSame(0,DB::table('journal_entries')->count());
    }
    public function test_base_currency_cannot_inherit_foreign_shipment_quote():void
    {
        $sid=$this->shipment();$input=$this->payload($sid);$input['exchange_rate']='3.75';
        try{app(ShipmentCostService::class)->storeDraft($input);self::fail('Inherited foreign quote accepted');}catch(\RuntimeException $e){self::assertStringContainsString('العملة الأساسية',$e->getMessage());}self::assertSame(0,DB::table('shipment_costs')->count());
    }
    public function test_multiple_currencies_sum_in_base_and_reopen_does_not_convert_again():void
    {
        $sid=$this->shipment();$service=app(ShipmentCostService::class);
        foreach([['SAR','500'],['USD','100'],['SAR','200']]as[$currency,$amount])$service->storeDraft($this->payload($sid,$currency,$amount));
        self::assertSame('1075.000',DB::table('shipment_costs')->sum('amount'));
        $id=(int)DB::table('shipment_costs')->where('currency_code','USD')->value('id');$before=(array)DB::table('shipment_costs')->where('id',$id)->first();
        $service->updateDraft(1,$id,['notes'=>'No money edit'],1);$after=DB::table('shipment_costs')->where('id',$id)->first();self::assertSame($before['amount'],$after->amount);self::assertSame($before['foreign_amount'],$after->foreign_amount);self::assertSame($before['exchange_rate'],$after->exchange_rate);
        $summary=$service->summary(1,1,$sid);$cost=$summary['costs']->firstWhere('id',$id);self::assertSame('100.000',$cost->original_amount);self::assertSame('375.000',$cost->base_amount);
    }
    public function test_currency_change_requires_explicit_mode_and_original_amount():void
    {
        $sid=$this->shipment();$service=app(ShipmentCostService::class);$id=$service->storeDraft($this->payload($sid,'SAR','187.5'));
        foreach([['currency_code'=>'USD'],['currency_code'=>'USD','currency_change_mode'=>'REENTER']]as$input){try{$service->updateDraft(1,$id,$input,1);self::fail('Ambiguous change accepted');}catch(\RuntimeException $e){self::assertNotEmpty($e->getMessage());}self::assertSame('SAR',DB::table('shipment_costs')->where('id',$id)->value('currency_code'));}
        $service->updateDraft(1,$id,['currency_code'=>'USD','currency_change_mode'=>'PRESERVE_BASE'],1);$row=DB::table('shipment_costs')->where('id',$id)->first();self::assertSame('50.000',$row->foreign_amount);self::assertSame('187.500',$row->amount);
        $service->updateDraft(1,$id,['currency_code'=>'SAR','currency_change_mode'=>'REENTER','original_amount'=>'200'],1);self::assertSame('200.000',DB::table('shipment_costs')->where('id',$id)->value('amount'));
    }
    public function test_invalid_and_disabled_quotes_never_save_a_cost():void
    {
        $sid=$this->shipment();$service=app(ShipmentCostService::class);
        foreach(['0','-1','NAN','INF']as$rate){$input=$this->payload($sid,'USD','50');$input['exchange_rate']=$rate;try{$service->storeDraft($input);self::fail('Bad rate accepted');}catch(\RuntimeException $e){self::assertNotEmpty($e->getMessage());}}
        DB::table('company_currencies')->where('company_id',1)->where('currency_code','USD')->update(['is_active'=>0]);try{$service->storeDraft($this->payload($sid,'USD','50'));self::fail('Disabled currency accepted');}catch(\RuntimeException $e){self::assertStringContainsString('غير مفعلة',$e->getMessage());}self::assertSame(0,DB::table('shipment_costs')->count());
    }
    public function test_manual_quote_requires_financial_permission_and_historical_quote_is_retained():void
    {
        $money=app(FinancialAccountService::class);try{$money->documentQuote(1,'USD','2026-12-01','4',2);self::fail('Foreign-company actor accepted');}catch(\RuntimeException $e){self::assertStringContainsString('صلاحية',$e->getMessage());}
        DB::table('roles')->insert(['id'=>1,'role_code'=>'COMPANY_OWNER','role_name'=>'QA owner','is_active'=>1]);DB::table('user_roles')->insert(['company_id'=>1,'user_id'=>1,'role_id'=>1,'is_active'=>1]);self::assertSame('4.0000000000',$money->documentQuote(1,'USD','2026-12-01','4',1));
        $previous=(object)['currency_code'=>'USD','exchange_rate'=>'3.75','expense_date'=>'2026-12-01'];DB::table('exchange_rates')->where('company_id',1)->update(['rate_to_base'=>4]);self::assertSame('3.7500000000',$money->documentQuote(1,'USD','2026-12-01','3.75',null,$previous));
    }
}
