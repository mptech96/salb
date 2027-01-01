<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Additive only. Existing prices are LEGACY, existing company policy is NULL. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['company_settings', 'shipment_items', 'shipment_costs', 'purchase_invoice_lines', 'sales_invoice_lines'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('FLEXIBLE_PRICING_BASE_SCHEMA_REQUIRED');
            }
        }
        foreach (['company_settings' => ['shipment_pricing_mode'], 'shipment_items' => ['preliminary_price_state', 'preliminary_price_snapshot'], 'shipment_costs' => ['cost_bearer', 'billing_treatment', 'billing_item_id'], 'purchase_invoice_lines' => ['final_price_state', 'source_pricing_snapshot', 'shipment_cost_id', 'billing_cost_snapshot'], 'sales_invoice_lines' => ['final_price_state', 'source_pricing_snapshot', 'shipment_cost_id', 'billing_cost_snapshot']] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    throw new RuntimeException('FLEXIBLE_PRICING_ALREADY_OR_PARTIALLY_APPLIED');
                }
            }
        }
        Schema::table('company_settings', function (Blueprint $t) {
            $t->string('shipment_pricing_mode', 20)->nullable();
        });
        Schema::table('shipment_items', function (Blueprint $t) {
            $t->string('preliminary_price_state', 12)->default('LEGACY');
            $t->json('preliminary_price_snapshot')->nullable();
        });
        Schema::table('shipment_costs', function (Blueprint $t) {
            $t->string('cost_bearer', 20)->default('COMPANY');
            $t->string('billing_treatment', 20)->default('INTERNAL');
            $t->unsignedBigInteger('billing_item_id')->nullable();
            $t->foreign('billing_item_id', 'fk_sc_billing_item')->references('id')->on('items')->restrictOnDelete();
        });
        foreach (['purchase_invoice_lines', 'sales_invoice_lines'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->string('final_price_state', 12)->default('LEGACY');
                $t->json('source_pricing_snapshot')->nullable();
                $t->unsignedBigInteger('shipment_cost_id')->nullable();
                $t->json('billing_cost_snapshot')->nullable();
                $t->foreign('shipment_cost_id', $table === 'purchase_invoice_lines' ? 'fk_pil_billing_cost' : 'fk_sil_billing_cost')->references('id')->on('shipment_costs')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('company_settings')->whereNotNull('shipment_pricing_mode')->exists() || DB::table('shipment_items')->where('preliminary_price_state', '<>', 'LEGACY')->orWhereNotNull('preliminary_price_snapshot')->exists() || DB::table('shipment_costs')->where('billing_treatment', '<>', 'INTERNAL')->orWhereNotNull('billing_item_id')->orWhere('cost_bearer', '<>', 'COMPANY')->exists()) {
            throw new RuntimeException('FLEXIBLE_PRICING_ROLLBACK_DATA_PRESENT');
        }
        foreach (['purchase_invoice_lines', 'sales_invoice_lines'] as $table) {
            if (DB::table($table)->where('final_price_state', '<>', 'LEGACY')->orWhereNotNull('source_pricing_snapshot')->orWhereNotNull('shipment_cost_id')->orWhereNotNull('billing_cost_snapshot')->exists()) {
                throw new RuntimeException('FLEXIBLE_PRICING_ROLLBACK_DATA_PRESENT');
            }
        }
        foreach (['purchase_invoice_lines', 'sales_invoice_lines'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropForeign($table === 'purchase_invoice_lines' ? 'fk_pil_billing_cost' : 'fk_sil_billing_cost');
                $t->dropColumn(['final_price_state', 'source_pricing_snapshot', 'shipment_cost_id', 'billing_cost_snapshot']);
            });
        }
        Schema::table('shipment_costs', function (Blueprint $t) {
            $t->dropForeign('fk_sc_billing_item');
            $t->dropColumn(['cost_bearer', 'billing_treatment', 'billing_item_id']);
        });
        Schema::table('shipment_items', fn (Blueprint $t) => $t->dropColumn(['preliminary_price_state', 'preliminary_price_snapshot']));
        Schema::table('company_settings', fn (Blueprint $t) => $t->dropColumn('shipment_pricing_mode'));
    }
};
