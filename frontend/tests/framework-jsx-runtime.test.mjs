import test from "node:test";
import assert from "node:assert/strict";
import {frameworkJsxRuntime} from "./framework-jsx-runtime.mjs";
test("standalone renderer consumes styled-jsx markers without changing style text or mutating source props",()=>{
 const props=Object.freeze({jsx:true,global:true,id:"local-style",children:"body { color: black }"});
 const result=frameworkJsxRuntime.jsx("style",props);
 assert.deepEqual(result.props,{id:"local-style",children:"body { color: black }"});assert.equal(props.jsx,true);assert.equal(props.global,true);
});
test("framework adapter does not filter arbitrary element props or conceal normal React diagnostics",()=>{
 const result=frameworkJsxRuntime.jsx("div",{jsx:true,"data-value":"keep"});assert.equal(result.props.jsx,true);assert.equal(result.props["data-value"],"keep");
});
