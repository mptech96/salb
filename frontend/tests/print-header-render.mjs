import React from "react";
import {renderToStaticMarkup} from "react-dom/server";
import * as jsxRuntime from "react/jsx-runtime";
import {createRequire} from "node:module";
import ts from "typescript";
import {componentLoader} from "./component-harness.mjs";
const require=createRequire(import.meta.url);
// Next's styled-jsx transform consumes these framework-only attributes; model that in standalone TS rendering.
const runtime={...jsxRuntime};
for(const key of ["jsx","jsxs"])runtime[key]=(type,props,id)=>{if(type==="style"){const clean={...props};delete clean.jsx;delete clean.global;return jsxRuntime[key](type,clean,id)}return jsxRuntime[key](type,props,id)};
export function renderHeader(source,props){
 const load=componentLoader({}, {"react/jsx-runtime":runtime}),compiledModule={exports:{}};
 const custom=name=>{if(name==="react/jsx-runtime")return runtime;if(name==="@/lib/print-branding")return load("lib/print-branding.ts");if(name.startsWith("@/components/"))return load(name.slice(2)+".tsx");return require(name)};
 new Function("require","module","exports",ts.transpileModule(source,{compilerOptions:{module:ts.ModuleKind.CommonJS,jsx:ts.JsxEmit.ReactJSX,esModuleInterop:true,target:ts.ScriptTarget.ES2020}}).outputText)(custom,compiledModule,compiledModule.exports);
 return renderToStaticMarkup(React.createElement(compiledModule.exports.default,props));
}
