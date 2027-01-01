<?php

namespace Tests\Integration\Shipments;

use App\Services\EnterpriseInvoiceService;
use App\Services\ShipmentService;
use Illuminate\Support\Facades\DB;
use Tests\Support\OperationalUomFixture;
use Tests\TestCase;

final class FlexibleBaseShipmentPricingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/OperationalUomFixture.php';
        OperationalUomFixture::install();
        (require base_path('database/uom-migrations/2026_10_25_000007_shipment_snapshots.php'))->up();
        foreach (['stock_movements_company_source_index.php', 'shipment_cost_parent_fk.php', 'shipment_cost_allocation_receipts.php', 'inventory_lot_value_balances.php'] as $file) {
            (require base_path('../docs/erp-baseline/proposed-migrations/'.$file))->up();
        }
        (require base_path('database/uom-migrations/2026_10_26_000010_base_capitalization.php'))->up();
        (require base_path('database/uom-migrations/2026_10_26_000011_invoice_header_cost.php'))->up();
        config(['shipment_cost_read.enabled' => true, 'shipment_allocation.enabled' => true, 'inventory_value.enabled' => true]);
        (require base_path('database/migrations/2026_12_31_000028_add_flexible_shipment_commercial_fields.php'))->up();
        DB::table('currencies')->insert(['currency_code' => 'USD', 'currency_name' => 'Synthetic USD', 'is_active' => 1]);
        DB::table('company_currencies')->insert(['company_id' => 1, 'currency_code' => 'USD', 'is_active' => 1]);
        DB::table('exchange_rates')->insert(['company_id' => 1, 'currency_code' => 'USD', 'rate_to_base' => '3.75', 'valid_from' => '2026-01-01']);
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    private function source(?string $price = '100'): array
    {
        $shipments = app(ShipmentService::class);
        $sid = $shipments->save(['branch_id' => 1, 'shipment_type' => 'PURCHASE', 'supplier_id' => 1, 'shipment_date' => '2026-10-25', 'currency_code' => 'USD', 'cost_allocation_method' => 'RELATIVE_VALUE', 'items' => [['item_id' => 1, 'quantity' => '1', 'unit_code' => 'CARTON', 'unit_price' => $price]]], 1, 1, 1);
        $shipments->ready(1, $sid, 1, 1);

        return [$sid, (int) DB::table('shipment_items')->where('shipment_id', $sid)->value('id')];
    }

    private function invoice(int $sid, int $line): int
    {
        return app(EnterpriseInvoiceService::class)->saveDraft('PURCHASE', ['supplier_id' => 1, 'invoice_date' => '2026-10-25', 'currency_code' => 'SAR', 'shipment_ids' => [$sid], 'source_lines' => [['shipment_item_id' => $line, 'unit_price' => '240', 'price_unit' => 'UNIT']]], 1, 1, 1);
    }

    public function test_base_quantity_and_factor_are_preserved_while_final_price_currency_and_inventory_value_are_independent(): void
    {
        [$sid,$line] = $this->source();
        $before = DB::table('shipment_items')->where('id', $line)->first();
        $id = $this->invoice($sid, $line);
        $saved = DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $id)->first();
        self::assertSame('12.000000', $saved->base_quantity);
        self::assertSame('240.000000', $saved->uom_price_snapshot);
        self::assertSame('SAR', $saved->currency_code);
        app(EnterpriseInvoiceService::class)->post('PURCHASE', 1, $id, 1, 1);
        $after = DB::table('shipment_items')->where('id', $line)->first();
        self::assertSame($before->uom_price_snapshot, $after->uom_price_snapshot);
        self::assertSame($before->preliminary_price_snapshot, $after->preliminary_price_snapshot);
        self::assertSame('USD', $after->currency_code);
        self::assertSame('12.000000', DB::table('inventory_lots')->value('received_base_qty'));
        self::assertSame('240.000', DB::table('inventory_lots')->value('total_cost'));
    }

    public function test_final_price_snapshot_never_authorizes_a_changed_source_quantity(): void
    {
        [$sid,$line] = $this->source();
        $id = $this->invoice($sid, $line);
        DB::table('shipment_items')->where('id', $line)->update(['quantity' => '2', 'base_quantity' => '24', 'remaining_base_qty' => '24']);
        try {
            app(EnterpriseInvoiceService::class)->post('PURCHASE', 1, $id, 1, 1);
            self::fail('Changed source quantity accepted');
        } catch (\RuntimeException $e) {
            self::assertSame('ALLOCATION_SOURCE_LINE_CHANGED', $e->getMessage());
        }self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('inventory_lots')->count());
    }

    public function test_counted_source_can_be_ready_without_a_price_and_missing_is_preserved(): void
    {
        [$sid,$line] = $this->source(null);
        self::assertSame('READY', DB::table('shipments')->where('id', $sid)->value('commercial_status'));
        self::assertSame('MISSING', DB::table('shipment_items')->where('id', $line)->value('preliminary_price_state'));
        $id = app(EnterpriseInvoiceService::class)->saveDraft('PURCHASE', ['supplier_id' => 1, 'invoice_date' => '2026-10-25', 'currency_code' => 'SAR', 'shipment_ids' => [$sid]], 1, 1, 1);
        self::assertSame('MISSING', DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $id)->value('final_price_state'));
        self::assertSame('12.000000', DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $id)->value('base_quantity'));
    }
}
