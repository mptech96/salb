<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('shipment_costs', 'billing_treatment')) {
            throw new RuntimeException('FLEXIBLE_SHIPMENT_SCHEMA_REQUIRED');
        }
        foreach (['financial_treatment', 'payer_type', 'payer_id', 'claim_party_type', 'claim_party_id', 'claim_account_id', 'claim_journal_id', 'settlement_journal_id', 'financial_policy_snapshot', 'billing_tax_code_id'] as $column) {
            if (Schema::hasColumn('shipment_costs', $column)) {
                throw new RuntimeException('SHIPMENT_FINANCIAL_SCHEMA_ALREADY_OR_PARTIALLY_APPLIED');
            }
        }
        Schema::table('shipment_costs', function (Blueprint $t) {
            $t->string('financial_treatment', 20)->default('COMPANY');
            $t->string('payer_type', 20)->nullable();
            $t->unsignedBigInteger('payer_id')->nullable();
            $t->string('claim_party_type', 20)->nullable();
            $t->unsignedBigInteger('claim_party_id')->nullable();
            $t->unsignedBigInteger('claim_account_id')->nullable();
            $t->unsignedBigInteger('claim_journal_id')->nullable();
            $t->unsignedBigInteger('settlement_journal_id')->nullable();
            $t->unsignedBigInteger('billing_tax_code_id')->nullable();
            $t->json('financial_policy_snapshot')->nullable();
            $t->foreign('claim_account_id')->references('id')->on('accounts')->restrictOnDelete();
            $t->foreign('claim_journal_id')->references('id')->on('journal_entries')->restrictOnDelete();
            $t->foreign('settlement_journal_id')->references('id')->on('journal_entries')->restrictOnDelete();
            $t->foreign('billing_tax_code_id')->references('id')->on('tax_codes')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('shipment_costs')->where('financial_treatment', '<>', 'COMPANY')->orWhereNotNull('financial_policy_snapshot')->orWhereNotNull('payer_type')->orWhereNotNull('payer_id')->orWhereNotNull('claim_party_type')->orWhereNotNull('claim_party_id')->orWhereNotNull('claim_account_id')->orWhereNotNull('claim_journal_id')->orWhereNotNull('settlement_journal_id')->orWhereNotNull('billing_tax_code_id')->exists()) {
            throw new RuntimeException('SHIPMENT_FINANCIAL_ROLLBACK_DATA_PRESENT');
        }
        Schema::table('shipment_costs', function (Blueprint $t) {
            foreach (['claim_account_id', 'claim_journal_id', 'settlement_journal_id', 'billing_tax_code_id'] as $key) {
                $t->dropForeign([$key]);
            }$t->dropColumn(['financial_treatment', 'payer_type', 'payer_id', 'claim_party_type', 'claim_party_id', 'claim_account_id', 'claim_journal_id', 'settlement_journal_id', 'financial_policy_snapshot', 'billing_tax_code_id']);
        });
    }
};
