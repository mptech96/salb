<?php

namespace App\Services;

use App\Services\Uom\OperationalDocument;
use Illuminate\Support\Facades\DB;

/** Financial overrides only. Quantity and source identity always come from locked rows. */
final class ShipmentInvoicePricing
{
    public function enrichReady(int $company, iterable $shipments): void
    {
        if (! app(ShipmentCommercialPolicy::class)->enabled()) {
            return;
        }
        $ids = [];
        foreach ($shipments as $shipment) {
            $ids[] = $shipment->id;
        }
        $lines = DB::table('shipment_items')->where('company_id', $company)->whereIn('shipment_id', $ids)->orderBy('sorting_order')->orderBy('id')->get();
        foreach ($shipments as $shipment) {
            $shipment->pricing_lines = $lines->where('shipment_id', $shipment->id)->map(fn ($line) => ['shipment_item_id' => (int) $line->id, 'item_id' => (int) $line->item_id, 'quantity' => OperationalDocument::isBase($line) ? (string) $line->quantity : (string) $line->accepted_qty_kg, 'unit_code' => OperationalDocument::isBase($line) ? $line->unit_code : 'KG', 'unit_price' => app(ShipmentCommercialPolicy::class)->preliminaryPrice($line), 'price_unit' => app(ShipmentCommercialPolicy::class)->priceUnit($line), 'discount_amount' => (string) $line->discount_amount, 'tax_code_id' => $line->tax_code_id])->values()->all();
        }
    }

    public function overrides(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || array_diff(array_keys($row), ['shipment_item_id', 'unit_price', 'price_unit', 'discount_amount', 'tax_code_id', 'vat_percent', 'notes'])) {
                throw new \RuntimeException('لا يمكن تغيير كمية أو هوية بند الشحنة من الفاتورة.');
            }
            $id = (int) ($row['shipment_item_id'] ?? 0);
            if ($id < 1 || isset($out[$id])) {
                throw new \RuntimeException('بند التسعير النهائي مفقود أو مكرر.');
            }
            $out[$id] = $row;
        }

        return $out;
    }

    public function source(object $shipment, object $line, array $row, string $invoiceCurrency, string $invoiceRate, ?array $override): array
    {
        if (strtoupper((string) $line->currency_code) !== strtoupper((string) $shipment->currency_code) || bccomp((string) $line->exchange_rate, (string) $shipment->exchange_rate, 10) !== 0) {
            throw new \RuntimeException('عملة أو سعر صرف بند الشحنة لا يطابق رأسها؛ صحح المصدر قبل الفوترة.');
        }
        $original = app(ShipmentCommercialPolicy::class)->preliminaryPrice($line);
        $sourceUnit = app(ShipmentCommercialPolicy::class)->priceUnit($line);
        $unit = $override['price_unit'] ?? $sourceUnit;
        if (! in_array($unit, OperationalDocument::isBase($line) ? ['UNIT'] : ['KG', 'TON'], true)) {
            throw new \RuntimeException('وحدة التسعير لا تطابق نوع بند الشحنة.');
        }
        $originalInUnit = $original;
        if ($original !== null && $unit !== $sourceUnit) {
            $originalInUnit = $unit === 'TON' ? bcmul($original, '1000', 12) : bcdiv($original, '1000', 12);
        }
        $converted = $originalInUnit === null ? null : DocumentMoney::convert($originalInUnit, (string) $shipment->exchange_rate, $invoiceRate);
        $price = $override !== null && array_key_exists('unit_price', $override) ? $override['unit_price'] : $converted;
        $state = $price === null || $price === '' ? 'MISSING' : 'SET';
        $price = $state === 'MISSING' ? '0' : DocumentMoney::round($price, 6);
        if (bccomp($price, '0', 6) < 0) {
            throw new \RuntimeException('السعر النهائي لا يقبل قيمة سالبة.');
        }
        $discount = DocumentMoney::convert($line->discount_amount ?? '0', (string) $shipment->exchange_rate, $invoiceRate, 3);
        $snapshot = ['version' => 'SHIPMENT_FINAL_PRICE_V1', 'shipment_id' => (int) $shipment->id, 'shipment_item_id' => (int) $line->id, 'source_currency' => $shipment->currency_code, 'source_exchange_rate' => (string) $shipment->exchange_rate, 'source_unit_price' => $original, 'source_price_unit' => $sourceUnit, 'source_price_state' => $line->preliminary_price_state ?? 'LEGACY', 'source_discount' => (string) ($line->discount_amount ?? 0), 'invoice_currency' => $invoiceCurrency, 'invoice_exchange_rate' => $invoiceRate, 'suggested_unit_price' => $converted];

        return [...$row, ...array_intersect_key($override ?? [], array_flip(['discount_amount', 'tax_code_id', 'vat_percent', 'notes'])), 'unit_price' => $price, 'price_unit' => $unit, 'discount_amount' => $override['discount_amount'] ?? ($state === 'MISSING' ? '0' : $discount), 'final_price_state' => $state, 'source_pricing_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }
}
