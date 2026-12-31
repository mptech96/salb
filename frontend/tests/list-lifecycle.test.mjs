import test,{afterEach} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import ts from 'typescript';
import React,{act} from 'react';
import {JSDOM} from 'jsdom';
const dom=new JSDOM('<!doctype html><html dir="rtl"><body></body></html>',{url:'http://localhost:3107'});
for(const key of ['window','document','HTMLElement','HTMLInputElement','HTMLSelectElement','Node','Event','MouseEvent'])Object.defineProperty(globalThis,key,{configurable:true,value:dom.window[key]});
globalThis.IS_REACT_ACT_ENVIRONMENT=true;
const {createRoot}=await import('react-dom/client');
function load(file){const url=new URL('../'+file,import.meta.url),mod={exports:{}};new Function('require','module','exports',ts.transpileModule(readFileSync(url,'utf8'),{compilerOptions:{module:ts.ModuleKind.CommonJS,jsx:ts.JsxEmit.ReactJSX,esModuleInterop:true,target:ts.ScriptTarget.ES2020}}).outputText)(createRequire(url),mod,mod.exports);return mod.exports;}
const {usePagedSearch}=load('components/sulb/ListUX.tsx');
const Search=load('components/sulb/SearchSelect.tsx').default;
let root,host,hook;
afterEach(async()=>{if(root)await act(()=>root.unmount());host?.remove();root=host=null;});
async function mount(element){host=document.createElement('div');document.body.append(host);root=createRoot(host);await act(()=>root.render(element));}
const rows=count=>Array.from({length:count},(_,id)=>({id,text:'row '+id}));
function Harness({data}){hook=usePagedSearch(data,row=>row.text);return React.createElement('output',null,JSON.stringify({page:hook.page,ids:hook.paged.map(x=>x.id),total:hook.total}));}
const output=()=>JSON.parse(host.querySelector('output').textContent);
async function click(element){await act(()=>element.click());}
async function query(input,value){await act(()=>{Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(input,value);input.dispatchEvent(new Event('input',{bubbles:true}));});}
test('paged search keeps user page, resets on filter and size changes and retains legacy clamp precedence',async()=>{
 const data=rows(60);await mount(React.createElement(Harness,{data}));
 assert.equal(output().page,1);assert.equal(output().ids.length,25);
 await act(()=>hook.setPage(3));assert.equal(output().ids[0],50);
 await act(()=>root.render(React.createElement(Harness,{data:rows(30)})));
 assert.equal(output().page,2);assert.deepEqual(output().ids,[25,26,27,28,29]);
 await act(()=>hook.setQuery('row 2'));assert.equal(output().page,1);
 await act(()=>hook.setPageSize(10));assert.equal(output().page,1);assert.equal(output().ids.length,10);
});
test('same-size row refresh preserves current page and a query with zero results remains page one',async()=>{
 await mount(React.createElement(Harness,{data:rows(60)}));await act(()=>hook.setPage(2));
 await act(()=>root.render(React.createElement(Harness,{data:rows(60)})));assert.equal(output().page,2);
 await act(()=>hook.setQuery('not found'));assert.equal(output().page,1);assert.deepEqual(output().ids,[]);
});
test('dropdown search and outside close reset paging without changing selection',async()=>{
 const calls=[],options=rows(65).map(row=>({value:row.id,label:row.text}));
 await mount(React.createElement(Search,{value:7,onChange:value=>calls.push(value),options,pageSize:10}));
 await click(host.querySelector('button'));await click([...host.querySelectorAll('button')].find(x=>x.textContent==='Next'));
 assert.ok(host.textContent.includes('2 / 7'));
 await query(host.querySelector('input'),'row 6');assert.ok(host.textContent.includes('row 60'));
 await act(()=>document.body.dispatchEvent(new MouseEvent('mousedown',{bubbles:true})));
 assert.equal(host.querySelector('input'),null);assert.deepEqual(calls,[]);
 await click(host.querySelector('button'));assert.equal(host.querySelector('input').value,'');assert.ok(host.textContent.includes('1 / 7'));
});
test('selecting option closes its own dropdown and emits string ID once; new options reset page',async()=>{
 const calls=[],options=rows(35).map(row=>({value:row.id,label:row.text}));
 await mount(React.createElement(Search,{value:'',onChange:value=>calls.push(value),options,pageSize:10}));
 await click(host.querySelector('button'));await click([...host.querySelectorAll('button')].find(x=>x.textContent==='Next'));
 await act(()=>root.render(React.createElement(Search,{value:'',onChange:value=>calls.push(value),options:options.slice(0,15),pageSize:10})));
 assert.ok(host.textContent.includes('1 / 2'));
 await click([...host.querySelectorAll('button')].find(x=>x.textContent==='row 3'));assert.deepEqual(calls,['3']);assert.equal(host.querySelector('input'),null);
});
