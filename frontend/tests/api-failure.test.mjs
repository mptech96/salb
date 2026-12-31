import test from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import ts from "typescript";
const mod={exports:{}};new Function("exports","module",ts.transpileModule(readFileSync(new URL("../lib/api-failure.ts",import.meta.url),"utf8"),{compilerOptions:{module:ts.ModuleKind.CommonJS}}).outputText)(mod.exports,mod);
const {apiFailure,validationErrors}=mod.exports;
test("valid API validation messages, HTTP status and normal Error messages remain available",()=>{
 const error={message:"request failed",response:{status:422,data:{message:"validation failed",errors:{email:["email invalid"]}}}};
 assert.deepEqual(apiFailure(error),error);
 assert.deepEqual(validationErrors(error),{email:["email invalid"]});
 assert.equal(apiFailure(new Error("offline")).message,"offline");
});
test("malformed failures use existing UI fallback instead of leaking token/header/config fields",()=>{
 for(const value of [null,undefined,3,"offline",[]])assert.equal(apiFailure(value).message,undefined);
 const result=apiFailure({response:{status:401,data:{message:{token:"private"},errors:[]},headers:{Authorization:"private"}},config:{password:"private"}});
 assert.equal(result.response.status,401);assert.equal(result.response.data.message,undefined);assert.equal(result.response.data.errors,undefined);
 assert.equal(JSON.stringify(result).includes("private"),false);
});
test("registration keeps valid field arrays and does not accept malformed field-message structures",()=>{
 assert.deepEqual(validationErrors({response:{data:{errors:{name:["required"],email:"invalid",password:[4],empty:[]}}}}),{name:["required"],empty:[]});
});
