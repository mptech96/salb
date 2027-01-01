<?php
namespace Tests\Feature\Shipments;
use App\Http\Middleware\EnsureRoutePermission;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
final class ShipmentCommercialPermissionTest extends \Tests\TestCase
{
    private function request(string $method,string $uri,array $permissions):Request{$request=Request::create('/api/'.str_replace('{id}','1',$uri),$method);$route=new Route([$method],'api/'.$uri,fn()=>response('',204));$request->setRouteResolver(fn()=>$route);$request->attributes->add(['actual_role_code'=>'EMPLOYEE','effective_role_code'=>'EMPLOYEE','permission_codes'=>$permissions]);return $request;}
    public function test_cost_edit_permission_never_grants_claim_approval_or_settlement():void
    {
        foreach(['approve-claim','settle-claim','approve-operating']as$action){$request=$this->request('POST','shipment-costs/{id}/'.$action,['shipments.cost']);$response=app(EnsureRoutePermission::class)->handle($request,fn()=>response('',204));self::assertSame(403,$response->getStatusCode());self::assertSame('journals.post',json_decode($response->getContent(),true)['required_permission']);}
    }
    public function test_card_delete_reuses_the_existing_delete_permission_and_view_alone_is_rejected():void
    {
        foreach([[['shipments.view'],403],[['shipments.delete'],204]]as[$permissions,$status]){$request=$this->request('DELETE','weighbridge/cards/{id}',$permissions);$response=app(EnsureRoutePermission::class)->handle($request,fn()=>response('',204));self::assertSame($status,$response->getStatusCode());}
    }
}
