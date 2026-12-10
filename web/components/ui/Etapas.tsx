"use client";

import type { CSSProperties, ReactNode } from "react";
import type { LucideIcon } from "lucide-react";

// Peças dos cards de criação (Imagem, Vídeo e Filme), 2026-12-10: cada card segue a ordem de criação em etapas
// numeradas com ícone, e todos os selects têm o mesmo visual (altura, raio e seta próprios).
export const SEL: CSSProperties = {
  width: "100%", height: 40, padding: "0 34px 0 12px", borderRadius: 10, fontSize: ".84rem", fontFamily: "inherit",
  background: "var(--panel2) url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23b3a89e' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E\") no-repeat right 12px center",
  color: "var(--text)", border: "1px solid var(--line2)", appearance: "none", WebkitAppearance: "none", cursor: "pointer", outline: "none",
};
/** Campo de texto no mesmo visual dos selects (altura, raio, cores). Para <input> e <textarea>. */
export const INP: CSSProperties = {
  width: "100%", minHeight: 40, padding: "9px 12px", borderRadius: 10, fontSize: ".88rem", fontFamily: "inherit", boxSizing: "border-box",
  background: "var(--panel2)", color: "var(--text)", border: "1px solid var(--line2)",
};
/** Select compacto (36px), para barras e cards onde o de 40px não cabe. */
export const SEL_SM: CSSProperties = { ...SEL, height: 36, fontSize: ".82rem", padding: "0 30px 0 10px", backgroundPosition: "right 10px center" };
export const GRADE: CSSProperties = { display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(190px, 1fr))", gap: 12 };
export const RODAPE: CSSProperties = { display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center", paddingTop: 14, borderTop: "1px solid var(--line)" };
export const ICONE_CARD: CSSProperties = { width: 34, height: 34, borderRadius: 10, display: "inline-flex", alignItems: "center", justifyContent: "center" };

export function Etapa({ n, icone: Icone, titulo, ajuda, children }: { n: number; icone: LucideIcon; titulo: string; ajuda?: string; children: ReactNode }) {
  return (
    <section style={{ display: "flex", flexDirection: "column", gap: 10 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
        <span style={{ width: 22, height: 22, borderRadius: "50%", background: "var(--panel2)", border: "1px solid var(--line2)", color: "var(--peach)", fontSize: ".7rem", fontWeight: 700, display: "inline-flex", alignItems: "center", justifyContent: "center" }}>{n}</span>
        <Icone size={15} style={{ color: "var(--peach)" }} />
        <strong style={{ fontSize: ".86rem" }}>{titulo}</strong>
        {ajuda && <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem" }}>· {ajuda}</span>}
      </div>
      <div style={{ display: "flex", flexDirection: "column", gap: 10, paddingLeft: 30 }}>{children}</div>
    </section>
  );
}

export function Campo({ icone: Icone, rotulo, largo, children }: { icone: LucideIcon; rotulo: string; largo?: boolean; children: ReactNode }) {
  // largo = ocupa duas colunas da grade (o seletor de modelo, de nome comprido).
  return (
    <label style={{ display: "flex", flexDirection: "column", gap: 5, minWidth: 0, gridColumn: largo ? "span 2" : undefined }}>
      <span className="txt" style={{ display: "inline-flex", alignItems: "center", gap: 5, color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}>
        <Icone size={12} /> {rotulo}
      </span>
      {children}
    </label>
  );
}

