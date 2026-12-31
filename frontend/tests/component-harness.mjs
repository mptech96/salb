import {readFileSync,existsSync} from 'node:fs';
import {createRequire} from 'node:module';
import path from 'node:path';
import ts from 'typescript';
import React from 'react';
import {frameworkJsxRuntime} from './framework-jsx-runtime.mjs';
import {JSDOM} from 'jsdom';
const base=path.resolve(import.meta.dirname,'..');
export function installDom(){
 const dom=new JSDOM('<!doctype html><html dir="rtl"><body></body></html>',{url:'http://localhost:3107'});
 for(const key of ['window','document','HTMLElement','HTMLInputElement','HTMLTextAreaElement','HTMLSelectElement','HTMLDialogElement','Node','Event','MouseEvent','KeyboardEvent','localStorage','sessionStorage'])Object.defineProperty(globalThis,key,{configurable:true,value:dom.window[key]});
 globalThis.IS_REACT_ACT_ENVIRONMENT=true;return dom;
}
export function componentLoader(api,overrides={}){
 const cache=new Map();
 function load(file){file=path.resolve(base,file);if(file===path.join(base,'app/api.ts'))return {__esModule:true,default:api};if(cache.has(file))return cache.get(file).exports;
 const compiledModule={exports:{}};cache.set(file,compiledModule);const require=createRequire(file);
 const custom=name=>{if(name in overrides)return overrides[name];if(name==='react/jsx-runtime')return frameworkJsxRuntime;if(name==='next/link')return {__esModule:true,default:({children,href,...props})=>React.createElement('a',{href,...props},children)};
 if(name.startsWith('@/')||name.startsWith('.')){const raw=name.startsWith('@/')?path.join(base,name.slice(2)):path.resolve(path.dirname(file),name);const found=[raw,raw+'.ts',raw+'.tsx',raw+'/index.ts',raw+'/index.tsx'].find(x=>existsSync(x)&&/\.tsx?$/.test(x));if(found)return load(found);}return require(name);};
 new Function('require','module','exports',ts.transpileModule(readFileSync(file,'utf8'),{compilerOptions:{module:ts.ModuleKind.CommonJS,jsx:ts.JsxEmit.ReactJSX,esModuleInterop:true,target:ts.ScriptTarget.ES2020}}).outputText)(custom,compiledModule,compiledModule.exports);return compiledModule.exports;
 }return load;
}
