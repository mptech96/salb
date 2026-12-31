import test from "node:test";
import assert from "node:assert/strict";
import {createHash} from "node:crypto";
import {readFileSync} from "node:fs";
import {renderHeader} from "./print-header-render.mjs";
const fixture=JSON.parse(readFileSync(new URL("./fixtures/print-header-parity.json",import.meta.url),"utf8"));
const current=readFileSync(new URL("../components/reports/PrintHeader.tsx",import.meta.url),"utf8");
for(const [index,row]of fixture.cases.entries())test(`print header ${index}: published rendering retained for nullable/localized/family options`,()=>{
 assert.equal(createHash("sha256").update(renderHeader(current,row.props)).digest("hex"),row.sha256);
});
