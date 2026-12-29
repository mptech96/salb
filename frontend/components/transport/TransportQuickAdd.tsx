"use client";
import {useState,useSyncExternalStore} from "react";
import {readSession,SESSION_CHANGED_EVENT} from "@/lib/session";
import {canEditTransport,type TransportKind} from "@/lib/transport-editor";
import TransportEditor from "./TransportEditor";
function subscribe(change:()=>void){window.addEventListener(SESSION_CHANGED_EVENT,change);window.addEventListener("storage",change);return()=>{window.removeEventListener(SESSION_CHANGED_EVENT,change);window.removeEventListener("storage",change);};}
export default function TransportQuickAdd({kind,onCreated}:{kind:TransportKind;onCreated:(id?:number)=>Promise<void>}){
  const [open,setOpen]=useState(false);
  const allowed=useSyncExternalStore(subscribe,()=>canEditTransport(readSession(),kind),()=>false);
  if(!allowed)return null;
  return <><button type="button" onClick={()=>setOpen(true)} className="shrink-0 rounded-md px-0.5 py-1 text-[10px] font-bold text-[#123D68] hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#123D68]">{kind==="cars"?"+ إضافة سيارة":"+ إضافة سائق"}</button>{open&&<TransportEditor kind={kind} onClose={()=>setOpen(false)} onSaved={async id=>{setOpen(false);await onCreated(id);}}/>}</>;
}
