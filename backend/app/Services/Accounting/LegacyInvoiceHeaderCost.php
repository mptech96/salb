<?php
namespace App\Services\Accounting;

/** Reuses the legacy GL's per-item split; each item's final LOT receives its residual. */
final class LegacyInvoiceHeaderCost
{
    public static function shares(iterable $lines,float $amount):array
    {
        $groups=[];$basis=0.0;
        foreach($lines as $line){
            if((int)$line->track_inventory_snapshot!==1||strtoupper((string)$line->item_type_snapshot)==='SERVICE')continue;
            $value=round((float)$line->base_total_before_vat,3);if($value<=0)continue;
            $groups[$line->item_id][]=$line;$basis+=$value;
        }
        if($basis<=0||$amount<=0)return [];
        $out=[];$remaining=round($amount,3);$lastItem=array_key_last($groups);
        foreach($groups as $itemId=>$rows){
            $itemBasis=array_sum(array_map(fn($row)=>(float)$row->base_total_before_vat,$rows));
            $itemAmount=$itemId===$lastItem?$remaining:round($amount*$itemBasis/$basis,3);$remaining=round($remaining-$itemAmount,3);
            $lineRemaining=$itemAmount;$last=array_key_last($rows);
            foreach($rows as $index=>$row){
                $share=$index===$last?$lineRemaining:round($itemAmount*(float)$row->base_total_before_vat/$itemBasis,3);
                if($share<0)throw new \RuntimeException('تعذر توزيع تقريب تكلفة رأس الفاتورة بصورة غير سالبة؛ راجع بنود التكلفة.');
                $out[$row->id]=$share;$lineRemaining=round($lineRemaining-$share,3);
            }
        }
        if(abs(round(array_sum($out)-$amount,3))>0.0001)throw new \RuntimeException('توزيع تكلفة رأس الفاتورة لا يطابق المبلغ المحفوظ.');
        return $out;
    }
}
