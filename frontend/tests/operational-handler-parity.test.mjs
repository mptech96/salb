import test from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import {createHash} from "node:crypto";
import ts from "typescript";
const fixture=JSON.parse(readFileSync(new URL("./fixtures/operational-handler-parity.json",import.meta.url),"utf8"));
/** Error-display boundaries have their own tests; these snapshots pin mutation inputs and validation/success/finally paths. */
export function handlerHash(source,name){
 const code=ts.transpileModule(source,{compilerOptions:{module:ts.ModuleKind.CommonJS,jsx:ts.JsxEmit.ReactJSX,target:ts.ScriptTarget.ES2020}}).outputText;
 const root=ts.createSourceFile("compiled.js",code,ts.ScriptTarget.ES2020,true,ts.ScriptKind.JS);let handler;
 const find=node=>{if(ts.isFunctionDeclaration(node)&&node.name?.text===name)handler=node;ts.forEachChild(node,find);};find(root);assert.ok(handler,"handler "+name);
 const transformed=ts.transform(handler,[context=>{const visit=node=>{if(ts.isCatchClause(node))return undefined;if(ts.isParenthesizedExpression(node))return ts.visitNode(node.expression,visit);return ts.visitEachChild(node,visit,context);};return node=>ts.visitNode(node,visit);}]);
 const normalized=ts.createPrinter({removeComments:true,newLine:ts.NewLineKind.LineFeed}).printNode(ts.EmitHint.Unspecified,transformed.transformed[0],root);transformed.dispose();
 return createHash("sha256").update(normalized).digest("hex");
}
for(const [file,handlers]of Object.entries(fixture.files))for(const [name,expected]of Object.entries(handlers))test(`${file}/${name}: validation and success paths match published ${fixture.baseline.slice(0,7)}`,()=>{
 assert.equal(handlerHash(readFileSync(new URL("../"+file,import.meta.url),"utf8"),name),expected);
});
