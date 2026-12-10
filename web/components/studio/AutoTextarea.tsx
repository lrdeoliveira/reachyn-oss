"use client";

import { useEffect, useRef } from "react";

// Textarea que cresce com o conteúdo (sem scroll interno) e continua editável.
export function AutoTextarea({ value, onChange, style, placeholder, minHeight = 70 }: { value: string; onChange: (v: string) => void; style?: React.CSSProperties; placeholder?: string; minHeight?: number }) {
  const ref = useRef<HTMLTextAreaElement>(null);
  useEffect(() => {
    const el = ref.current;
    if (el) { el.style.height = "auto"; el.style.height = Math.max(minHeight, el.scrollHeight) + "px"; }
  }, [value, minHeight]);
  return <textarea ref={ref} value={value} placeholder={placeholder} onChange={(e) => onChange(e.target.value)} style={{ ...style, minHeight, overflow: "hidden", resize: "none" }} />;
}
