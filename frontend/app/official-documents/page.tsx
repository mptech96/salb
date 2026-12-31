"use client";
import {apiFailure} from "@/lib/api-failure";


import Image from "next/image";
import type {PrintProfile,PrintOptions} from "@/lib/print-branding";
import type {ReactNode,RefObject} from "react";
import { useCallback,useEffect, useMemo, useRef, useState } from "react";
import api from "../api";
import Link from "next/link";
import useSystemFeedback from "@/components/common/useSystemFeedback";
import { printVisible, resolvePrintOptions } from "@/lib/print-branding";

type PrintMeta = { template_key:string; reference:string; document_date:string; addressee:string; subject:string; attachments_note:string; signatory_name:string; signatory_title:string; footer_note:string; auto_branding:boolean };
const blankPrintMeta = ():PrintMeta => ({template_key:"CLASSIC",reference:"",document_date:"",addressee:"",subject:"",attachments_note:"",signatory_name:"",signatory_title:"",footer_note:"",auto_branding:true});
const escapeHtml = (value:unknown) => String(value??"").replace(/[&<>"']/g, character=>({"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}[character] || "&#39;"));

type OfficialDoc = {
  id: number;
  doc_title: string;
  doc_type: string;
  doc_content: string;
  status: string;
  created_at?: string;
  branch_name?: string;
  created_by_name?: string;
  attachments_count?: number;
};

type FloatingItem = {
  id: string;
  type: "image" | "stamp" | "signature";
  src: string;
  x: number;
  y: number;
  w: number;
  h: number;
};

type OfficialSettings=Omit<PrintProfile,"print_options"|"print_header_texts"|"print_footer_texts">&{print_options?:PrintOptions;print_header_texts?:{ar?:string};print_footer_texts?:{ar?:string}};
type OfficialAttachment={id:number;original_name?:string};
export default function OfficialDocumentsPage() {
  const editorRef = useRef<HTMLDivElement>(null);
  const paperRef = useRef<HTMLDivElement>(null);

  const [docs, setDocs] = useState<OfficialDoc[]>([]);
  const [settings, setSettings] = useState<OfficialSettings|null>(null);
  const [selected, setSelected] = useState<OfficialDoc | null>(null);
  const [showEditor, setShowEditor] = useState(false);
  const [loading, setLoading] = useState(false);

  const [attachments, setAttachments] = useState<File[]>([]);
  const [savedAttachments, setSavedAttachments] = useState<OfficialAttachment[]>([]);
  const [floatingItems, setFloatingItems] = useState<FloatingItem[]>([]);
  const [activeDrag, setActiveDrag] = useState<string | null>(null);
  const [search, setSearch] = useState("");
  const { notify, requestConfirmation, feedbackDialog } = useSystemFeedback();

  const [form, setForm] = useState({
    doc_title: "",
    doc_type: "GENERAL",
    status: "DRAFT",
  });
  const [printMeta,setPrintMeta]=useState<PrintMeta>(blankPrintMeta());

  const loadDocs=useCallback(()=>api.get("/official-documents").then(res=>setDocs(res.data.data||[])),[]);
  const loadSettings=useCallback(()=>api.get("/company-settings").then(res=>setSettings(res.data.data||{})),[]);
  useEffect(()=>{void loadDocs();void loadSettings()},[loadDocs,loadSettings]);

  const filteredDocs = useMemo(() => {
    return docs.filter((d) =>
      `${d.doc_title} ${d.doc_type} ${d.status}`
        .toLowerCase()
        .includes(search.toLowerCase())
    );
  }, [docs, search]);

  const exec = (cmd: string, value?: string) => {
    document.execCommand(cmd, false, value);
  };

  const openNew = () => {
    setSelected(null);
    setPrintMeta(blankPrintMeta());
    setForm({ doc_title: "", doc_type: "GENERAL", status: "DRAFT" });
    setAttachments([]);
    setSavedAttachments([]);
    setFloatingItems([]);
    setShowEditor(true);

    setTimeout(() => {
      if (editorRef.current) editorRef.current.innerHTML = "";
    }, 100);
  };

  const openEdit = async (id: number) => {
    const res = await api.get(`/official-documents/${id}`);
    const doc = res.data.data.document;
    const set = res.data.data.settings;

    setSelected(doc);
    try { setPrintMeta((doc as OfficialDoc & {print_metadata?:string}).print_metadata ? {...blankPrintMeta(),...JSON.parse((doc as OfficialDoc & {print_metadata:string}).print_metadata)} : {...blankPrintMeta(),auto_branding:false}); } catch { setPrintMeta({...blankPrintMeta(),auto_branding:false}); }
    setSettings(set || settings);
    setSavedAttachments(res.data.data.attachments || []);
    setAttachments([]);

    setForm({
      doc_title: doc.doc_title || "",
      doc_type: doc.doc_type || "GENERAL",
      status: doc.status || "DRAFT",
    });

    setShowEditor(true);

    setTimeout(() => {
      if (editorRef.current) editorRef.current.innerHTML = doc.doc_content || "";
      loadFloatingFromContent(doc.doc_content || "");
    }, 100);
  };

  const loadFloatingFromContent = (html: string) => {
    const temp = document.createElement("div");
    temp.innerHTML = html;
    const raw = temp.querySelector("#floating-data")?.textContent;

    if (raw) {
      try {
        setFloatingItems(JSON.parse(raw));
      } catch {
        setFloatingItems([]);
      }
    } else {
      setFloatingItems([]);
    }

    temp.querySelector("#floating-data")?.remove();
    if (editorRef.current) editorRef.current.innerHTML = temp.innerHTML;
  };

  const getContentWithFloating = () => {
    const content = editorRef.current?.innerHTML || "";
    return `${content}<script id="floating-data" type="application/json">${JSON.stringify(
      floatingItems
    )}</script>`;
  };

  const saveDoc = async () => {
    if (loading) return;
    if (!form.doc_title.trim()) return notify("اكتب عنوان الورقة", "warning");

    setLoading(true);

    try {
      const payload = {
        ...form,
        doc_content: getContentWithFloating(),
        print_metadata: printMeta,
      };

      let docId = selected?.id;

      if (selected) {
        await api.put(`/official-documents/${selected.id}`, payload);
      } else {
        const res = await api.post("/official-documents", payload);
        docId = res.data.id;
      }

      if (docId && attachments.length > 0) {
        const fd = new FormData();
        attachments.forEach((file) => fd.append("files[]", file));

        await api.post(`/official-documents/${docId}/attachments`, fd, {
          headers: { "Content-Type": "multipart/form-data" },
        });
      }

      notify("تم حفظ الورقة", "success");
      setShowEditor(false);
      loadDocs();
    } catch (e: unknown) {const caughtApiError0=apiFailure(e);
      notify(caughtApiError0?.response?.data?.message || "حدث خطأ أثناء الحفظ", "error");
    } finally {
      setLoading(false);
    }
  };

  const deleteDoc = (id: number) => {
    requestConfirmation("هل تريد حذف هذه الورقة؟", async () => {
      await api.delete(`/official-documents/${id}`);
      notify("تم حذف الورقة", "success");
      await loadDocs();
    }, "تأكيد حذف الورقة الرسمية");
  };

  const downloadAttachment = async (attachment:OfficialAttachment) => {
    const response = await api.get(
      `/official-documents/attachments/${attachment.id}/download`,
      { responseType: "blob" }
    );
    const objectUrl = URL.createObjectURL(response.data);
    const link = document.createElement("a");
    link.href = objectUrl;
    link.download = attachment.original_name || "attachment";
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);
  };

  const addFloatingImage = (file: File) => {
    const reader = new FileReader();
    reader.onload = () => {
      setFloatingItems((old) => [
        ...old,
        {
          id: `${Date.now()}-${Math.random()}`,
          type: "image",
          src: String(reader.result),
          x: 120,
          y: 240,
          w: 180,
          h: 120,
        },
      ]);
    };
    reader.readAsDataURL(file);
  };

  const addStampOrSignature = async (type: "stamp" | "signature") => {
    const configured = type === "stamp" ? settings?.stamp_path : settings?.signature_path;
    const src = await loadPrivateBrandingAsset(type, configured);

    if (!src) return notify(type === "stamp" ? "ارفع الختم من الإعدادات أولًا" : "ارفع التوقيع من الإعدادات أولًا", "warning");

    setFloatingItems((old) => [
      ...old,
      {
        id: `${Date.now()}-${type}`,
        type,
        src,
        x: type === "stamp" ? 360 : 160,
        y: 760,
        w: type === "stamp" ? 140 : 180,
        h: 90,
      },
    ]);
  };

  const onDragMove = (e: React.MouseEvent<HTMLDivElement>) => {
    if (!activeDrag || !paperRef.current) return;

    const rect = paperRef.current.getBoundingClientRect();
    const x = e.clientX - rect.left;
    const y = e.clientY - rect.top;

    setFloatingItems((items) =>
      items.map((item) =>
        item.id === activeDrag
          ? { ...item, x: Math.max(0, x - item.w / 2), y: Math.max(0, y - item.h / 2) }
          : item
      )
    );
  };

  const resizeItem = (id: string, diff: number) => {
    setFloatingItems((items) =>
      items.map((item) =>
        item.id === id
          ? {
              ...item,
              w: Math.max(50, item.w + diff),
              h: Math.max(35, item.h + diff * 0.6),
            }
          : item
      )
    );
  };

  const removeFloating = (id: string) => {
    setFloatingItems((items) => items.filter((x) => x.id !== id));
  };

  const cleanContentForPrint = () => {
    const temp = document.createElement("div");
    temp.innerHTML = editorRef.current?.innerHTML || selected?.doc_content || "";
    temp.querySelector("#floating-data")?.remove();
    return temp.innerHTML;
  };

  const buildOfficialPaperHtml = (assets: {logo:string;header:string;footer:string;signature:string;stamp:string;watermark:string}) => {
    const storedOptions=settings?.print_options || {};
    const options=resolvePrintOptions({
      ...storedOptions,
      templates:{...storedOptions.templates,official:{...storedOptions.templates?.official,
        selected:printMeta.template_key || storedOptions.templates?.official?.selected}},
    },"official");
    const show=(key:Parameters<typeof printVisible>[1])=>printVisible(options,key);
    const showCompanyField=(key:string)=>options.company_fields?.[key]!==false;
    const fullHeader=options.header_mode==="FULL_IMAGE";
    const pageOrientation=options.orientation==="landscape"?"landscape":"portrait";
    const pageMargin=Math.max(0,Math.min(35,Number(options.margin_mm)||10));
    const logoWidth=Math.max(10,Math.min(70,Number(options.logo_width_mm)||32));
    const mark=options.watermark;
    const markOpacity=Math.max(.03,Math.min(.3,Number(mark?.opacity ?? .12)));
    const markSize=Math.max(12,Math.min(160,Number(mark?.size ?? 48)));
    const markAngle=Math.max(-70,Math.min(70,Number(mark?.angle ?? -30)));
    const markTop=mark?.position==="TOP"?"28%":mark?.position==="BOTTOM"?"72%":"50%";
    const markColor=/^#[0-9a-f]{6}$/i.test(mark?.color || "")?mark?.color:"#64748b";
    const markPosition=mark?.pages==="FIRST"?"absolute":"fixed";
    const automaticApproval=printMeta.auto_branding && Boolean((selected as OfficialDoc & {print_metadata?:string}|null)?.print_metadata || !selected);
    const floatingHtml = floatingItems
      .map(
        (item) => `
          <img src="${item.src}" style="
            position:absolute;
            left:${item.x}px;
            top:${item.y}px;
            width:${item.w}px;
            height:${item.h}px;
            object-fit:contain;
            z-index:20;
            ${item.type === "stamp" ? "opacity:.88;" : ""}
          " />
        `
      )
      .join("");

    return `
      <html lang="ar" dir="rtl">
        <head>
          <title>${escapeHtml(form.doc_title || "ورقة رسمية")}</title>
          <style>
            @page { size: A4 ${pageOrientation}; margin: ${pageMargin}mm; }
            * { box-sizing: border-box; }
            body { margin: 0; background: white; font-family: Arial, Tahoma, sans-serif; color: #111827; }
            .paper { width: 100%; min-height: 100%; background: white; margin: 0 auto; padding: 8mm; position: relative; }
            .brand-image { display:block; width:100%; max-height:28mm; object-fit:contain; margin-bottom:8px; }
            .header { display: flex; align-items: center; justify-content: space-between; border-bottom: 3px solid ${settings?.primary_color || "#0B2A4A"}; padding-bottom: 14px; page-break-after:avoid; }
            .company h1 { margin: 0 0 8px; color: ${settings?.primary_color || "#0B2A4A"}; font-size: 24px; }
            .company div { font-size: 13px; line-height: 1.8; color: #475569; }
            .logo { width:${logoWidth}mm; max-height:${Math.max(12,Math.min(45,logoWidth))}mm; object-fit: contain; }
            .doc-title { text-align: center; margin: 30px 0 20px; font-size: 22px; color: ${settings?.primary_color || "#0B2A4A"}; }
            .content { min-height: 80mm; line-height: 2; font-size: 16px; position:relative; z-index:2; overflow-wrap:anywhere; }
            .watermark { position:${markPosition}; top:${markTop}; left:15%; width:70%; text-align:center; opacity:${markOpacity}; font-size:${markSize}px; color:${markColor}; transform:rotate(${markAngle}deg); z-index:0; pointer-events:none; }
            .footer { margin-top:12mm; border-top: 1px solid #cbd5e1; padding-top: 10px; font-size: 12px; color: #64748b; text-align: center; page-break-inside:avoid; }
            .footer img { display:block; width:100%; max-height:20mm; object-fit:contain; margin-top:8px; }
            table thead { display:table-header-group; } tr { page-break-inside:avoid; }
          </style>
        </head>
        <body>
          <div class="paper">
            ${floatingHtml}
            ${show("watermark")&&options.watermark?.enabled ? `<div class="watermark">${options.watermark.mode==="IMAGE"&&assets.watermark?`<img src="${assets.watermark}" style="max-width:140mm;max-height:65mm"/>`:escapeHtml(options.watermark.text||settings?.print_company_name||"")}</div>`:""}
            ${show("header_image")&&options.header_mode!=="TEXT"&&assets.header ? `<img class="brand-image" src="${assets.header}" alt="" />` : ""}
            <div class="header">
              <div class="company">
                ${!fullHeader&&show("company_name")?`<h1>${escapeHtml(settings?.print_company_name||"اسم المكتب")}</h1>`:""}
                ${!fullHeader&&show("company_details")&&showCompanyField("address")?`<div>${escapeHtml(settings?.print_address)}</div>`:""}
                ${!fullHeader&&show("company_details")?`<div>${[showCompanyField("phone")?settings?.print_phone:"",showCompanyField("email")?settings?.print_email:"",showCompanyField("city")?settings?.print_city:""].filter(Boolean).map(escapeHtml).join(" - ")}</div>`:""}
                ${!fullHeader&&show("commercial_register")&&showCompanyField("commercial_register")?`<div>السجل التجاري: ${escapeHtml(settings?.commercial_register)}</div>`:""}
                ${!fullHeader&&show("tax_number")&&showCompanyField("tax_number")?`<div>الرقم الضريبي: ${escapeHtml(settings?.tax_number)}</div>`:""}
              </div>
              ${!fullHeader&&show("logo")&&options.header_mode!=="TEXT"&&assets.logo ? `<img class="logo" src="${assets.logo}" alt="" />` : ""}
            </div>
            ${settings?.print_header_texts?.ar ? `<div>${escapeHtml(settings.print_header_texts.ar)}</div>` : ""}
            <h2 class="doc-title">${escapeHtml(form.doc_title || "ورقة رسمية")}</h2>
            ${printMeta.reference?`<p>المرجع: ${escapeHtml(printMeta.reference)}</p>`:""}${printMeta.document_date?`<p>التاريخ: ${escapeHtml(printMeta.document_date)}</p>`:""}
            ${printMeta.addressee?`<p>إلى: ${escapeHtml(printMeta.addressee)}</p>`:""}${printMeta.subject?`<p>الموضوع: ${escapeHtml(printMeta.subject)}</p>`:""}
            <div class="content">${cleanContentForPrint()}</div>
            ${printMeta.attachments_note?`<p>المرفقات: ${escapeHtml(printMeta.attachments_note)}</p>`:""}
            ${printMeta.signatory_name?`<p>${escapeHtml(printMeta.signatory_name)} — ${escapeHtml(printMeta.signatory_title)}</p>`:""}
            ${automaticApproval&&show("signature")&&assets.signature?`<img src="${assets.signature}" alt="" style="max-width:35mm;max-height:18mm" />`:""}
            ${automaticApproval&&show("stamp")&&assets.stamp?`<img src="${assets.stamp}" alt="" style="max-width:28mm;max-height:25mm" />`:""}
            <div class="footer">${show("footer_notes")?escapeHtml(printMeta.footer_note||settings?.print_footer_texts?.ar||settings?.report_footer||""):""}${show("footer_image")&&options.footer_mode!=="TEXT"&&assets.footer ? `<img src="${assets.footer}" alt="" />` : ""}</div>
          </div>
        </body>
      </html>
    `;
  };

  const printDoc = async () => {
    const win = window.open("", "_blank");
    if (!win) return;
    const [logo, header, footer, signature, stamp, watermark] = await Promise.all([
      loadPrivateBrandingAsset("logo", settings?.logo_path),
      loadPrivateBrandingAsset("header_image", settings?.header_image_path),
      loadPrivateBrandingAsset("footer_image", settings?.footer_image_path),
      loadPrivateBrandingAsset("signature", settings?.signature_path),
      loadPrivateBrandingAsset("stamp", settings?.stamp_path),
      loadPrivateBrandingAsset("watermark", settings?.watermark_path),
    ]);
    win.document.write(buildOfficialPaperHtml({logo, header, footer, signature, stamp, watermark}));
    win.document.close();
    await waitForPrintWindow(win);
    win.print();
  };

  return (
    <section dir="rtl" className="space-y-5">
      <div className="rounded-3xl bg-gradient-to-l from-[#0B2A4A] to-[#123D68] p-6 text-white shadow-lg">
        <p className="text-sm text-blue-100">الأوراق الرسمية والمراسلات</p>
        <h1 className="mt-2 text-3xl font-black">إدارة المستندات الرسمية</h1>
        <p className="mt-2 text-sm text-blue-100">
          محرر مرن مع صور قابلة للسحب، ختم وتوقيع بأي مكان، مرفقات وطباعة رسمية.
        </p>
        <Link href="/road-waybills" className="mt-3 inline-block rounded-lg border border-white/50 px-3 py-2 text-sm">طلبات نقل المواد — ورقة الطريق</Link>
      </div>

      <div className="grid grid-cols-1 gap-4 md:grid-cols-4">
        <Stat title="إجمالي الأوراق" value={docs.length} />
        <Stat title="مسودات" value={docs.filter((d) => d.status === "DRAFT").length} />
        <Stat title="معتمدة" value={docs.filter((d) => d.status === "APPROVED").length} />
        <button onClick={openNew} className="rounded-3xl bg-[#0B2A4A] p-5 text-xl font-black text-white shadow-sm">
          + إنشاء ورقة
        </button>
      </div>

      <div className="rounded-3xl border bg-white p-4 shadow-sm">
        <input
          className="w-full rounded-2xl border bg-slate-50 p-4 outline-none focus:border-[#0B2A4A]"
          placeholder="بحث بعنوان الورقة أو النوع أو الحالة..."
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
      </div>

      <div className="overflow-hidden rounded-3xl border bg-white shadow-sm">
        <div className="border-b p-4">
          <h2 className="text-xl font-black text-[#0B2A4A]">الأوراق المحفوظة</h2>
        </div>

        <div className="overflow-x-auto">
          <table className="min-w-[1100px] w-full text-right">
            <thead className="bg-slate-100 text-slate-700">
              <tr>
                <th className="p-4">العنوان</th>
                <th className="p-4">النوع</th>
                <th className="p-4">الحالة</th>
                <th className="p-4">المرفقات</th>
                <th className="p-4">الفرع</th>
                <th className="p-4">أنشئت بواسطة</th>
                <th className="p-4">التاريخ</th>
                <th className="p-4">الإجراءات</th>
              </tr>
            </thead>

            <tbody>
              {filteredDocs.length === 0 ? (
                <tr>
                  <td colSpan={8} className="p-6 text-center text-slate-500">لا توجد أوراق</td>
                </tr>
              ) : (
                filteredDocs.map((doc) => (
                  <tr key={doc.id} className="border-t hover:bg-slate-50">
                    <td className="p-4 font-bold text-[#0B2A4A]">{doc.doc_title}</td>
                    <td className="p-4">{doc.doc_type}</td>
                    <td className="p-4">
                      <span className="rounded-full bg-blue-100 px-3 py-1 text-xs font-bold text-blue-700">
                        {doc.status}
                      </span>
                    </td>
                    <td className="p-4">{doc.attachments_count || 0}</td>
                    <td className="p-4">{doc.branch_name || "-"}</td>
                    <td className="p-4">{doc.created_by_name || "-"}</td>
                    <td className="p-4">{doc.created_at || "-"}</td>
                    <td className="p-4">
                      <div className="flex flex-wrap gap-2">
                        <button onClick={() => openEdit(doc.id)} className="rounded-xl bg-blue-700 px-4 py-2 text-sm font-bold text-white">فتح</button>
                        <button onClick={() => void openEdit(doc.id)} className="rounded-xl bg-slate-700 px-4 py-2 text-sm font-bold text-white">فتح للطباعة</button>
                        <button onClick={() => deleteDoc(doc.id)} className="rounded-xl bg-rose-600 px-4 py-2 text-sm font-bold text-white">حذف</button>
                      </div>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>

      {showEditor && (
        <div className="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 p-4 backdrop-blur-sm">
          <div className="mx-auto max-w-7xl rounded-3xl bg-white shadow-2xl">
            <div className="sticky top-0 z-10 rounded-t-3xl border-b bg-white p-4">
              <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div>
                  <h2 className="text-2xl font-black text-[#0B2A4A]">
                    {selected ? "تعديل ورقة رسمية" : "إنشاء ورقة رسمية"}
                  </h2>
                  <p className="text-sm text-slate-500">
                    اسحب الصور والختم والتوقيع داخل الورقة وحدد مكانها بدقة.
                  </p>
                </div>

                <div className="flex flex-wrap gap-2">
                  <button onClick={saveDoc} disabled={loading} className="rounded-2xl bg-[#0B2A4A] px-5 py-3 font-bold text-white disabled:opacity-60">
                    {loading ? "جاري الحفظ..." : "حفظ"}
                  </button>
                  <button onClick={printDoc} className="rounded-2xl bg-emerald-600 px-5 py-3 font-bold text-white">طباعة رسمية</button>
                  <button onClick={() => setShowEditor(false)} className="rounded-2xl bg-slate-200 px-5 py-3 font-bold text-slate-700">إغلاق</button>
                </div>
              </div>

              <div className="mt-4 grid grid-cols-1 gap-3 md:grid-cols-3">
                <input className="rounded-2xl border bg-slate-50 p-4" placeholder="عنوان الورقة" value={form.doc_title} onChange={(e) => setForm({ ...form, doc_title: e.target.value })} />
                <select className="rounded-2xl border bg-slate-50 p-4" value={form.doc_type} onChange={(e) => setForm({ ...form, doc_type: e.target.value })}>
                  <option value="GENERAL">عام</option>
                  <option value="ROAD_PAPER">ورقة طريق</option>
                  <option value="LETTER">خطاب</option>
                  <option value="AGREEMENT">اتفاق</option>
                  <option value="NOTICE">إشعار</option>
                </select>
                <select className="rounded-2xl border bg-slate-50 p-4" value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value })}>
                  <option value="DRAFT">مسودة</option>
                  <option value="APPROVED">معتمدة</option>
                  <option value="ARCHIVED">مؤرشفة</option>
                </select>
              </div>
              <details className="mt-3 rounded-xl border p-3"><summary className="cursor-pointer font-bold">بيانات وقالب الطباعة الرسمية</summary><div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                <label className="text-sm">القالب<select className="mt-1 w-full rounded-lg border p-2" value={printMeta.template_key} onChange={e=>setPrintMeta(m=>({...m,template_key:e.target.value}))}>{[["CLASSIC","رسمي"],["MODERN","حديث"],["FULL_HEADER","ترويسة كاملة"],["COMPACT","مختصر"],["COMPANY","مخصص للشركة"]].map(([key,label])=><option key={key} value={key}>{label}</option>)}</select></label>
                {([['reference','رقم المرجع'],['document_date','التاريخ'],['addressee','الجهة الموجه إليها'],['subject','الموضوع'],['attachments_note','بيان المرفقات'],['signatory_name','اسم الموقّع'],['signatory_title','صفة الموقّع'],['footer_note','ملاحظة التذييل']] as [keyof PrintMeta,string][]).map(([key,label])=><label key={key} className="text-sm">{label}<input type={key==='document_date'?'date':'text'} className="mt-1 w-full rounded-lg border p-2" value={String(printMeta[key]||'')} onChange={e=>setPrintMeta(m=>({...m,[key]:e.target.value}))}/></label>)}
                <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={printMeta.auto_branding} onChange={e=>setPrintMeta(m=>({...m,auto_branding:e.target.checked}))}/> إظهار الختم والتوقيع المحفوظين عند توفرهما (صورة وليست اعتمادًا إلكترونيًا)</label>
              </div></details>

              <Toolbar exec={exec} />
            </div>

            <div className="grid grid-cols-1 gap-4 p-4 xl:grid-cols-[1fr_370px]">
              <div className="rounded-3xl bg-slate-200 p-5">
                <div
                  ref={paperRef}
                  onMouseMove={onDragMove}
                  onMouseUp={() => setActiveDrag(null)}
                  onMouseLeave={() => setActiveDrag(null)}
                  className="relative mx-auto min-h-[1120px] max-w-[850px] overflow-hidden bg-white p-10 shadow-xl"
                >
                  {floatingItems.map((item) => (
                    <div
                      key={item.id}
                      onMouseDown={() => setActiveDrag(item.id)}
                      className="absolute cursor-move rounded-lg border border-blue-400 bg-white/10"
                      style={{ left: item.x, top: item.y, width: item.w, height: item.h, zIndex: 30 }}
                    >
                      <Image src={item.src} width={item.w} height={item.h} unoptimized loading="eager" alt="عنصر صورة مضاف للمستند" className="h-full w-full object-contain" draggable={false} />
                      <div className="absolute -top-8 left-0 flex gap-1">
                        <button onClick={(e) => { e.stopPropagation(); resizeItem(item.id, 15); }} className="rounded bg-blue-700 px-2 py-1 text-xs text-white">+</button>
                        <button onClick={(e) => { e.stopPropagation(); resizeItem(item.id, -15); }} className="rounded bg-slate-700 px-2 py-1 text-xs text-white">-</button>
                        <button onClick={(e) => { e.stopPropagation(); removeFloating(item.id); }} className="rounded bg-rose-600 px-2 py-1 text-xs text-white">حذف</button>
                      </div>
                    </div>
                  ))}

                  <div
                    ref={editorRef}
                    contentEditable
                    suppressContentEditableWarning
                    className="relative z-10 min-h-[980px] leading-9 outline-none"
                    style={{ fontSize: "17px" }}
                  />
                </div>
              </div>

              <div className="space-y-4">
                <Panel title="عناصر داخل الورقة">
                  <div className="grid grid-cols-1 gap-2">
                    <button onClick={() => addStampOrSignature("stamp")} className="rounded-2xl bg-slate-100 px-4 py-3 font-bold">إضافة الختم وتحريكه</button>
                    <button onClick={() => addStampOrSignature("signature")} className="rounded-2xl bg-slate-100 px-4 py-3 font-bold">إضافة التوقيع وتحريكه</button>
                    <label className="cursor-pointer rounded-2xl bg-slate-100 px-4 py-3 text-center font-bold">
                      إضافة صورة داخل الورقة
                      <input type="file" accept="image/*" className="hidden" onChange={(e) => {
                        const file = e.target.files?.[0];
                        if (file) addFloatingImage(file);
                      }} />
                    </label>
                  </div>
                </Panel>

                <Panel title="المرفقات">
                  <input type="file" multiple className="w-full rounded-2xl border bg-slate-50 p-4" onChange={(e) => setAttachments(Array.from(e.target.files || []))} />

                  <div className="mt-4 space-y-2">
                    {savedAttachments.map((att) => (
                      <div key={att.id} className="flex items-center justify-between rounded-2xl bg-slate-50 p-3 text-sm">
                        <button onClick={() => downloadAttachment(att)} className="font-bold text-[#0B2A4A]">{att.original_name}</button>
                        <button
                          onClick={async () => {
                            await api.delete(`/official-documents/attachments/${att.id}`);
                            setSavedAttachments(savedAttachments.filter((x) => x.id !== att.id));
                          }}
                          className="rounded-xl bg-rose-600 px-3 py-1 font-bold text-white"
                        >
                          حذف
                        </button>
                      </div>
                    ))}

                    {attachments.map((file, index) => (
                      <div key={index} className="rounded-2xl bg-amber-50 p-3 text-sm font-bold text-amber-700">
                        جاهز للرفع: {file.name}
                      </div>
                    ))}
                  </div>
                </Panel>

                <Panel title="قوالب سريعة">
                  <div className="grid grid-cols-1 gap-2">
                    <TemplateButton editorRef={editorRef} title="قالب ورقة طريق" html={`
                      <h2 style="text-align:center;">ورقة طريق</h2>
                      <p><b>التاريخ:</b> ${new Date().toLocaleDateString("ar-SA")}</p>
                      <p><b>السائق:</b> ................................</p>
                      <p><b>السيارة:</b> ................................</p>
                      <p><b>الوجهة:</b> ................................</p>
                      <p><b>الملاحظات:</b></p>
                      <p>................................................................</p>
                    `} />
                    <TemplateButton editorRef={editorRef} title="قالب خطاب رسمي" html={`
                      <h2 style="text-align:center;">خطاب رسمي</h2>
                      <p>السادة / ................................ المحترمين</p>
                      <p>السلام عليكم ورحمة الله وبركاته،</p>
                      <p>نفيدكم بأنه ....................................................</p>
                      <p>وتقبلوا خالص التحية والتقدير.</p>
                    `} />
                  </div>
                </Panel>
              </div>
            </div>
          </div>
        </div>
      )}
      {feedbackDialog}
    </section>
  );
}

function Stat({ title, value }: {title:string;value:ReactNode}) {
  return (
    <div className="rounded-3xl bg-white p-5 shadow-sm">
      <div className="text-sm text-slate-500">{title}</div>
      <div className="mt-2 text-3xl font-black text-[#0B2A4A]">{value}</div>
    </div>
  );
}

function Panel({ title, children }: {title:string;children:ReactNode}) {
  return (
    <div className="rounded-3xl border bg-white p-5 shadow-sm">
      <h3 className="mb-3 text-lg font-black text-[#0B2A4A]">{title}</h3>
      {children}
    </div>
  );
}

function TemplateButton({ editorRef, title, html }: {editorRef:RefObject<HTMLDivElement|null>;title:string;html:string}) {
  return (
    <button
      onClick={() => {
        if (editorRef.current) editorRef.current.innerHTML += html;
      }}
      className="rounded-2xl bg-slate-100 px-4 py-3 font-bold text-slate-700"
    >
      {title}
    </button>
  );
}

function Toolbar({ exec }: { exec: (cmd: string, value?: string) => void }) {
  return (
    <div className="mt-4 flex flex-wrap gap-2 rounded-2xl bg-slate-100 p-3">
      <button onClick={() => exec("bold")} className="tool-btn">غامق</button>
      <button onClick={() => exec("italic")} className="tool-btn">مائل</button>
      <button onClick={() => exec("underline")} className="tool-btn">تحته خط</button>
      <button onClick={() => exec("justifyRight")} className="tool-btn">يمين</button>
      <button onClick={() => exec("justifyCenter")} className="tool-btn">وسط</button>
      <button onClick={() => exec("justifyLeft")} className="tool-btn">يسار</button>
      <button onClick={() => exec("insertUnorderedList")} className="tool-btn">نقاط</button>
      <button onClick={() => exec("insertOrderedList")} className="tool-btn">ترقيم</button>
      <button onClick={() => exec("fontSize", "4")} className="tool-btn">حجم +</button>
      <button onClick={() => exec("foreColor", "#0B2A4A")} className="tool-btn">كحلي</button>

      <style jsx>{`
        .tool-btn {
          border-radius: 12px;
          background: white;
          padding: 8px 12px;
          font-weight: 700;
          color: #0f172a;
          border: 1px solid #e2e8f0;
        }
        .tool-btn:hover {
          background: #0b2a4a;
          color: white;
        }
      `}</style>
    </div>
  );
}

async function loadPrivateBrandingAsset(asset: "logo" | "header_image" | "footer_image" | "stamp" | "signature" | "watermark", configured: unknown): Promise<string> {
  if (!configured) return "";
  try {
    const response = await api.get(`/company-settings/assets/${asset}`, { responseType: "blob" });
    return await blobToDataUrl(response.data);
  } catch {
    return "";
  }
}

function blobToDataUrl(blob: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result || ""));
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(blob);
  });
}

async function waitForPrintWindow(win: Window): Promise<void> {
  if (win.document.readyState !== "complete") {
    await new Promise<void>((resolve) => win.addEventListener("load", () => resolve(), { once: true }));
  }
  if (win.document.fonts?.ready) await win.document.fonts.ready;
  await Promise.all(Array.from(win.document.images).map(async (image) => {
    if (!image.complete) {
      await new Promise<void>((resolve) => {
        image.addEventListener("load", () => resolve(), { once: true });
        image.addEventListener("error", () => resolve(), { once: true });
      });
    }
    if (image.complete && image.naturalWidth > 0 && typeof image.decode === "function") {
      await image.decode().catch(() => undefined);
    }
  }));
}
