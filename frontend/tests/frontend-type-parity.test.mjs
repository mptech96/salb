import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import ts from 'typescript';
const baseline=JSON.parse(readFileSync(new URL('./fixtures/frontend-type-parity.json',import.meta.url),'utf8'));
for(const [file,expected] of Object.entries(baseline.files))test(`${file}: runtime JavaScript remains identical to ${baseline.baseline.slice(0,7)}`,()=>{
 const source=readFileSync(new URL('../'+file,import.meta.url),'utf8');
 const code=ts.transpileModule(source,{compilerOptions:{module:ts.ModuleKind.CommonJS,jsx:ts.JsxEmit.ReactJSX,target:ts.ScriptTarget.ES2020}}).outputText;
 const parsed=ts.createSourceFile('compiled.js',code,ts.ScriptTarget.ES2020,true,ts.ScriptKind.JS);
 const transformed=ts.transform(parsed,[context=>{const visit=node=>ts.isParenthesizedExpression(node)?ts.visitNode(node.expression,visit):ts.visitEachChild(node,visit,context);return source=>ts.visitNode(source,visit);}]);
 const normalized=ts.createPrinter({removeComments:true,newLine:ts.NewLineKind.LineFeed}).printFile(transformed.transformed[0]);transformed.dispose();
 assert.equal(createHash('sha256').update(normalized).digest('hex'),expected);
});
