import test,{afterEach} from "node:test";
import assert from "node:assert/strict";
import React,{act} from "react";
import {installDom,componentLoader} from "./component-harness.mjs";
installDom();const {createRoot}=await import("react-dom/client");
let root,host,calls,failUpdate;
const worker={id:1,employee_no:"E-1",worker_name:"عامل محلي",salary_type:"MONTHLY",salary_rate:"23.125",worker_status:"ACTIVE",job_title:"تشغيل",phone:null,notes:null};
const detail=()=>({worker:{...worker},loans:[],commissions:[],attendance:[],salary_lines:[],summary:{total_loans:0,total_commissions:0,total_net_salary:0}});
const api={get:async(url,config)=>{calls.push(["GET",url,config]);return {data:{data:url==="/workers"?[{...worker}]:detail()}};},put:async(url,payload)=>{calls.push(["PUT",url,payload]);if(failUpdate)throw {response:{data:{message:"رفض تحديث العامل"}}};return {data:{status:true}};},post:async(url,payload)=>{calls.push(["POST",url,payload]);return {data:{status:true}};}};
const Page=componentLoader(api)("app/workers/page.tsx").default;
afterEach(async()=>{if(root)await act(async()=>root.unmount());host?.remove();root=host=null;});
async function mount(){calls=[];failUpdate=false;host=document.createElement("div");document.body.append(host);root=createRoot(host);await act(async()=>root.render(React.createElement(Page)));}
const button=text=>[...host.querySelectorAll("button")].find(node=>node.textContent.trim()===text);
async function click(text){const node=button(text);assert.ok(node,text);await act(async()=>node.click());}
async function field(label,value){const node=[...host.querySelectorAll("label")].find(x=>x.textContent.includes(label))?.querySelector("input");assert.ok(node,label);await act(async()=>{Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,"value").set.call(node,value);node.dispatchEvent(new Event("input",{bubbles:true}));});}
test("worker detail reads do not write; existing salary editing preserves identity and numeric request",async()=>{
 await mount();assert.ok(host.textContent.includes("عامل محلي"));await click("فتح");assert.equal(calls.filter(x=>x[0]!=="GET").length,0);
 await field("الأجر","123.450");await click("حفظ البيانات");const writes=calls.filter(x=>x[0]==="PUT");assert.equal(writes.length,1);assert.equal(writes[0][1],"/workers/1");assert.equal(writes[0][2].salary_rate,123.45);assert.equal(writes[0][2].worker_name,"عامل محلي");
});
test("blank worker creation remains blocked without a request",async()=>{
 await mount();await click("+ عامل جديد");await click("حفظ البيانات");assert.equal(calls.filter(x=>x[0]!=="GET").length,0);assert.ok(host.textContent.includes("اكتب اسم العامل"));
});
test("update rejection preserves the open worker and exposes the actual API message",async()=>{
 await mount();await click("فتح");failUpdate=true;await click("حفظ البيانات");assert.ok(host.textContent.includes("رفض تحديث العامل"));assert.ok(host.querySelector('[role="dialog"][aria-label^="مركز العامل"]'));
});
