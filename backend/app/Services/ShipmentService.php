<?php

namespace App\Services;

use App\Services\Accounting\AccountingContext;
use Illuminate\Support\Facades\DB;

class ShipmentService
{
    public function __construct(
        private PartyBranchScopeService $parties,
        private TaxEngineService $taxes,
        private FinancialAccountService $money,
        private WeighbridgeService $weighbridge,
        private ShipmentWeighbridgeAllocationService $weighbridgeAllocations,
        private DefaultPartyService $defaultParties,
        private SulbDocumentSequenceService $sequences,
    ) {}

    public function save(array $d, int $cid, int $bid, int $uid, ?int $shipmentId = null, ?int $sourceBranchFilter = null): int
    {
        return DB::transaction(function () use ($d,$cid,$bid,$uid,$shipmentId,$sourceBranchFilter) {
            app(ShipmentLineIdentity::class)->assertServerOwned($d['items'] ?? []);
            $identityEnabled = app(ShipmentLineIdentity::class)->enabled();
            $old = $shipmentId
                ? DB::table('shipments')->where('company_id',$cid)->where('id',$shipmentId)->lockForUpdate()->first()
                : null;
            if ($shipmentId && !$old) throw new \RuntimeException('الشحنة غير موجودة.');
            $mutation=app(ShipmentMutationPolicy::class);
            if ($old) $mutation->assertMutable($old,$sourceBranchFilter);
            if (!DB::table('branches')->where('company_id',$cid)->where('id',$bid)->where('is_active',1)->exists()) throw new \RuntimeException('الفرع غير متاح ضمن المؤسسة.');

            $type = strtoupper(trim((string)($d['shipment_type'] ?? ($old->shipment_type ?? 'PURCHASE'))));
            if (!in_array($type,['PURCHASE','SALE','TRANSFER','INTERNAL'],true)) {
                throw new \RuntimeException('نوع الشحنة غير صحيح.');
            }

            $supplierId = isset($d['supplier_id']) && (int)$d['supplier_id']>0 ? (int)$d['supplier_id'] : null;
            $customerId = isset($d['customer_id']) && (int)$d['customer_id']>0 ? (int)$d['customer_id'] : null;
            if ($type === 'PURCHASE') {
                if ($supplierId) $this->parties->assertAccessible($cid,'SUPPLIER',$supplierId,$bid);
                $customerId = null;
            } elseif ($type === 'SALE') {
                if ($customerId) $this->parties->assertAccessible($cid,'CUSTOMER',$customerId,$bid);
                $supplierId = null;
            } else {
                if ($supplierId) $this->parties->assertAccessible($cid,'SUPPLIER',$supplierId,$bid);
                if ($customerId) $this->parties->assertAccessible($cid,'CUSTOMER',$customerId,$bid);
            }

            $carId = isset($d['car_id']) && (int)$d['car_id']>0 ? (int)$d['car_id'] : null;
            $driverId = isset($d['driver_id']) && (int)$d['driver_id']>0 ? (int)$d['driver_id'] : null;
            $car = null; $driver = null;
            if ($carId) {
                $car = DB::table('cars')->where('company_id',$cid)->where('id',$carId)->where('is_active',1)->first();
                if (!$car) throw new \RuntimeException('السيارة الافتراضية غير موجودة أو غير نشطة.');
                if ($car->branch_id!==null&&(int)$car->branch_id!==$bid) throw new \RuntimeException('السيارة الافتراضية لا تتبع فرع الشحنة.');
                // السيارة في الشحنة مرنة: قد تكون للمورد أو مستأجرة/بديلة/طرف ثالث.
                // علاقة السيارة بالطرف تستخدم للترتيب والاقتراح في الواجهة فقط، وليست قيدًا على الحفظ.
                if (!$driverId && !empty($car->driver_id)) $driverId=(int)$car->driver_id;
            }
            if ($driverId) {
                $driver=DB::table('drivers')->where('company_id',$cid)->where('id',$driverId)->where('is_active',1)->first();
                if (!$driver) throw new \RuntimeException('السائق غير موجود أو غير نشط.');
                if ($driver->branch_id !== null && (int) $driver->branch_id !== $bid) {
                    throw new \RuntimeException('السائق لا يتبع فرع الشحنة.');
                }
            }

            $date=(string)($d['shipment_date'] ?? ($old->shipment_date ?? date('Y-m-d')));
            $currency=strtoupper(trim((string)($d['currency_code'] ?? ($old->currency_code ?? $this->money->baseCurrency($cid)))));
            $requestedRate=$d['exchange_rate']??($old&&strtoupper((string)$old->currency_code)===$currency?$old->exchange_rate:null);
            $rate=$this->money->documentRate($cid,$currency,$date,$requestedRate,$uid,$old);
            $moneyChanged=$old&&(strtoupper((string)$old->currency_code)!==$currency||(float)$old->exchange_rate!==$rate);
            if($old&&strtoupper((string)$old->currency_code)!==$currency&&DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$old->id)->exists()&&!($d['confirm_currency_repricing']??false))
                throw new \RuntimeException('تغيير عملة شحنة مسعّرة يحتاج إقرارًا صريحًا: ستبقى أرقام الأسعار والخصومات بالعملة الجديدة ويعاد احتساب قيمتها الأساسية دون تغيير الكميات أو الأوزان.');

            $number=$old?->shipment_number ?: $this->sequences->next($cid,$bid,'SHIPMENT',$date,'SHP');
            $header=[
                'company_id'=>$cid,'branch_id'=>$bid,'shipment_number'=>$number,'shipment_date'=>$date,
                'shipment_type'=>$type,'supplier_id'=>$supplierId,'customer_id'=>$customerId,'car_id'=>$carId,'driver_id'=>$driverId,
                'plate_number'=>$car?->plate_number,'flow_type'=>$type==='SALE'?'SALE_OUTBOUND':($type==='PURCHASE'?'PURCHASE_INBOUND':'INTERNAL_TRANSFER'),
                'currency_code'=>$currency,'exchange_rate'=>$rate,'cost_allocation_method'=>strtoupper((string)($d['cost_allocation_method']??($old->cost_allocation_method??'WEIGHT'))),
                'commercial_status'=>'DRAFT','status'=>'DRAFT','notes'=>$d['notes']??null,'updated_at'=>now(),
            ];
            if($old){$mutation->assertHeaderChanges($old,$header,array_key_exists('items',$d));$header['ready_at']=null;$header['ready_by']=null;}
            if($shipmentId){
                DB::table('shipments')->where('id',$shipmentId)->update($header);
                $sid=$shipmentId;
            }else{
                $header['created_by']=$uid;$header['created_at']=now();
                $sid=DB::table('shipments')->insertGetId($header);
            }

            if($moneyChanged&&!array_key_exists('items',$d))$this->revalueDraftLines($old,$currency,$rate);
            if(array_key_exists('items',$d)) $this->saveItems($sid,$cid,$type,$date,$currency,$rate,$d['items']??[],$identityEnabled);
            if(array_key_exists('items',$d)&&DB::getSchemaBuilder()->hasColumn('shipment_items','uom_version')&&DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->where('uom_version','BASE_V1')->exists())app(\App\Services\Uom\BaseShipmentAdmission::class)->captureCostPolicy($cid,$sid,$uid,$header['cost_allocation_method'],$d['items']??[]);
            $this->recalculateShipment($sid,$cid);
            if ($old) $mutation->audit($old,$uid,'UPDATE',array_intersect_key($header,array_flip(['shipment_date','branch_id','shipment_type','supplier_id','customer_id','car_id','driver_id','currency_code','exchange_rate','commercial_status'])));
            return $sid;
        });
    }

    public function ready(int $cid,int $sid,int $uid,?int $branchFilter=null): array
    {
        return DB::transaction(function()use($cid,$sid,$uid,$branchFilter){
            $s=DB::table('shipments')->where('company_id',$cid)->where('id',$sid)->lockForUpdate()->first();
            if(!$s)throw new \RuntimeException('الشحنة غير موجودة.');
            if($branchFilter!==null&&(int)$s->branch_id!==$branchFilter)throw new \RuntimeException('الشحنة خارج نطاق فرعك.');
            if(($s->commercial_status??'DRAFT')==='INVOICED')throw new \RuntimeException('الشحنة مفوترة ولا يمكن تغيير حالتها.');
            app(ShipmentCommercialPolicy::class)->assertOperationalReady($cid,$sid);
            if(DB::getSchemaBuilder()->hasColumn('shipment_items','uom_version')&&DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->where('uom_version','BASE_V1')->exists()){
                $this->recalculateShipment($sid,$cid);$diff=app(\App\Services\Uom\BaseShipmentAdmission::class)->validate($cid,$s);
                if(($s->shipment_type==='PURCHASE'&&!$s->supplier_id)||($s->shipment_type==='SALE'&&!$s->customer_id))throw new \RuntimeException('اختر طرف الشحنة قبل تجهيزها للفوترة.');
                DB::table('shipments')->where('company_id',$cid)->where('id',$sid)->update(['commercial_status'=>'READY','status'=>'READY','ready_at'=>now(),'ready_by'=>$uid,'weight_variance_kg'=>$diff,'updated_at'=>now()]);return $this->details($cid,$sid,$branchFilter);
            }

            $open=DB::table('weighbridge_cards')->where('company_id',$cid)->where('shipment_id',$sid)->where('status','OPEN')->count();
            $closed=DB::table('weighbridge_cards')->where('company_id',$cid)->where('shipment_id',$sid)->where('status','CLOSED')->count();
            if($open>0)throw new \RuntimeException('يوجد كرت ميزان مفتوح. أغلق جميع كروت الشحنة أولاً.');
            if($closed<1)throw new \RuntimeException('الشحنة تحتاج كرت ميزان مغلق واحدًا على الأقل.');
            $this->weighbridge->aggregateShipment($sid);
            $this->recalculateShipment($sid,$cid);
            $s=DB::table('shipments')->where('id',$sid)->first();
            $count=DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->count();
            if($count<1)throw new \RuntimeException('وزّع وزن الشحنة على صنف واحد على الأقل.');
            $tol=(float)(DB::table('company_settings')->where('company_id',$cid)->value('shipment_item_tolerance_kg')??5);
            $physical=round((float)($s->physical_net_weight_kg??0),3);
            $gross=round((float)DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->sum('gross_qty_kg'),3);
            $diff=round($gross-$physical,3);
            if(abs($diff)>$tol)throw new \RuntimeException('مجموع الوزن الموزع على الأصناف لا يطابق صافي كروت الميزان. الفرق '.number_format($diff,3).' كجم، والسماحية '.number_format($tol,3).' كجم.');
            $accepted=round((float)DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->sum('accepted_qty_kg'),3);
            if($accepted<=0)throw new \RuntimeException('الكمية المقبولة للشحنة يجب أن تكون أكبر من صفر.');
            if(app(ShipmentCommercialPolicy::class)->enabled()&&DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->where(fn($query)=>$query->where('gross_qty_kg','<=',0)->orWhere('accepted_qty_kg','<=',0))->exists())throw new \RuntimeException('توجد بنود بلا وزن مقبول بعد تعديل الكروت؛ راجع تجهيز الشحنة وأزل البند الفارغ أو صحح وزنه قبل الجاهزية.');
            $partyDefaults=$this->defaultParties->ensure($cid,$uid);
            if(strtoupper((string)$s->shipment_type)==='PURCHASE'&&!$s->supplier_id){DB::table('shipments')->where('id',$sid)->update(['supplier_id'=>$partyDefaults['supplier']['id'],'updated_at'=>now()]);$s=DB::table('shipments')->where('id',$sid)->first();}
            if(strtoupper((string)$s->shipment_type)==='SALE'&&!$s->customer_id){DB::table('shipments')->where('id',$sid)->update(['customer_id'=>$partyDefaults['customer']['id'],'updated_at'=>now()]);$s=DB::table('shipments')->where('id',$sid)->first();}
            $this->weighbridgeAllocations->assertReady($cid,$sid);
            DB::table('shipments')->where('id',$sid)->update(['commercial_status'=>'READY','status'=>'READY','ready_at'=>now(),'ready_by'=>$uid,'weight_variance_kg'=>$diff,'updated_at'=>now()]);
            return $this->details($cid,$sid,$branchFilter);
        });
    }

    public function reopen(int $cid,int $sid,?int $branchFilter=null): array
    {
        return DB::transaction(function()use($cid,$sid,$branchFilter){
            $s=DB::table('shipments')->where('company_id',$cid)->where('id',$sid)->lockForUpdate()->first();
            if(!$s)throw new \RuntimeException('الشحنة غير موجودة.');
            if($branchFilter!==null&&(int)$s->branch_id!==$branchFilter)throw new \RuntimeException('الشحنة خارج نطاق فرعك.');
            if(($s->commercial_status??'DRAFT')==='INVOICED'||DB::table('invoice_shipment_links')->where('company_id',$cid)->where('shipment_id',$sid)->exists())throw new \RuntimeException('لا يمكن إعادة فتح شحنة مرتبطة بفاتورة.');
            DB::table('shipments')->where('id',$sid)->update(['commercial_status'=>'DRAFT','status'=>'DRAFT','ready_at'=>null,'ready_by'=>null,'updated_at'=>now()]);
            return $this->details($cid,$sid,$branchFilter);
        });
    }

    public function deleteDraft(int $cid,int $sid,?int $branchFilter=null,?int $uid=null): void
    {
        DB::transaction(function()use($cid,$sid,$branchFilter,$uid){
            $s=DB::table('shipments')->where('company_id',$cid)->where('id',$sid)->lockForUpdate()->first();
            if(!$s)throw new \RuntimeException('الشحنة غير موجودة أو حذفت بالفعل.');
            $policy=app(ShipmentMutationPolicy::class);$policy->assertMutable($s,$branchFilter);
            $cards=DB::table('weighbridge_cards')->where('shipment_id',$sid)->orderBy('id')->lockForUpdate()->get();
            $items=DB::table('shipment_items')->where('shipment_id',$sid)->orderBy('id')->lockForUpdate()->get();
            $costs=DB::table('shipment_costs')->where('shipment_id',$sid)->orderBy('id')->lockForUpdate()->get();
            $cardIds=$cards->pluck('id')->all();$itemIds=$items->pluck('id')->all();
            foreach($cards as $card)if((int)$card->branch_id!==(int)$s->branch_id)throw new \RuntimeException('فرع كرت الميزان لا يطابق الشحنة؛ أوقف الحذف حتى تصحيح العلاقة.');
            foreach(['shipment_weights','weighbridge_card_item_allocations'] as $table){
                if(!DB::getSchemaBuilder()->hasTable($table))throw new \RuntimeException('بنية روابط الميزان غير مكتملة؛ أوقف الحذف.');
                $conflicting=DB::table($table)->whereIn('weighbridge_card_id',$cardIds)->where(function($q)use($sid,$cid,$table){$q->where('company_id','<>',$cid)->orWhereNull('company_id')->orWhere('shipment_id','<>',$sid);if($table==='weighbridge_card_item_allocations')$q->orWhereNull('shipment_id');})->lockForUpdate()->first();
                if($conflicting)throw new \RuntimeException('الكرت مرتبط بتخصيص أو قراءة خارج هذه الشحنة؛ لا يمكن فك ارتباطه قبل تصحيح العلاقة.');
                $rows=DB::table($table)->where('shipment_id',$sid)->orderBy('id')->lockForUpdate()->get();
                foreach($rows as $row){
                    if(!in_array($row->weighbridge_card_id,$cardIds) || (isset($row->shipment_item_id)&&!in_array($row->shipment_item_id,$itemIds)))throw new \RuntimeException('تخصيص أو قراءة مرتبطة بكرت أو بند خارج الشحنة؛ أوقف الحذف.');
                }
            }
            $policy->assertMutable($s,$branchFilter); // Recheck effects after child locks.
            $policy->assertDeleteReferences($s,$itemIds,$costs->pluck('id')->all());
            $policy->audit($s,$uid??app(AccountingContext::class)->userId(request())??0,'DELETE',['cards_retained'=>$cardIds,'card_links_before_detach'=>$cards->map(fn($card)=>array_intersect_key((array)$card,array_flip(['id','shipment_id','linked_at','linked_by'])))->all(),'items_deleted'=>count($itemIds),'draft_costs_deleted'=>$costs->count()]);
            // Preserve cards, physical readings, snapshots and any card-owned attachments.
            DB::table('shipment_weights')->where('company_id',$cid)->where('shipment_id',$sid)->whereIn('weighbridge_card_id',$cardIds)->update(['shipment_id'=>null,'updated_at'=>now()]);
            DB::table('weighbridge_card_item_allocations')->where('company_id',$cid)->where('shipment_id',$sid)->delete();
            DB::table('weighbridge_cards')->where('company_id',$cid)->where('shipment_id',$sid)->whereIn('id',$cardIds)->update(['shipment_id'=>null,'unassigned_reason'=>'احتفظ بالكرت بعد حذف الشحنة التشغيلية '.$s->shipment_number,'linked_at'=>null,'linked_by'=>null,'updated_at'=>now()]);
            DB::table('shipment_costs')->where('company_id',$cid)->where('shipment_id',$sid)->delete();
            DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->delete();
            DB::table('shipments')->where('company_id',$cid)->where('id',$sid)->delete();
        },3);
    }

    public function list(int $cid,?int $branchFilter=null,?string $type=null)
    {
        $q=DB::table('shipments as s')->leftJoin('branches as b','b.id','=','s.branch_id')->leftJoin('suppliers as sp','sp.id','=','s.supplier_id')->leftJoin('customers as cu','cu.id','=','s.customer_id')->leftJoin('cars as c','c.id','=','s.car_id')->where('s.company_id',$cid);
        if($branchFilter!==null)$q->where('s.branch_id',$branchFilter);
        if($type)$q->where('s.shipment_type',strtoupper($type));
        return $q->select('s.*','b.branch_name','sp.supplier_name','cu.customer_name','c.car_number','c.plate_number',
            DB::raw('(SELECT COUNT(*) FROM weighbridge_cards w WHERE w.company_id=s.company_id AND w.shipment_id=s.id) weighbridge_cards_count'),
            DB::raw("(SELECT COUNT(*) FROM weighbridge_cards w WHERE w.company_id=s.company_id AND w.shipment_id=s.id AND w.status='OPEN') open_cards_count"),
            DB::raw('(SELECT COALESCE(SUM(sc.amount),0) FROM shipment_costs sc WHERE sc.company_id=s.company_id AND sc.shipment_id=s.id) shipment_cost_total'),
            DB::raw('(SELECT COUNT(*) FROM invoice_shipment_links il WHERE il.company_id=s.company_id AND il.shipment_id=s.id) invoice_links_count')
        )->orderByDesc('s.shipment_date')->orderByDesc('s.id')->get();
    }

    public function details(int $cid,int $sid,?int $branchFilter=null): ?array
    {
        $q=DB::table('shipments as s')->leftJoin('branches as b','b.id','=','s.branch_id')->leftJoin('suppliers as sp','sp.id','=','s.supplier_id')->leftJoin('customers as cu','cu.id','=','s.customer_id')->leftJoin('cars as c','c.id','=','s.car_id')->leftJoin('drivers as d','d.id','=','s.driver_id')->where('s.company_id',$cid)->where('s.id',$sid);
        if($branchFilter!==null)$q->where('s.branch_id',$branchFilter);
        $s=$q->select('s.*','b.branch_name','sp.supplier_name','cu.customer_name','c.car_number','c.plate_number','d.driver_name')->first();
        if(!$s)return null;
        $items=DB::table('shipment_items as si')->join('items as i','i.id','=','si.item_id')->leftJoin('tax_codes as t','t.id','=','si.tax_code_id')->where('si.company_id',$cid)->where('si.shipment_id',$sid)->select('si.*','i.item_code','i.item_name','i.item_type','i.track_inventory','t.tax_code','t.tax_name')->orderBy('si.sorting_order')->orderBy('si.id')->get();
        foreach($items as $row)if(\App\Services\Uom\OperationalDocument::isBase($row)){
            $row->base_unit_code_snapshot=DB::table('uom_units')->where('id',$row->base_uom_id_snapshot)->value('code');$row->on_hand_base_quantity=null;$row->remaining_base_qty=null;$row->sold_base_qty=null;
            if($row->inventory_lot_id){$lot=DB::table('inventory_lots')->where('company_id',$cid)->where('branch_id',$s->branch_id)->where('item_id',$row->item_id)->where('id',$row->inventory_lot_id)->where('uom_version','BASE_V1')->where('base_uom_id_snapshot',$row->base_uom_id_snapshot)->first();if($lot){$row->on_hand_base_quantity=$lot->remaining_base_qty;$row->remaining_base_qty=$lot->remaining_base_qty;$row->sold_base_qty=$lot->sold_base_qty;}}
        }
        $cards=DB::table('weighbridge_cards as w')->leftJoin('items as wi','wi.id','=','w.item_id')->leftJoin('cars as c','c.id','=','w.car_id')->leftJoin('drivers as d','d.id','=','w.driver_id')->where('w.company_id',$cid)->where('w.shipment_id',$sid)->select('w.*','wi.item_code as weighed_item_code','wi.item_name as weighed_item_name','c.car_number','c.plate_number','d.driver_name')->orderBy('w.entry_at')->orderBy('w.id')->get();
        $costs=DB::table('shipment_costs as sc')->leftJoin('expense_types as et','et.id','=','sc.expense_type_id')->leftJoin('financial_accounts as fa','fa.id','=','sc.financial_account_id')->where('sc.company_id',$cid)->where('sc.shipment_id',$sid)->select('sc.*','et.type_name','fa.account_name as financial_account_name')->orderBy('sc.expense_date')->orderBy('sc.id')->get();
        $links=DB::table('invoice_shipment_links')->where('company_id',$cid)->where('shipment_id',$sid)->orderBy('id')->get();
        return ['shipment'=>$s,'items'=>$items,'cards'=>$cards,'weighbridge_allocations'=>$this->weighbridgeAllocations->summary($cid,$sid),'costs'=>$costs,'invoice_links'=>$links,'mutation_policy'=>app(ShipmentMutationPolicy::class)->forDisplay($s)];
    }

    public function recalculateShipment(int $sid,int $cid): void
    {
        $s=DB::table('shipments')->where('company_id',$cid)->where('id',$sid)->first();if(!$s)return;
        $rows=DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->get();
        $gross=0;$ded=0;$accepted=0;$before=0;$vat=0;$after=0;$taxLines=[];
        foreach($rows as$r){$gross+=(float)($r->gross_qty_kg??0);$ded+=(float)($r->deduction_qty_kg??0);$accepted+=(float)($r->accepted_qty_kg??0);$before+=(float)($r->total_before_vat??0);$vat+=(float)($r->vat_amount??0);$after+=(float)($r->total_after_vat??0);$taxLines[]=['tax_code_id'=>$r->tax_code_id??null,'tax_code_snapshot'=>$r->tax_code_snapshot??null,'tax_name_snapshot'=>$r->tax_name_snapshot??null,'tax_rate_snapshot'=>(float)($r->tax_rate_snapshot??0),'vat_amount'=>(float)($r->vat_amount??0),'total_before_vat'=>(float)($r->total_before_vat??0),'total_after_vat'=>(float)($r->total_after_vat??0)];}
        $physical=(float)($s->physical_net_weight_kg??0);
        DB::table('shipments')->where('id',$sid)->update([
            'accepted_weight_kg'=>round($accepted,3),'item_deduction_weight_kg'=>round($ded,3),'weight_variance_kg'=>round($gross-$physical,3),
            'total_before_discount'=>round($before,3),'discount_amount'=>round((float)DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid)->sum('discount_amount'),3),
            'vat_amount'=>round($vat,3),'total_amount'=>round($after,3),'base_total_before_vat'=>round((float)$rows->sum('base_total_before_vat'),3),'base_vat_amount'=>round((float)$rows->sum('base_vat_amount'),3),'base_total_amount'=>round((float)$rows->sum('base_total_before_vat')+(float)$rows->sum('base_vat_amount'),3),
            'tax_summary_json'=>json_encode($this->taxes->summary($taxLines),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'updated_at'=>now(),
        ]);
    }

    /** Header-only FX edits never rebuild identities, allocations or physical evidence. */
    private function revalueDraftLines(object $old,string $currency,float $rate):void
    {
        $rows=DB::table('shipment_items')->where('company_id',$old->company_id)->where('shipment_id',$old->id)->orderBy('id')->lockForUpdate()->get();
        foreach($rows as $row){
            if(strtoupper((string)$row->currency_code)!==strtoupper((string)$old->currency_code)||abs((float)$row->exchange_rate-(float)$old->exchange_rate)>0.0000000001)
                throw new \RuntimeException('عملة أو سعر صرف أحد بنود الشحنة لا يطابق رأسها؛ راجع تجهيز البنود قبل تغيير العملة.');
            $before=round((float)$row->total_before_vat*$rate,3);$vat=round((float)$row->vat_amount*$rate,3);
            $values=['currency_code'=>$currency,'exchange_rate'=>$rate,'base_total_before_vat'=>$before,'base_vat_amount'=>$vat,'base_total_after_vat'=>round($before+$vat,3),'base_cost'=>$before,'updated_at'=>now()];
            if(!\App\Services\Uom\OperationalDocument::isBase($row)){
                $kg=(float)$row->accepted_qty_kg;$values['final_unit_cost_per_kg']=$kg>0?round($before/$kg,6):0;$values['average_cost']=$kg>0?round($before/($kg/1000),3):0;
            }
            if(!empty($row->preliminary_price_snapshot)){$snapshot=json_decode($row->preliminary_price_snapshot,true,512,JSON_THROW_ON_ERROR);if($snapshot['currency_code']!==$currency||bccomp((string)$snapshot['exchange_rate'],(string)$rate,10)!==0){$prior=$snapshot;$snapshot['currency_code']=$currency;$snapshot['exchange_rate']=DocumentMoney::round($rate,10);$snapshot['previous']=$prior;}$values['preliminary_price_snapshot']=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
            DB::table('shipment_items')->where('company_id',$old->company_id)->where('shipment_id',$old->id)->where('id',$row->id)->update($values);
        }
    }

    private function saveItems(int $sid,int $cid,string $type,string $date,string $currency,float $rate,array $items,bool $identityEnabled): void
    {
        $scope=fn()=>DB::table('shipment_items')->where('company_id',$cid)->where('shipment_id',$sid);
        $existing=$identityEnabled ? $scope()->get()->keyBy('id') : collect();
        $seen=[];
        if($identityEnabled){
            if(DB::table('invoice_shipment_links')->where('company_id',$cid)->where('shipment_id',$sid)->exists()
                || DB::table('shipment_costs')->where('company_id',$cid)->where('shipment_id',$sid)->where('cost_status','POSTED')->exists()
                || $existing->contains(fn($r)=>$r->inventory_created || $r->inventory_lot_id || $r->purchase_line_id))throw new \RuntimeException('SLI_SOURCE_NOT_EDITABLE');
            // Legacy clients cannot silently replace existing identities by omission.
            if($existing->isNotEmpty() && $items && !array_filter($items,fn($r)=>!empty($r['id'])))throw new \RuntimeException('SLI_EXISTING_LINE_IDS_REQUIRED');
            foreach($items as $r){
                $id=(int)($r['id']??0);
                if($id && (!$existing->has($id)||isset($seen[$id])))throw new \RuntimeException('SLI_INVALID_LINE_ID');
                if($id)$seen[$id]=true;
            }
        }else{
            $scope()->delete();
        }
        $retained=[];
        foreach($items as$i=>$r){
            $baseItem=DB::table('items')->where('company_id',$cid)->where('id',(int)($r['item_id']??0))->where('is_active',1)->first();
            if(($baseItem->inventory_quantity_version??'LEGACY_KG')==='BASE_V1'){
                if(($type==='PURCHASE'&&!($baseItem->can_purchase??1))||($type==='SALE'&&!($baseItem->can_sell??1)))throw new \RuntimeException('UOM_MAPPING_SCOPE_OR_SIDE');
                $pricing=app(ShipmentCommercialPolicy::class);$pricingEnabled=$pricing->enabled();$priceState=$pricing->state($r);
                $baseInput=$r;if($pricingEnabled&&$priceState==='MISSING')$baseInput['unit_price']='0';
                $values=\App\Services\Uom\ShipmentBaseLine::values($cid,$sid,$baseItem,$baseInput,$type,$date,$currency,$rate,$i+1);
                if($pricingEnabled){$values['preliminary_price_state']=$priceState;$values['preliminary_price_snapshot']=$pricing->snapshot($r,$currency,$rate,true);}
                $id=$identityEnabled?(int)($r['id']??0):0;
                if($id){unset($values['created_at']);$scope()->where('id',$id)->update($values);$retained[]=$id;}
                else $retained[]=DB::table('shipment_items')->insertGetId($values+app(ShipmentLineIdentity::class)->newAttributes($identityEnabled));
                continue;
            }
            if(isset($r['quantity']))throw new \RuntimeException('LEGACY_WEIGHT_QUANTITY_REQUIRED');
            $itemId=(int)($r['item_id']??0);$gross=round((float)($r['gross_qty_kg']??$r['qty_kg']??0),3);$ded=round((float)($r['deduction_qty_kg']??0),3);$accepted=round((float)($r['accepted_qty_kg']??max(0,$gross-$ded)),3);
            if(!$itemId||$gross<=0)continue;
            if($ded<0||$accepted<0||abs(($gross-$ded)-$accepted)>0.011)throw new \RuntimeException('السطر '.($i+1).': الكمية المقبولة يجب أن تساوي الموزع ناقص الخصم.');
            $item=DB::table('items')->where('company_id',$cid)->where('id',$itemId)->where('is_active',1)->first();if(!$item)throw new \RuntimeException('الصنف في السطر '.($i+1).' غير صالح.');
            if($type==='PURCHASE'&&!($item->can_purchase??1))throw new \RuntimeException('الصنف '.$item->item_name.' غير متاح للشراء.');
            if($type==='SALE'&&!($item->can_sell??1))throw new \RuntimeException('الصنف '.$item->item_name.' غير متاح للبيع.');
            $priceUnit=strtoupper((string)($r['price_unit']??'KG'));if(!in_array($priceUnit,['KG','TON'],true))$priceUnit='KG';
            $pricing=app(ShipmentCommercialPolicy::class);$pricingEnabled=$pricing->enabled();$priceState=$pricing->state($r);
            $entered=round((float)($r['unit_price']??$r['unit_price_per_kg']??0),6);$perKg=$priceUnit==='TON'?round($entered/1000,6):$entered;$legacyTon=round($perKg*1000,3);
            $disc=round((float)($r['discount_amount']??0),3);$grossValue=DocumentMoney::round(bcmul($priceUnit==='TON'?bcdiv((string)$accepted,'1000',6):(string)$accepted,DocumentMoney::round($r['unit_price']??$r['unit_price_per_kg']??0,6),18));
            $tax=$this->taxes->line($cid,$grossValue,$disc,isset($r['tax_code_id'])&&$r['tax_code_id']!==''?(int)$r['tax_code_id']:null,$date,$type==='SALE'?'SALES':'PURCHASE',isset($r['vat_percent'])?(float)$r['vat_percent']:null);
            $baseBefore=round((float)$tax['total_before_vat']*$rate,3);$baseVat=round((float)$tax['vat_amount']*$rate,3);$baseAfter=round($baseBefore+$baseVat,3);
            $values=[
                'company_id'=>$cid,'shipment_id'=>$sid,'item_id'=>$itemId,'gross_weight'=>0,'tare_weight'=>0,'deduction_weight'=>round($ded/1000,6),'net_weight'=>round($accepted/1000,6),
                'remaining_qty'=>round($accepted/1000,6),'sold_qty'=>0,'qty_kg'=>$accepted,'remaining_qty_kg'=>$accepted,'sold_qty_kg'=>0,
                'gross_qty_kg'=>$gross,'deduction_qty_kg'=>$ded,'accepted_qty_kg'=>$accepted,'inventory_qty_kg'=>$accepted,'deduction_reason'=>$r['deduction_reason']??null,
                'price_unit'=>$priceUnit,'unit_price_per_kg'=>$perKg,'unit_price'=>$legacyTon,'discount_amount'=>$disc,'vat_percent'=>$tax['tax_rate_snapshot'],'vat_amount'=>$tax['vat_amount'],'total_before_vat'=>$tax['total_before_vat'],'total_after_vat'=>$tax['total_after_vat'],'line_total'=>$tax['line_total'],
                'tax_code_id'=>$tax['tax_code_id'],'tax_code_snapshot'=>$tax['tax_code_snapshot'],'tax_name_snapshot'=>$tax['tax_name_snapshot'],'tax_rate_snapshot'=>$tax['tax_rate_snapshot'],'currency_code'=>$currency,'exchange_rate'=>$rate,
                'base_total_before_vat'=>$baseBefore,'base_vat_amount'=>$baseVat,'base_total_after_vat'=>$baseAfter,'base_cost'=>$baseBefore,'allocated_cost'=>0,'final_unit_cost_per_kg'=>$accepted>0?round($baseBefore/$accepted,6):0,
                'cost_share_percent'=>$r['cost_share_percent']??null,'manual_allocated_cost'=>$r['manual_allocated_cost']??null,'average_cost'=>$accepted>0?round($baseBefore/($accepted/1000),3):0,'distributed_cost'=>0,'profit'=>0,'inventory_created'=>0,'sorting_order'=>$i+1,'status'=>'OPEN','notes'=>$r['notes']??null,'created_at'=>now(),'updated_at'=>now(),
            ];
            if($pricingEnabled){$values['preliminary_price_state']=$priceState;$values['preliminary_price_snapshot']=$pricing->snapshot([...$r,'price_unit'=>$priceUnit],$currency,$rate,false);}
            $id=$identityEnabled?(int)($r['id']??0):0;
            if($id){
                unset($values['created_at']);
                $scope()->where('id',$id)->update($values);
                $retained[]=$id;
            }else{
                $retained[]=DB::table('shipment_items')->insertGetId($values+app(ShipmentLineIdentity::class)->newAttributes($identityEnabled));
            }
        }
        if($identityEnabled)$scope()->whereNotIn('id',$retained)->delete();
    }

} 
