<?php

namespace App\Services;

use App\Services\Accounting\ItemAccountingResolver;
use App\Services\Accounting\PostingSupport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Explicit commercial roles; does not create a claim, invoice, tax or settlement. */
final class ShipmentCostFinancialPolicy
{
    public function enabled(): bool
    {
        $columns = ['financial_treatment', 'payer_type', 'payer_id', 'claim_party_type', 'claim_party_id', 'claim_account_id', 'claim_journal_id', 'settlement_journal_id', 'financial_policy_snapshot', 'billing_tax_code_id'];
        $flags = array_map(fn ($column) => Schema::hasColumn('shipment_costs', $column), $columns);
        if (in_array(true, $flags, true) && in_array(false, $flags, true)) {
            throw new \RuntimeException('SHIPMENT_FINANCIAL_SCHEMA_INCOMPLETE');
        }

        return ! in_array(false, $flags, true);
    }

    public function fields(object $shipment, array $input, ?object $previous = null): array
    {
        $keys = ['financial_treatment', 'payer_type', 'payer_id', 'claim_party_type', 'claim_party_id', 'claim_account_id', 'billing_tax_code_id', 'billing_treatment', 'billing_item_id'];
        if (! $this->enabled()) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $input)) {
                    throw new \RuntimeException('SHIPMENT_FINANCIAL_SCHEMA_REQUIRED');
                }
            }

            return [];
        }
        $d = [];
        foreach ($keys as $key) {
            $d[$key] = array_key_exists($key, $input) ? $input[$key] : ($previous->$key ?? null);
        }
        $d['financial_treatment'] = $d['financial_treatment'] ?? 'COMPANY';
        $d['billing_treatment'] = $d['billing_treatment'] ?? 'INTERNAL';
        if (! in_array($d['financial_treatment'], ['COMPANY', 'RECOVERABLE', 'PAYABLE'], true) || ! in_array($d['billing_treatment'], ['INTERNAL', 'INCLUDED', 'INVOICE', 'CLAIM'], true)) {
            throw new \RuntimeException('اختر معالجة مالية وطريقة تحميل صريحتين للتكلفة.');
        }
        $company = (int) $shipment->company_id;
        $branch = (int) $shipment->branch_id;
        $paid = strtoupper((string) ($input['payment_status'] ?? $previous->payment_status ?? 'UNPAID')) === 'PAID';
        if (! $previous && ! array_key_exists('payer_type', $input)) {
            $d['payer_type'] = $paid ? 'COMPANY' : null;
        }
        foreach (['payer', 'claim_party'] as $role) {
            $type = $d[$role.'_type'];
            $id = $d[$role.'_id'];
            if ($type === 'COMPANY' && $role === 'payer') {
                if ($id !== null && (int) $id !== $company) {
                    throw new \RuntimeException('هوية المؤسسة الدافعة لا تطابق النطاق.');
                }$d[$role.'_id'] = null;

                continue;
            }if ($type === null && $id === null) {
                continue;
            }if (! in_array($type, ['CUSTOMER', 'SUPPLIER'], true)) {
                throw new \RuntimeException('اختر طرفًا مسجلاً وموثقًا؛ يمثل الناقل المستقل بمورد خدمة مستقل.');
            }ShipmentCostPayee::assertAccessible($company, $branch, $type, $id !== null ? (int) $id : null);
        }
        if ($paid && ! $d['payer_type']) {
            throw new \RuntimeException('حدد من دفع التكلفة فعليًا؛ لا يستنتج من متحملها.');
        }
        $recoverable = $d['financial_treatment'] === 'RECOVERABLE';
        $d['cost_bearer'] = $recoverable ? 'COUNTERPARTY' : 'COMPANY';
        if ($recoverable) {
            $expected = $shipment->shipment_type === 'SALE' ? 'CUSTOMER' : 'SUPPLIER';
            $party = $expected === 'CUSTOMER' ? $shipment->customer_id : $shipment->supplier_id;
            if ($d['claim_party_type'] !== $expected || (int) $d['claim_party_id'] !== (int) $party) {
                throw new \RuntimeException('جهة المطالبة يجب أن تطابق طرف الشحنة ونطاقها.');
            }if (! in_array($d['billing_treatment'], ['CLAIM', 'INVOICE', 'INCLUDED'], true)) {
                throw new \RuntimeException('اختر المطالبة المستقلة أو بند الفاتورة أو أنها مشمولة في السعر دون إضافة جديدة.');
            }if ($d['billing_treatment'] === 'INVOICE' && $expected !== 'CUSTOMER') {
                throw new \RuntimeException('مطالبة المورد تستخدم مستند مطالبة وتسوية مستقلين ولا تخصم من فاتورة مشتريات مباشرة.');
            }
        } elseif ($d['claim_party_type'] !== null || $d['claim_party_id'] !== null) {
            throw new \RuntimeException('جهة المطالبة تخص تكلفة مستحقة على الطرف المقابل فقط.');
        }
        if ($d['financial_treatment'] === 'COMPANY' && ! in_array($d['billing_treatment'], ['INTERNAL', 'INCLUDED'], true)) {
            throw new \RuntimeException('التكلفة التي تتحملها المؤسسة لا تنشئ مطالبة أو تحميلًا تلقائيًا.');
        }
        if ($d['financial_treatment'] === 'PAYABLE') {
            if ($paid) {
                throw new \RuntimeException('السداد لفاتورة المستحق الفعلي يتم بسندها المعتمد؛ لا تثبت سداد التكلفة مرتين.');
            }if ($d['billing_treatment'] !== 'INVOICE') {
                throw new \RuntimeException('المستحق للطرف المقابل يحتاج اختيار فاتورة شراء أو خدمة صريحة.');
            }$payeeType = array_key_exists('payee_type', $input) ? $input['payee_type'] : ($previous->payee_type ?? null);
            $payeeId = array_key_exists('payee_id', $input) ? $input['payee_id'] : ($previous->payee_id ?? null);
            if ($payeeType !== 'SUPPLIER' || ! $payeeId) {
                throw new \RuntimeException('حدد المورد المستحق فعليًا؛ الناقل المستقل لا يضاف إلى ذمة مورد البضاعة.');
            }ShipmentCostPayee::assertAccessible($company, $branch, 'SUPPLIER', (int) $payeeId);
        }
        if (! empty($input['capitalizable'] ?? $previous->capitalizable ?? false) && ($shipment->shipment_type === 'SALE' || $d['financial_treatment'] === 'PAYABLE')) {
            throw new \RuntimeException('رسملة التكلفة تحتاج مسار تكلفة مخزون الشراء؛ لا ترسمل مصروف خدمة بيع أو فاتورة ناقل مستقلة تلقائيًا.');
        }
        if ($paid && $d['payer_type'] !== 'COMPANY' && ! empty($input['financial_account_id'] ?? $previous->financial_account_id ?? null)) {
            throw new \RuntimeException('الدافع طرف خارجي؛ لا تربط السداد بخزينة المؤسسة في الوقت نفسه.');
        }
        if ($d['billing_treatment'] === 'CLAIM') {
            if (! empty($input['capitalizable'] ?? $previous->capitalizable ?? false)) {
                throw new \RuntimeException('المبلغ المسترد من الطرف الآخر لا يرسمل تلقائيًا ضمن مخزون المؤسسة.');
            }
            $account = DB::table('accounts')->where('company_id', $company)->where('id', (int) $d['claim_account_id'])->where('is_active', 1)->where('is_group', 0)->where('allow_posting', 1)->where('account_type', 'ASSET')->first();
            if (! $account) {
                throw new \RuntimeException('اختر حساب أصل مطالبات فعليًا صالحًا للترحيل؛ لا ينشئ النظام حسابًا بديلًا.');
            }if (DB::table('financial_accounts')->where('company_id', $company)->where('gl_account_id', $account->id)->exists() || DB::table('items')->where('company_id', $company)->where('inventory_account_id', $account->id)->exists() || DB::table('accounting_settings')->where('company_id', $company)->where('setting_key', 'INVENTORY_ACCOUNT')->where('account_id', $account->id)->exists()) {
                throw new \RuntimeException('حساب المطالبة مستقل عن النقد والمخزون؛ اختر حساب ذمم أو مطالبات مناسبًا.');
            }
        } elseif ($d['claim_account_id'] !== null) {
            throw new \RuntimeException('حساب المطالبة يخص المستند المستقل فقط.');
        }
        if ($d['billing_treatment'] === 'INVOICE') {
            if (! $d['billing_tax_code_id']) {
                throw new \RuntimeException('اختر المعالجة الضريبية الفعلية لبند التكلفة قبل الفوترة.');
            }app(TaxEngineService::class)->resolve($company, (int) $d['billing_tax_code_id'], (string) ($input['expense_date'] ?? $previous->expense_date), $d['financial_treatment'] === 'PAYABLE' ? 'PURCHASE' : 'SALES');
            $item = DB::table('items')->where('company_id', $company)->where('id', (int) $d['billing_item_id'])->where('is_active', 1)->where('item_type', 'SERVICE')->where('track_inventory', 0)->first();
            if (! $item) {
                throw new \RuntimeException('اختر صنف خدمة فعليًا وربطه المحاسبي والضريبي قبل تحميل التكلفة على فاتورة.');
            }
        }
        $d['financial_policy_snapshot'] = json_encode(['version' => 'SHIPMENT_COST_FINANCIAL_V1', 'roles' => array_intersect_key($d, array_flip($keys))], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $d;
    }

    public function assertApprovedClaim(object $cost): void
    {
        if (! $cost->claim_journal_id || $cost->cost_status !== 'POSTED' || ! DB::table('journal_entries')->where('company_id', $cost->company_id)->where('branch_id', $cost->branch_id)->where('id', $cost->claim_journal_id)->where('source_type', 'SHIPMENT_COST')->where('source_id', $cost->id)->where('status', 'POSTED')->whereNull('reversed_at')->lockForUpdate()->first()) {
            throw new \RuntimeException('قيد المطالبة المعتمد غير متاح أو معكوس؛ لا تنفذ تسوية بدونه.');
        }
    }

    public function credit(object $cost, object $shipment): array
    {
        $company = (int) $shipment->company_id;
        $branch = (int) $shipment->branch_id;
        $paid = $cost->payment_status === 'PAID';
        $payer = $cost->payer_type ?? 'COMPANY';
        $line = ['debit' => '0', 'credit' => (string) $cost->amount, 'currency_code' => $cost->currency_code, 'exchange_rate' => $cost->exchange_rate, 'foreign_debit' => '0', 'foreign_credit' => (string) $cost->foreign_amount, 'description' => 'الطرف الدائن الفعلي لتكلفة الشحن'];
        if ($paid && $payer === 'COMPANY') {
            $account = DB::table('financial_accounts')->where('company_id', $company)->where('id', $cost->financial_account_id)->where('is_active', 1)->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch))->first();
            if (! $account) {
                throw new \RuntimeException('حساب السداد غير صالح لنطاق المؤسسة والفرع.');
            }app(FinancialAccountService::class)->assertCurrency($account, $cost->currency_code);
            $line['account_id'] = (int) $account->gl_account_id;
            $line['financial_account_id'] = (int) $account->id;
        } else {
            $type = $paid ? $payer : $cost->payee_type;
            $id = $paid ? $cost->payer_id : $cost->payee_id;
            if (in_array($type, ['CUSTOMER', 'SUPPLIER'], true)) {
                $id = (int) $id;
                ShipmentCostPayee::assertAccessible($company, $branch, $type, $id);
                $resolver = app(ItemAccountingResolver::class);
                $line['account_id'] = $type === 'SUPPLIER' ? $resolver->payable($company, $id) : $resolver->receivable($company, $id);
                $line['party_type'] = $type;
                $line['party_id'] = $id;
            } else {
                $line['account_id'] = app(PostingSupport::class)->setting($company, 'ACCRUED_EXPENSE_ACCOUNT');
                if ($type && $id) {
                    $line['party_type'] = $type;
                    $line['party_id'] = $id;
                }
            }
        }

        return $line;
    }
}
