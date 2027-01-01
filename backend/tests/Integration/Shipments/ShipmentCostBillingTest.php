<?php

namespace Tests\Integration\Shipments;

use App\Services\EnterpriseInvoiceService;
use App\Services\ShipmentCostService;
use App\Services\ShipmentService;
use Illuminate\Support\Facades\DB;
use Tests\Support\SyntheticShipmentCommercialFixture;
use Tests\TestCase;

final class ShipmentCostBillingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Support/SyntheticShipmentCommercialFixture.php';
        SyntheticShipmentCommercialFixture::install(true, true);
        foreach ([[31, 'EXPENSE', 'DEBIT'], [32, 'REVENUE', 'CREDIT'], [33, 'ASSET', 'DEBIT']] as [$id,$type,$side]) {
            DB::table('accounts')->insert(['id' => $id, 'company_id' => 1, 'account_code' => 'QA-'.$id, 'account_name' => 'Synthetic mapping', 'account_type' => $type, 'normal_side' => $side, 'allow_posting' => 1, 'allow_cost_center' => 0]);
        }
        DB::table('tax_codes')->insert(['id' => 1, 'company_id' => 1, 'tax_code' => 'QA-OUT', 'tax_name' => 'Synthetic out of scope', 'tax_type' => 'VAT', 'rate' => 0, 'is_out_of_scope' => 1, 'is_active' => 1]);
        DB::table('expense_types')->where('id', 1)->update(['account_id' => 31]);
        DB::table('items')->where('id', 1)->update(['item_type' => 'SERVICE', 'track_inventory' => 0, 'purchase_expense_account_id' => 31, 'sales_account_id' => 32]);
        DB::table('customers')->insert(['id' => 1, 'company_id' => 1, 'customer_name' => 'Synthetic customer', 'ledger_account_id' => 33, 'scope_all_branches' => 1]);
        DB::table('suppliers')->insert(['id' => 3, 'company_id' => 1, 'supplier_name' => 'Synthetic independent carrier', 'ledger_account_id' => 12, 'scope_all_branches' => 1]);
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    private function cost(string $mode = 'PURCHASE', int $payee = 1, string $billing = 'INVOICE'): int
    {
        $sid = app(ShipmentService::class)->save(['shipment_type' => $mode, 'branch_id' => 1, 'shipment_date' => '2026-12-01', 'supplier_id' => $mode === 'PURCHASE' ? 1 : null, 'customer_id' => $mode === 'SALE' ? 1 : null, 'currency_code' => 'SAR'], 1, 1, 1);

        return app(ShipmentCostService::class)->storeDraft(['company_id' => 1, 'branch_id' => 1, 'shipment_id' => $sid, 'expense_type_id' => 1, 'expense_date' => '2026-12-01', 'currency_code' => 'USD', 'original_amount' => '100', 'payment_status' => 'UNPAID', 'capitalizable' => false, 'payee_type' => 'SUPPLIER', 'payee_id' => $payee, 'financial_treatment' => $mode === 'PURCHASE' ? 'PAYABLE' : 'RECOVERABLE', 'billing_treatment' => $billing, 'billing_tax_code_id' => $billing === 'INVOICE' ? 1 : null, 'billing_item_id' => $billing === 'INVOICE' ? 1 : null, 'claim_party_type' => $mode === 'SALE' ? 'CUSTOMER' : null, 'claim_party_id' => $mode === 'SALE' ? 1 : null, 'created_by' => 1]);
    }

    private function invoice(int $cost, string $mode = 'PURCHASE', int $party = 1): int
    {
        return app(EnterpriseInvoiceService::class)->saveDraft($mode, ['supplier_id' => $party, 'customer_id' => $party, 'invoice_date' => '2026-12-01', 'currency_code' => 'SAR', 'cost_ids' => [$cost]], 1, 1, 1);
    }

    public function test_supplier_freight_is_invoiced_once_using_actual_service_mapping_and_no_second_cost_journal(): void
    {
        $cost = $this->cost();
        $id = $this->invoice($cost);
        $line = DB::table('purchase_invoice_lines')->where('purchase_invoice_id', $id)->first();
        self::assertSame($cost, (int) $line->shipment_cost_id);
        self::assertNull($line->shipment_id);
        self::assertSame('375.000', $line->base_total_before_vat);
        self::assertSame(0, DB::table('journal_entries')->count());
        $posted = app(EnterpriseInvoiceService::class)->post('PURCHASE', 1, $id, 1, 1);
        self::assertSame($posted['journal_entry_id'], app(EnterpriseInvoiceService::class)->post('PURCHASE', 1, $id, 1, 1)['journal_entry_id']);
        self::assertSame(1, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('inventory_lots')->count());
        self::assertSame('POSTED', DB::table('shipment_costs')->where('id', $cost)->value('cost_status'));
        self::assertSame((int) $posted['journal_entry_id'], (int) DB::table('shipment_costs')->where('id', $cost)->value('journal_entry_id'));
        try {
            $this->invoice($cost);
            self::fail('Freight invoiced twice');
        } catch (\RuntimeException $e) {
            self::assertNotEmpty($e->getMessage());
        }self::assertSame(1, DB::table('purchase_invoices')->count());
    }

    public function test_independent_carrier_cannot_be_added_to_goods_supplier_payable(): void
    {
        $cost = $this->cost('PURCHASE', 3);
        try {
            $this->invoice($cost, 'PURCHASE', 1);
            self::fail('Carrier payable assigned to goods supplier');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('المستحق الفعلي', $e->getMessage());
        }self::assertSame(0, DB::table('purchase_invoices')->count());
        $id = $this->invoice($cost, 'PURCHASE', 3);
        self::assertSame(3, (int) DB::table('purchase_invoices')->where('id', $id)->value('supplier_id'));
    }

    public function test_customer_recharge_requires_posted_cost_and_explicit_selection_and_does_not_post_the_cost_twice(): void
    {
        $cost = $this->cost('SALE', 3);
        try {
            $this->invoice($cost, 'SALE');
            self::fail('Unrecognized cost recharged');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('اعتمد التكلفة', $e->getMessage());
        }
        app(ShipmentCostService::class)->approveOperating(1, $cost, 1, ['reference' => 'QA-EXPENSE', 'reason' => 'Synthetic approved operational expense'], 1);
        $id = $this->invoice($cost, 'SALE');
        app(EnterpriseInvoiceService::class)->post('SALE', 1, $id, 1, 1);
        self::assertSame(2, DB::table('journal_entries')->count());
        self::assertSame(1, DB::table('journal_entries')->where('source_type', 'SHIPMENT_COST')->count());
        self::assertSame('375.000', DB::table('journal_entry_lines')->where('account_id', 31)->sum('debit'));
        self::assertSame('375.000', DB::table('journal_entry_lines')->where('account_id', 32)->sum('credit'));
    }

    public function test_cost_included_in_sale_price_is_never_added_as_a_second_line(): void
    {
        $cost = $this->cost('SALE', 3, 'INCLUDED');
        try {
            $this->invoice($cost, 'SALE');
            self::fail('Included freight recharged');
        } catch (\RuntimeException $e) {
            self::assertNotEmpty($e->getMessage());
        }self::assertSame(0, DB::table('sales_invoices')->count());
        self::assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_goods_and_same_supplier_freight_share_one_invoice_without_invalidating_current_cost_read(): void
    {
        DB::statement('ALTER TABLE shipment_costs ADD CONSTRAINT qa_cost_parent FOREIGN KEY (shipment_id) REFERENCES shipments(id) ON DELETE RESTRICT ON UPDATE RESTRICT');
        config(['shipment_cost_read.enabled' => true, 'shipment_allocation.enabled' => false]);
        $cost = $this->cost();
        $sid = (int) DB::table('shipment_costs')->where('id', $cost)->value('shipment_id');
        DB::table('shipments')->where('id', $sid)->update(['commercial_status' => 'READY', 'status' => 'READY']);
        DB::table('shipment_items')->insert(['company_id' => 1, 'shipment_id' => $sid, 'item_id' => 2, 'gross_qty_kg' => 10, 'accepted_qty_kg' => 10, 'qty_kg' => 10, 'currency_code' => 'SAR', 'exchange_rate' => '1', 'unit_price_per_kg' => 2, 'unit_price' => 2000, 'preliminary_price_state' => 'SET']);
        $service = app(EnterpriseInvoiceService::class);
        $id = $service->saveDraft('PURCHASE', ['supplier_id' => 1, 'invoice_date' => '2026-12-01', 'currency_code' => 'SAR', 'shipment_ids' => [$sid], 'cost_ids' => [$cost]], 1, 1, 1);
        $result = $service->post('PURCHASE', 1, $id, 1, 1);
        self::assertSame(1, DB::table('journal_entries')->count());
        self::assertSame('395.000', DB::table('purchase_invoices')->where('id', $id)->value('base_total_amount'));
        self::assertSame('20.000', DB::table('inventory_lots')->sum('total_cost'));
        self::assertSame((int) $result['journal_entry_id'], (int) DB::table('shipment_costs')->where('id', $cost)->value('journal_entry_id'));
    }

    public function test_void_of_supplier_service_invoice_preserves_source_and_creates_unposted_replacement(): void
    {
        DB::table('financial_years')->where('company_id', 1)->update(['end_date' => '2030-12-31']);
        $cost = $this->cost();
        $service = app(EnterpriseInvoiceService::class);
        $id = $this->invoice($cost);
        $posted = $service->post('PURCHASE', 1, $id, 1, 1);
        $service->void('PURCHASE', 1, $id, 1, 'Synthetic service invoice cancellation', 1);
        self::assertSame('VOID', DB::table('purchase_invoices')->where('id', $id)->value('document_status'));
        $old = DB::table('shipment_costs')->where('id', $cost)->first();
        self::assertSame('VOID', $old->cost_status);
        self::assertSame((int) $posted['journal_entry_id'], (int) $old->journal_entry_id);
        $copy = DB::table('shipment_costs')->where('recreated_from_cost_id', $cost)->first();
        self::assertNotNull($copy);
        self::assertSame('DRAFT', $copy->cost_status);
        self::assertNull($copy->journal_entry_id);
        self::assertSame($old->foreign_amount, $copy->foreign_amount);
        self::assertSame($old->currency_code, $copy->currency_code);
        self::assertSame(2, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('inventory_lots')->count());
        try {
            $service->void('PURCHASE', 1, $id, 1, 'Synthetic repeated cancellation', 1);
            self::fail('VOID invoice reversed twice');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('المرحلة', $e->getMessage());
        }
        self::assertSame(1, DB::table('shipment_costs')->where('recreated_from_cost_id', $cost)->count());
    }

    public function test_clearing_actual_payee_cannot_preserve_a_payable_financial_policy(): void
    {
        $cost = $this->cost();
        try {
            app(ShipmentCostService::class)->updateDraft(1, $cost, ['payee_type' => null, 'payee_id' => null], 1);
            self::fail('Payable lost its actual creditor');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('المستحق', $e->getMessage());
        }
        self::assertSame('SUPPLIER', DB::table('shipment_costs')->where('id', $cost)->value('payee_type'));
    }

    public function test_omitted_capitalization_cannot_bypass_actual_cost_type_policy_for_sale(): void
    {
        DB::table('expense_types')->where('id', 1)->update(['affects_cost' => 1]);
        $sid = app(ShipmentService::class)->save(['shipment_type' => 'SALE', 'branch_id' => 1, 'shipment_date' => '2026-12-01', 'customer_id' => 1, 'currency_code' => 'SAR'], 1, 1, 1);
        try {
            app(ShipmentCostService::class)->storeDraft(['company_id' => 1, 'branch_id' => 1, 'shipment_id' => $sid, 'expense_type_id' => 1, 'expense_date' => '2026-12-01', 'original_amount' => '100', 'currency_code' => 'SAR', 'payment_status' => 'UNPAID', 'financial_treatment' => 'COMPANY', 'billing_treatment' => 'INTERNAL', 'created_by' => 1]);
            self::fail('Implicit capitalization accepted on sale');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('رسملة', $e->getMessage());
        }
        self::assertSame(0, DB::table('shipment_costs')->count());
    }

    public function test_reversed_recharge_cost_cannot_post_invoice_saved_before_the_reversal(): void
    {
        $cost = $this->cost('SALE', 3);
        app(ShipmentCostService::class)->approveOperating(1, $cost, 1, ['reference' => 'QA-EXPENSE', 'reason' => 'Synthetic expense approval'], 1);
        $invoice = $this->invoice($cost, 'SALE');
        $journal = DB::table('shipment_costs')->where('id', $cost)->value('journal_entry_id');
        DB::table('journal_entries')->where('id', $journal)->update(['reversed_at' => now()]);
        try {
            app(EnterpriseInvoiceService::class)->post('SALE', 1, $invoice, 1, 1);
            self::fail('A reversed source expense was recharged');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('معكوس', $e->getMessage());
        }
        self::assertSame('DRAFT', DB::table('sales_invoices')->where('id', $invoice)->value('document_status'));
        self::assertSame(1, DB::table('journal_entries')->count());
    }
}
