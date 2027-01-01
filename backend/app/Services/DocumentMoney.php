<?php
namespace App\Services;

/** Decimal money boundaries. Rates are base-currency units per one original unit. */
final class DocumentMoney
{
    public static function decimal(mixed $value):string
    {
        if(is_float($value)){if(!is_finite($value))throw new \RuntimeException('القيمة المالية غير صالحة.');$value=rtrim(rtrim(sprintf('%.12F',$value),'0'),'.');}
        if(is_int($value))$value=(string)$value;
        if(!is_string($value)||!preg_match('/^-?\d{1,18}(?:\.\d{1,18})?$/D',$value))throw new \RuntimeException('أدخل قيمة عشرية مالية صالحة.');
        return $value;
    }
    public static function round(mixed $value,int $scale=3):string
    {
        $value=self::decimal($value);$half='0.'.str_repeat('0',$scale).'5';
        return bcadd($value,bccomp($value,'0',18)<0?'-'.$half:$half,$scale);
    }
    public static function positive(mixed $value):string
    {
        $value=self::decimal($value);if(bccomp($value,'0',18)<=0)throw new \RuntimeException('القيمة المالية يجب أن تكون أكبر من صفر.');return $value;
    }
    public static function base(mixed $original,mixed $rate):string{return self::round(bcmul(self::decimal($original),self::positive($rate),18));}
    public static function original(mixed $base,mixed $rate,int $scale=3):string{return self::round(bcdiv(self::decimal($base),self::positive($rate),18),$scale);}
    public static function convert(mixed $amount,mixed $sourceRate,mixed $invoiceRate,int $scale=6):string
    {return self::round(bcdiv(bcmul(self::decimal($amount),self::positive($sourceRate),18),self::positive($invoiceRate),18),$scale);}
    public static function sum(iterable $values):string{$sum='0';foreach($values as$value)$sum=bcadd($sum,self::decimal($value),18);return self::round($sum);}
}
