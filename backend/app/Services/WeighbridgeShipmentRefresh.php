<?php

namespace App\Services;

use App\Services\Uom\OperationalDocument;
use Illuminate\Support\Facades\DB;

/** Recomputes mutable physical preparation only; never modifies an invoice or stock LOT. */
final class WeighbridgeShipmentRefresh
{
    public function afterRemoval(int $company, int $shipment): void
    {
        $head = DB::table('shipments')->where('company_id', $company)->where('id', $shipment)->lockForUpdate()->first();
        $lines = DB::table('shipment_items')->where('company_id', $company)->where('shipment_id', $shipment)->orderBy('id')->lockForUpdate()->get();
        $cards = DB::table('weighbridge_cards')->where('company_id', $company)->where('shipment_id', $shipment)->where('status', 'CLOSED')->orderBy('id')->lockForUpdate()->get();
        $weights = [];
        foreach ($cards as $card) {
            if ($card->item_id) {
                $matching = $lines->where('item_id', $card->item_id);
                if ($matching->count() > 1) {
                    throw new \RuntimeException('توجد بنود متعددة للمادة؛ وثق توزيع الوزن على البنود قبل حذف الكرت.');
                }if ($matching->count() === 1) {
                    $id = $matching->first()->id;
                    $weights[$id] = bcadd($weights[$id] ?? '0', (string) $card->net_weight_kg, 3);
                }
            } else {
                foreach (DB::table('weighbridge_card_item_allocations')->where('company_id', $company)->where('shipment_id', $shipment)->where('weighbridge_card_id', $card->id)->get() as $allocation) {
                    $id = $allocation->shipment_item_id;
                    if (! $id || ! $lines->contains('id', $id)) {
                        throw new \RuntimeException('توزيع أحد الكروت المتبقية غير مكتمل؛ أوقف الحذف.');
                    }$weights[$id] = bcadd($weights[$id] ?? '0', (string) $allocation->gross_qty_kg, 3);
                }
            }
        }
        foreach ($lines as $line) {
            $gross = $weights[$line->id] ?? '0.000';
            if (OperationalDocument::isBase($line)) {
                DB::table('shipment_items')->where('id', $line->id)->where('company_id', $company)->update(['actual_weight_kg' => bccomp($gross, '0', 3) > 0 ? $gross : null, 'updated_at' => now()]);

                continue;
            }
            if (bccomp((string) $line->deduction_qty_kg, $gross, 3) > 0) {
                throw new \RuntimeException('الوزن المتبقي أقل من الخصم اليدوي؛ راجع الخصم صراحةً قبل حذف الكرت دون تغييره تلقائيًا.');
            }$ded = (string) $line->deduction_qty_kg;
            $accepted = bcsub($gross, $ded, 3);
            $pricing = app(ShipmentCommercialPolicy::class);
            $price = $pricing->preliminaryPrice($line) ?? '0';
            $quantity = $pricing->priceUnit($line) === 'TON' ? bcdiv($accepted, '1000', 6) : $accepted;
            $value = DocumentMoney::round(bcmul($quantity, $price, 18));
            if (bccomp((string) $line->discount_amount, $value, 3) > 0) {
                throw new \RuntimeException('قيمة الوزن المتبقي أقل من الخصم المالي؛ راجعه صراحةً قبل حذف الكرت.');
            }
            $tax = app(TaxEngineService::class)->decimalLine($company, $value, $line->discount_amount, $line->tax_code_id ? (int) $line->tax_code_id : null, $head->shipment_date, $head->shipment_type === 'SALE' ? 'SALES' : 'PURCHASE', (float) $line->vat_percent);
            $rate = $line->exchange_rate;
            $base = DocumentMoney::base($tax['total_before_vat'], $rate);
            $vat = DocumentMoney::base($tax['vat_amount'], $rate);
            DB::table('shipment_items')->where('company_id', $company)->where('id', $line->id)->update(['weighed_qty_kg' => $gross, 'gross_qty_kg' => $gross, 'gross_weight' => bcdiv($gross, '1000', 6), 'deduction_qty_kg' => $ded, 'deduction_weight' => bcdiv($ded, '1000', 6), 'accepted_qty_kg' => $accepted, 'qty_kg' => $accepted, 'inventory_qty_kg' => $accepted, 'remaining_qty_kg' => $accepted, 'remaining_qty' => bcdiv($accepted, '1000', 6), 'net_weight' => bcdiv($accepted, '1000', 6), 'total_before_vat' => $tax['total_before_vat'], 'vat_amount' => $tax['vat_amount'], 'total_after_vat' => $tax['total_after_vat'], 'line_total' => $tax['line_total'], 'base_total_before_vat' => $base, 'base_vat_amount' => $vat, 'base_total_after_vat' => bcadd($base, $vat, 3), 'base_cost' => $base, 'updated_at' => now()]);
        }
        app(WeighbridgeService::class)->aggregateShipment($shipment);
        app(ShipmentService::class)->recalculateShipment($shipment, $company);
    }
}
