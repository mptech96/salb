<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Current relationships, not a user-supplied status, decide whether mutation is safe. */
final class ShipmentMutationPolicy
{
    private ?array $schema = null;
    private ?array $foreignKeys = null;
    public const RESTRICTED = ['branch_id','shipment_type','supplier_id','customer_id','currency_code','exchange_rate','cost_allocation_method'];
    private const OWNED = ['shipment_items','shipment_costs','weighbridge_cards','shipment_weights','weighbridge_card_item_allocations'];
    private const BILLING = ['invoice_shipment_links','purchase_invoice_shipments','purchase_invoice_lines','sales_invoice_lines'];

    private function schema(): array
    {
        if ($this->schema !== null) return $this->schema;
        $this->schema = [];
        if (DB::connection()->getDriverName() === 'mysql') {
            foreach (DB::select('SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as $row) {
                $this->schema[$row->table_name][] = $row->column_name;
            }
        } else {
            foreach (DB::getSchemaBuilder()->getTables() as $table) {
                $this->schema[$table['name']] = DB::getSchemaBuilder()->getColumnListing($table['name']);
            }
        }
        return $this->schema;
    }

    /** RR snapshots can predate the parent lock (for example schema admission reads).
     * Mutation authorization must use current locking reads, not that earlier view.
     * GET policy hints stay read-only; the write service always rechecks in its transaction.
     */
    private function existsCurrent(\Illuminate\Database\Query\Builder $query): bool
    {
        return DB::connection()->transactionLevel()>0
            ? $query->selectRaw('1 as mutation_present')->lockForUpdate()->first()!==null
            : $query->exists();
    }

    private function rowsCurrent(\Illuminate\Database\Query\Builder $query)
    {
        if(DB::connection()->transactionLevel()>0)$query->orderBy('id')->lockForUpdate();
        return $query->get();
    }

    private function sourceIds(object $shipment): array
    {
        return $this->rowsCurrent(DB::table('shipment_items')->where('shipment_id',$shipment->id))->pluck('id')->map(fn ($id)=>(int)$id)->all();
    }

    private function references(string $table, int $sid, array $items, array $costs = [], array $cards = [], bool $billing = false): bool
    {
        $columns = $this->schema()[$table] ?? [];
        $conditions = [];
        foreach (['shipment_id'=>[$sid], 'shipment_item_id'=>$items, 'shipment_cost_id'=>$costs] as $column=>$ids) {
            if ($ids && in_array($column,$columns,true)) $conditions[$column]=$ids;
        }
        if ($billing && $cards && in_array('weighbridge_card_id',$columns,true)) $conditions['weighbridge_card_id']=$cards;
        if (!$conditions) return false;
        return $this->existsCurrent(DB::table($table)->where(function ($query) use ($conditions) {
            foreach ($conditions as $column=>$ids) $query->orWhereIn($column,$ids);
        }));
    }

    public function assertUnbilled(object $shipment): void
    {
        foreach (self::BILLING as $table) {
            if (!in_array('shipment_id',$this->schema()[$table] ?? [],true)) {
                throw new \RuntimeException('تعذر إثبات روابط الفوترة الحالية؛ أوقف التعديل والحذف حتى تكتمل مراجعة المخطط.');
            }
        }
        $ids=$this->sourceIds($shipment);
        $cards=$this->rowsCurrent(DB::table('weighbridge_cards')->where('shipment_id',$shipment->id))->pluck('id')->all();
        foreach ($this->schema() as $table=>$columns) {
            if ((str_contains($table,'invoice') || $table==='shipment_item_sources') && $this->references($table,(int)$shipment->id,$ids,[], $cards,true)) {
                throw new \RuntimeException('الشحنة مرتبطة بفاتورة أو بسجل فوترة؛ لا يمكن تعديلها أو حذفها حتى لو كانت الفاتورة مسودة.');
            }
        }
        if(in_array(strtoupper((string)($shipment->status??'')),['INVOICED','POSTED','APPROVED'],true))throw new \RuntimeException('حالة اعتماد الشحنة لا تسمح بالتعديل أو الحذف.');
        foreach (['purchase_invoice_id','sales_invoice_id','journal_entry_id','approved_at','approved_by','invoiced_at','invoiced_by'] as $field) {
            if (!empty($shipment->$field)) throw new \RuntimeException('للشحنة أثر فوترة أو اعتماد محفوظ؛ لا يمكن تعديلها أو حذفها.');
        }
        if (($shipment->commercial_status ?? 'DRAFT')==='INVOICED' || in_array(strtoupper((string)($shipment->invoice_status ?? '')),['INVOICED','PARTIAL','PARTIALLY_INVOICED','POSTED'],true)) {
            throw new \RuntimeException('حالة فوترة الشحنة تحتاج مراجعة؛ لا يسمح بالتعديل أو الحذف.');
        }
        foreach (['weighbridge_cards','shipment_weights'] as $table) {
            foreach ($this->rowsCurrent(DB::table($table)->where('shipment_id',$shipment->id)) as $row) {
                if (!empty($row->sales_invoice_id) || !empty($row->purchase_invoice_id) || !empty($row->journal_entry_id)) throw new \RuntimeException('قراءات الميزان مرتبطة بفوترة؛ لا يمكن تعديل الشحنة أو حذفها.');
            }
        }
        foreach ($this->rowsCurrent(DB::table('shipment_items')->where('shipment_id',$shipment->id)) as $row) {
            foreach (['purchase_line_id','inventory_lot_id','inventory_created','invoiced_qty_kg','invoiced_base_qty','sold_qty','sold_qty_kg'] as $field) {
                if (!empty($row->$field) && (float)$row->$field!=0) throw new \RuntimeException('لبنود الشحنة أثر فوترة أو مخزون محفوظ؛ استخدم مسار التصحيح الرسمي.');
            }
        }
    }

    public function assertMutable(object $shipment, ?int $sourceBranch = null): void
    {
        if ($sourceBranch!==null && (int)$shipment->branch_id!==$sourceBranch) throw new \RuntimeException('الشحنة خارج نطاق فرعك.');
        if (!in_array($shipment->commercial_status ?? '',['DRAFT','READY'],true)) throw new \RuntimeException('حالة الشحنة لا تسمح بالتعديل أو الحذف.');
        $this->assertUnbilled($shipment);
        $items=$this->sourceIds($shipment);
        $costRows=$this->rowsCurrent(DB::table('shipment_costs')->where('shipment_id',$shipment->id));
        $costs=$costRows->pluck('id')->all();
        foreach ($costRows as $cost) {
            if (($cost->cost_status ?? '')!=='DRAFT' || !empty($cost->journal_entry_id) || !empty($cost->voucher_id) || !empty($cost->posted_at) || !empty($cost->distributed)) {
                throw new \RuntimeException('للشحنة تكلفة معتمدة أو مستند مالي؛ استخدم مسار الإلغاء أو التصحيح الرسمي.');
            }
        }
        if ($costs && in_array('recreated_from_cost_id',$this->schema()['shipment_costs'] ?? [],true) && $this->existsCurrent(DB::table('shipment_costs')->whereIn('recreated_from_cost_id',$costs)->whereNotIn('id',$costs))) throw new \RuntimeException('لتكاليف الشحنة سجلات تصحيح مرتبطة؛ لا يمكن حذف مصدرها أو تغييره.');
        foreach (self::OWNED as $table) {
            if (!isset($this->schema()[$table]) || !in_array('shipment_id',$this->schema()[$table],true)) continue;
            if ($this->existsCurrent(DB::table($table)->where('shipment_id',$shipment->id)->where(function($q)use($shipment){$q->where('company_id','<>',$shipment->company_id)->orWhereNull('company_id');}))) {
                throw new \RuntimeException('روابط الشحنة غير متسقة بين المؤسسات؛ يلزم تصحيحها قبل التعديل أو الحذف.');
            }
        }
        // Unknown extensions/attachments/effects are retained and block, never cascaded away.
        foreach ($this->schema() as $table=>$columns) {
            if (in_array($table,[...self::OWNED,...self::BILLING],true)) continue;
            if ($this->references($table,(int)$shipment->id,$items,$costs)) throw new \RuntimeException('للشحنة مستندات أو حركات أو مرفقات مرتبطة؛ يلزم فكها أو تصحيحها عبر مسارها الرسمي أولاً.');
            foreach (['source_type'=>'source_id','reference_type'=>'reference_id','entity_type'=>'entity_id','attachable_type'=>'attachable_id'] as $type=>$id) {
                if (!in_array($type,$columns,true) || !in_array($id,$columns,true)) continue;
                $groups=['SHIPMENT'=>[$shipment->id],'SHIPMENT_ITEM'=>$items,'SHIPMENT_COST'=>$costs];
                foreach ($groups as $kind=>$values) {
                    if ($values && $this->existsCurrent(DB::table($table)->whereIn($type,[$kind,strtolower($kind),'App\\Models\\'.str_replace(' ','',ucwords(strtolower(str_replace('_',' ',$kind))))])->whereIn($id,$values))) {
                        throw new \RuntimeException('للشحنة أثر مالي أو سجل مرتبط لا يمكن حذفه أو تغييره من هذه الشاشة.');
                    }
                }
            }
        }
        $this->assertDeleteReferences($shipment,$items,$costs);
    }

    private function foreignKeys(): array
    {
        if($this->foreignKeys!==null)return $this->foreignKeys;
        $this->foreignKeys=[];
        if(DB::connection()->getDriverName()==='mysql'){
            $rows=DB::select("SELECT TABLE_NAME AS child_table, CONSTRAINT_NAME AS constraint_name, COLUMN_NAME AS child_column, REFERENCED_TABLE_NAME AS parent_table, REFERENCED_COLUMN_NAME AS parent_column FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IN ('shipments','shipment_items','shipment_costs') ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION");
            foreach($rows as $row){$key=$row->child_table.':'.$row->constraint_name;$this->foreignKeys[$key]['table']=$row->child_table;$this->foreignKeys[$key]['foreign_table']=$row->parent_table;$this->foreignKeys[$key]['columns'][]=$row->child_column;$this->foreignKeys[$key]['foreign_columns'][]=$row->parent_column;}
        }else{
            foreach($this->schema() as $table=>$columns)foreach(DB::getSchemaBuilder()->getForeignKeys($table)as$foreign)$this->foreignKeys[]=['table'=>$table,...$foreign];
        }
        return $this->foreignKeys;
    }

    public function assertDeleteReferences(object $shipment, array $itemIds, array $costIds): void
    {
        $targets=['shipments'=>[$shipment->id],'shipment_items'=>$itemIds,'shipment_costs'=>$costIds];
        foreach($this->foreignKeys() as $foreign){
            $ids=$targets[$foreign['foreign_table']]??[];if(!$ids)continue;$table=$foreign['table'];
            $references=DB::table($table.' as mutation_child')->join($foreign['foreign_table'].' as mutation_parent',function($join)use($foreign){foreach($foreign['columns']as$i=>$column)$join->on('mutation_child.'.$column,'=','mutation_parent.'.$foreign['foreign_columns'][$i]);})->whereIn('mutation_parent.id',$ids);
            $known=($foreign['foreign_table']==='shipments'&&$foreign['columns']===['shipment_id']&&in_array($table,self::OWNED,true))||($table==='weighbridge_card_item_allocations'&&$foreign['foreign_table']==='shipment_items'&&$foreign['columns']===['shipment_item_id']);
            if($known)$references->where(function($q)use($shipment){$q->where('mutation_child.shipment_id','<>',$shipment->id)->orWhereNull('mutation_child.shipment_id');});
            if($this->existsCurrent($references))throw new \RuntimeException('يوجد سجل مرتبط بالشحنة يمنع التعديل والحذف؛ لن تحذف السجلات التابعة تلقائيًا.');
        }
    }

    public function restrictedFields(object $shipment): array
    {
        foreach (['shipment_items','shipment_costs','weighbridge_cards','shipment_weights'] as $table) {
            if (isset($this->schema()[$table]) && $this->existsCurrent(DB::table($table)->where('shipment_id',$shipment->id))) return self::RESTRICTED;
        }
        return [];
    }

    public function assertHeaderChanges(object $old, array $header, bool $preparingItems = false): void
    {
        foreach ($this->restrictedFields($old) as $field) {
            if($field==='cost_allocation_method'&&$preparingItems)continue; // Existing validated item-preparation workflow owns cost-basis changes.
            $before=$old->$field ?? null;$after=$header[$field] ?? null;
            $same=$field==='exchange_rate'?(float)$before===(float)$after:(string)($before??'')===(string)($after??'');
            if (!$same) throw new \RuntimeException('لا يمكن تغيير الفرع أو نوع الشحنة أو الطرف أو العملة وطريقة توزيع التكلفة بعد ارتباط بيانات تشغيل؛ يمكن تصحيح التاريخ والملاحظات والسيارة والسائق الافتراضيين دون تغيير قراءات الميزان.');
        }
    }

    public function forDisplay(object $shipment): array
    {
        try {
            $this->assertMutable($shipment);
            return ['can_edit'=>true,'can_delete'=>true,'restricted_fields'=>$this->restrictedFields($shipment),'reason'=>null,'cards_preserved_on_delete'=>true];
        } catch (\Throwable $e) {
            return ['can_edit'=>false,'can_delete'=>false,'restricted_fields'=>self::RESTRICTED,'reason'=>\App\Support\ApiExceptionMessage::for($e),'cards_preserved_on_delete'=>true];
        }
    }

    public function audit(object $old, int $uid, string $action, array $after): void
    {
        if ($uid<1) throw new \RuntimeException('تعذر إثبات منفذ العملية لتسجيل التدقيق.');
        DB::table('audit_logs')->insert(['company_id'=>$old->company_id,'branch_id'=>$old->branch_id,'user_id'=>$uid,
            'module_name'=>'SHIPMENTS','action_type'=>$action,'record_id'=>$old->id,
            'description'=>json_encode(['shipment_number'=>$old->shipment_number,'before'=>array_intersect_key((array)$old,array_flip(['shipment_date','branch_id','shipment_type','supplier_id','customer_id','car_id','driver_id','commercial_status'])),'after'=>$after],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            'created_at'=>now(),'updated_at'=>now()]);
    }
}
