<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class ShipmentCostBilling
{
    public function available(int $company, ?int $branch): array
    {
        if (! app(ShipmentCostFinancialPolicy::class)->enabled()) {
            return [];
        }

        return DB::table('shipment_costs as c')->join('shipments as s', 's.id', '=', 'c.shipment_id')->where('c.company_id', $company)->where('s.company_id', $company)->when($branch !== null, fn ($q) => $q->where('c.branch_id', $branch))->where('c.billing_treatment', 'INVOICE')->whereNull('c.claim_journal_id')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('purchase_invoice_lines as p')->join('purchase_invoices as h', 'h.id', '=', 'p.purchase_invoice_id')->where('h.document_status', '<>', 'VOID')->whereColumn('p.shipment_cost_id', 'c.id'))->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sales_invoice_lines as p')->join('sales_invoices as h', 'h.id', '=', 'p.sales_invoice_id')->where('h.document_status', '<>', 'VOID')->whereColumn('p.shipment_cost_id', 'c.id'))->orderBy('c.id')->get(['c.id', 'c.branch_id', 'c.shipment_id', 'c.financial_treatment', 'c.payee_type', 'c.payee_id', 'c.claim_party_type', 'c.claim_party_id', 'c.foreign_amount', 'c.currency_code', 'c.cost_status', 's.shipment_number'])->all();
    }

    public function lines(string $mode, int $company, int $branch, int $party, array $ids, ?int $editing, string $currency, string $rate): array
    {
        if (! $ids) {
            return [];
        }if (! app(ShipmentCostFinancialPolicy::class)->enabled()) {
            throw new \RuntimeException('SHIPMENT_FINANCIAL_SCHEMA_REQUIRED');
        }
        $normalized = array_values(array_unique(array_map('intval', $ids)));
        if (count($normalized) !== count($ids) || min($normalized) < 1) {
            throw new \RuntimeException('تكلفة الفاتورة مفقودة أو مكررة.');
        }sort($normalized, SORT_NUMERIC);
        $sources = DB::table('shipment_costs')->where('company_id', $company)->whereIn('id', $normalized)->orderBy('shipment_id')->get(['id', 'shipment_id']);
        if ($sources->count() !== count($ids)) {
            throw new \RuntimeException('إحدى التكاليف غير متاحة في نطاق المؤسسة.');
        }
        foreach ($sources->pluck('shipment_id')->unique()->sort() as $shipment) {
            if (! DB::table('shipments')->where('company_id', $company)->where('branch_id', $branch)->where('id', $shipment)->lockForUpdate()->first()) {
                throw new \RuntimeException('مصدر التكلفة خارج نطاق الفرع.');
            }
        }
        $out = [];
        foreach ($normalized as $id) {
            $cost = DB::table('shipment_costs')->where('company_id', $company)->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->first();
            if (! $cost || $cost->billing_treatment !== 'INVOICE' || $cost->claim_journal_id) {
                throw new \RuntimeException('التكلفة غير مؤهلة لبند فاتورة أو لها مطالبة مستقلة.');
            }
            if ($mode === 'PURCHASE') {
                if ($cost->financial_treatment !== 'PAYABLE' || $cost->payee_type !== 'SUPPLIER' || (int) $cost->payee_id !== $party || $cost->cost_status !== 'DRAFT' || $cost->journal_entry_id) {
                    throw new \RuntimeException('فاتورة الشراء تخص المستحق الفعلي فقط؛ لا تضم أجرة ناقل مستقل إلى مورد البضاعة أو تثبت تكلفة سبق ترحيلها.');
                }
            } else {
                if ($cost->financial_treatment !== 'RECOVERABLE' || $cost->claim_party_type !== 'CUSTOMER' || (int) $cost->claim_party_id !== $party || $cost->cost_status !== 'POSTED' || ! $cost->journal_entry_id) {
                    throw new \RuntimeException('إعادة تحميل العميل تحتاج تكلفة مثبتة ومستحقًا مطابقًا؛ اعتمد التكلفة أولًا ثم أضف بند الخدمة صراحة.');
                }
            }
            if ($mode === 'SALE') {
                $this->assertOperatingSource($cost);
            }
            foreach (['PURCHASE' => ['purchase_invoice_lines', 'purchase_invoice_id'], 'SALE' => ['sales_invoice_lines', 'sales_invoice_id']] as $type => [$table,$fk]) {
                $head = $type === 'PURCHASE' ? 'purchase_invoices' : 'sales_invoices';
                $q = DB::table($table.' as l')->join($head.' as h', 'h.id', '=', 'l.'.$fk)->where('h.document_status', '<>', 'VOID')->where('l.shipment_cost_id', $id);
                if ($type === $mode && $editing) {
                    $q->where('l.'.$fk, '<>', $editing);
                }if ($q->lockForUpdate()->first()) {
                    throw new \RuntimeException('التكلفة محملة على فاتورة أخرى؛ لا تحملها مرتين.');
                }
            }
            $item = DB::table('items')->where('company_id', $company)->where('id', $cost->billing_item_id)->where('is_active', 1)->where('item_type', 'SERVICE')->where('track_inventory', 0)->first();
            if (! $item) {
                throw new \RuntimeException('صنف خدمة التكلفة غير صالح.');
            }
            $snapshot = ['version' => 'SHIPMENT_COST_INVOICE_V1', 'cost_id' => $id, 'shipment_id' => (int) $cost->shipment_id, 'financial_treatment' => $cost->financial_treatment, 'original_amount' => (string) $cost->foreign_amount, 'original_currency' => $cost->currency_code, 'original_rate' => (string) $cost->exchange_rate, 'base_amount' => (string) $cost->amount, 'payee_type' => $cost->payee_type, 'payee_id' => $cost->payee_id, 'claim_party_type' => $cost->claim_party_type, 'claim_party_id' => $cost->claim_party_id];
            $out[] = ['item_id' => (int) $item->id, 'quantity' => '1', 'unit_code' => $item->base_unit_code ?: 'UNIT', 'price_unit' => 'UNIT', 'unit_price' => DocumentMoney::convert($cost->foreign_amount, $cost->exchange_rate, $rate), 'discount_amount' => '0', 'tax_code_id' => $cost->billing_tax_code_id, 'shipment_cost_id' => $id, 'billing_cost_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'notes' => 'تكلفة شحن مستقلة #'.$id];
        }

        return $out;
    }

    public function voided(string $mode, int $company, int $invoice, int $user): void
    {
        if (! app(ShipmentCostFinancialPolicy::class)->enabled() || $mode !== 'PURCHASE') {
            return;
        }
        foreach (DB::table('purchase_invoice_lines')->where('company_id', $company)->where('purchase_invoice_id', $invoice)->whereNotNull('shipment_cost_id')->orderBy('shipment_cost_id')->lockForUpdate()->get() as $line) {
            $cost = DB::table('shipment_costs')->where('company_id', $company)->where('id', $line->shipment_cost_id)->lockForUpdate()->first();
            if (! $cost || $cost->financial_treatment !== 'PAYABLE' || $cost->cost_status !== 'POSTED' || $cost->claim_journal_id) {
                throw new \RuntimeException('مصدر أجرة المورد لا يسمح بعكس الفاتورة.');
            }
            DB::table('shipment_costs')->where('id', $cost->id)->update(['cost_status' => 'VOID', 'updated_at' => now()]);
            $copy = (array) $cost;
            unset($copy['id']);
            $copy['cost_status'] = 'DRAFT';
            $copy['journal_entry_id'] = null;
            $copy['voucher_id'] = null;
            $copy['claim_journal_id'] = null;
            $copy['settlement_journal_id'] = null;
            $copy['posted_at'] = null;
            $copy['posted_by'] = null;
            $copy['distributed'] = 0;
            $copy['recreated_from_cost_id'] = $cost->id;
            $copy['created_by'] = $user;
            $copy['created_at'] = now();
            $copy['updated_at'] = now();
            DB::table('shipment_costs')->insert($copy);
        }
    }

    public function posted(string $mode, int $company, int $invoice, int $journal, int $user): void
    {
        if (! app(ShipmentCostFinancialPolicy::class)->enabled()) {
            return;
        }$sale = $mode === 'SALE';
        $table = $sale ? 'sales_invoice_lines' : 'purchase_invoice_lines';
        $fk = $sale ? 'sales_invoice_id' : 'purchase_invoice_id';
        foreach (DB::table($table)->where('company_id', $company)->where($fk, $invoice)->whereNotNull('shipment_cost_id')->orderBy('shipment_cost_id')->lockForUpdate()->get() as $line) {
            $cost = DB::table('shipment_costs')->where('company_id', $company)->where('id', $line->shipment_cost_id)->lockForUpdate()->first();
            $snapshot = json_decode($line->billing_cost_snapshot ?? '', true, 512, JSON_THROW_ON_ERROR);
            if (! $cost || ($snapshot['version'] ?? null) !== 'SHIPMENT_COST_INVOICE_V1' || (int) $snapshot['cost_id'] !== (int) $cost->id || $snapshot['original_amount'] !== (string) $cost->foreign_amount || $snapshot['original_currency'] !== $cost->currency_code || $snapshot['original_rate'] !== (string) $cost->exchange_rate || $cost->claim_journal_id) {
                throw new \RuntimeException('تغير مصدر تكلفة الفاتورة؛ لا يمكن الترحيل.');
            }
            foreach (['financial_treatment', 'base_amount', 'payee_type', 'payee_id', 'claim_party_type', 'claim_party_id'] as $field) {
                $actual = $field === 'base_amount' ? $cost->amount : $cost->$field;
                if ((string) ($snapshot[$field] ?? '') !== (string) ($actual ?? '')) {
                    throw new \RuntimeException('تغيرت أدوار أو قيمة مصدر التكلفة بعد حفظ المسودة.');
                }
            }
            if ($sale) {
                $this->assertOperatingSource($cost);
            }
            if (! $sale) {
                if ($cost->cost_status !== 'DRAFT' || $cost->journal_entry_id || $cost->financial_treatment !== 'PAYABLE') {
                    throw new \RuntimeException('سبق ترحيل تكلفة المستحق الفعلي.');
                }DB::table('shipment_costs')->where('id', $cost->id)->update(['cost_status' => 'POSTED', 'journal_entry_id' => $journal, 'distributed' => 1, 'posted_at' => now(), 'posted_by' => $user, 'updated_at' => now()]);
            }
        }
    }

    private function assertOperatingSource(object $cost): void
    {
        if ($cost->cost_status !== 'POSTED' || ! $cost->journal_entry_id || ! DB::table('journal_entries')->where('company_id', $cost->company_id)->where('branch_id', $cost->branch_id)->where('id', $cost->journal_entry_id)->where('source_type', 'SHIPMENT_COST')->where('source_id', $cost->id)->where('status', 'POSTED')->whereNull('reversed_at')->lockForUpdate()->first()) {
            throw new \RuntimeException('قيد تكلفة التحميل غير معتمد أو معكوس؛ صحح المستند قبل فوترة العميل.');
        }
    }
}
