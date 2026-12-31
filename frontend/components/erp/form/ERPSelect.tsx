"use client";
import type {ReactNode,Key} from "react";
type Props<T extends object,V extends string>={label?:ReactNode;value?:string|number|null;onChange:(value:V)=>void;options?:T[];nameKey?:string;valueKey?:string;disabled?:boolean;placeholder?:string};

export default function ERPSelect<T extends object,V extends string=string>({
  label,
  value,
  onChange,
  options = [],
  nameKey = "name",
  valueKey = "id",
  disabled = false,
  placeholder = "اختر",
}: Props<T,V>) {
  return (
    <label className="block">
      {label && <div className="mb-1 text-sm font-bold text-slate-600">{label}</div>}

      <select
        disabled={disabled}
        value={value ?? ""}
        onChange={(e) => onChange(e.target.value as V)}
        className="w-full rounded-2xl border bg-slate-50 p-3 outline-none focus:border-[#0B2A4A] disabled:opacity-60"
      >
        <option value="">{placeholder}</option>
        {options.map((x) => (
          <option key={(x as Record<string,ReactNode>)[valueKey] as Key} value={(x as Record<string,ReactNode>)[valueKey] as string|number}>
            {(x as Record<string,ReactNode>)[nameKey] || (x as Record<string,ReactNode>).name || (x as Record<string,ReactNode>).title || (x as Record<string,ReactNode>)[valueKey]}
          </option>
        ))}
      </select>
    </label>
  );
}