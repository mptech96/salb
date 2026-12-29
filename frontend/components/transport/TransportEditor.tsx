"use client";
import {useEffect,useId,useRef,useState} from "react";
import api from "@/app/api";
import {readSession} from "@/lib/session";
import {canEditTransport,transportError,transportForm,transportPayload,type TransportKind,type TransportMeta} from "@/lib/transport-editor";
import {Btn} from "@/components/sulb/EnterpriseUI";
import CarFields from "./CarFields";
import DriverFields from "./DriverFields";

type Props={kind:TransportKind;initialValue?:Record<string,unknown>;editId?:number|null;onClose:()=>void;onSaved:(id?:number)=>void|Promise<void>};
export default function TransportEditor({kind,initialValue,editId,onClose,onSaved}:Props){
  const [form,setForm]=useState(()=>transportForm(initialValue));
  const [meta,setMeta]=useState<TransportMeta>({branches:[],suppliers:[],customers:[],drivers:[]});
  const [ready,setReady]=useState(false),[saving,setSaving]=useState(false),[error,setError]=useState("");
  const [saved,setSaved]=useState(false);
  const [retry,setRetry]=useState(0);const busy=useRef(false),persisted=useRef(false),dialog=useRef<HTMLDialogElement>(null),titleId=useId();
  const canSave=canEditTransport(readSession(),kind,!!editId);
  useEffect(()=>{
    const node=dialog.current;if(!node)return;const focus=document.activeElement as HTMLElement|null;const overflow=document.body.style.overflow;
    document.body.style.overflow="hidden";node.showModal();return()=>{node.close();document.body.style.overflow=overflow;if(focus?.isConnected)focus.focus();};
  },[]);
  useEffect(()=>{let cancelled=false;if(!canSave)return;api.get(`/${kind}/meta`).then(r=>{if(r.data.status!==true||!r.data.data)throw {response:{data:r.data}};if(!cancelled){setMeta({branches:[],suppliers:[],customers:[],drivers:[],...r.data.data});setReady(true);setError("");}}).catch(e=>{if(!cancelled)setError(transportError(e,"تعذر تحميل بيانات النموذج. حاول مجددًا."));});return()=>{cancelled=true;};},[kind,canSave,retry]);
  const close=()=>{if(!busy.current)onClose();};
  async function save(){
    if(busy.current||persisted.current||!ready)return;
    if(!canEditTransport(readSession(),kind,!!editId)){setError("لا تملك صلاحية حفظ هذا السجل.");return;}
    if(kind==="cars"?!form.plate_number.trim():!form.driver_name.trim()){setError(kind==="cars"?"أدخل رقم اللوحة.":"أدخل اسم السائق.");return;}
    busy.current=true;setSaving(true);setError("");let id=editId??undefined;
    try{const payload=transportPayload(kind,form);const r=editId?await api.put(`/${kind}/${editId}`,payload):await api.post(`/${kind}`,payload);if(r.data.status!==true)throw {response:{data:r.data}};id=r.data.id??id;persisted.current=true;setSaved(true);}
    catch(e){busy.current=false;setSaving(false);setError(transportError(e,kind==="cars"?"تعذر حفظ السيارة.":"تعذر حفظ السائق."));return;}
    // A confirmed POST must never be repeated if refreshing the shipment options fails.
    try{await onSaved(id);}catch{setError("تم الحفظ، لكن تعذر تحديث القائمة. أغلق النموذج وحدّث الخيارات دون إعادة الحفظ.");}finally{busy.current=false;setSaving(false);}
  }
  const title=kind==="cars"?(editId?"تعديل السيارة":"إضافة سيارة"):(editId?"تعديل السائق":"إضافة سائق");
  return <dialog ref={dialog} aria-labelledby={titleId} aria-modal="true" dir="rtl" onCancel={e=>{e.preventDefault();close();}} onKeyDownCapture={e=>{if(e.key==="Escape")e.stopPropagation();}} className={`fixed inset-0 m-auto max-h-[95dvh] w-[calc(100%-1.5rem)] overflow-hidden rounded-[28px] bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/60 backdrop:backdrop-blur-sm ${kind==="cars"?"max-w-4xl":"max-w-2xl"}`}>
    <div className="flex max-h-[95dvh] min-w-0 flex-col">
      <header className="flex shrink-0 items-center justify-between gap-2 border-b p-4"><h2 id={titleId} className="text-lg font-black text-[#0B2A4A]">{title}</h2><button type="button" disabled={saving} onClick={close} className="rounded-xl border px-3 py-2 text-sm font-bold disabled:opacity-50">إغلاق</button></header>
      <div className="min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain p-4">
        {!canSave?<p role="alert">لا تملك صلاحية إضافة أو تعديل هذا السجل.</p>:<>
          {error&&<p role="alert" className="mb-3 whitespace-pre-line rounded-xl bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}
          {!ready?<div className="text-sm">{error?<button type="button" onClick={()=>setRetry(x=>x+1)} className="rounded-lg border px-3 py-2">إعادة المحاولة</button>:"جارٍ تحميل بيانات النموذج..."}</div>:<fieldset disabled={saving||saved} className="min-w-0">{kind==="cars"?<CarFields form={form} setForm={setForm} meta={meta}/>:<DriverFields form={form} setForm={setForm} meta={meta}/>}</fieldset>}
        </>}
      </div>
      <footer className="flex shrink-0 justify-end gap-2 border-t bg-white p-4"><Btn kind="light" onClick={close} disabled={saving}>إلغاء</Btn><Btn onClick={save} disabled={!canSave||!ready||saving||saved}>{saving?"جارٍ الحفظ...":kind==="cars"?"حفظ السيارة":"حفظ السائق"}</Btn></footer>
    </div>
  </dialog>;
}
