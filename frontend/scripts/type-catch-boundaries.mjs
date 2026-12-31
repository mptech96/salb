/** Reviewed migration of display-only error fields. Original thrown/logged errors stay intact. */
import fs from "node:fs";
import ts from "typescript";
export function typeCatchBoundaries(source,file="page.tsx"){
 const ast=ts.createSourceFile(file,source,ts.ScriptTarget.Latest,true,file.endsWith(".tsx")?ts.ScriptKind.TSX:ts.ScriptKind.TS),edits=[];let count=0,needsImport=false;
 function visit(node){
  if(ts.isCatchClause(node)&&node.variableDeclaration?.type?.kind===ts.SyntaxKind.AnyKeyword&&ts.isIdentifier(node.variableDeclaration.name)){
   const name=node.variableDeclaration.name.text,reads=[];
   function fields(child){if(ts.isCatchClause(child))return;if(ts.isPropertyAccessExpression(child)&&ts.isIdentifier(child.expression)&&child.expression.text===name&&["response","message"].includes(child.name.text))reads.push(child.expression);ts.forEachChild(child,fields);}
   ts.forEachChild(node.block,fields);
   edits.push([node.variableDeclaration.type.getStart(ast),node.variableDeclaration.type.end,"unknown"]);
   if(reads.length){let local="caughtApiError"+count;while(source.includes(local))local+="_";count++;needsImport=true;edits.push([node.block.getStart(ast)+1,node.block.getStart(ast)+1,`const ${local}=apiFailure(${name});`]);for(const read of reads)edits.push([read.getStart(ast),read.end,local]);}
  }
  ts.forEachChild(node,visit);
 }
 visit(ast);for(const[start,end,text]of edits.sort((a,b)=>b[0]-a[0]))source=source.slice(0,start)+text+source.slice(end);
 if(needsImport&&!/import\s*\{[^}]*\bapiFailure\b[^}]*\}\s*from\s*["']@\/lib\/api-failure["']/.test(source)){
  const prefix=source.match(/^["']use client["'];?/);const at=prefix?prefix[0].length:0;source=source.slice(0,at)+'\nimport {apiFailure} from "@/lib/api-failure";\n'+source.slice(at);
 }
 return source;
}
if(process.argv[1]&&new URL(import.meta.url).pathname.endsWith(process.argv[1].replaceAll("\\","/"))){for(const file of process.argv.slice(2)){const before=fs.readFileSync(file,"utf8"),after=typeCatchBoundaries(before,file);if(before!==after)fs.writeFileSync(file,after);}}
