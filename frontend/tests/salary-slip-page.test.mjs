import test,{afterEach} from "node:test";
import assert from "node:assert/strict";
import React,{act,useLayoutEffect} from "react";
import {installDom,componentLoader} from "./component-harness.mjs";
installDom();const {createRoot}=await import("react-dom/client");
let root,host,calls,params,holds,waiters,commits;
const payload=id=>({company:{company_name:"شركة محلية"},salary:{worker_name:"LOCAL-WORKER-"+id,salary_month:"2026-12-01",run_status:"DRAFT",payment_status:"UNPAID",payment_method:null,basic_amount:"100.125"},summary:{total_additions:0,total_deductions:0,net_salary:100.125}});
const api={get:async(url,config)=>{calls.push([url,config]);if(url==="/company-settings")return {data:{data:{}}};const id=url.split('/').at(-1);if(holds.has(id))return new Promise(resolve=>waiters.set(id,()=>resolve({data:{data:payload(id)}})));return {data:{data:payload(id)}};}};
const Page=componentLoader(api,{"next/navigation":{useParams:()=>params},"@/components/reports/PrintHeader":{__esModule:true,default:({title})=>React.createElement("h1",null,title)},"@/components/reports/PrintFooter":{__esModule:true,default:()=>null}})("app/payroll/[runId]/salary-slip/[workerId]/page.tsx").default;
function Frame(){useLayoutEffect(()=>{commits.push(host.textContent)});return React.createElement(Page);}
afterEach(async()=>{if(root)await act(async()=>root.unmount());host?.remove();root=host=null;});
async function mount(pending=[]){params={runId:"8",workerId:"1"};calls=[];holds=new Set(pending);waiters=new Map();commits=[];host=document.createElement("div");document.body.append(host);root=createRoot(host);await act(async()=>root.render(React.createElement(Frame)));}
test("salary-slip displays server-owned data and keeps the operation read-only",async()=>{
 await mount();assert.ok(host.textContent.includes("LOCAL-WORKER-1"));assert.deepEqual(calls.map(x=>x[0]).sort(),["/company-settings","/payroll/8/salary-slip/1"]);
});
test("late previous employee response cannot overwrite the currently requested employee",async()=>{
 await mount(["1"]);params={runId:"8",workerId:"2"};await act(async()=>root.render(React.createElement(Frame)));
 assert.ok(host.textContent.includes("LOCAL-WORKER-2"));await act(async()=>waiters.get("1")());
 assert.ok(host.textContent.includes("LOCAL-WORKER-2"));assert.equal(host.textContent.includes("LOCAL-WORKER-1"),false);
 assert.equal(calls.find(x=>x[0].endsWith("salary-slip/1"))[1].signal.aborted,true);
});
test("route change hides the previous employee in the first committed frame before the next request finishes",async()=>{
 await mount();assert.ok(host.textContent.includes("LOCAL-WORKER-1"));holds.add("2");commits=[];params={runId:"8",workerId:"2"};await act(async()=>root.render(React.createElement(Frame)));
 assert.ok(commits.length>0);assert.equal(commits[0].includes("LOCAL-WORKER-1"),false);
 await act(async()=>waiters.get("2")());assert.ok(host.textContent.includes("LOCAL-WORKER-2"));
});
