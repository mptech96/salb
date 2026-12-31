<?php
namespace Tests\Unit;
use App\Services\Accounting\LegacyInvoiceHeaderCost;
final class LegacyInvoiceHeaderCostTest extends \PHPUnit\Framework\TestCase
{
    private function row(int $id,int $item,float $basis):object{return(object)['id'=>$id,'item_id'=>$item,'base_total_before_vat'=>$basis,'track_inventory_snapshot'=>1,'item_type_snapshot'=>'STOCK'];}
    public function test_per_item_gl_distribution_is_retained_and_last_lot_receives_the_residual():void
    {
        $r=LegacyInvoiceHeaderCost::shares([$this->row(1,7,10),$this->row(2,8,20),$this->row(3,7,10)],1.003);
        self::assertEquals([1=>0.251,3=>0.251,2=>0.501],$r);self::assertSame('1.003',number_format(array_sum($r),3,'.',''));
    }
    public function test_tiny_header_cost_is_never_lost_across_multiple_lots():void
    {$r=LegacyInvoiceHeaderCost::shares([$this->row(1,7,3.77),$this->row(2,7,3.77),$this->row(3,7,3.77)],0.004);self::assertEquals([1=>0.001,2=>0.001,3=>0.002],$r);}
    public function test_no_stock_value_does_not_manufacture_a_capitalization_basis():void
    {self::assertSame([],LegacyInvoiceHeaderCost::shares([$this->row(1,7,0)],1));}
}
