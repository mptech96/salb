"use client";
import type {OpeningLookupRow} from "@/lib/opening-page-types";
import type {UiId} from "@/lib/shipment-page-types";
import { useEffect, useState } from "react";
import api from "@/app/api";
import AccountSearchSelect from "@/components/finance/AccountSearchSelect";

type Props = { title: string; type: string; value: string; branch?: string; options:ReadonlyArray<ReadonlyArray<UiId|undefined>>; onChange: (value: string, row?:OpeningLookupRow) => void; empty?: string };
export default function OpeningLookup(props: Props) {
  if (props.type === "accounts" || props.type === "financial_accounts") return <AccountSearchSelect endpoint={props.type === "accounts" ? "/opening-balances/gl-options" : "/opening-balances/account-options"} label={props.title} value={props.value} branch={props.branch} onChange={props.onChange} />;
  return <LegacyOpeningLookup {...props} />;
}
function LegacyOpeningLookup({title,type,value,branch,options,onChange,empty="اختر"}:Props) {
  const [search,setSearch]=useState("");
  const [rows,setRows]=useState<OpeningLookupRow[]|null>(null);
  const [error,setError]=useState("");
  const [loading,setLoading]=useState(false);
  useEffect(()=>{
    let active=true;
    const timer=setTimeout(async()=>{
      if(!type){setRows([]);return;}
      setLoading(true);setError("");
      try { const response=await api.get("/opening-balances/lookup",{params:{type,search,branch_id:branch||undefined}});if(active)setRows(response.data?.data||[]); }
      catch { if(active)setError("تعذر البحث؛ حاول مرة أخرى."); }
      finally { if(active)setLoading(false); }
    },300);
    return()=>{active=false;clearTimeout(timer);};
  },[type,search,branch]);
  const label=(r:OpeningLookupRow)=>[r.account_code||r.cost_center_code||r.customer_code||r.supplier_code||r.item_code,r.account_name||r.cost_center_name||r.customer_name||r.supplier_name||r.item_name||r.category_name].filter(Boolean).join(" - ");
  const choices=rows===null?options:rows.map(r=>[r.id,label(r)]);
  const selected=choices.find(r=>String(r[0])===String(value))||options.find(r=>String(r[0])===String(value));
  return <label className="min-w-0 space-y-1"><span className="text-xs font-bold text-slate-600">{title}</span><input aria-label={`بحث ${title}`} className="input" value={search} onChange={e=>setSearch(e.target.value)} placeholder="ابحث بالاسم أو الكود…" disabled={!type}/><select aria-label={title} className="input" value={value||""} onChange={e=>onChange(e.target.value,rows?.find(r=>String(r.id)===e.target.value))} disabled={!type}><option value="">{loading?"جاري البحث…":empty}</option>{value&&!choices.some(r=>String(r[0])===String(value))&&<option value={value}>{selected?.[1]||`#${value}`}</option>}{choices.map(r=><option key={r[0]} value={r[0]}>{r[1]}</option>)}</select>{error&&<span role="alert" className="block text-xs text-rose-700">{error}</span>}<span className="block text-[10px] text-slate-500">أول 25 نتيجة؛ ضيّق البحث عند الحاجة.</span></label>;
}
