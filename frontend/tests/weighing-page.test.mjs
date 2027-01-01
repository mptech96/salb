import test,{afterEach} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync,existsSync} from 'node:fs';
import {createRequire} from 'node:module';
import path from 'node:path';
import ts from 'typescript';
import React,{act} from 'react';
import {JSDOM} from 'jsdom';
const base=path.resolve(import.meta.dirname,'..');
const dom=new JSDOM('<!doctype html><html dir="rtl"><body></body></html>',{url:'http://localhost:3107'});
for(const key of ['window','document','HTMLElement','HTMLInputElement','HTMLTextAreaElement','HTMLSelectElement','Node','Event','MouseEvent'])Object.defineProperty(globalThis,key,{configurable:true,value:dom.window[key]});
globalThis.IS_REACT_ACT_ENVIRONMENT=true;
const {createRoot}=await import('react-dom/client');
let root,host,calls,failClose,detail,failDelete=false,deleted=false;let session={user:{role:{role_code:'COMPANY_OWNER'}},permissions:[]};
const card=()=>({id:1,branch_id:1,flow_type:'PURCHASE_INBOUND',transport_mode:'VEHICLE',status:'OPEN',card_number:'WB-1',item_id:1,item_name:'حديد',item_code:'IRON',plate_number:'TEST',loaded_weight_kg:'100.000',empty_weight_kg:'20.000',net_weight_kg:'80.000',shipment_id:null});
const shipments=[{id:41,branch_id:1,shipment_type:'PURCHASE',shipment_number:'BUY-41',branch_name:'فرع 1',supplier_name:'مورد محلي'},{id:42,branch_id:1,shipment_type:'SALE',shipment_number:'SALE-42',branch_name:'فرع 1'},{id:43,branch_id:2,shipment_type:'PURCHASE',shipment_number:'OTHER-43',branch_name:'فرع 2'}];
const api={delete:async(url)=>{calls.push(['DELETE',url]);if(failDelete)throw {response:{data:{message:'الكرت مرتبط بفاتورة'}}};deleted=true;return {data:{status:true}};},get:async(url,config)=>{calls.push(['GET',url,config]);let data;if(url==='/weighbridge/cards')data=deleted?[]:[detail.card];else if(url==='/weighbridge/cards/1')data=structuredClone(detail);else if(url==='/weighbridge/available-shipments')data=shipments;else if(url==='/cars')data=[{id:7,plate_number:'TEST',car_number:'7'}];else if(url==='/drivers')data=[];else if(url==='/weighbridge/meta')data={branches:[{id:1,branch_name:'فرع 1'}],items:[{id:1,item_code:'IRON',item_name:'حديد',can_sell:1,can_purchase:1,track_inventory:1}],transport_modes:[{code:'VEHICLE',name:'سيارة مسجلة'}]};else throw Error('unexpected GET '+url);return {data:{status:true,data}};},post:async(url,payload)=>{calls.push(['POST',url,payload]);if(url.endsWith('/close')&&failClose)throw {response:{data:{message:'رفض الخادم إغلاق الكرت'}}};if(url.endsWith('/link-shipment'))detail.card.shipment_id=payload.shipment_id;return {data:{status:true,data:structuredClone(detail)}};}};
const cache=new Map();
function load(file){file=path.resolve(file);if(file===path.join(base,'app/api.ts'))return {__esModule:true,default:api};if(cache.has(file))return cache.get(file).exports;const mod={exports:{}};cache.set(file,mod);const require=createRequire(file);const custom=name=>{if(name==='@/lib/session')return {readSession:()=>session};if(name==='next/link')return {__esModule:true,default:({children,href,...props})=>React.createElement('a',{href,...props},children)};if(name.startsWith('@/')||name.startsWith('.')){const raw=name.startsWith('@/')?path.join(base,name.slice(2)):path.resolve(path.dirname(file),name);const found=[raw,raw+'.ts',raw+'.tsx'].find(x=>existsSync(x)&&/\.tsx?$/.test(x));if(found)return load(found);}return require(name);};new Function('require','module','exports',ts.transpileModule(readFileSync(file,'utf8'),{compilerOptions:{module:ts.ModuleKind.CommonJS,jsx:ts.JsxEmit.ReactJSX,esModuleInterop:true,target:ts.ScriptTarget.ES2020}}).outputText)(custom,mod,mod.exports);return mod.exports;}
const Page=load(path.join(base,'app/weighing/page.tsx')).default;
afterEach(async()=>{if(root)await act(async()=>root.unmount());host?.remove();root=host=null;});
async function mount({readonly=false,failure=false}={}){session={user:{role:{role_code:readonly?'EMPLOYEE':'COMPANY_OWNER'}},permissions:[]};deleted=false;failDelete=failure;calls=[];failClose=false;detail={card:card(),events:[{id:11,event_type:'LOADED',weight_kg:'100.000',created_by_name:'fixture'}]};host=document.createElement('div');document.body.append(host);root=createRoot(host);await act(async()=>root.render(React.createElement(Page)));}
const button=text=>[...host.querySelectorAll('button')].find(x=>x.textContent.trim()===text);
async function click(text){const node=button(text);assert.ok(node,'button '+text);await act(async()=>node.click());}
async function input(node,value){await act(async()=>{Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(node,value);node.dispatchEvent(new Event('input',{bubbles:true}));});}
test('actual weighing page loads the five documented collections and opens its card without mutations',async()=>{
 await mount();assert.ok(host.textContent.includes('WB-1'));assert.ok(host.textContent.includes('80'));
 await click('فتح');assert.ok(host.textContent.includes('حديد'));assert.ok(host.textContent.includes('fixture'));
 assert.equal(calls.filter(x=>x[0]!=='GET').length,0);
});
test('actual reading editor retains card ID, kilogram amount and target in the existing request contract',async()=>{
 await mount();await click('فتح');const number=host.querySelector('input[type="number"]');assert.ok(number);await input(number,'110.125');await click('تسجيل الوزنة');
 const writes=calls.filter(x=>x[0]==='POST');assert.equal(writes.length,1);assert.equal(writes[0][1],'/weighbridge/cards/1/weights');
 assert.equal(writes[0][2].weight_kg,110.125);assert.equal(writes[0][2].effective_weight_type,'LOADED');assert.equal(writes[0][2].event_type,'LOADED');
 assert.equal(writes[0][2].ticket_number,'');assert.equal(writes[0][2].notes,'');
});
test('link picker keeps branch and shipment type filtering; no foreign branch/type is forced',async()=>{
 await mount();await click('فتح');await click('ربط بشحنة');
 const selected=[...host.querySelectorAll('button')].find(x=>x.textContent.includes('BUY-41'));assert.ok(selected);await act(async()=>selected.click());
 assert.equal(host.textContent.includes('SALE-42'),false);assert.equal(host.textContent.includes('OTHER-43'),false);
 await click('ربط بالشحنة');const writes=calls.filter(x=>x[0]==='POST');assert.deepEqual(writes.map(x=>x.slice(1)),[['/weighbridge/cards/1/link-shipment',{shipment_id:41}]]);
});
test('server rejection remains visible and does not close or replace the current card',async()=>{
 await mount();await click('فتح');failClose=true;await click('إغلاق واعتماد الوزن النهائي');
 assert.ok(host.textContent.includes('رفض الخادم إغلاق الكرت'));assert.ok(host.textContent.includes('WB-1'));
 assert.equal(calls.filter(x=>x[0]==='POST').length,1);assert.equal(detail.card.status,'OPEN');
});

test('card deletion requires confirmation, cancel preserves the card, and repeated confirm sends one DELETE',async()=>{await mount();await click('فتح');await click('حذف كرت الميزان');assert.ok(host.textContent.includes('WB-1'));await click('إلغاء');assert.equal(calls.filter(row=>row[0]==='DELETE').length,0);await click('حذف كرت الميزان');const confirm=button('تأكيد');await act(async()=>{confirm.click();confirm.click()});assert.equal(calls.filter(row=>row[0]==='DELETE').length,1);assert.equal(calls.find(row=>row[0]==='DELETE')[1],'/weighbridge/cards/1');assert.ok(host.textContent.includes('تم حذف الكرت'));});
test('financial rejection retains the card and read-only users have no delete action',async()=>{await mount({failure:true});await click('فتح');await click('حذف كرت الميزان');await click('تأكيد');assert.ok(host.textContent.includes('الكرت مرتبط بفاتورة'));assert.ok(host.textContent.includes('WB-1'));await act(async()=>root.unmount());host.remove();root=host=null;await mount({readonly:true});await click('فتح');assert.equal(button('حذف كرت الميزان'),undefined);assert.equal(calls.filter(row=>row[0]==='DELETE').length,0);});
