<?php

namespace App\Services;

use App\Services\Accounting\PostingResult;
use App\Services\Accounting\PostingSupport;
use Illuminate\Support\Facades\DB;

/** Existing voucher engine adapter for the full settlement of one approved claim. */
final class ShipmentClaimReceipt
{
    public function post(object $voucher, object $cash, bool $receipt, int $user): PostingResult
    {
        if (! $receipt || ! app(ShipmentCostFinancialPolicy::class)->enabled()) {
            throw new \RuntimeException('تسوية المطالبة النقدية تستخدم سند قبض معتمدًا فقط.');
        }
        $company = (int) $voucher->company_id;
        $id = (int) $voucher->reference_id;
        $source = DB::table('shipment_costs')->where('company_id', $company)->where('id', $id)->first();
        if (! $source) {
            throw new \RuntimeException('المطالبة غير موجودة في نطاق المؤسسة.');
        }
        $shipment = DB::table('shipments')->where('company_id', $company)->where('id', $source->shipment_id)->lockForUpdate()->first();
        $cost = DB::table('shipment_costs')->where('company_id', $company)->where('id', $id)->lockForUpdate()->first();
        if (! $shipment || ! $cost || (int) $cost->branch_id !== (int) $voucher->branch_id || $cost->cost_status !== 'POSTED' || ! $cost->claim_journal_id || $cost->billing_treatment !== 'CLAIM' || $cost->settlement_journal_id) {
            throw new \RuntimeException('المطالبة غير معتمدة أو خارج الفرع أو تمت تسويتها بالفعل.');
        }
        app(ShipmentCostFinancialPolicy::class)->assertApprovedClaim($cost);
        if ($voucher->currency_code !== $cost->currency_code || bccomp((string) $voucher->foreign_amount, (string) $cost->foreign_amount, 3) !== 0) {
            throw new \RuntimeException('سند القبض يجب أن يسوي كامل مبلغ المطالبة بعملتها الأصلية؛ لا تحولها ضمنيًا إلى عملة أخرى.');
        }
        $money = app(FinancialAccountService::class);
        $money->assertCurrency($cash, $cost->currency_code);
        $rate = $money->documentQuote($company, $cost->currency_code, $voucher->voucher_date, $voucher->exchange_rate, $user);
        $cashBase = DocumentMoney::base($voucher->foreign_amount, $rate);
        if (bccomp($cashBase, (string) $voucher->amount, 3) !== 0) {
            throw new \RuntimeException('قيمة سند القبض الأساسية لا تطابق المبلغ الأصلي وسعر الصرف المعتمد.');
        }
        $lines = [['account_id' => (int) $cash->gl_account_id, 'financial_account_id' => (int) $cash->id, 'debit' => $cashBase, 'credit' => '0', 'currency_code' => $cost->currency_code, 'exchange_rate' => $rate, 'foreign_debit' => $cost->foreign_amount, 'foreign_credit' => '0'], ['account_id' => (int) $cost->claim_account_id, 'debit' => '0', 'credit' => $cost->amount, 'party_type' => $cost->claim_party_type, 'party_id' => (int) $cost->claim_party_id, 'currency_code' => $cost->currency_code, 'exchange_rate' => $cost->exchange_rate, 'foreign_debit' => '0', 'foreign_credit' => $cost->foreign_amount]];
        $difference = bcsub($cashBase, (string) $cost->amount, 3);
        if (bccomp($difference, '0', 3) !== 0) {
            $gain = bccomp($difference, '0', 3) > 0;
            $fx = app(PostingSupport::class)->setting($company, $gain ? 'FX_GAIN_ACCOUNT' : 'FX_LOSS_ACCOUNT');
            $absolute = ltrim($difference, '-');
            $lines[] = ['account_id' => $fx, 'debit' => $gain ? '0' : $absolute, 'credit' => $gain ? $absolute : '0', 'currency_code' => $money->baseCurrency($company), 'exchange_rate' => '1', 'description' => 'فرق صرف محقق عند تحصيل المطالبة'];
        }
        $journal = app(AccountingService::class)->post(['company_id' => $company, 'branch_id' => (int) $cost->branch_id, 'entry_date' => $voucher->voucher_date, 'source_type' => 'VOUCHER', 'source_id' => (int) $voucher->id, 'reference_no' => $voucher->voucher_number, 'description' => 'تحصيل مطالبة الشحن #'.$id, 'currency_code' => $cost->currency_code, 'exchange_rate' => $rate, 'lines' => $lines, 'is_system_generated' => 1, 'created_by' => $user]);
        DB::table('vouchers')->where('id', $voucher->id)->update(['journal_entry_id' => $journal, 'cash_account_id' => $cash->gl_account_id, 'financial_account_id' => $cash->id, 'updated_at' => now()]);
        DB::table('shipment_costs')->where('id', $id)->update(['settlement_journal_id' => $journal, 'updated_at' => now()]);
        DB::table('audit_logs')->insert(['company_id' => $company, 'branch_id' => $cost->branch_id, 'user_id' => $user, 'module_name' => 'SHIPMENT_COST', 'action_type' => 'CLAIM_RECEIVED', 'record_id' => $id, 'description' => json_encode(['voucher_id' => (int) $voucher->id, 'journal_entry_id' => $journal, 'claim_base' => (string) $cost->amount, 'cash_base' => $cashBase, 'realized_fx' => $difference], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

        return PostingResult::success('اعتمد تحصيل المطالبة وسند القبض دون تكرار ذمة أو إيراد.', $journal, (int) $voucher->id);
    }
}
