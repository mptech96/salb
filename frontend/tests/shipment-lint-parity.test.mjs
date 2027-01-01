import test from 'node:test';
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFileSync} from 'node:fs';
import ts from 'typescript';
// Immutable runtime-handler fingerprints from the approved pre-lint commit, not financial data.
const baseline=JSON.parse(readFileSync(new URL('./fixtures/shipment-lint-baseline.json',import.meta.url),'utf8'));
const source=readFileSync(new URL('../app/shipments/page.tsx',import.meta.url),'utf8');
const js=ts.transpileModule(source,{compilerOptions:{module:ts.ModuleKind.CommonJS,jsx:ts.JsxEmit.ReactJSX,target:ts.ScriptTarget.ES2020}}).outputText.replace(/catch \(error\) \{\s*const e = error;\s*/g,'catch (e) {');
const file=ts.createSourceFile('p.js',js,ts.ScriptTarget.Latest,true,ts.ScriptKind.JS),printer=ts.createPrinter({removeComments:true}),functions=new Map();
function visit(node){if(ts.isFunctionDeclaration(node)&&node.name)functions.set(node.name.text,printer.printNode(ts.EmitHint.Unspecified,node,file));ts.forEachChild(node,visit);}visit(file);
// Header editing and save submission now intentionally implement pre-invoice mutation policy;
// their full legacy payload and new header-only contracts are covered by DOM tests.
// Cost editing/FX intentionally changed in eebcfd5; original/base, edit and currency-mode
// behavior are asserted in shipment-invoice-currency.test.mjs rather than old handler hashes.
for(const[name,sha]of Object.entries(baseline.emitted_handler_sha256).filter(([name])=>!["editCurrent","saveShipment","startCost","saveCost"].includes(name)))test(`${name}: emitted business handler is identical to approved source after type erasure`,()=>{assert.ok(functions.has(name));assert.equal(createHash('sha256').update(functions.get(name)).digest('hex'),sha);});
