"use client";
import {documentRate} from "@/lib/document-currency";
import {apiFailure} from "@/lib/api-failure";
import type {VoucherRow,VoucherMeta,VoucherFilters,ScopedParty,PaymentAccount} from "@/lib/voucher-page-types";
import type {UiNumber,UiId} from "@/lib/shipment-page-types";
import type {ComponentProps,ReactNode} from "react";
import { useCallback,useEffect, useMemo, useState } from "react";
import api from "../api";
import AccountSearchSelect from "@/components/finance/AccountSearchSelect";
import SystemDialog from "@/components/common/SystemDialog";
import ServerPagination, {
  PaginationMeta,
} from "@/components/finance/ServerPagination";

const n = (v: unknown) => Number(v || 0);
const money = (v: unknown) =>
  n(v).toLocaleString("en-US", {
    minimumFractionDigits: 3,
    maximumFractionDigits: 3,
  });
const today = () => new Date().toISOString().slice(0, 10);
export default function VouchersPage() {
  const [rows, setRows] = useState<VoucherRow[]>([]),
    [meta, setMeta] = useState<VoucherMeta>({
      branches: [],
      voucher_types: [],
      customers: [],
      suppliers: [],
      drivers: [],
      workers: [],
      financial_accounts: [],
      currencies: [],
    });
  const [loading, setLoading] = useState(true),
    [saving, setSaving] = useState(false),
    [show, setShow] = useState(false);
  const [filters, setFilters] = useState<VoucherFilters>({
    page: 1,
    per_page: 25,
    search: "",
    from_date: "",
    to_date: "",
    voucher_type_id: "",
    financial_account_id: "",
    branch_id: "",
  });
  const [pagination, setPagination] = useState<PaginationMeta>({
    current_page: 1,
    last_page: 1,
    per_page: 25,
    total: 0,
  });
  const [summary, setSummary] = useState<{receipt_total?:UiNumber;payment_total?:UiNumber}>({
    receipt_total: 0,
    payment_total: 0,
  });
  const [dialog, setDialog] = useState<Pick<ComponentProps<typeof SystemDialog>,"open"|"type"|"title"|"message">>({
    open: false,
    type: "info",
    title: "",
    message: "",
  });
  const blank = () => ({
    branch_id: "",
    voucher_type_id: "1",
    voucher_number: "",
    voucher_date: today(),
    reference_type: "CUSTOMER",
    reference_id: "",
    amount: "",
    payment_method: "CASH",
    financial_account_id: "",
    currency_code: "",
    exchange_rate: 1,
    notes: "",
  });
  const [form, setForm] = useState<Omit<ReturnType<typeof blank>,"exchange_rate">&{exchange_rate:string|number}>(blank());
  const message = useCallback((type:ComponentProps<typeof SystemDialog>["type"],title:string,msg:string)=>setDialog({open:true,type,title,message:msg}),[]);
  const apiMsg=useCallback((raw:unknown)=>{const e=apiFailure(raw);return e.response?.data?.message||e.message||"تعذر إكمال العملية."},[]);
  const fetchVouchers=useCallback(async(next:VoucherFilters)=>{
    setLoading(true);
    try {
      const [r, m] = await Promise.all([
        api.get("/vouchers", {
          params: Object.fromEntries(
            Object.entries(next).filter(([, v]) => v !== ""),
          ),
        }),
        api.get<{data?:Omit<VoucherMeta,"financial_accounts">&{financial_accounts?:PaymentAccount[]|{data:PaymentAccount[]}}}>("/vouchers/meta"),
      ]);
      const rawMeta = m.data.data || {},
        md = {
          ...rawMeta,
          financial_accounts: Array.isArray(rawMeta.financial_accounts)
            ? rawMeta.financial_accounts
            : rawMeta.financial_accounts?.data || [],
        },
        pg = r.data.data || {};
      setRows(pg.data || []);
      setPagination(pg);
      setSummary(r.data.summary || {});
      setMeta(md);
      setForm((f) => ({
        ...f,
        branch_id:
          f.branch_id ||
          String(md.scoped_branch_id || md.branches?.[0]?.id || ""),
        currency_code:
          f.currency_code ||
          md.base_currency ||
          md.currencies?.[0]?.currency_code ||
          "",
      }));
    } catch (e: unknown) {
      message("error", "تعذر تحميل السندات", apiMsg(e));
    } finally {
      setLoading(false);
    }
  },[apiMsg,message]);
  function load(next=filters){return fetchVouchers(next)}
  useEffect(() => {
    const timer = setTimeout(() => void fetchVouchers(filters), 300);
    return () => clearTimeout(timer);
  }, [filters,fetchVouchers]);
  const branch = String(form.branch_id || "");
  const fa = useMemo(
    () =>
      meta.financial_accounts?.filter(
        (x) =>
          (!x.branch_id || String(x.branch_id) === branch) &&
          Number(x.is_active) === 1,
      ) || [],
    [meta.financial_accounts, branch],
  );
  const references = useMemo(() => {
    const filter = <T extends ScopedParty,>(a:T[]) =>
      a.filter((x) => {
        if (Number(x.scope_all_branches) === 1) return true;
        if (x.branch_ids) return x.branch_ids.map(String).includes(branch);
        return !x.branch_id || String(x.branch_id) === branch;
      });
    if(form.reference_type==="SHIPMENT_CLAIM")return (meta.shipment_claims||[]).filter(claim=>String(claim.branch_id)===branch).map(claim=>({id:claim.id,name:`مطالبة #${claim.id} — ${claim.shipment_number} — ${money(claim.foreign_amount)} ${claim.currency_code}`}));
    if (form.reference_type === "SUPPLIER")
      return filter(meta.suppliers || []).map((x) => ({
        id: x.id,
        name: x.supplier_name,
      }));
    if (form.reference_type === "DRIVER")
      return filter(meta.drivers || []).map((x) => ({
        id: x.id,
        name: x.driver_name,
      }));
    if (form.reference_type === "WORKER")
      return filter(meta.workers || []).map((x) => ({
        id: x.id,
        name: x.worker_name,
      }));
    return filter(meta.customers || []).map((x) => ({
      id: x.id,
      name: x.customer_name,
    }));
  }, [form.reference_type, branch, meta]);
  const chosenFa = fa.find(
    (x) => String(x.id) === String(form.financial_account_id),
  );
  const docAmount = n(form.amount);
  const baseAmount = docAmount * n(form.exchange_rate || 1);
  function openNew() {
    const b = String(meta.scoped_branch_id || meta.branches?.[0]?.id || "");
    setForm({
      ...blank(),
      branch_id: b,
      currency_code:
        meta.base_currency || meta.currencies?.[0]?.currency_code || "",
    });
    setShow(true);
  }
  function pickMethod(v: string) {
    const wanted = ["BANK", "BANK_TRANSFER", "CARD"].includes(v)
      ? "BANK"
      : v === "WALLET"
        ? "WALLET"
        : "CASH";
    const x = fa.find((a) => a.account_type === wanted) || fa[0];
    setForm({
      ...form,
      payment_method: v,
      financial_account_id: x ? String(x.id) : "",
      currency_code: x?.currency_code || form.currency_code,
      exchange_rate:
        (x?.currency_code || form.currency_code) === meta.base_currency
          ? 1
          : form.exchange_rate,
    });
  }
  async function save() {
    if (
      !form.branch_id ||
      !form.reference_id ||
      !form.voucher_date ||
      docAmount <= 0
    )
      return message(
        "warning",
        "بيانات ناقصة",
        "حدد الفرع والجهة والتاريخ والمبلغ.",
      );
    setSaving(true);
    try {
      await api.post("/vouchers", {
        ...form,
        branch_id: Number(form.branch_id),
        voucher_type_id: Number(form.voucher_type_id),
        reference_id: Number(form.reference_id),
        financial_account_id: form.financial_account_id
          ? Number(form.financial_account_id)
          : null,
        amount: baseAmount,
        foreign_amount:
          form.reference_type==="SHIPMENT_CLAIM"||form.currency_code !== meta.base_currency ? docAmount : null,
        exchange_rate: n(form.exchange_rate) || 1,
      });
      message(
        "success",
        "تم ترحيل السند",
        `المبلغ الدفتري ${money(baseAmount)} ${meta.base_currency || ""} من خلال ${chosenFa?.account_name || "الحساب المالي الافتراضي"}.`,
      );
      setShow(false);
      await load();
    } catch (e: unknown) {
      message("error", "تعذر حفظ السند", apiMsg(e));
    } finally {
      setSaving(false);
    }
  }
  const refName = (x:VoucherRow) => {
    const pools = [
      ...(meta.customers || []),
      ...(meta.suppliers || []),
      ...(meta.drivers || []),
      ...(meta.workers || []),
    ];
    const p = pools.find((z) => String(z.id) === String(x.reference_id));
    return (
      p?.customer_name ||
      p?.supplier_name ||
      p?.driver_name ||
      p?.worker_name ||
      `#${x.reference_id}`
    );
  };
  return (
    <section dir="rtl" className="space-y-5">
      <Header
        title="سندات القبض والصرف"
        subtitle="كل حركة مرتبطة بفرع وخزينة/بنك فعلي، بينما يبقى حساب الأستاذ موحدًا للشركة."
        onAdd={openNew}
      />
      <div className="grid gap-3 sm:grid-cols-3">
        <Card t="نتائج الفلتر" v={pagination.total} />
        <Card t="إجمالي القبض" v={money(summary.receipt_total)} />
        <Card t="إجمالي الصرف" v={money(summary.payment_total)} />
      </div>
      <div className="grid gap-3 rounded-2xl border bg-white p-4 md:grid-cols-3 xl:grid-cols-7">
        <input
          className="rounded-xl border p-3 xl:col-span-2"
          placeholder="بحث بالرقم أو البيان..."
          value={filters.search}
          onChange={(e) =>
            setFilters({ ...filters, search: e.target.value, page: 1 })
          }
        />
        <input
          type="date"
          className="rounded-xl border p-3"
          value={filters.from_date}
          onChange={(e) =>
            setFilters({ ...filters, from_date: e.target.value, page: 1 })
          }
        />
        <input
          type="date"
          className="rounded-xl border p-3"
          value={filters.to_date}
          onChange={(e) =>
            setFilters({ ...filters, to_date: e.target.value, page: 1 })
          }
        />
        <select
          className="rounded-xl border p-3"
          value={filters.voucher_type_id}
          onChange={(e) =>
            setFilters({ ...filters, voucher_type_id: e.target.value, page: 1 })
          }
        >
          <option value="">قبض وصرف</option>
          {meta.voucher_types?.map((x) => (
            <option key={x.id} value={x.id}>
              {x.type_name}
            </option>
          ))}
        </select>
        {(meta.branches?.length||0) > 1 && (
          <select className="rounded-xl border p-3" value={filters.branch_id} onChange={(e)=>setFilters({...filters,branch_id:e.target.value,page:1})}>
            <option value="">كل الفروع</option>
            {meta.branches?.map((branch)=><option key={branch.id} value={branch.id}>{branch.branch_name}</option>)}
          </select>
        )}
        <select className="rounded-xl border p-3" value={filters.financial_account_id} onChange={(e)=>setFilters({...filters,financial_account_id:e.target.value,page:1})}>
          <option value="">كل الخزائن والبنوك</option>
          {meta.financial_accounts?.map((account)=><option key={account.id} value={account.id}>{account.account_name}</option>)}
        </select>
      </div>
      <div className="overflow-hidden rounded-3xl border bg-white shadow-sm">
        <div className="overflow-x-auto">
          <table className="min-w-[1200px] w-full text-right">
            <thead className="bg-slate-100">
              <tr>
                {[
                  "الرقم",
                  "التاريخ",
                  "الفرع",
                  "النوع",
                  "الجهة",
                  "المبلغ الدفتري",
                  "العملة",
                  "الخزينة/البنك",
                  "القيد",
                ].map((x) => (
                  <th key={x} className="p-4">
                    {x}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {!rows.length ? (
                <tr>
                  <td colSpan={9} className="p-8 text-center text-slate-500">
                    {loading ? "جاري التحميل..." : "لا توجد سندات"}
                  </td>
                </tr>
              ) : (
                rows.map((x) => (
                  <tr key={x.id} className="border-t">
                    <td className="p-4 font-black">
                      {x.voucher_number || `#${x.id}`}
                    </td>
                    <td className="p-4">{x.voucher_date}</td>
                    <td className="p-4">{x.branch_name || "-"}</td>
                    <td className="p-4">{x.type_name || x.voucher_type_id}</td>
                    <td className="p-4">{refName(x)}</td>
                    <td className="p-4 font-black">{money(x.amount)}</td>
                    <td className="p-4">
                      {x.currency_code || meta.base_currency}
                    </td>
                    <td className="p-4">{x.financial_account_name || "-"}</td>
                    <td className="p-4"><div>{x.journal_entry_id || "-"}</div><a target="_blank" href={`/print/voucher/${x.id}`} className="mt-1 inline-block text-xs font-bold text-sky-700">طباعة</a></td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
        <ServerPagination
          meta={pagination}
          onPage={(page) => setFilters({ ...filters, page })}
          onPerPage={(per_page) =>
            setFilters({ ...filters, per_page, page: 1 })
          }
        />
      </div>
      {show && (
        <Modal title="سند مالي جديد" close={() => setShow(false)}>
          <div className="grid gap-4 md:grid-cols-3">
            <Select
              l="الفرع *"
              v={form.branch_id}
              set={(v) =>
                setForm({
                  ...form,
                  branch_id: v,
                  reference_id: "",
                  financial_account_id: "",
                })
              }
              o={(meta.branches || []).map((x) => ({
                id: x.id,
                name: x.branch_name,
              }))}
            />
            <Select
              l="نوع السند"
              v={form.voucher_type_id}
              set={(v) => setForm({ ...form, voucher_type_id: v })}
              o={(meta.voucher_types || []).map((x) => ({
                id: x.id,
                name: x.type_name,
              }))}
            />
            <Input
              l="التاريخ"
              type="date"
              v={form.voucher_date}
              set={(v) => setForm({ ...form, voucher_date: v })}
            />
            <Select
              l="نوع الجهة"
              v={form.reference_type}
              set={(v) =>
                setForm({ ...form, reference_type: v, reference_id: "" })
              }
              o={[
                { id: "CUSTOMER", name: "عميل" },
                { id: "SUPPLIER", name: "مورد" },
                { id: "DRIVER", name: "سائق" },
                { id: "WORKER", name: "عامل/موظف" },
                ...((meta.shipment_claims||[]).length?[{id:"SHIPMENT_CLAIM",name:"تحصيل مطالبة شحن معتمدة"}]:[]),
              ]}
            />
            <Select
              l="الجهة *"
              v={form.reference_id}
              set={(v) => {const claim=form.reference_type==="SHIPMENT_CLAIM"?(meta.shipment_claims||[]).find(row=>String(row.id)===v):null;setForm({...form,reference_id:v,...(claim?{amount:String(claim.foreign_amount),currency_code:claim.currency_code,exchange_rate:documentRate(claim.currency_code,meta.base_currency,form.voucher_date,meta.exchange_rates)}:{})})}}
              o={references}
            />
            <Input
              l="رقم السند - اختياري"
              v={form.voucher_number}
              set={(v) => setForm({ ...form, voucher_number: v })}
            />
            <Select
              l="طريقة الدفع"
              v={form.payment_method}
              set={pickMethod}
              o={[
                { id: "CASH", name: "نقد" },
                { id: "BANK", name: "بنك" },
                { id: "BANK_TRANSFER", name: "تحويل بنكي" },
                { id: "CARD", name: "بطاقة" },
                { id: "WALLET", name: "محفظة" },
              ]}
            />
            <AccountSearchSelect
              endpoint="/vouchers/account-options"
              branch={branch}
              label="الخزينة / البنك / العهدة"
              value={form.financial_account_id}
              onChange={(v, x) => {
                setForm({
                  ...form,
                  financial_account_id: v,
                  currency_code: x?.currency_code || form.currency_code,
                  exchange_rate:
                    (x?.currency_code || form.currency_code) ===
                    meta.base_currency
                      ? 1
                      : form.exchange_rate,
                });
              }}
            />
            <Select
              l="عملة السند"
              v={form.currency_code}
              set={(v) =>
                setForm({
                  ...form,
                  currency_code: v,
                  exchange_rate:
                    v === meta.base_currency ? 1 : form.exchange_rate,
                })
              }
              o={(meta.currencies || []).map((x) => ({
                id: x.currency_code,
                name: `${x.currency_code} - ${x.currency_name}`,
              }))}
            />
            <Input
              l={`المبلغ (${form.currency_code || ""})`}
              type="number"
              v={form.amount}
              set={(v) => setForm({ ...form, amount: v })}
            />
            <Input
              l={`سعر الصرف إلى ${meta.base_currency || "الأساسية"}`}
              type="number"
              v={form.exchange_rate}
              set={(v) => setForm({ ...form, exchange_rate: v })}
            />
            <div className="rounded-2xl bg-slate-50 p-4">
              <div className="text-xs text-slate-500">المبلغ الدفتري</div>
              <div className="text-xl font-black">
                {money(baseAmount)} {meta.base_currency}
              </div>
            </div>
          </div>
          <textarea
            className="w-full rounded-2xl border bg-slate-50 p-4"
            rows={3}
            placeholder="ملاحظات"
            value={form.notes}
            onChange={(e) => setForm({ ...form, notes: e.target.value })}
          />
          <button
            disabled={saving}
            onClick={save}
            className="w-full rounded-2xl bg-[#0B2A4A] p-4 font-black text-white disabled:opacity-50"
          >
            {saving ? "جاري الترحيل..." : "حفظ وترحيل السند"}
          </button>
        </Modal>
      )}
      <SystemDialog
        {...dialog}
        onClose={() => setDialog((d) => ({ ...d, open: false }))}
        onConfirm={() => setDialog((d) => ({ ...d, open: false }))}
      />
    </section>
  );
}
function Header({ title, subtitle, onAdd }: {title:string;subtitle:string;onAdd:()=>void}) {
  return (
    <div className="rounded-3xl bg-gradient-to-l from-[#0B2A4A] to-[#123D68] p-6 text-white">
      <div className="flex items-end justify-between gap-4">
        <div>
          <h1 className="text-3xl font-black">{title}</h1>
          <p className="mt-2 text-sm text-blue-100">{subtitle}</p>
        </div>
        <button
          onClick={onAdd}
          className="rounded-2xl bg-white px-5 py-3 font-black text-[#0B2A4A]"
        >
          + سند جديد
        </button>
      </div>
    </div>
  );
}
function Card({ t, v }: {t:string;v:ReactNode}) {
  return (
    <div className="rounded-3xl border bg-white p-5">
      <div className="text-sm text-slate-500">{t}</div>
      <div className="mt-2 text-2xl font-black text-[#0B2A4A]">{v}</div>
    </div>
  );
}
function Modal({ title, close, children }: {title:string;close:()=>void;children:ReactNode}) {
  return (
    <div className="fixed inset-0 z-50 overflow-y-auto bg-black/45 p-4">
      <div className="mx-auto max-w-5xl rounded-3xl bg-white">
        <div className="flex justify-between border-b p-5">
          <h2 className="text-2xl font-black">{title}</h2>
          <button onClick={close} className="rounded-xl bg-slate-100 px-4 py-2">
            إغلاق
          </button>
        </div>
        <div className="space-y-4 p-5">{children}</div>
      </div>
    </div>
  );
}
function Input({
  l,
  v,
  set,
  type = "text",
}: {
  l: string;
  v:UiNumber;
  set: (v: string) => void;
  type?: string;
}) {
  return (
    <label>
      <span className="mb-1 block text-sm font-bold">{l}</span>
      <input
        type={type}
        step="0.001"
        className="w-full rounded-2xl border bg-slate-50 p-3"
        value={v ?? ""}
        onChange={(e) => set(e.target.value)}
      />
    </label>
  );
}
function Select({
  l,
  v,
  set,
  o,
}: {
  l: string;
  v:UiNumber;
  set: (v: string) => void;
  o:{id:UiId;name:ReactNode}[];
}) {
  return (
    <label>
      <span className="mb-1 block text-sm font-bold">{l}</span>
      <select
        className="w-full rounded-2xl border bg-slate-50 p-3"
        value={v ?? ""}
        onChange={(e) => set(e.target.value)}
      >
        <option value="">اختر</option>
        {o.map((x, i: number) => (
          <option key={`${x.id}-${i}`} value={x.id}>
            {x.name}
          </option>
        ))}
      </select>
    </label>
  );
}
