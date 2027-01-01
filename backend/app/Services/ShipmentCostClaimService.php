<?php

namespace App\Services;

use App\Services\Accounting\ItemAccountingResolver;
use App\Services\Accounting\PostingSupport;
use Illuminate\Support\Facades\DB;

/** Approved documents use the existing JournalService, year locks, account mappings and audit. */
final class ShipmentCostClaimService
{
    private function locked(int $company, int $id, ?int $branch): array
    {
        if (! app(ShipmentCostFinancialPolicy::class)->enabled()) {
            throw new \RuntimeException('SHIPMENT_FINANCIAL_SCHEMA_REQUIRED');
        }
        $source = DB::table('shipment_costs')->where('company_id', $company)->where('id', $id)->first();
        if (! $source) {
            throw new \RuntimeException('التكلفة غير موجودة.');
        }
        $shipment = DB::table('shipments')->where('company_id', $company)->where('id', $source->shipment_id)->lockForUpdate()->first();
        $cost = DB::table('shipment_costs')->where('company_id', $company)->where('id', $id)->lockForUpdate()->first();
        if (! $shipment || ! $cost || (int) $shipment->branch_id !== (int) $cost->branch_id || ($branch !== null && (int) $cost->branch_id !== $branch)) {
            throw new \RuntimeException('المطالبة خارج نطاق المؤسسة أو الفرع.');
        }
        if ($cost->financial_treatment !== 'RECOVERABLE' || $cost->billing_treatment !== 'CLAIM' || ! $cost->financial_policy_snapshot) {
            throw new \RuntimeException('اختر معالجة المطالبة المستقلة صراحةً قبل الاعتماد.');
        }
        if (DB::table('purchase_invoice_lines')->where('company_id', $company)->where('shipment_cost_id', $id)->exists() || DB::table('sales_invoice_lines')->where('company_id', $company)->where('shipment_cost_id', $id)->exists()) {
            throw new \RuntimeException('التكلفة محملة على فاتورة بالفعل؛ لا تنشئ مطالبة ثانية.');
        }

        return [$shipment, $cost];
    }

    public function approve(int $company, int $id, int $user, array $approval, ?int $branch = null): int
    {
        return DB::transaction(function () use ($company, $id, $user, $approval, $branch) {
            [$shipment,$cost] = $this->locked($company, $id, $branch);
            if ($cost->claim_journal_id) {
                return (int) $cost->claim_journal_id;
            }
            $reason = trim((string) ($approval['reason'] ?? ''));
            $reference = trim((string) ($approval['reference'] ?? ''));
            if (mb_strlen($reason) < 10 || $reference === '') {
                throw new \RuntimeException('مرجع اعتماد وسبب محاسبي واضح مطلوبان للمطالبة المستقلة.');
            }
            app(ShipmentCostFinancialPolicy::class)->fields($shipment, [], $cost);
            $tax = app(TaxEngineService::class)->resolve($company, $cost->billing_tax_code_id ? (int) $cost->billing_tax_code_id : null, $cost->expense_date, 'SALES');
            if (! $tax || (! $tax->is_out_of_scope && ! $tax->is_exempt)) {
                throw new \RuntimeException('المطالبة المستقلة هنا لتعويض موثق معفى أو خارج نطاق الضريبة؛ أي تحميل خاضع للضريبة يستخدم فاتورة بكودها الفعلي.');
            }
            if ($cost->cost_status !== 'DRAFT' || $cost->journal_entry_id || $cost->voucher_id) {
                throw new \RuntimeException('سبق إثبات التكلفة؛ لا تعيد إثباتها بمطالبة ثانية.');
            }
            app(SulbDocumentSequenceService::class)->lockVoucherCompany($company);
            $debit = ['account_id' => (int) $cost->claim_account_id, 'debit' => $cost->amount, 'credit' => '0', 'party_type' => $cost->claim_party_type, 'party_id' => (int) $cost->claim_party_id, 'currency_code' => $cost->currency_code, 'exchange_rate' => $cost->exchange_rate, 'foreign_debit' => $cost->foreign_amount, 'foreign_credit' => '0', 'description' => 'مطالبة شحن معتمدة '.$reference];
            $journal = app(AccountingService::class)->post(['company_id' => $company, 'branch_id' => (int) $cost->branch_id, 'entry_date' => $cost->expense_date, 'source_type' => 'SHIPMENT_COST', 'source_id' => $id, 'reference_no' => $reference, 'description' => $reason, 'currency_code' => $cost->currency_code, 'exchange_rate' => $cost->exchange_rate, 'lines' => [$debit, app(ShipmentCostFinancialPolicy::class)->credit($cost, $shipment)], 'is_system_generated' => 1, 'created_by' => $user]);
            $voucher = app(ShipmentCostService::class)->recordClaimVoucher($cost, $shipment, $user, $journal);
            DB::table('shipment_costs')->where('id', $id)->update(['cost_status' => 'POSTED', 'claim_journal_id' => $journal, 'journal_entry_id' => $journal, 'voucher_id' => $voucher, 'distributed' => 1, 'posted_at' => now(), 'posted_by' => $user, 'updated_at' => now()]);
            $this->audit($cost, $user, 'CLAIM_APPROVED', ['journal_entry_id' => $journal, 'reference' => $reference, 'reason' => $reason, 'tax_code_id' => (int) $tax->id]);

            return $journal;
        }, 3);
    }

    public function settleSupplier(int $company, int $id, int $user, array $approval, ?int $branch = null): int
    {
        return DB::transaction(function () use ($company, $id, $user, $approval, $branch) {
            [$shipment,$cost] = $this->locked($company, $id, $branch);
            if ($cost->settlement_journal_id) {
                return (int) $cost->settlement_journal_id;
            }
            app(ShipmentCostFinancialPolicy::class)->assertApprovedClaim($cost);
            if (! $cost->claim_journal_id || $cost->claim_party_type !== 'SUPPLIER') {
                throw new \RuntimeException('تحتاج تسوية المورد إلى مطالبة مورد معتمدة أولًا.');
            }
            $reason = trim((string) ($approval['reason'] ?? ''));
            $reference = trim((string) ($approval['reference'] ?? ''));
            $date = (string) ($approval['entry_date'] ?? '');
            if (mb_strlen($reason) < 10 || $reference === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                throw new \RuntimeException('مرجع التسوية وتاريخها وسبب اعتمادها مطلوبة.');
            }
            $account = app(ItemAccountingResolver::class)->payable($company, (int) $cost->claim_party_id);
            // Supplier row serializes settlements against this party, in addition to the claim row.
            DB::table('suppliers')->where('company_id', $company)->where('id', $cost->claim_party_id)->lockForUpdate()->first();
            $year = DB::table('financial_years')->where('company_id', $company)->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->lockForUpdate()->first();
            if (! $year || (int) $year->is_closed === 1) {
                throw new \RuntimeException('السنة المالية غير متاحة للتسوية.');
            }
            $entries = DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->where('j.company_id', $company)->where('j.status', 'POSTED')->where('l.company_id', $company)->where('l.branch_id', $cost->branch_id)->where('l.account_id', $account)->where('l.party_type', 'SUPPLIER')->where('l.party_id', $cost->claim_party_id)->where('l.currency_code', $cost->currency_code)->select('l.id', 'l.credit', 'l.debit', 'l.foreign_credit', 'l.foreign_debit')->orderBy('l.id')->lockForUpdate()->get();
            $balance = '0';
            $foreignBalance = '0';
            foreach ($entries as $entry) {
                $balance = bcadd($balance, bcsub((string) $entry->credit, (string) $entry->debit, 3), 3);
                $foreignBalance = bcadd($foreignBalance, bcsub((string) ($entry->foreign_credit ?? 0), (string) ($entry->foreign_debit ?? 0), 3), 3);
            }
            $baseCurrency = app(FinancialAccountService::class)->baseCurrency($company);
            $payableBase = (string) $cost->amount;
            if ($cost->currency_code !== $baseCurrency) {
                if (bccomp($foreignBalance, (string) $cost->foreign_amount, 3) < 0 || bccomp($balance, '0', 3) <= 0) {
                    throw new \RuntimeException('الرصيد المثبت بعملة المطالبة لا يكفي أو أن بياناته الأجنبية غير مكتملة؛ لا تسوِّ على رصيد بعملة أخرى.');
                }$payableBase = DocumentMoney::round(bcdiv(bcmul($balance, (string) $cost->foreign_amount, 18), $foreignBalance, 18));
            }
            if (bccomp($balance, $payableBase, 3) < 0) {
                throw new \RuntimeException('مستحقات المورد المثبتة لا تكفي للتسوية الكاملة؛ لا تخصم مبلغًا غير مستحق.');
            }
            $common = ['party_type' => 'SUPPLIER', 'party_id' => (int) $cost->claim_party_id, 'currency_code' => $cost->currency_code, 'exchange_rate' => $cost->exchange_rate];
            $lines = [[...$common, 'exchange_rate' => DocumentMoney::round(bcdiv($payableBase, (string) $cost->foreign_amount, 18), 10), 'account_id' => $account, 'debit' => $payableBase, 'credit' => '0', 'foreign_debit' => $cost->foreign_amount, 'foreign_credit' => '0'], [...$common, 'account_id' => (int) $cost->claim_account_id, 'debit' => '0', 'credit' => $cost->amount, 'foreign_debit' => '0', 'foreign_credit' => $cost->foreign_amount]];
            $difference = bcsub($payableBase, (string) $cost->amount, 3);
            if (bccomp($difference, '0', 3) !== 0) {
                $gain = bccomp($difference, '0', 3) > 0;
                $fx = app(PostingSupport::class)->setting($company, $gain ? 'FX_GAIN_ACCOUNT' : 'FX_LOSS_ACCOUNT');
                $absolute = ltrim($difference, '-');
                $lines[] = ['account_id' => $fx, 'debit' => $gain ? '0' : $absolute, 'credit' => $gain ? $absolute : '0', 'currency_code' => $baseCurrency, 'exchange_rate' => '1', 'description' => 'فرق صرف محقق بتسوية المطالبة'];
            }
            $journal = app(AccountingService::class)->post(['company_id' => $company, 'branch_id' => (int) $cost->branch_id, 'entry_date' => $date, 'source_type' => 'SHIPMENT_CLAIM_SETTLEMENT', 'source_id' => $id, 'reference_no' => $reference, 'description' => $reason, 'currency_code' => $cost->currency_code, 'exchange_rate' => $cost->exchange_rate, 'lines' => $lines, 'is_system_generated' => 1, 'created_by' => $user]);
            DB::table('shipment_costs')->where('id', $id)->update(['settlement_journal_id' => $journal, 'updated_at' => now()]);
            $this->audit($cost, $user, 'CLAIM_SETTLED', ['journal_entry_id' => $journal, 'reference' => $reference, 'reason' => $reason, 'basis' => 'CURRENT_PARTY_CURRENCY_WEIGHTED_BOOK_VALUE', 'payable_base' => $payableBase, 'claim_base' => (string) $cost->amount, 'realized_fx' => $difference, 'source_line_ids' => $entries->pluck('id')->all()]);

            return $journal;
        }, 3);
    }

    private function audit(object $cost, int $user, string $action, array $data): void
    {
        DB::table('audit_logs')->insert(['company_id' => $cost->company_id, 'branch_id' => $cost->branch_id, 'user_id' => $user, 'module_name' => 'SHIPMENT_COST', 'action_type' => $action, 'record_id' => $cost->id, 'description' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
}
