<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Accounting\AccountingContext;
use App\Services\ShipmentCostService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShipmentCostController extends Controller
{
    public function types(Request $r,AccountingContext $c){$cid=$c->companyId($r);return response()->json(['status'=>true,'data'=>DB::table('expense_types')->where('is_active',1)->where(fn($q)=>$q->where('company_id',$cid)->orWhereNull('company_id'))->whereIn('usage_type',['SHIPMENT','BOTH','GENERAL'])->orderBy('type_name')->get()]);}
    public function index(Request $r,int $shipmentId,ShipmentCostService $s,AccountingContext $c){try{return response()->json(['status'=>true,'data'=>$s->summary($c->companyId($r),$c->branchFilter($r),$shipmentId)]);}catch(\Throwable $e){return response()->json(['status'=>false,'message'=>\App\Support\ApiExceptionMessage::for($e)],404);}}
    public function store(Request $r,ShipmentCostService $s,AccountingContext $c)
    {
        $v=$this->validateCost($r);$sh=DB::table('shipments')->where('company_id',$c->companyId($r))->where('id',(int)$v['shipment_id'])->first();if(!$sh)return response()->json(['status'=>false,'message'=>'الشحنة غير موجودة.'],404);$bf=$c->branchFilter($r);if($bf!==null&&(int)$sh->branch_id!==$bf)return response()->json(['status'=>false,'message'=>'الشحنة خارج نطاق الفرع.'],403);
        try{$id=$s->storeDraft([...$v,'company_id'=>$c->companyId($r),'branch_id'=>(int)$sh->branch_id,'created_by'=>$c->userId($r)]);return response()->json(['status'=>true,'message'=>'تم حفظ تكلفة الشحنة كمسودة. ستُثبت محاسبيًا عند ترحيل فاتورة الشراء.','id'=>$id,'data'=>$s->summary($c->companyId($r),$c->branchFilter($r),(int)$v['shipment_id'])],201);}catch(\Throwable $e){return response()->json(['status'=>false,'message'=>\App\Support\ApiExceptionMessage::for($e)],422);}
    }
    public function update(Request $r,int $id,ShipmentCostService $s,AccountingContext $c){$v=$this->validateCost($r,false);try{$s->updateDraft($c->companyId($r),$id,$v,$c->branchFilter($r));return response()->json(['status'=>true,'message'=>'تم تحديث تكلفة الشحنة المسودة.']);}catch(\Throwable $e){return response()->json(['status'=>false,'message'=>\App\Support\ApiExceptionMessage::for($e)],422);}}
    public function destroy(Request $r,int $id,ShipmentCostService $s,AccountingContext $c){try{$s->deleteDraft($c->companyId($r),$id,$c->branchFilter($r));return response()->json(['status'=>true,'message'=>'تم حذف تكلفة الشحنة المسودة.']);}catch(\Throwable $e){return response()->json(['status'=>false,'message'=>\App\Support\ApiExceptionMessage::for($e)],422);}}

    public function approveOperating(Request $r,int $id,ShipmentCostService $service,AccountingContext $context){$data=$r->validate(['reference'=>'required|string|max:100','reason'=>'required|string|min:10|max:1000']);try{$result=$service->approveOperating($context->companyId($r),$id,$context->userId($r),$data,$context->branchFilter($r));return response()->json(['status'=>true,'data'=>$result,'message'=>'اعتمدت التكلفة بقيدها الفعلي دون تحميل تلقائي على العميل.']);}catch(\Throwable $e){return response()->json(['status'=>false,'message'=>\App\Support\ApiExceptionMessage::for($e)],422);}}
    public function approveClaim(Request $r,int $id,\App\Services\ShipmentCostClaimService $service,AccountingContext $context){$data=$r->validate(['reference'=>'required|string|max:100','reason'=>'required|string|min:10|max:1000']);try{$journal=$service->approve($context->companyId($r),$id,$context->userId($r),$data,$context->branchFilter($r));return response()->json(['status'=>true,'journal_entry_id'=>$journal,'message'=>'اعتمدت المطالبة بقيدها الفعلي دون إنشاء فاتورة أو خصم تلقائي.']);}catch(\Throwable $e){return response()->json(['status'=>false,'message'=>\App\Support\ApiExceptionMessage::for($e)],422);}}
    public function settleClaim(Request $r,int $id,\App\Services\ShipmentCostClaimService $service,AccountingContext $context){$data=$r->validate(['reference'=>'required|string|max:100','reason'=>'required|string|min:10|max:1000','entry_date'=>'required|date']);try{$journal=$service->settleSupplier($context->companyId($r),$id,$context->userId($r),$data,$context->branchFilter($r));return response()->json(['status'=>true,'journal_entry_id'=>$journal,'message'=>'اعتمدت التسوية المستقلة دون تعديل الفاتورة المرحلة.']);}catch(\Throwable $e){return response()->json(['status'=>false,'message'=>\App\Support\ApiExceptionMessage::for($e)],422);}}

    private function validateCost(Request $r,bool $shipmentRequired=true):array{
        $r->merge(\App\Services\ShipmentCostPayee::normalize($r->all()));
        $amountRule=$r->input('currency_change_mode')==='PRESERVE_BASE'&&!$shipmentRequired?'nullable':'nullable|required_without:original_amount';
        $originalRule=$r->input('currency_change_mode')==='PRESERVE_BASE'&&!$shipmentRequired?'nullable':'nullable|required_without:amount';
        return $r->validate([
        'financial_treatment'=>'sometimes|in:COMPANY,RECOVERABLE,PAYABLE','payer_type'=>'nullable|in:COMPANY,SUPPLIER,CUSTOMER','payer_id'=>'nullable|integer|min:1','claim_party_type'=>'nullable|in:SUPPLIER,CUSTOMER','claim_party_id'=>'nullable|integer|min:1','claim_account_id'=>'nullable|integer|min:1','billing_treatment'=>'sometimes|in:INTERNAL,INCLUDED,INVOICE,CLAIM','billing_item_id'=>'nullable|integer|min:1','billing_tax_code_id'=>'nullable|integer|min:1','shipment_id'=>[$shipmentRequired?'required':'sometimes','integer'],'expense_type_id'=>'required|integer','expense_date'=>'required|date','amount'=>$amountRule.'|numeric|gt:0','original_amount'=>$originalRule.'|numeric|gt:0','currency_change_mode'=>'nullable|in:REENTER,PRESERVE_BASE','base_amount'=>'prohibited','currency_code'=>'nullable|string|max:10','exchange_rate'=>'nullable|numeric|gt:0','payment_status'=>'required|in:PAID,UNPAID','payment_method'=>'nullable|string|max:50','financial_account_id'=>'nullable|integer','capitalizable'=>'nullable|boolean','payee_type'=>'nullable|in:SUPPLIER,CUSTOMER,DRIVER,WORKER,CARRIER,OTHER','payee_id'=>'nullable|integer|min:1','beneficiary_name'=>'nullable|string|max:255','notes'=>'nullable|string|max:2000']);}
}
