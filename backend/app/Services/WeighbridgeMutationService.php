<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Parent shipment -> card -> children. Financial source guards remain authoritative. */
final class WeighbridgeMutationService
{
    private function current($query): bool
    {
        return $query->selectRaw('1 as present')->lockForUpdate()->first() !== null;
    }

    public function delete(int $company, int $cardId, int $user, ?int $branch = null): array
    {
        return DB::transaction(function () use ($company, $cardId, $user, $branch) {
            $source = DB::table('weighbridge_cards')->where('company_id', $company)->where('id', $cardId)->first();
            if (! $source) {
                throw new \RuntimeException('كرت الميزان غير موجود أو حُذف بالفعل.');
            }
            if ($branch !== null && (int) $source->branch_id !== $branch) {
                throw new \RuntimeException('كرت الميزان خارج نطاق فرعك.');
            }
            $shipment = $source->shipment_id ? DB::table('shipments')->where('company_id', $company)->where('id', $source->shipment_id)->lockForUpdate()->first() : null;
            if ($source->shipment_id && ! $shipment) {
                throw new \RuntimeException('ارتباط الشحنة غير صالح؛ أوقف حذف الكرت.');
            }
            $card = DB::table('weighbridge_cards')->where('company_id', $company)->where('id', $cardId)->lockForUpdate()->first();
            if (! $card || (string) ($card->shipment_id ?? '') !== (string) ($source->shipment_id ?? '') || (int) $card->branch_id !== (int) $source->branch_id) {
                throw new \RuntimeException('تغير ارتباط الكرت أثناء الطلب؛ أعد فتحه قبل الحذف.');
            }
            if ($shipment) {
                foreach (['shipment_items', 'shipment_costs', 'weighbridge_cards', 'shipment_weights', 'weighbridge_card_item_allocations'] as $table) {
                    if (DB::table($table)->where('shipment_id', $shipment->id)->where('company_id', '<>', $company)->lockForUpdate()->first()) {
                        throw new \RuntimeException('توجد بيانات تابعة بنطاق مؤسسة آخر؛ أوقف الحذف لحماية العلاقات.');
                    }
                }
            }
            if ($shipment) {
                if ((int) $shipment->branch_id !== (int) $card->branch_id) {
                    throw new \RuntimeException('فرع الكرت لا يطابق الشحنة.');
                }app(ShipmentMutationPolicy::class)->assertMutable($shipment, $branch);
            }
            if ($card->sales_invoice_id) {
                throw new \RuntimeException('الكرت مرتبط بفاتورة؛ استخدم إجراء الإلغاء النظامي ولا تحذف الوزن.');
            }
            $children = [];
            foreach (['shipment_weights', 'weighbridge_card_item_allocations'] as $table) {
                $rows = DB::table($table)->where('weighbridge_card_id', $cardId)->orderBy('id')->lockForUpdate()->get();
                foreach ($rows as $row) {
                    if ((int) $row->company_id !== $company || (int) $row->branch_id !== (int) $card->branch_id || ($row->shipment_id !== null && (int) $row->shipment_id !== (int) $card->shipment_id) || ($row->sales_invoice_id ?? null)) {
                        throw new \RuntimeException('قراءة أو تخصيص الكرت مرتبط بمستند مالي أو بنطاق آخر؛ أوقف الحذف.');
                    }
                }
                if ($table === 'weighbridge_card_item_allocations') {
                    foreach ($rows as $row) {
                        if (! DB::table('shipment_items')->where('company_id', $company)->where('shipment_id', $card->shipment_id)->where('id', $row->shipment_item_id)->lockForUpdate()->first()) {
                            throw new \RuntimeException('تخصيص الكرت لا يتبع بندًا في الشحنة؛ أوقف الحذف.');
                        }
                    }
                }
                $children[$table] = $rows;
            }
            $this->assertReferences($card, $children);
            if ($shipment) {
                app(ShipmentMutationPolicy::class)->assertMutable($shipment, $branch);
            }
            $audit = ['shipment_before' => $shipment ? (array) $shipment : null, 'shipment_lines_before' => $shipment ? DB::table('shipment_items')->where('company_id', $company)->where('shipment_id', $shipment->id)->get()->map(fn ($line) => (array) $line)->all() : [], 'card' => (array) $card, 'weights' => $children['shipment_weights']->map(fn ($row) => (array) $row)->all(), 'allocations' => $children['weighbridge_card_item_allocations']->map(fn ($row) => (array) $row)->all()];
            DB::table('audit_logs')->insert(['company_id' => $company, 'branch_id' => $card->branch_id, 'user_id' => $user, 'module_name' => 'WEIGHBRIDGE', 'action_type' => 'DELETE', 'record_id' => $cardId, 'description' => json_encode($audit, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            foreach (['weighbridge_card_item_allocations', 'shipment_weights'] as $table) {
                DB::table($table)->where('company_id', $company)->where('weighbridge_card_id', $cardId)->delete();
            }
            DB::table('weighbridge_cards')->where('company_id', $company)->where('id', $cardId)->delete();
            if ($shipment) {
                DB::table('shipments')->where('company_id', $company)->where('id', $shipment->id)->update(['commercial_status' => 'DRAFT', 'status' => 'DRAFT', 'ready_at' => null, 'ready_by' => null, 'updated_at' => now()]);
                app(WeighbridgeShipmentRefresh::class)->afterRemoval($company, (int) $shipment->id);
            }
            if ($shipment) {
                $audit['shipment_lines_after'] = DB::table('shipment_items')->where('company_id', $company)->where('shipment_id', $shipment->id)->get()->map(fn ($line) => (array) $line)->all();
                DB::table('audit_logs')->where('company_id', $company)->where('module_name', 'WEIGHBRIDGE')->where('action_type', 'DELETE')->where('record_id', $cardId)->update(['description' => json_encode($audit, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            }

            return ['deleted_card_id' => $cardId, 'shipment_id' => $shipment?->id, 'shipment' => $shipment ? app(ShipmentService::class)->details($company, (int) $shipment->id, $branch) : null];
        }, 3);
    }

    private function assertReferences(object $card, array $children): void
    {
        $targets = ['weighbridge_cards' => [$card->id], 'shipment_weights' => $children['shipment_weights']->pluck('id')->all(), 'weighbridge_card_item_allocations' => $children['weighbridge_card_item_allocations']->pluck('id')->all()];
        $owned = ['weighbridge_cards', 'shipment_weights', 'weighbridge_card_item_allocations'];
        foreach (Schema::getTables() as $entry) {
            $table = $entry['name'];
            if ($table === 'audit_logs') {
                continue;
            }
            foreach (Schema::getForeignKeys($table) as $fk) {
                $ids = $targets[$fk['foreign_table']] ?? [];
                if (! $ids) {
                    continue;
                }
                $query = DB::table($table.' as child')->join($fk['foreign_table'].' as parent', function ($join) use ($fk) {
                    foreach ($fk['columns'] as $i => $column) {
                        $join->on('child.'.$column, '=', 'parent.'.$fk['foreign_columns'][$i]);
                    }
                })->whereIn('parent.id', $ids);
                if (in_array($table, $owned, true)) {
                    $query->whereNotIn('child.id', $targets[$table] ?? []);
                }
                if ($this->current($query)) {
                    throw new \RuntimeException('الكرت أو قراءاته مرتبط بسجل آخر؛ لا يمكن حذف السجلات التابعة تلقائيًا.');
                }
            }
            if (in_array($table, $owned, true)) {
                continue;
            }$columns = Schema::getColumnListing($table);
            foreach (['weighbridge_card_id' => [$card->id], 'shipment_weight_id' => $targets['shipment_weights']] as $column => $ids) {
                if ($ids && in_array($column, $columns, true) && $this->current(DB::table($table)->whereIn($column, $ids))) {
                    throw new \RuntimeException('الكرت مرتبط بمستند مالي أو مخزني أو مرفق محفوظ؛ استخدم إجراء الإلغاء المناسب.');
                }
            }
            foreach (['source_type' => 'source_id', 'reference_type' => 'reference_id', 'entity_type' => 'entity_id', 'attachable_type' => 'attachable_id'] as $type => $id) {
                if (in_array($type, $columns, true) && in_array($id, $columns, true) && $this->current(DB::table($table)->whereIn($type, ['WEIGHBRIDGE_CARD', 'weighbridge_card', 'WEIGHBRIDGE', 'App\\Models\\WeighbridgeCard'])->where($id, $card->id))) {
                    throw new \RuntimeException('للكرت أثر مرتبط يجب إلغاؤه نظاميًا قبل الحذف.');
                }
            }
        }
    }
}
