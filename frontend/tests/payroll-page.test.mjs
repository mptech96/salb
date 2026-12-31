import test,{afterEach} from "node:test";
import assert from "node:assert/strict";
import React,{act} from "react";
import {installDom,componentLoader} from "./component-harness.mjs";
installDom();window.scrollTo=()=>{};const {createRoot}=await import("react-dom/client");
let root,host,calls,run;
const accounts=[{id:31,branch_id:7,account_type:"CASH",account_name:"صندوق محلي",account_code:"C31",is_active:1,gl_account_id:71},{id:32,branch_id:7,account_type:"BANK",account_name:"بنك محلي",account_code:"B32",is_active:1,gl_account_id:72},{id:99,branch_id:8,account_type:"BANK",account_name:"فرع آخر",is_active:1},{id:44,branch_id:7,account_type:"CASH",account_name:"غير نشط",is_active:0}];
const api={get:async(url)=>{calls.push(["GET",url]);if(url==="/payroll")return {data:{data:[{...run}]}};if(url==="/payroll/meta")return {data:{data:{branches:[{id:7,branch_name:"فرع محلي"}],financial_accounts:accounts,base_currency:"SAR"}}};if(url==="/payroll/8")return {data:{run:{...run},lines:[]}};if(url==="/payroll/account-options")return {data:{status:true,data:{data:accounts.filter(x=>x.branch_id===7&&x.is_active===1),last_page:1}}};if(url.startsWith("/payroll/account-options/"))return {data:{status:true,data:accounts.find(x=>String(x.id)===url.split('/').at(-1))}};throw Error("unexpected GET "+url);},post:async(url,payload)=>{calls.push(["POST",url,payload]);if(url.endsWith("/approve"))run.status="APPROVED";if(url.endsWith("/pay"))run.status="PAID";return {data:{data:{paid_amount:"100.000",journal_entry_id:55}}};}};
const Page=componentLoader(api)("app/payroll/page.tsx").default;
afterEach(async()=>{if(root)await act(async()=>root.unmount());host?.remove();root=host=null;});
async function mount(status="DRAFT"){calls=[];localStorage.clear();sessionStorage.clear();run={id:8,company_id:3,branch_id:7,salary_month:"2026-12-01",run_number:"PAY-8",status,total_amount:"100.000",paid_amount:"0.000"};host=document.createElement("div");document.body.append(host);root=createRoot(host);await act(async()=>root.render(React.createElement(Page)));}
async function click(text){const node=[...host.querySelectorAll("button")].find(x=>x.textContent.trim()===text);assert.ok(node,text);await act(async()=>node.click());}
test("payroll initial read and detail inspection do not create financial requests",async()=>{
 await mount();assert.ok(host.textContent.includes("PAY-8"));await click("التفاصيل");assert.ok(calls.some(x=>x[1]==="/payroll/8"));assert.equal(calls.filter(x=>x[0]==="POST").length,0);
});
test("approval stays behind explicit confirmation and targets the existing run ID once",async()=>{
 await mount();await click("اعتماد");assert.equal(calls.filter(x=>x[0]==="POST").length,0);await click("اعتماد وإنشاء القيد");assert.deepEqual(calls.filter(x=>x[0]==="POST").map(x=>x[1]),["/payroll/8/approve"]);
});
test("payment confirmation preserves selected operational bank ID and excludes foreign/inactive defaults",async()=>{
 await mount("APPROVED");await click("صرف");const select=[...host.querySelectorAll("select")].find(x=>[...x.options].some(o=>o.value==="BANK"));assert.ok(select);
 await act(async()=>{Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype,"value").set.call(select,"BANK");select.dispatchEvent(new Event("change",{bubbles:true}));});
 await click("متابعة الصرف");assert.equal(calls.filter(x=>x[0]==="POST").length,0);await click("صرف الرواتب");
 const writes=calls.filter(x=>x[0]==="POST");assert.equal(writes.length,1);assert.equal(writes[0][1],"/payroll/8/pay");assert.deepEqual(writes[0][2],{payment_method:"BANK",financial_account_id:32});
});
