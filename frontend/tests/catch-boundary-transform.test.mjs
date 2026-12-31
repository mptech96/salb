import test from "node:test";
import assert from "node:assert/strict";
import {typeCatchBoundaries} from "../scripts/type-catch-boundaries.mjs";
test("display fields use an unknown error boundary while rethrow and diagnostics retain the original object",()=>{
 const out=typeCatchBoundaries('"use client"; try{run()}catch(error:any){console.error(error);notify(error?.response?.data?.message||error.message);throw error}');
 assert.ok(out.startsWith('"use client";'));assert.ok(out.includes('catch(error:unknown)'));assert.ok(out.includes('console.error(error)'));assert.ok(out.includes('throw error'));assert.ok(out.includes('caughtApiError0?.response'));assert.ok(out.includes('caughtApiError0.message'));
});
test("AST-scoped conversion preserves strings and nested same-name catch scopes",()=>{
 const out=typeCatchBoundaries('try{run()}catch(e:any){const text="e.response";try{retry()}catch(e:any){notify(e.message)}notify(e?.response)}');
 assert.ok(out.includes('"e.response"'));assert.ok(out.includes('caughtApiError0?.response'));assert.ok(out.includes('caughtApiError1.message'));
 assert.equal(out.match(/import \{apiFailure\}/g).length,1);
});
test("a catch used only for rethrow needs no runtime helper",()=>{
 const out=typeCatchBoundaries('try{run()}catch(e:any){throw e}');
 assert.equal(out,'try{run()}catch(e:unknown){throw e}');
});
