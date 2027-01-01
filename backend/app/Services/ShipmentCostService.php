<?php

namespace App\Services;

use App\Services\Accounting\PostingSupport;
use App\Services\Accounting\ItemAccountingResolver;
use Illuminate\Support\Facades\DB;

class ShipmentCostService
{
    public function __construct(private ShipmentCostDistributionService $distribution,private PostingSupport $support,private FinancialAccountService $money,private ItemAccountingResolver $itemAccounts,private SulbDocumentSequenceService $sequences){}

    public function storeDraft(array $d): int
    {
        $d=ShipmentCostPayee::normalize($d);
        return DB::transaction(function()use($d){
            $cid=(int)$d['company_id'];$sid=(int)$d['shipment_id'];$bid=(int)$d['branch_id'];
            $s=DB::table('shipments')->where('company_id',$cid)->where('id',$sid)->lockForUpdate()->first();
            if(!$s||((int)$s->branch_id!==$bid))throw new \RuntimeException('الشحنة غير موجودة ضمن الفرع.');
            if(!in_array(($s->commercial_status??'DRAFT'),['DRAFT','READY'],true))throw new \RuntimeException('لا يمكن إضافة تكلفة لشحنة مفوترة.');
            $type=DB::table('expense_types')->where('id',(int)$d['expense_type_id'])->where('is_active',1)->where(fn($q)=>$q->where('company_id',$cid)->orWhereNull('company_id'))->first();
            if(!$type || !in_array($type->usage_type,['SHIPMENT','BOTH','GENERAL'],true))throw new \RuntimeException('نوع التكلفة غير صالح للشحنات.');
            ShipmentCostPayee::assertAccessible($cid,$bid,$d['payee_type']??null,isset($d['payee_id'])?(int)$d['payee_id']:null);
            $baseCurrency=$this->money->baseCurrency($cid);$currency=strtoupper(trim((string)($d['currency_code']??$baseCurrency)));
            $foreign=DocumentMoney::round(DocumentMoney::positive($this->inputOriginal($d)));
            $rate=$this->money->documentQuote($cid,$currency,$d['expense_date'],$d['exchange_rate']??null,isset($d['created_by'])?(int)$d['created_by']:null);$base=DocumentMoney::base($foreign,$rate);if(bccomp($base,'0',3)<=0)throw new \RuntimeException('المبلغ غير صالح بعد التقريب.');
            $paid=strtoupper((string)($d['payment_status']??'UNPAID'))==='PAID';$faId=isset($d['financial_account_id'])&&(int)$d['financial_account_id']>0?(int)$d['financial_account_id']:null;
            if($paid&&($d['payer_type']??'COMPANY')==='COMPANY'&&!$faId)throw new \RuntimeException('اختر الصندوق/البنك عند تسجيل تكلفة مدفوعة.');
            if($faId){$fa=DB::table('financial_accounts')->where('company_id',$cid)->where('id',$faId)->where('is_active',1)->where(fn($q)=>$q->where('branch_id',$bid)->orWhereNull('branch_id'))->first();if(!$fa)throw new \RuntimeException('الحساب المالي غير صالح لهذا الفرع.');$this->money->assertCurrency($fa,$currency);}
            $d['capitalizable']=isset($d['capitalizable'])?(bool)$d['capitalizable']:(bool)($type->affects_cost??1);
            $financial=app(ShipmentCostFinancialPolicy::class)->fields($s,$d);
            return DB::table('shipment_costs')->insertGetId([
                ...$financial,
                'company_id'=>$cid,'branch_id'=>$bid,'shipment_id'=>$sid,'expense_type_id'=>(int)$d['expense_type_id'],'expense_date'=>$d['expense_date'],
                'amount'=>$base,'foreign_amount'=>$foreign,'currency_code'=>$currency,'exchange_rate'=>$rate,'payment_status'=>$paid?'PAID':'UNPAID','payment_method'=>$d['payment_method']??null,'financial_account_id'=>$faId,
                'capitalizable'=>isset($d['capitalizable'])?(int)(bool)$d['capitalizable']:(int)($type->affects_cost??1),'payee_type'=>$d['payee_type']??null,'payee_id'=>$d['payee_id']??null,'cost_code'=>$type->type_code??null,'cost_status'=>'DRAFT','distributed'=>0,
                'beneficiary_name'=>$d['beneficiary_name']??null,'notes'=>$d['notes']??null,'created_by'=>$d['created_by']??null,'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
    }

    public function updateDraft(int $cid,int $id,array $d,?int $branchFilter=null): void
    {
        $d=ShipmentCostPayee::normalize($d);
        DB::transaction(function()use($cid,$id,$d,$branchFilter){
            $c=$this->lockedDraft($cid,$id,$branchFilter);
            $typeId=(int)($d['expense_type_id']??$c->expense_type_id);$type=DB::table('expense_types')->where('id',$typeId)->where('is_active',1)->where(fn($q)=>$q->where('company_id',$cid)->orWhereNull('company_id'))->first();if(!$type || !in_array($type->usage_type,['SHIPMENT','BOTH','GENERAL'],true))throw new \RuntimeException('نوع التكلفة غير صالح للشحنات.');
            $payeeType=array_key_exists('payee_type',$d)?$d['payee_type']:$c->payee_type;
            $payeeId=array_key_exists('payee_id',$d)?$d['payee_id']:$c->payee_id;
            ShipmentCostPayee::assertAccessible($cid,(int)$c->branch_id,$payeeType,$payeeId!==null?(int)$payeeId:null);
            $baseCurrency=$this->money->baseCurrency($cid);$currency=strtoupper(trim((string)($d['currency_code']??$c->currency_code??$baseCurrency)));$date=$d['expense_date']??$c->expense_date;
            $changed=$currency!==strtoupper((string)$c->currency_code);
            $requested=$d['exchange_rate']??(!$changed&&$date===$c->expense_date?$c->exchange_rate:null);
            $rate=$this->money->documentQuote($cid,$currency,$date,$requested,app(\App\Services\Accounting\AccountingContext::class)->userId(request()),$c);
            if($changed&&!in_array($d['currency_change_mode']??'', ['REENTER','PRESERVE_BASE'],true))throw new \RuntimeException('حدد صراحة هل تريد إدخال مبلغ أصلي جديد أم الحفاظ على القيمة الأساسية عند تغيير العملة.');
            if($changed&&$d['currency_change_mode']==='PRESERVE_BASE'){
                if(isset($d['amount'])||isset($d['original_amount']))throw new \RuntimeException('الحفاظ على القيمة يحسب المبلغ الأصلي من التكلفة المحفوظة؛ لا ترسل مبلغًا بديلًا.');
                $foreign=DocumentMoney::original($c->amount,$rate);$base=DocumentMoney::base($foreign,$rate);
                if(bccomp($base,(string)$c->amount,3)!==0)throw new \RuntimeException('دقة المبلغ الأصلي لا تحفظ القيمة الأساسية تمامًا بهذا السعر؛ أدخل مبلغًا جديدًا معتمدًا بدل تحويل صامت.');
            }else{
                $original=$this->inputOriginal($d,false);
                if($original===null){if($changed)throw new \RuntimeException('أدخل المبلغ الأصلي بالعملة الجديدة.');$original=$c->foreign_amount??($currency===$baseCurrency?$c->amount:null);}
                if($original===null)throw new \RuntimeException('المبلغ الأصلي التاريخي غير مثبت لهذه التكلفة؛ أدخله صراحة دون استخدام القيمة الأساسية كمبلغ أصلي.');
                $foreign=DocumentMoney::round(DocumentMoney::positive($original));$base=DocumentMoney::base($foreign,$rate);
            }
            if(bccomp($base,'0',3)<=0)throw new \RuntimeException('المبلغ غير صالح بعد التقريب.');
            $status=strtoupper((string)($d['payment_status']??$c->payment_status??'UNPAID'));$faId=isset($d['financial_account_id'])&&$d['financial_account_id']!==''?(int)$d['financial_account_id']:(int)($c->financial_account_id??0);if($status==='PAID'&&($d['payer_type']??$c->payer_type??'COMPANY')==='COMPANY'&&!$faId)throw new \RuntimeException('اختر الصندوق/البنك عند تسجيل تكلفة مدفوعة.');
            if($faId){$fa=DB::table('financial_accounts')->where('company_id',$cid)->where('id',$faId)->where('is_active',1)->where(fn($q)=>$q->where('branch_id',(int)$c->branch_id)->orWhereNull('branch_id'))->first();if(!$fa)throw new \RuntimeException('الحساب المالي غير صالح لهذا الفرع.');$this->money->assertCurrency($fa,$currency);}
            $d=[...$d,'capitalizable'=>isset($d['capitalizable'])?(bool)$d['capitalizable']:(bool)$c->capitalizable,'payment_status'=>$status,'payee_type'=>$payeeType,'payee_id'=>$payeeId,'financial_account_id'=>$faId?:null];
            $financial=app(ShipmentCostFinancialPolicy::class)->fields(DB::table('shipments')->where('company_id',$cid)->where('id',$c->shipment_id)->first(),$d,$c);
            DB::table('shipment_costs')->where('id',$id)->update([...$financial,'expense_type_id'=>$typeId,'cost_code'=>$type->type_code??$c->cost_code,'expense_date'=>$date,'amount'=>$base,'foreign_amount'=>$foreign,'currency_code'=>$currency,'exchange_rate'=>$rate,'payment_status'=>$status,'payment_method'=>$d['payment_method']??$c->payment_method,'financial_account_id'=>$faId?:null,'capitalizable'=>isset($d['capitalizable'])?(int)(bool)$d['capitalizable']:$c->capitalizable,'payee_type'=>$payeeType,'payee_id'=>$payeeId,'beneficiary_name'=>$d['beneficiary_name']??$c->beneficiary_name,'notes'=>$d['notes']??$c->notes,'updated_at'=>now()]);
        });
    }

    private function inputOriginal(array $input,bool $required=true):mixed
    {
        if(isset($input['amount'],$input['original_amount'])&&bccomp(DocumentMoney::decimal($input['amount']),DocumentMoney::decimal($input['original_amount']),18)!==0)throw new \RuntimeException('المبلغ الأصلي المرسل متعارض؛ لا ترسل القيمة الأساسية مكانه.');
        $value=$input['original_amount']??$input['amount']??null;
        if($required&&$value===null)throw new \RuntimeException('المبلغ الأصلي مطلوب.');return $value;
    }

    public function deleteDraft(int $cid,int $id,?int $branchFilter=null): void
    {DB::transaction(function()use($cid,$id,$branchFilter){$this->lockedDraft($cid,$id,$branchFilter);DB::table('shipment_costs')->where('company_id',$cid)->where('id',$id)->delete();});}

    private function lockedDraft(int $cid,int $id,?int $branchFilter): object
    {
        $source=DB::table('shipment_costs')->where('company_id',$cid)->where('id',$id)->first();
        if(!$source)throw new \RuntimeException('التكلفة غير موجودة.');
        // Same parent-before-child lock order as posting; reread status after acquiring locks.
        $shipment=DB::table('shipments')->where('company_id',$cid)->where('id',$source->shipment_id)->lockForUpdate()->first();
        $cost=DB::table('shipment_costs')->where('company_id',$cid)->where('id',$id)->lockForUpdate()->first();
        if(!$shipment||!$cost)throw new \RuntimeException('التكلفة أو الشحنة غير موجودة.');
        if($branchFilter!==null&&(int)$cost->branch_id!==$branchFilter)throw new \RuntimeException('التكلفة خارج نطاق فرعك.');
        if(($cost->claim_journal_id??null)||($cost->settlement_journal_id??null)||(app(ShipmentCommercialPolicy::class)->enabled()&&(DB::table('purchase_invoice_lines')->where('company_id',$cid)->where('shipment_cost_id',$id)->exists()||DB::table('sales_invoice_lines')->where('company_id',$cid)->where('shipment_cost_id',$id)->exists())))throw new \RuntimeException('التكلفة مرتبطة بمطالبة أو فاتورة؛ لا تعدل أو تحذف مصدرها.');
        if(($cost->cost_status??'DRAFT')!=='DRAFT'||$cost->journal_entry_id||$cost->voucher_id
            ||DB::table('journal_entries')->where('company_id',$cid)->where('source_type','SHIPMENT_COST')->where('source_id',$id)->exists())
            throw new \RuntimeException('التكلفة المرحلة لا تعدل أو تحذف مباشرة.');
        return $cost;
    }

    public function postPendingForShipment(int $cid,int $sid,int $uid,?array $onlyCostIds=null): array
    {
        $nested=DB::transactionLevel()>0;
        if($nested)app(ShipmentInventoryLockScope::class)->assertPrepared($cid,$sid);
        elseif(DB::connection()->getPdo()->inTransaction())throw new \RuntimeException('SHIPMENT_SCOPE_FOREIGN_PDO');
        return DB::transaction(function()use($cid,$sid,$uid,$nested,$onlyCostIds){
            $this->sequences->lockVoucherCompany($cid);
            $s=DB::table('shipments')->where('company_id',$cid)->where('id',$sid)->lockForUpdate()->first();if(!$s)throw new \RuntimeException('الشحنة غير موجودة.');
            if(!$nested)app(ShipmentInventoryLockScope::class)->prepare($cid,[$sid]);
            $costs=app(ShipmentPurchaseCostRead::class)->draftsForCurrentPurchase($cid,$sid)
                ??DB::table('shipment_costs')->where('company_id',$cid)->where('shipment_id',$sid)->where('cost_status','DRAFT')->orderBy('id')->lockForUpdate()->get();$posted=[];
            if($onlyCostIds!==null)$costs=$costs->filter(fn($cost)=>in_array((int)$cost->id,$onlyCostIds,true));
            foreach($costs as$c){
                if(($c->financial_treatment??'COMPANY')==='RECOVERABLE'&&($c->billing_treatment??'INTERNAL')==='CLAIM')throw new \RuntimeException('اعتمد مستند المطالبة الصريح قبل ترحيل تكلفته؛ لا تحوله إلى مصروف أو إيراد تلقائيًا.');
                if(($c->financial_treatment??'COMPANY')==='PAYABLE'){if(!DB::table('purchase_invoice_lines as l')->join('purchase_invoices as h','h.id','=','l.purchase_invoice_id')->where('l.company_id',$cid)->where('h.company_id',$cid)->where('l.shipment_cost_id',$c->id)->where('h.document_status','POSTED')->where('h.supplier_id',$c->payee_id)->where('h.branch_id',$s->branch_id)->whereNotNull('h.journal_entry_id')->lockForUpdate()->first())throw new \RuntimeException('التكلفة مستحقة لمورد خدمة؛ اربطها بفاتورة المستحق الفعلي قبل ترحيلها.');continue;}
                $base=round((float)$c->amount,3);if($base<=0)continue;$paid=strtoupper((string)$c->payment_status)==='PAID'&&($c->payer_type??'COMPANY')==='COMPANY';$fa=null;
                if($paid){$fa=DB::table('financial_accounts')->where('company_id',$cid)->where('id',$c->financial_account_id)->where('is_active',1)->where(fn($q)=>$q->where('branch_id',(int)$s->branch_id)->orWhereNull('branch_id'))->first();if(!$fa)throw new \RuntimeException('الحساب المالي لتكلفة الشحنة غير صالح لهذا الفرع.');$this->money->assertCurrency($fa,(string)($c->currency_code?:$this->money->baseCurrency($cid)));}
                $creditAcc=$paid?(int)$fa->gl_account_id:(!empty($c->financial_policy_snapshot)?app(ShipmentCostFinancialPolicy::class)->credit($c,$s)['account_id']:$this->support->setting($cid,'ACCRUED_EXPENSE_ACCOUNT'));$baseCurrency=$this->money->baseCurrency($cid);$foreign=(float)($c->foreign_amount??$c->amount);$currency=$c->currency_code?:$baseCurrency;$rate=(float)($c->exchange_rate?:1);
                $debits=(int)$c->capitalizable===1?(config('shipment_allocation.enabled')
                    ?app(ShipmentAllocationLedger::class)->debitLines($cid,$sid,$c,$currency,$baseCurrency,$rate)
                    :$this->capitalizedDebitLines($cid,$sid,$base,$foreign,$currency,$baseCurrency,$rate)):[
                    ['account_id'=>(int)(DB::table('expense_types')->where('id',$c->expense_type_id)->value('account_id')?:$this->support->setting($cid,'GENERAL_EXPENSE_ACCOUNT')),'debit'=>$base,'credit'=>0,'description'=>'مصروف تشغيلي للشحنة','currency_code'=>$currency,'exchange_rate'=>$rate,'foreign_debit'=>$currency!==$baseCurrency?$foreign:0,'foreign_credit'=>0]
                ];
                $credit=['account_id'=>$creditAcc,'debit'=>0,'credit'=>$base,'description'=>$paid?'سداد تكلفة شحنة':'تكلفة شحنة مستحقة','currency_code'=>$currency,'exchange_rate'=>$rate,'foreign_debit'=>0,'foreign_credit'=>$currency!==$baseCurrency?$foreign:0];if($fa)$credit['financial_account_id']=(int)$fa->id;if($c->payee_type&&$c->payee_id){$credit['party_type']=$c->payee_type;$credit['party_id']=$c->payee_id;}
                if(!empty($c->financial_policy_snapshot))$credit=app(ShipmentCostFinancialPolicy::class)->credit($c,$s);
                $jid=app(AccountingService::class)->post(['company_id'=>$cid,'branch_id'=>(int)$s->branch_id,'entry_date'=>$c->expense_date,'source_type'=>'SHIPMENT_COST','source_id'=>$c->id,'description'=>((int)$c->capitalizable===1?'رسملة':'مصروف').' تكلفة الشحنة '.$s->shipment_number,'currency_code'=>$currency,'exchange_rate'=>$rate,'lines'=>array_merge($debits,[$credit]), 'is_system_generated'=>1,'created_by'=>$uid]);
                $voucher=$paid?$this->voucher((object)$c,$s,$uid,(int)$fa->id,(int)$fa->gl_account_id,$currency,$rate,$foreign,$jid):null;
                DB::table('shipment_costs')->where('id',$c->id)->update(['cost_status'=>'POSTED','journal_entry_id'=>$jid,'voucher_id'=>$voucher,'posted_at'=>now(),'posted_by'=>$uid,'distributed'=>(int)$c->capitalizable===1?0:1,'updated_at'=>now()]);$posted[]=['id'=>(int)$c->id,'journal_entry_id'=>$jid,'voucher_id'=>$voucher];
                if((int)$c->capitalizable===1&&config('shipment_allocation.enabled'))app(ShipmentAllocationLedger::class)->record($cid,$sid,$c,$jid,$uid);
            }
            $dist=$onlyCostIds!==null?['shipment_id'=>$sid,'new_distributed_cost'=>0,'items'=>[]]:$this->distribution->distributeByShipmentId($cid,$sid);
            return ['posted'=>$posted,'distribution'=>$dist];
        });
    }

    public function approveOperating(int $company,int $id,int $user,array $approval,?int $branch=null):array
    {
        return DB::transaction(function()use($company,$id,$user,$approval,$branch){
            if(!app(ShipmentCostFinancialPolicy::class)->enabled())throw new \RuntimeException('SHIPMENT_FINANCIAL_SCHEMA_REQUIRED');
            $source=DB::table('shipment_costs')->where('company_id',$company)->where('id',$id)->first();if(!$source)throw new \RuntimeException('التكلفة غير موجودة.');
            $shipment=DB::table('shipments')->where('company_id',$company)->where('id',$source->shipment_id)->lockForUpdate()->first();if(!$shipment||($branch!==null&&(int)$shipment->branch_id!==$branch))throw new \RuntimeException('التكلفة خارج نطاق الفرع.');
            app(ShipmentInventoryLockScope::class)->prepare($company,[(int)$shipment->id]);$cost=DB::table('shipment_costs')->where('company_id',$company)->where('id',$id)->lockForUpdate()->first();
            if((int)$cost->capitalizable===1||$cost->financial_treatment==='PAYABLE'||$cost->billing_treatment==='CLAIM')throw new \RuntimeException('هذه المعالجة تعتمد عبر فاتورتها أو مطالبتها أو رسملة مخزون الشراء، ولا ترحل كمصروف مستقل.');
            if($cost->cost_status==='POSTED'&&$cost->journal_entry_id)return ['journal_entry_id'=>(int)$cost->journal_entry_id];
            if(trim((string)($approval['reference']??''))===''||mb_strlen(trim((string)($approval['reason']??'')))<10)throw new \RuntimeException('مرجع اعتماد التكلفة وسببها مطلوبان.');
            $result=$this->postPendingForShipment($company,(int)$shipment->id,$user,[$id]);
            DB::table('audit_logs')->insert(['company_id'=>$company,'branch_id'=>$shipment->branch_id,'user_id'=>$user,'module_name'=>'SHIPMENT_COST','action_type'=>'COST_APPROVED','record_id'=>$id,'description'=>json_encode(array_intersect_key($approval,array_flip(['reference','reason'])),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);return $result;
        },3);
    }

    public function summary(int $cid,?int $bid,int $sid): array
    {
        $q=DB::table('shipments')->where('company_id',$cid)->where('id',$sid);if($bid!==null)$q->where('branch_id',$bid);$s=$q->first();if(!$s)throw new \RuntimeException('الشحنة غير موجودة.');
        $costs=DB::table('shipment_costs as sc')->leftJoin('expense_types as t','t.id','=','sc.expense_type_id')->leftJoin('financial_accounts as fa','fa.id','=','sc.financial_account_id')->where('sc.company_id',$cid)->where('sc.shipment_id',$sid)->select('sc.*','t.type_name','t.type_code','fa.account_name as financial_account_name')->orderByDesc('sc.id')->get();
        foreach($costs as$cost){$cost->original_amount=$cost->foreign_amount??($cost->currency_code===$this->money->baseCurrency($cid)?$cost->amount:null);$cost->base_amount=$cost->amount;$cost->base_currency=$this->money->baseCurrency($cid);$cost->rate_date=$cost->expense_date;}
        $sum=DocumentMoney::sum($costs->pluck('amount'));$kg=round((float)($s->accepted_weight_kg??0),3);
        return ['shipment'=>$s,'costs'=>$costs,'total_costs'=>$sum,'draft_costs'=>round((float)$costs->where('cost_status','DRAFT')->sum('amount'),3),'posted_costs'=>round((float)$costs->where('cost_status','POSTED')->sum('amount'),3),'total_weight_kg'=>$kg,'cost_per_kg'=>$kg>0?round($sum/$kg,6):0,'cost_per_ton'=>$kg>0?round(($sum/$kg)*1000,3):0];
    }

    private function capitalizedDebitLines(int $companyId,int $shipmentId,float $base,float $foreign,string $currency,string $baseCurrency,float $rate): array
    {
        $shipment=DB::table('shipments')->where('company_id',$companyId)->where('id',$shipmentId)->first();
        $rows=DB::table('shipment_items')->where('company_id',$companyId)->where('shipment_id',$shipmentId)->where('accepted_qty_kg','>',0)->get(['item_id','accepted_qty_kg','base_cost','cost_share_percent','manual_allocated_cost']);
        if(!$shipment||$rows->isEmpty())throw new \RuntimeException('لا يمكن رسملة تكلفة الشحنة قبل تحديد أصنافها وكمياتها المقبولة.');
        $method=strtoupper((string)($shipment->cost_allocation_method??'WEIGHT'));$raw=[];$rawTotal=0.0;
        foreach($rows as$r){$v=match($method){'RELATIVE_VALUE'=>(float)($r->base_cost??0),'MANUAL_PERCENT'=>(float)($r->cost_share_percent??0),'MANUAL_COST'=>(float)($r->manual_allocated_cost??0),default=>(float)($r->accepted_qty_kg??0)};$v=max(0,$v);$raw[]=['row'=>$r,'basis'=>$v];$rawTotal+=$v;}
        if($rawTotal<=0){$rawTotal=0;foreach($raw as&$x){$x['basis']=max(0,(float)$x['row']->accepted_qty_kg);$rawTotal+=$x['basis'];}unset($x);}
        if($rawTotal<=0)throw new \RuntimeException('لا يوجد أساس صالح لتوزيع تكلفة الشحنة على حسابات المخزون.');

        // First distribute exactly like ShipmentCostDistributionService, then aggregate by resolved inventory account.
        $byAccount=[];$remainBase=$base;$remainForeign=$foreign;$lastIndex=count($raw)-1;
        foreach($raw as$i=>$x){$b=$i===$lastIndex?$remainBase:round($base*($x['basis']/$rawTotal),3);$f=$i===$lastIndex?$remainForeign:round($foreign*($x['basis']/$rawTotal),3);$remainBase=round($remainBase-$b,3);$remainForeign=round($remainForeign-$f,3);$acc=$this->itemAccounts->inventory($companyId,(int)$x['row']->item_id);if(!isset($byAccount[$acc]))$byAccount[$acc]=['base'=>0.0,'foreign'=>0.0];$byAccount[$acc]['base']=round($byAccount[$acc]['base']+$b,3);$byAccount[$acc]['foreign']=round($byAccount[$acc]['foreign']+$f,3);}
        $lines=[];foreach($byAccount as$acc=>$x)$lines[]=['account_id'=>(int)$acc,'debit'=>$x['base'],'credit'=>0,'description'=>'رسملة تكلفة مباشرة على مخزون الأصناف — '.$method,'currency_code'=>$currency,'exchange_rate'=>$rate,'foreign_debit'=>$currency!==$baseCurrency?$x['foreign']:0,'foreign_credit'=>0];
        return $lines;
    }

    public function recordClaimVoucher(object $cost,object $shipment,int $user,int $journal):?int
    {
        if(($cost->financial_treatment??null)!=='RECOVERABLE'||$cost->billing_treatment!=='CLAIM')throw new \RuntimeException('SHIPMENT_CLAIM_PAYMENT_SCOPE');
        if($cost->payment_status!=='PAID'||($cost->payer_type??null)!=='COMPANY')return null;
        $credit=app(ShipmentCostFinancialPolicy::class)->credit($cost,$shipment);
        return $this->voucher($cost,$shipment,$user,(int)$credit['financial_account_id'],(int)$credit['account_id'],$cost->currency_code,(float)$cost->exchange_rate,(float)$cost->foreign_amount,$journal);
    }

    private function voucher(object $c,object $s,int $uid,int $faId,int $glId,string $currency,float $rate,float $foreign,int $journalId): int
    {
        if(!DB::table('journal_entries')->where('id',$journalId)->where('company_id',$c->company_id)->where('branch_id',$s->branch_id)->where('source_type','SHIPMENT_COST')->where('source_id',$c->id)->where('status','POSTED')->exists())throw new \RuntimeException('قيد تكلفة الشحنة غير متوافق مع المصدر.');
        $voucherTypeId=DB::table('voucher_types')->where('type_code','PAYMENT')->value('id')?:DB::table('voucher_types')->where('id',2)->value('id');if(!$voucherTypeId)throw new \RuntimeException('نوع سند الصرف غير معرف.');$voucherNo=$this->sequences->reserveVoucher((int)$c->company_id,'PAYMENT',(string)$c->expense_date);
        return DB::table('vouchers')->insertGetId(['company_id'=>$c->company_id,'branch_id'=>$s->branch_id,'voucher_type_id'=>$voucherTypeId,'voucher_number'=>$voucherNo,'voucher_date'=>$c->expense_date,'journal_entry_id'=>$journalId,'reference_type'=>'SHIPMENT_COST','reference_id'=>$c->id,'amount'=>$c->amount,'foreign_amount'=>$foreign,'payment_method'=>$c->payment_method,'financial_account_id'=>$faId,'cash_account_id'=>$glId,'currency_code'=>$currency,'exchange_rate'=>$rate,'notes'=>'تكلفة الشحنة '.$s->shipment_number,'created_by'=>$uid,'created_at'=>now(),'updated_at'=>now()]);
    }
}
