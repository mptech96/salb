/** Loopback-only, in-memory fixture. Never imports DB, production config, credentials or app API clients. */
import {createServer} from 'node:http';
let rows={cars:[],drivers:[]},calls=[],failNext=false,refreshFail=false;const port=18157;
const user={id:900001,company_id:900001,branch_id:1,name:'مستخدم اختبار محلي',username:'fixture',company_name:'مؤسسة اختبار معزولة',branch_name:'فرع الاختبار',role:{role_code:'COMPANY_OWNER'},permissions:[]};
const meta=()=>({branches:[{id:1,branch_name:'فرع الاختبار'},{id:2,branch_name:'فرع آخر'}],suppliers:[{id:11,supplier_name:'مورد تجريبي'}],customers:[{id:12,customer_name:'عميل تجريبي'}],cars:rows.cars.filter(x=>x.is_active),drivers:rows.drivers.filter(x=>x.is_active),currencies:[{currency_code:'SAR',currency_name:'ريال'},{currency_code:'USD',currency_name:'دولار'}],base_currency:'SAR',scoped_branch_id:1,items:[]});
const mutationMode=process.env.SULB_PREINVOICE_FIXTURE==='1';
const fixtureShipments=mutationMode?[{id:41,branch_id:1,shipment_number:'LOCAL-EDIT-41',shipment_type:'PURCHASE',shipment_date:'2026-12-01',commercial_status:'DRAFT',currency_code:'SAR',exchange_rate:1,cost_allocation_method:'WEIGHT',notes:'مسودة محلية محفوظة'},{id:42,branch_id:1,shipment_number:'LOCAL-BILLED-42',shipment_type:'SALE',shipment_date:'2026-12-01',commercial_status:'DRAFT',currency_code:'SAR',exchange_rate:1,cost_allocation_method:'WEIGHT'}]:[];
const details=Object.fromEntries(fixtureShipments.map(shipment=>[shipment.id,{shipment,cards:[],items:[],costs:[],invoice_links:shipment.id===42?[{invoice_id:7}]:[],mutation_policy:{can_edit:shipment.id!==42,can_delete:shipment.id!==42,restricted_fields:[],reason:shipment.id===42?'الشحنة مرتبطة بفاتورة مسودة.':null}}]));
rows.shipments=fixtureShipments;
const server=createServer(async(req,res)=>{const origin=req.headers.origin;if(origin&&!['http://127.0.0.1:3107','http://localhost:3107'].includes(origin)){res.writeHead(403);res.end();return;}res.setHeader('Access-Control-Allow-Origin',origin||'http://127.0.0.1:3107');res.setHeader('Access-Control-Allow-Headers','Authorization,Content-Type,Accept');res.setHeader('Access-Control-Allow-Methods','GET,POST,PUT,DELETE,OPTIONS');res.setHeader('Content-Type','application/json');if(req.method==='OPTIONS'){res.writeHead(204);res.end();return;}
 const url=new URL(req.url,'http://127.0.0.1').pathname;const send=(status,data)=>{res.writeHead(status);res.end(JSON.stringify(data));};let raw='';for await(const chunk of req){raw+=chunk;if(raw.length>65536){send(413,{status:false});return;}}let body={};try{body=raw?JSON.parse(raw):{};}catch{send(400,{status:false});return;}
 if(url==='/__test/status'){send(200,{fixture:true,rows:Object.fromEntries(Object.entries(rows).map(([k,v])=>[k,v.length])),calls,production_connections:0});return;}
 if(url==='/__test/control'&&req.method==='POST'){failNext=body.failNext===true;refreshFail=body.refreshFail===true;send(200,{fixture:true});return;}
 calls.push([req.method,url]);if(url==='/api/login'&&req.method==='POST'){send(200,{status:true,token:body.username==='readonly'?'local-fixture-readonly':'local-fixture-only',user:{...user,role:{role_code:body.username==='readonly'?'VIEWER':'COMPANY_OWNER'},permissions:body.username==='readonly'?['shipments.view']:[]},subscription:{status:'ACTIVE'}});return;}
 if(url==='/api/me'){const ro=req.headers.authorization?.includes('readonly');send(200,{user:ro?{...user,role:{role_code:'VIEWER'},permissions:['shipments.view']}:user,subscription:{status:'ACTIVE'}});return;}
 if(mutationMode&&/^\/api\/shipments\/\d+$/.test(url)){
  const id=url.split('/').at(-1),d=details[id];if(!d){send(404,{status:false,message:'شحنة الاختبار غير موجودة'});return;}
  if(req.method==='GET'){send(200,{status:true,data:d});return;}
  if(id==='42'){send(422,{status:false,message:'شحنة الاختبار مرتبطة بفاتورة مسودة.'});return;}
  if(req.method==='PUT'){Object.assign(d.shipment,body,{commercial_status:'DRAFT'});send(200,{status:true,id:Number(id),message:'تم التصحيح في ذاكرة الاختبار فقط.'});return;}
  if(req.method==='DELETE'){rows.shipments=rows.shipments.filter(x=>String(x.id)!==id);delete details[id];send(200,{status:true,message:'تم الحذف في ذاكرة الاختبار فقط.'});return;}
 }
 if(req.method==='GET'&&url.endsWith('/meta')){if(url==='/api/shipments/meta'&&refreshFail){refreshFail=false;send(503,{status:false,message:'تعذر تحديث الخيارات في الاختبار'});return;}send(200,{status:true,data:meta()});return;}
 if(req.method==='GET'&&['/api/shipments','/api/cars','/api/drivers'].includes(url)){send(200,{status:true,data:rows[url.split('/').at(-1)]||[]});return;}
 if(req.method==='POST'&&['/api/cars','/api/drivers'].includes(url)){if(failNext||body.plate_number==='FAIL'||body.driver_name==='FAIL'){failNext=false;send(422,{status:false,message:'تعذر الحفظ التجريبي؛ بيانات الشحنة لم تتغير.'});return;}const kind=url.split('/').at(-1),id=100+rows[kind].length;rows[kind].push({id,...body});setTimeout(()=>send(201,{status:true,id,message:'تم الحفظ في ذاكرة الاختبار فقط.'}),700);return;}
 send(404,{status:false,message:'لا يوجد مسار وهمي مطابق؛ لا يتم الاتصال بأي خدمة خارجية.'});
});server.listen(port,'127.0.0.1',()=>console.log('ISOLATED_TRANSPORT_FIXTURE http://127.0.0.1:'+port+' production_connections=0'));
