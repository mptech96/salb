import { ESLint } from "eslint";
import { execFileSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
const revision=process.argv[2];
const eslint=new ESLint();
let results;
if(revision){
 const files=execFileSync("git",["-C","..","ls-tree","--full-tree","-r","--name-only",revision,"--","frontend"],{encoding:"utf8"}).trim().split("\n").filter(file=>/\.(?:[cm]?[jt]sx?)$/.test(file)&&!file.endsWith("next-env.d.ts"));
 results=[];
 for(const file of files){const relative=file.slice("frontend/".length);if(await eslint.isPathIgnored(relative))continue;const content=execFileSync("git",["show",`${revision}:${file}`],{encoding:"utf8"});results.push(...await eslint.lintText(content,{filePath:relative}));}
}else results=await eslint.lintFiles(["."]);
const risk=(file,rule)=>({priority:/hooks/.test(rule)?"lifecycle":/(sales|purchases|invoice|account|journal|voucher|opening|inventory|shipment|weighbridge)/.test(file)?"financial-operational":/(login|session|permission|subscription)/.test(file)?"identity-access":"general",repairRisk:/hooks|immutability/.test(rule)?"requires lifecycle acceptance":/any|function-type/.test(rule)?"requires API and value-contract review":"review emitted runtime parity"});
const files=results.map(result=>({file:path.relative(process.cwd(),result.filePath).replaceAll("\\","/"),errors:result.errorCount,warnings:result.warningCount,messages:result.messages.map(({ruleId,severity,line,column,message})=>({ruleId,severity,line,column,message,...risk(result.filePath,ruleId||"")}))}));
const summary={revision:revision||"working-tree",generatedOutputExcluded:[".next/**",".next-qa-uom/**","out/**","build/**","next-env.d.ts"],errors:files.reduce((n,f)=>n+f.errors,0),warnings:files.reduce((n,f)=>n+f.warnings,0),byRule:{},files};
for(const f of files)for(const m of f.messages){const r=summary.byRule[m.ruleId]??={errors:0,warnings:0};r[m.severity===2?"errors":"warnings"]++;}
fs.writeFileSync(`docs/frontend-eslint-${revision?"baseline":"current"}.json`,JSON.stringify(summary,null,2)+"\n");
console.log(JSON.stringify({revision:summary.revision,errors:summary.errors,warnings:summary.warnings,byRule:summary.byRule}));

