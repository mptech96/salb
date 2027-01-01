<?php

use App\Services\EnterpriseInvoiceService;
use App\Services\ShipmentCostClaimService;
use App\Services\ShipmentCostService;
use App\Services\ShipmentService;
use Illuminate\Support\Facades\DB;

/** Synthetic financial acceptance against the restored production schema only. */
function commercialFinancialSmoke(object $app): array
{
    $db = DB::connection();
    $pdo = $db->getPdo();
    $name = $pdo->query('SELECT DATABASE()')->fetchColumn();
    commercialRequire((bool) preg_match('/^sulb_ship_test_[a-f0-9]{16}$/D', $name), 'COMMERCIAL_SYNTHETIC_DATABASE_REQUIRED');
    $token = bin2hex(random_bytes(5));
    $date = '2027-01-01';
    $t = fn ($n) => DB::table($n);
    foreach (['SAR', 'USD'] as $currency) {
        commercialRequire($t('currencies')->where('currency_code', $currency)->exists(), 'COMMERCIAL_REHEARSAL_CURRENCIES_REQUIRED');
    }
    $company = $t('companies')->insertGetId(['company_name' => 'Commercial isolated QA '.$token]);
    $branch = $t('branches')->insertGetId(['company_id' => $company, 'branch_name' => 'QA '.$token]);
    $user = $t('users')->insertGetId(['company_id' => $company, 'branch_id' => $branch, 'name' => 'Isolated QA', 'username' => 'commercial-'.$token, 'password' => 'synthetic-disabled']);
    $t('financial_years')->insert(['company_id' => $company, 'year_name' => 'QA 2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    $t('company_settings')->insert(['company_id' => $company, 'base_currency_code' => 'SAR', 'currency_code' => 'SAR', 'shipment_pricing_mode' => 'FLEXIBLE']);
    foreach (['SAR', 'USD'] as $currency) {
        $t('company_currencies')->insert(['company_id' => $company, 'currency_code' => $currency, 'is_active' => 1, 'is_base' => $currency === 'SAR']);
    }$t('exchange_rates')->insert(['company_id' => $company, 'currency_code' => 'USD', 'rate_to_base' => '3.75', 'valid_from' => $date]);
    $accounts = [];
    foreach (['expense' => ['EXPENSE', 'DEBIT'], 'payable' => ['LIABILITY', 'CREDIT'], 'claim' => ['ASSET', 'DEBIT'], 'revenue' => ['REVENUE', 'CREDIT'], 'receivable' => ['ASSET', 'DEBIT']] as $role => [$type,$side]) {
        $accounts[$role] = $t('accounts')->insertGetId(['company_id' => $company, 'account_code' => 'QA-'.$role, 'account_name' => 'Synthetic '.$role, 'account_type' => $type, 'normal_side' => $side, 'allow_posting' => 1, 'allow_cost_center' => 0]);
    }
    foreach (['SUPPLIER_ACCOUNT' => 'payable', 'CUSTOMER_ACCOUNT' => 'receivable', 'ACCRUED_EXPENSE_ACCOUNT' => 'payable', 'GENERAL_EXPENSE_ACCOUNT' => 'expense'] as $key => $role) {
        $t('accounting_settings')->insert(['company_id' => $company, 'setting_key' => $key, 'account_id' => $accounts[$role]]);
    }
    $supplier = $t('suppliers')->insertGetId(['company_id' => $company, 'supplier_name' => 'Synthetic supplier', 'ledger_account_id' => $accounts['payable'], 'scope_all_branches' => 1]);
    $tax = $t('tax_codes')->insertGetId(['company_id' => $company, 'tax_code' => 'QA-OUT', 'tax_name' => 'Synthetic exempt reimbursement', 'tax_type' => 'VAT', 'rate' => 0, 'is_out_of_scope' => 1, 'is_active' => 1]);
    $item = $t('items')->insertGetId(['company_id' => $company, 'item_code' => 'QA-SERVICE', 'item_name' => 'Synthetic carrier service', 'item_type' => 'SERVICE', 'track_inventory' => 0, 'purchase_expense_account_id' => $accounts['expense'], 'sales_account_id' => $accounts['revenue']]);
    $expense = $t('expense_types')->insertGetId(['company_id' => $company, 'type_code' => 'QA', 'type_name' => 'Synthetic transport', 'account_id' => $accounts['expense'], 'usage_type' => 'SHIPMENT', 'affects_cost' => 0]);
    $shipments = $app->make(ShipmentService::class);
    $costs = $app->make(ShipmentCostService::class);
    $claims = $app->make(ShipmentCostClaimService::class);
    $shipment = $shipments->save(['shipment_type' => 'PURCHASE', 'branch_id' => $branch, 'supplier_id' => $supplier, 'shipment_date' => $date, 'currency_code' => 'SAR'], $company, $user, $branch);
    $common = ['company_id' => $company, 'branch_id' => $branch, 'shipment_id' => $shipment, 'expense_type_id' => $expense, 'expense_date' => $date, 'original_amount' => '100', 'currency_code' => 'USD', 'payment_status' => 'UNPAID', 'capitalizable' => false, 'payee_type' => 'SUPPLIER', 'payee_id' => $supplier, 'created_by' => $user];
    $claim = $costs->storeDraft($common + ['financial_treatment' => 'RECOVERABLE', 'billing_treatment' => 'CLAIM', 'claim_party_type' => 'SUPPLIER', 'claim_party_id' => $supplier, 'claim_account_id' => $accounts['claim'], 'billing_tax_code_id' => $tax]);
    commercialRequire($t('journal_entries')->where('company_id', $company)->count() === 0, 'COMMERCIAL_UNAPPROVED_FINANCIAL_EFFECT');
    $approval = ['reference' => 'QA-'.$token, 'reason' => 'Isolated synthetic approval only', 'entry_date' => $date];
    $jid = $claims->approve($company, $claim, $user, $approval, $branch);
    commercialRequire($claims->approve($company, $claim, $user, $approval, $branch) === $jid, 'COMMERCIAL_DUPLICATE_CLAIM_EFFECT');
    $claims->settleSupplier($company, $claim, $user, $approval, $branch);
    $balance = $t('journal_entry_lines')->where('company_id', $company)->where('account_id', $accounts['claim'])->selectRaw('SUM(debit-credit) b')->first()->b;
    commercialRequire(bccomp($balance, '0', 3) === 0, 'COMMERCIAL_CLAIM_BALANCE_FAILED');
    $payable = $costs->storeDraft($common + ['financial_treatment' => 'PAYABLE', 'billing_treatment' => 'INVOICE', 'billing_item_id' => $item, 'billing_tax_code_id' => $tax]);
    $invoices = $app->make(EnterpriseInvoiceService::class);
    $invoice = $invoices->saveDraft('PURCHASE', ['supplier_id' => $supplier, 'invoice_date' => $date, 'currency_code' => 'SAR', 'cost_ids' => [$payable]], $company, $user, $branch);
    $result = $invoices->post('PURCHASE', $company, $invoice, $user, $branch);
    commercialRequire($t('purchase_invoices')->where('id', $invoice)->value('base_total_amount') === '375.000', 'COMMERCIAL_DOUBLE_FX_OR_BILLING');
    commercialRequire($t('journal_entries')->where('company_id', $company)->count() === 3, 'COMMERCIAL_DUPLICATE_COST_JOURNAL');
    commercialIntegrity($pdo);
    commercialRequire(! commercialNoNewMeanings($pdo), 'COMMERCIAL_ROLLBACK_GUARD_NOT_EFFECTIVE');

    return ['financial_smoke' => 'PASS', 'claims_balanced' => true, 'same_currency_full_netting' => true, 'duplicate_claim_prevented' => true, 'supplier_service_invoice' => 'PASS', 'base_100_usd_at_3_75' => '375.000', 'new_meanings_block_old_rollback' => true, 'synthetic_company_only' => true];
}
