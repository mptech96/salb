<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SyntheticShipmentCommercialFixture
{
    public static function install(bool $flexible = false, bool $financial = false): void
    {
        require_once __DIR__.'/UomStageAProof.php';
        require_once __DIR__.'/UomOperationalLockFixture.php';
        UomStageAProof::guard();
        Schema::dropAllTables();
        UomOperationalLockFixture::install();
        DB::table('currencies')->insert(['currency_code' => 'USD', 'currency_name' => 'QA USD', 'is_active' => 1]);
        DB::table('company_currencies')->insert(['company_id' => 1, 'currency_code' => 'USD', 'is_active' => 1]);
        DB::table('exchange_rates')->insert(['company_id' => 1, 'currency_code' => 'USD', 'rate_to_base' => '3.75', 'valid_from' => '2026-01-01']);
        DB::table('expense_types')->insert(['id' => 1, 'company_id' => 1, 'type_name' => 'Synthetic transport', 'type_code' => 'QA', 'usage_type' => 'SHIPMENT', 'account_id' => 11, 'affects_cost' => 0]);
        DB::table('accounting_settings')->insert(['company_id' => 1, 'setting_key' => 'CUSTOMER_ACCOUNT', 'account_id' => 11]);
        if ($flexible || $financial) {
            (require base_path('database/migrations/2026_12_31_000028_add_flexible_shipment_commercial_fields.php'))->up();
        }
        if ($financial) {
            (require base_path('database/migrations/2026_12_31_000029_add_shipment_cost_financial_treatment.php'))->up();
        }
    }
}
