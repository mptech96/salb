"use client";

import type {ReactNode,HTMLInputTypeAttribute} from "react";

type Props<T extends HTMLInputTypeAttribute>={label?:ReactNode;value?:string|number|null;onChange:(value:T extends "number"?number:string)=>void;type?:T;disabled?:boolean;placeholder?:string};
export default function ERPInput<T extends HTMLInputTypeAttribute="text">({
  label,
  value,
  onChange,
  type = "text" as T,
  disabled = false,
  placeholder = "",
}: Props<T>) {
  const isNumber = type === "number";

  return (
    <label className="block">
      {label && <div className="mb-1 text-sm font-bold text-slate-600">{label}</div>}

      <input
        disabled={disabled}
        type={type}
        inputMode={isNumber ? "decimal" : undefined}
        step={isNumber ? "0.001" : undefined}
        min={isNumber ? "0" : undefined}
        placeholder={placeholder}
        className="w-full rounded-2xl border bg-slate-50 p-3 outline-none focus:border-[#0B2A4A] disabled:opacity-60"
        value={value ?? ""}
        onWheel={(e) => isNumber && e.currentTarget.blur()}
        onChange={(e) => onChange((isNumber ? Number(e.target.value) : e.target.value) as T extends "number"?number:string)}
      />
    </label>
  );
}