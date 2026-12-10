"use client";

import { AlertTriangle } from "lucide-react";
import { ROTULO_AVISO, type AvisoVoz } from "@/lib/pronuncia";

// Avisos do texto que vai para a voz (sigla sem pronúncia, frase curta…). Aparecem ANTES de gerar
// e não bloqueiam: quem decide é quem escreve. `falado` mostra como a voz vai receber o texto.
export function AvisosVoz({ avisos, falado, original }: { avisos: AvisoVoz[]; falado?: string; original?: string }) {
  const mudou = !!falado && falado.trim() !== (original ?? "").trim().replace(/\s+/g, " ");
  if (!avisos.length && !mudou) return null;
  return (
    <div role="status" aria-label="Conferência do texto falado" style={{ display: "flex", flexDirection: "column", gap: 6, padding: 12, borderRadius: 10, border: "1px solid var(--line2)", background: "var(--panel2)" }}>
      {mudou && (
        <div className="txt" style={{ fontSize: ".8rem" }}>
          <strong>A voz vai ler:</strong> {falado}
          <span style={{ color: "var(--muted)" }}> · a legenda e o post ficam com o texto original.</span>
        </div>
      )}
      {avisos.map((a, i) => (
        <div key={i} className="txt" style={{ display: "flex", gap: 8, alignItems: "flex-start", fontSize: ".8rem" }}>
          <AlertTriangle size={14} style={{ color: "var(--peach)", flexShrink: 0, marginTop: 3 }} />
          <span><strong>{ROTULO_AVISO[a.tipo] ?? "Atenção"}:</strong> {a.mensagem}</span>
        </div>
      ))}
    </div>
  );
}
