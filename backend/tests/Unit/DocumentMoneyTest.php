<?php
namespace Tests\Unit;
use App\Services\DocumentMoney;
final class DocumentMoneyTest extends \PHPUnit\Framework\TestCase
{
    public function test_decimal_conversion_and_rounding_boundaries():void
    {
        self::assertSame('375.000',DocumentMoney::base('100','3.75'));self::assertSame('200.000',DocumentMoney::base('200','1'));self::assertSame('187.500',DocumentMoney::base('50','3.75'));self::assertSame('100.000',DocumentMoney::original('375','3.75'));self::assertSame('1075.000',DocumentMoney::sum(['500','375','200']));self::assertSame('0.301',DocumentMoney::round('0.3005'));self::assertSame('-0.301',DocumentMoney::round('-0.3005'));self::assertSame('0.300',DocumentMoney::round('0.30049999'));
    }
    public function test_invalid_decimal_values_are_rejected():void{foreach(['INF','NAN','1e20','',null,[],0,-1]as$value){try{DocumentMoney::positive($value);self::fail('Invalid accepted');}catch(\RuntimeException $e){self::assertNotEmpty($e->getMessage());}}}
}
