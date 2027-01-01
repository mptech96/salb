<?php

namespace Tests\Integration\Shipments;

use App\Services\EnterpriseInvoiceService;
use App\Services\ShipmentService;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticShipmentCommercialFixture;
use Tests\TestCase;

final class FlexibleShipmentPricingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/SyntheticShipmentCommercialFixture.php';
        SyntheticShipmentCommercialFixture::install(true);
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    private function source(string $currency = 'USD', string $state = 'SET', string $price = '2'): array
    {
        $rate = $currency === 'USD' ? '3.75' : '1';
        $sid = DB::table('shipments')->insertGetId(['company_id' => 1, 'branch_id' => 1, 'supplier_id' => 1, 'shipment_number' => 'QA-'.bin2hex(random_bytes(4)), 'shipment_date' => '2026-12-01', 'shipment_type' => 'PURCHASE', 'currency_code' => $currency, 'exchange_rate' => $rate, 'commercial_status' => 'READY', 'status' => 'READY']);
        $lid = DB::table('shipment_items')->insertGetId(['company_id' => 1, 'shipment_id' => $sid, 'item_id' => 2, 'gross_qty_kg' => 10, 'accepted_qty_kg' => 10, 'qty_kg' => 10, 'unit_price_per_kg' => $price, 'unit_price' => bcmul($price, '1000', 3), 'currency_code' => $currency, 'exchange_rate' => $rate, 'preliminary_price_state' => $state]);

        return [$sid, $lid];
    }

    private function save(array $ids, array $overrides = []): int
    {
        return app(EnterpriseInvoiceService::class)->saveDraft('PURCHASE', ['supplier_id' => 1, 'invoice_date' => '2026-12-01', 'currency_code' => 'SAR', 'exchange_rate' => '1', 'shipment_ids' => $ids, 'source_lines' => $overrides], 1, 1, 1);
    }

    public function test_mixed_preliminary_currencies_convert_once_and_final_override_does_not_mutate_source(): void
    {
        [$a,$la] = $this->source();
        [$b,$lb] = $this->source('SAR');
        $before = (array) DB::table('shipment_items')->where('id', $la)->first();
        $id = $this->save([$a, $b], [['shipment_item_id' => $la, 'unit_price' => '9']]);
        $rows = DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $id)->orderBy('shipment_item_id')->get();
        self::assertSame('9.000000', $rows[0]->unit_price_per_kg);
        self::assertSame('2.000000', $rows[1]->unit_price_per_kg);
        self::assertSame('110.000', DB::table('purchase_invoices')->where('id', $id)->value('total_before_vat'));
        self::assertSame($before, (array) DB::table('shipment_items')->where('id', $la)->first());
        $snapshot = json_decode($rows[0]->source_pricing_snapshot, true);
        self::assertSame('2.000000', $snapshot['source_unit_price']);
        self::assertSame('7.500000', $snapshot['suggested_unit_price']);
        self::assertSame(2, DB::table('invoice_shipment_links')->count());
    }

    public function test_missing_is_not_explicit_zero_and_blocks_post_before_any_effect(): void
    {
        [$sid,$lid] = $this->source('SAR', 'MISSING', '0');
        $id = $this->save([$sid]);
        self::assertSame('MISSING', DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $id)->value('final_price_state'));
        try {
            app(EnterpriseInvoiceService::class)->post('PURCHASE', 1, $id, 1, 1);
            self::fail('Missing price posted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('السعر النهائي', $e->getMessage());
        }foreach (['journal_entries', 'inventory_lots', 'stock_movements'] as $table) {
            self::assertSame(0, DB::table($table)->count());
        }
        $input = ['supplier_id' => 1, 'invoice_date' => '2026-12-01', 'currency_code' => 'SAR', 'shipment_ids' => [$sid], 'source_lines' => [['shipment_item_id' => $lid, 'unit_price' => '0']]];
        app(EnterpriseInvoiceService::class)->saveDraft('PURCHASE', $input, 1, 1, 1, $id);
        self::assertSame('SET', DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $id)->value('final_price_state'));
    }

    public function test_foreign_or_duplicate_overrides_are_atomic_and_quantities_cannot_be_overridden(): void
    {
        [$sid,$lid] = $this->source();
        foreach ([[['shipment_item_id' => $lid + 99, 'unit_price' => '8']], [['shipment_item_id' => $lid, 'unit_price' => '8'], ['shipment_item_id' => $lid, 'unit_price' => '9']], [['shipment_item_id' => $lid, 'unit_price' => '8', 'qty_kg' => '999']]] as $overrides) {
            try {
                $this->save([$sid], $overrides);
                self::fail('Untrusted override accepted');
            } catch (\RuntimeException $e) {
                self::assertNotEmpty($e->getMessage());
            }self::assertSame(0, DB::table('purchase_invoices')->count());
            self::assertSame(0, DB::table('invoice_shipment_links')->count());
        }
    }

    public function test_legacy_policy_and_data_are_not_silently_reclassified_and_rollback_refuses_new_meanings(): void
    {
        self::assertNull(DB::table('company_settings')->where('company_id', 1)->value('shipment_pricing_mode'));
        [$sid,$lid] = $this->source();
        try {
            (require base_path('database/migrations/2026_12_31_000028_add_flexible_shipment_commercial_fields.php'))->down();
            self::fail('Meaningful data discarded');
        } catch (\RuntimeException $e) {
            self::assertSame('FLEXIBLE_PRICING_ROLLBACK_DATA_PRESENT', $e->getMessage());
        }self::assertSame('SET', DB::table('shipment_items')->where('id', $lid)->value('preliminary_price_state'));
    }

    public function test_unpriced_operational_shipment_can_be_ready_but_opt_in_shipment_pricing_policy_requires_explicit_price(): void
    {
        [$sid,$lid] = $this->source('SAR', 'MISSING', '0');
        DB::table('shipments')->where('id', $sid)->update(['commercial_status' => 'DRAFT', 'status' => 'DRAFT']);
        DB::table('weighbridge_cards')->insert(['company_id' => 1, 'branch_id' => 1, 'shipment_id' => $sid, 'card_number' => 'QA-READY', 'opened_at' => '2026-12-01 08:00:00', 'status' => 'CLOSED', 'net_weight_kg' => 10, 'item_id' => 2]);
        DB::table('company_settings')->where('company_id', 1)->update(['shipment_pricing_mode' => 'AT_SHIPMENT']);
        try {
            app(ShipmentService::class)->ready(1, $sid, 1, 1);
            self::fail('Required price omitted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('التسعير المبدئي', $e->getMessage());
        }self::assertSame('DRAFT', DB::table('shipments')->where('id', $sid)->value('commercial_status'));
        DB::table('company_settings')->where('company_id', 1)->update(['shipment_pricing_mode' => 'FLEXIBLE']);
        app(ShipmentService::class)->ready(1, $sid, 1, 1);
        self::assertSame('READY', DB::table('shipments')->where('id', $sid)->value('commercial_status'));
        self::assertSame('MISSING', DB::table('shipment_items')->where('id', $lid)->value('preliminary_price_state'));
        self::assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_ton_price_is_not_rounded_through_a_coarser_per_kg_intermediate(): void
    {
        $id = app(EnterpriseInvoiceService::class)->saveDraft('PURCHASE', ['supplier_id' => 1, 'invoice_date' => '2026-12-01', 'currency_code' => 'SAR', 'items' => [['item_id' => 2, 'qty_kg' => '1000000', 'price_unit' => 'TON', 'unit_price' => '0.000555']]], 1, 1, 1);
        $line = DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $id)->first();
        self::assertSame('0.555',$line->total_before_vat);
        self::assertSame('0.555',$line->base_total_before_vat);
        $snapshot = json_decode($line->source_pricing_snapshot,true);
        self::assertSame('0.000555',$snapshot['final_entered_price']);
        self::assertSame('TON',$snapshot['final_price_unit']);
    }
}
