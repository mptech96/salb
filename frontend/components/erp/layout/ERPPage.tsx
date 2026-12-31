"use client";

import type {ReactNode} from "react";

export default function ERPPage({ children }: {children?:ReactNode}) {
  return (
    <section dir="rtl" className="min-h-screen space-y-5">
      {children}
    </section>
  );
}