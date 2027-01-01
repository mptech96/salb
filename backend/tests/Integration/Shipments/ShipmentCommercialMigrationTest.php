<?php

namespace Tests\Integration\Shipments;

use App\Services\ShipmentCommercialPolicy;
use App\Services\ShipmentCostFinancialPolicy;
use App\Services\ShipmentCostService;
use App\Services\ShipmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SyntheticShipmentCommercialFixture;
use Tests\TestCase;

final class ShipmentCommercialMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/SyntheticShipmentCommercialFixture.php';
        SyntheticShipmentCommercialFixture::install();
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    public function test_additive_pricing_migration_preserves_users_settings_and_legacy_rows_then_clean_down_preserves_them(): void
    {
        $users = DB::table('users')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $settings = DB::table('company_settings')->orderBy('company_id')->get()->map(fn ($row) => (array) $row)->all();
        $migration = require base_path('database/migrations/2026_12_31_000028_add_flexible_shipment_commercial_fields.php');
        $migration->up();
        self::assertSame($users, DB::table('users')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        self::assertNull(DB::table('company_settings')->where('company_id', 1)->value('shipment_pricing_mode'));
        self::assertTrue(app(ShipmentCommercialPolicy::class)->enabled());
        $migration->down();
        self::assertFalse(Schema::hasColumn('shipment_items', 'preliminary_price_state'));
        self::assertSame($settings, DB::table('company_settings')->orderBy('company_id')->get()->map(fn ($row) => (array) $row)->all());
        self::assertSame($users, DB::table('users')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_financial_migration_does_not_infer_historical_payer_or_create_documents(): void
    {
        (require base_path('database/migrations/2026_12_31_000028_add_flexible_shipment_commercial_fields.php'))->up();
        $sid = app(ShipmentService::class)->save(['shipment_type' => 'PURCHASE', 'branch_id' => 1, 'supplier_id' => 1, 'shipment_date' => '2026-12-01', 'currency_code' => 'SAR'], 1, 1, 1);
        $cost = app(ShipmentCostService::class)->storeDraft(['company_id' => 1, 'branch_id' => 1, 'shipment_id' => $sid, 'expense_type_id' => 1, 'expense_date' => '2026-12-01', 'original_amount' => '200', 'currency_code' => 'SAR', 'payment_status' => 'UNPAID', 'capitalizable' => false, 'created_by' => 1]);
        $before = (array) DB::table('shipment_costs')->where('id', $cost)->first();
        $migration = require base_path('database/migrations/2026_12_31_000029_add_shipment_cost_financial_treatment.php');
        $migration->up();
        $after = (array) DB::table('shipment_costs')->where('id', $cost)->first();
        foreach ($before as $key => $value) {
            self::assertSame($value, $after[$key], $key);
        }self::assertNull($after['payer_type']);
        self::assertNull($after['financial_policy_snapshot']);
        self::assertSame('COMPANY', $after['financial_treatment']);
        self::assertSame(0, DB::table('journal_entries')->count());
        $migration->down();
        self::assertSame($before, (array) DB::table('shipment_costs')->where('id', $cost)->first());
    }

    public function test_partially_installed_financial_schema_and_reapplication_are_rejected(): void
    {
        (require base_path('database/migrations/2026_12_31_000028_add_flexible_shipment_commercial_fields.php'))->up();
        $migration = require base_path('database/migrations/2026_12_31_000029_add_shipment_cost_financial_treatment.php');
        $migration->up();
        Schema::table('shipment_costs', fn ($table) => $table->dropColumn('payer_id'));
        try {
            app(ShipmentCostFinancialPolicy::class)->enabled();
            self::fail('Partial schema enabled');
        } catch (\RuntimeException $e) {
            self::assertSame('SHIPMENT_FINANCIAL_SCHEMA_INCOMPLETE', $e->getMessage());
        }try {
            $migration->up();
            self::fail('Partial installation overwritten');
        } catch (\RuntimeException $e) {
            self::assertSame('SHIPMENT_FINANCIAL_SCHEMA_ALREADY_OR_PARTIALLY_APPLIED', $e->getMessage());
        }self::assertSame(2, DB::table('users')->count());
    }
}
