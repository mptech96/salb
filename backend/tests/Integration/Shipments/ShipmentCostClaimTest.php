<?php

namespace Tests\Integration\Shipments;

use App\Services\Accounting\AccountingEngine;
use App\Services\AccountingService;
use App\Services\ShipmentCostClaimService;
use App\Services\ShipmentCostService;
use App\Services\ShipmentService;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticShipmentCommercialFixture;
use Tests\TestCase;

final class ShipmentCostClaimTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/SyntheticShipmentCommercialFixture.php';
        SyntheticShipmentCommercialFixture::install(true, true);
        DB::table('accounts')->insert(['id' => 31, 'company_id' => 1, 'account_code' => 'QA-CLAIM', 'account_name' => 'Synthetic claims', 'account_type' => 'ASSET', 'normal_side' => 'DEBIT', 'allow_cost_center' => 0, 'allow_posting' => 1]);
        DB::table('tax_codes')->insert(['id' => 1, 'company_id' => 1, 'tax_code' => 'QA-OUT', 'tax_name' => 'Synthetic out of scope', 'tax_type' => 'VAT', 'rate' => 0, 'is_out_of_scope' => 1, 'is_active' => 1]);
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    private function cost(string $currency = 'SAR'): int
    {
        $sid = app(ShipmentService::class)->save(['shipment_type' => 'PURCHASE', 'branch_id' => 1, 'shipment_date' => '2026-12-01', 'supplier_id' => 1, 'currency_code' => 'SAR'], 1, 1, 1);

        return app(ShipmentCostService::class)->storeDraft(['company_id' => 1, 'branch_id' => 1, 'shipment_id' => $sid, 'expense_type_id' => 1, 'expense_date' => '2026-12-01', 'currency_code' => $currency, 'original_amount' => '100', 'payment_status' => 'UNPAID', 'capitalizable' => false, 'payee_type' => 'SUPPLIER', 'payee_id' => 1, 'financial_treatment' => 'RECOVERABLE', 'claim_party_type' => 'SUPPLIER', 'claim_party_id' => 1, 'claim_account_id' => 31, 'billing_treatment' => 'CLAIM', 'billing_tax_code_id' => 1, 'created_by' => 1]);
    }

    private function approval(): array
    {
        return ['reference' => 'QA-APPROVAL', 'reason' => 'Synthetic owner approved reimbursement', 'entry_date' => '2026-12-01'];
    }

    public function test_claim_is_explicit_balanced_idempotent_and_does_not_create_invoice_or_expense(): void
    {
        $id = $this->cost('USD');
        self::assertSame(0, DB::table('journal_entries')->count());
        $service = app(ShipmentCostClaimService::class);
        $journal = $service->approve(1, $id, 1, $this->approval(), 1);
        self::assertSame($journal, $service->approve(1, $id, 1, $this->approval(), 1));
        $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $journal)->get();
        self::assertSame('375.000', DB::table('shipment_costs')->where('id', $id)->value('amount'));
        self::assertEquals(375, (float) $lines->sum('debit'));
        self::assertEquals(375, (float) $lines->sum('credit'));
        self::assertSame(31, (int) $lines->firstWhere('debit', '375.000')->account_id);
        self::assertSame('SUPPLIER', $lines->firstWhere('credit', '375.000')->party_type);
        self::assertSame(1, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('purchase_invoices')->count());
        self::assertSame(0, DB::table('sales_invoices')->count());
        self::assertSame(1, DB::table('audit_logs')->where('action_type', 'CLAIM_APPROVED')->count());
    }

    public function test_supplier_netting_requires_explicit_approval_and_sufficient_real_payable_then_posts_once(): void
    {
        $id = $this->cost();
        $service = app(ShipmentCostClaimService::class);
        $service->approve(1, $id, 1, $this->approval(), 1);
        $journal = $service->settleSupplier(1, $id, 1, $this->approval(), 1);
        self::assertSame($journal, $service->settleSupplier(1, $id, 1, $this->approval(), 1));
        $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $journal)->get();
        self::assertSame(12, (int) $lines->firstWhere('debit', '100.000')->account_id);
        self::assertSame(31, (int) $lines->firstWhere('credit', '100.000')->account_id);
        self::assertSame(2, DB::table('journal_entries')->count());
        self::assertSame('0.000', DB::table('journal_entry_lines')->where('account_id', 12)->selectRaw('SUM(credit-debit) total')->first()->total);
    }

    public function test_wrong_scope_missing_approval_and_taxable_recharge_cannot_post_partial_effect(): void
    {
        $id = $this->cost();
        $service = app(ShipmentCostClaimService::class);
        foreach ([[2, 2, $this->approval()], [1, 2, $this->approval()], [1, 1, []]] as [$company,$branch,$approval]) {
            try {
                $service->approve($company, $id, 1, $approval, $branch);
                self::fail('Unapproved claim posted');
            } catch (\RuntimeException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        DB::table('tax_codes')->where('id', 1)->update(['is_out_of_scope' => 0, 'rate' => 15]);
        try {
            $service->approve(1, $id, 1, $this->approval(), 1);
            self::fail('Taxable claim bypassed invoice');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('الضريبة', $e->getMessage());
        }self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame('DRAFT', DB::table('shipment_costs')->where('id', $id)->value('cost_status'));
    }

    public function test_claim_cannot_be_recapitalized_deleted_or_reinterpreted_as_supplier_freight(): void
    {
        $id = $this->cost();
        app(ShipmentCostClaimService::class)->approve(1, $id, 1, $this->approval(), 1);
        foreach (['update', 'delete'] as $action) {
            try {
                if ($action === 'update') {
                    app(ShipmentCostService::class)->updateDraft(1, $id, ['financial_treatment' => 'PAYABLE'], 1);
                } else {
                    app(ShipmentCostService::class)->deleteDraft(1, $id, 1);
                }self::fail('Approved source changed');
            } catch (\RuntimeException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }self::assertSame(1, DB::table('shipment_costs')->count());
        self::assertSame(1, DB::table('journal_entries')->count());
    }

    public function test_foreign_supplier_netting_uses_current_currency_book_value_and_actual_fx_account(): void
    {
        $id = $this->cost('USD');
        app(ShipmentCostClaimService::class)->approve(1, $id, 1, $this->approval(), 1);
        DB::table('accounts')->insert(['id' => 32, 'company_id' => 1, 'account_code' => 'QA-FX', 'account_name' => 'Synthetic actual FX gain', 'account_type' => 'REVENUE', 'normal_side' => 'CREDIT', 'allow_posting' => 1, 'allow_cost_center' => 0]);
        DB::table('accounting_settings')->insert(['company_id' => 1, 'setting_key' => 'FX_GAIN_ACCOUNT', 'account_id' => 32]);
        app(AccountingService::class)->post(['company_id' => 1, 'branch_id' => 1, 'entry_date' => '2026-12-01', 'source_type' => 'MANUAL', 'description' => 'Synthetic separate supplier debt', 'currency_code' => 'USD', 'exchange_rate' => '4', 'created_by' => 1, 'lines' => [['account_id' => 11, 'debit' => '400', 'credit' => '0'], ['account_id' => 12, 'debit' => '0', 'credit' => '400', 'party_type' => 'SUPPLIER', 'party_id' => 1, 'currency_code' => 'USD', 'exchange_rate' => '4', 'foreign_credit' => '100', 'foreign_debit' => '0']]]);
        $jid = app(ShipmentCostClaimService::class)->settleSupplier(1, $id, 1, $this->approval(), 1);
        $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $jid)->get();
        self::assertSame('387.500', $lines->firstWhere('account_id', 12)->debit);
        self::assertSame('375.000', $lines->firstWhere('account_id', 31)->credit);
        self::assertSame('12.500', $lines->firstWhere('account_id', 32)->credit);
        self::assertEquals((float) $lines->sum('debit'), (float) $lines->sum('credit'));
    }

    public function test_claim_receipt_uses_existing_voucher_engine_once_and_accounts_for_realized_fx(): void
    {
        $id = $this->cost('USD');
        app(ShipmentCostClaimService::class)->approve(1, $id, 1, $this->approval(), 1);
        foreach ([[32, 'REVENUE', 'CREDIT'], [33, 'ASSET', 'DEBIT']] as [$account,$type,$side]) {
            DB::table('accounts')->insert(['id' => $account, 'company_id' => 1, 'account_code' => 'QA-'.$account, 'account_name' => 'Synthetic FX / bank', 'account_type' => $type, 'normal_side' => $side, 'allow_posting' => 1, 'allow_cost_center' => 0]);
        }DB::table('accounting_settings')->insert(['company_id' => 1, 'setting_key' => 'FX_GAIN_ACCOUNT', 'account_id' => 32]);
        DB::table('financial_accounts')->insert(['id' => 1, 'company_id' => 1, 'branch_id' => 1, 'account_code' => 'QA-USD', 'account_name' => 'Synthetic USD bank', 'account_type' => 'BANK', 'gl_account_id' => 33, 'currency_code' => 'USD']);
        DB::table('voucher_types')->insert(['id' => 1, 'type_code' => 'RECEIPT', 'type_name' => 'Synthetic receipt']);
        DB::table('exchange_rates')->insert(['company_id' => 1, 'currency_code' => 'USD', 'rate_to_base' => '4', 'valid_from' => '2026-12-02']);
        $voucher = DB::table('vouchers')->insertGetId(['company_id' => 1, 'branch_id' => 1, 'voucher_type_id' => 1, 'voucher_number' => 'QA-CLAIM-RECEIPT', 'voucher_date' => '2026-12-02', 'reference_type' => 'SHIPMENT_CLAIM', 'reference_id' => $id, 'amount' => '400', 'foreign_amount' => '100', 'currency_code' => 'USD', 'exchange_rate' => '4', 'financial_account_id' => 1, 'payment_method' => 'BANK', 'created_by' => 1]);
        $engine = app(AccountingEngine::class);
        $result = $engine->voucher(['company_id' => 1, 'voucher_id' => $voucher, 'created_by' => 1]);
        self::assertTrue($result->success, $result->message);
        self::assertSame($result->journalEntryId, $engine->voucher(['company_id' => 1, 'voucher_id' => $voucher, 'created_by' => 1])->journalEntryId);
        $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $result->journalEntryId)->get();
        self::assertSame('400.000', $lines->firstWhere('account_id', 33)->debit);
        self::assertSame('375.000', $lines->firstWhere('account_id', 31)->credit);
        self::assertSame('25.000', $lines->firstWhere('account_id', 32)->credit);
        self::assertSame(2, DB::table('journal_entries')->count());
        self::assertSame((int) $result->journalEntryId, (int) DB::table('shipment_costs')->where('id', $id)->value('settlement_journal_id'));
        try {
            app(ShipmentCostClaimService::class)->settleSupplier(1, $id, 1, $this->approval(), 1);
            self::assertSame(2, DB::table('journal_entries')->count());
        } catch (\RuntimeException $e) {
            self::fail('Idempotent completed settlement should remain completed');
        }
    }

    public function test_supplier_claim_cannot_be_netted_against_debt_to_another_carrier(): void
    {
        $id = $this->cost();
        DB::table('suppliers')->insert(['id' => 3, 'company_id' => 1, 'supplier_name' => 'Synthetic carrier', 'ledger_account_id' => 12, 'scope_all_branches' => 1]);
        DB::table('shipment_costs')->where('id', $id)->update(['payee_id' => 3]);
        $service = app(ShipmentCostClaimService::class);
        $service->approve(1, $id, 1, $this->approval(), 1);
        try {
            $service->settleSupplier(1, $id, 1, $this->approval(), 1);
            self::fail('A different carrier debt netted against goods supplier');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('لا تكفي', $e->getMessage());
        }
        self::assertSame(1, DB::table('journal_entries')->count());
        self::assertNull(DB::table('shipment_costs')->where('id', $id)->value('settlement_journal_id'));
    }

    public function test_partial_claim_receipt_cannot_post_a_journal_or_mark_settlement(): void
    {
        $id = $this->cost();
        app(ShipmentCostClaimService::class)->approve(1, $id, 1, $this->approval(), 1);
        DB::table('accounts')->insert(['id' => 33, 'company_id' => 1, 'account_code' => 'QA-BANK', 'account_name' => 'Synthetic bank', 'account_type' => 'ASSET', 'normal_side' => 'DEBIT', 'allow_posting' => 1, 'allow_cost_center' => 0]);
        DB::table('financial_accounts')->insert(['id' => 1, 'company_id' => 1, 'branch_id' => 1, 'account_code' => 'QA-SAR', 'account_name' => 'Synthetic bank', 'account_type' => 'BANK', 'gl_account_id' => 33, 'currency_code' => 'SAR']);
        DB::table('voucher_types')->insert(['id' => 1, 'type_code' => 'RECEIPT', 'type_name' => 'Synthetic receipt']);
        $voucher = DB::table('vouchers')->insertGetId(['company_id' => 1, 'branch_id' => 1, 'voucher_type_id' => 1, 'voucher_number' => 'QA-PARTIAL', 'voucher_date' => '2026-12-01', 'reference_type' => 'SHIPMENT_CLAIM', 'reference_id' => $id, 'amount' => '50', 'foreign_amount' => '50', 'currency_code' => 'SAR', 'exchange_rate' => '1', 'financial_account_id' => 1, 'payment_method' => 'BANK', 'created_by' => 1]);
        $result = app(AccountingEngine::class)->voucher(['company_id' => 1, 'voucher_id' => $voucher, 'created_by' => 1]);
        self::assertFalse($result->success);
        self::assertSame(1, DB::table('journal_entries')->count());
        self::assertNull(DB::table('shipment_costs')->where('id', $id)->value('settlement_journal_id'));
        self::assertNull(DB::table('vouchers')->where('id',$voucher)->value('journal_entry_id'));
    }
}
