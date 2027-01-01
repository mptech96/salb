<?php

namespace App\Services;

use App\Services\Uom\OperationalDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ShipmentCommercialPolicy
{
    public function enabled(): bool
    {
        $flags = [];
        foreach (['company_settings' => ['shipment_pricing_mode'], 'shipment_items' => ['preliminary_price_state', 'preliminary_price_snapshot'], 'shipment_costs' => ['cost_bearer', 'billing_treatment', 'billing_item_id'], 'purchase_invoice_lines' => ['final_price_state', 'source_pricing_snapshot', 'shipment_cost_id', 'billing_cost_snapshot'], 'sales_invoice_lines' => ['final_price_state', 'source_pricing_snapshot', 'shipment_cost_id', 'billing_cost_snapshot']] as $table => $columns) {
            foreach ($columns as $column) {
                $flags[] = Schema::hasColumn($table, $column);
            }
        }
        if (in_array(true, $flags, true) && in_array(false, $flags, true)) {
            throw new \RuntimeException('FLEXIBLE_SHIPMENT_SCHEMA_INCOMPLETE');
        }

        return ! in_array(false, $flags, true);
    }

    public function mode(int $company): string
    {
        return $this->enabled() ? (DB::table('company_settings')->where('company_id', $company)->value('shipment_pricing_mode') ?? 'LEGACY') : 'LEGACY';
    }

    public function state(array $input): string
    {
        return array_key_exists('unit_price', $input) && $input['unit_price'] !== null && $input['unit_price'] !== '' ? 'SET' : 'MISSING';
    }

    public function preliminaryPrice(object $line): ?string
    {
        $state = $line->preliminary_price_state ?? 'LEGACY';
        if ($state === 'MISSING') {
            return null;
        }
        if (! empty($line->preliminary_price_snapshot)) {
            $snapshot = json_decode($line->preliminary_price_snapshot, true, 512, JSON_THROW_ON_ERROR);
            if (($snapshot['version'] ?? null) !== 'SHIPMENT_PRELIMINARY_V1' || ($snapshot['currency_code'] ?? null) !== $line->currency_code || bccomp((string) ($snapshot['exchange_rate'] ?? '0'), (string) $line->exchange_rate, 10) !== 0) {
                throw new \RuntimeException('SHIPMENT_PRELIMINARY_SNAPSHOT_MISMATCH');
            }

            return DocumentMoney::round($snapshot['entered_price'], 6);
        }
        $value = OperationalDocument::isBase($line) ? ($line->uom_price_snapshot ?? $line->unit_price) : ($line->unit_price_per_kg ?? 0);
        if ($state === 'LEGACY' && bccomp((string) $value, '0', 6) === 0) {
            return null;
        }

        return DocumentMoney::round($value, 6);
    }

    public function snapshot(array $input, string $currency, float $rate, bool $base): string
    {
        $price = $this->state($input) === 'MISSING' ? null : DocumentMoney::round($input['unit_price'], 6);
        if ($price !== null && bccomp($price, '0', 6) < 0) {
            throw new \RuntimeException('السعر المبدئي لا يقبل قيمة سالبة.');
        }

        return json_encode(['version' => 'SHIPMENT_PRELIMINARY_V1', 'entered_price' => $price, 'price_unit' => $base ? 'UNIT' : ($input['price_unit'] ?? 'KG'), 'currency_code' => $currency, 'exchange_rate' => DocumentMoney::round($rate, 10)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function priceUnit(object $line): string
    {
        if (OperationalDocument::isBase($line)) {
            return 'UNIT';
        }if (! empty($line->preliminary_price_snapshot)) {
            $snapshot = json_decode($line->preliminary_price_snapshot, true, 512, JSON_THROW_ON_ERROR);

            return (string) $snapshot['price_unit'];
        }

        return 'KG';
    }

    public function assertOperationalReady(int $company, int $shipment): void
    {
        if ($this->mode($company) !== 'AT_SHIPMENT') {
            return;
        }
        foreach (DB::table('shipment_items')->where('company_id', $company)->where('shipment_id', $shipment)->get() as $line) {
            if ($this->preliminaryPrice($line) === null) {
                throw new \RuntimeException('سياسة المؤسسة تتطلب التسعير المبدئي قبل الجاهزية؛ أدخل السعر أو اعتمد طريقة التسعير المرن من الإعداد المالي.');
            }
        }
    }
}
