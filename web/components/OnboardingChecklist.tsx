"use client";

// S3 (PLANO-UX-INTERFACE): checklist de primeiro uso — ativação do freemium.
// Aparece na home enquanto o usuário não completou os passos-chave; cada passo marca
// SOZINHO (estado derivado do banco via GET /api/onboarding). Dispensa guardada por usuário E marca (localStorage).
// Também faz o papel de tour: cada item linka direto pra tela certa.

import { useEffect, useMemo, useState } from "react";
import { sfetch } from "@/lib/api";
import { useArmazenado } from "@/lib/navegador";
import { chaveDispensaOnboarding, montarPassos, type RespostaOnboarding } from "@/lib/onboarding";

export function OnboardingChecklist() {
  const [resp, setResp] = useState<RespostaOnboarding | null>(null);
  const chave = chaveDispensaOnboarding(resp?.user_id, resp?.tenant_id);
  const [dispensado, gravarDispensa] = useArmazenado(chave);
  const itens = useMemo(() => (resp ? montarPassos(resp.steps) : []), [resp]);

  useEffect(() => {
    sfetch("/api/onboarding").then((r) => r.json()).then((j) => {
      if (j.ok) setResp(j);
    }).catch(() => {});
  }, []);

  if (!resp || !chave || dispensado) return null;
  const done = itens.filter((i) => i.feito).length;
  if (done === itens.length) return null; // completou tudo — some pra sempre

  return (
    <article className="card" style={{ marginBottom: 22, borderColor: "rgba(226,74,49,.35)" }}>
      <div className="body">
        <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 10 }}>
          <span className="title">🦊 Primeiros passos no Reachyn — {done}/{itens.length}</span>
          <button className="fechar"
            aria-label="Dispensar checklist"
            onClick={() => gravarDispensa("1")}
            style={{ fontSize: "1rem" }}
>×</button>
        </div>
        <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(min(220px,100%),1fr))", gap: 10, marginTop: 8 }}>
          {itens.map((it, i) => (
            <a key={it.key} href={it.href} style={{
              display: "flex", gap: 10, alignItems: "flex-start", padding: "10px 12px", borderRadius: 10,
              background: it.feito ? "rgba(63,185,80,.08)" : "var(--bg2)",
              border: `1px solid ${it.feito ? "rgba(63,185,80,.4)" : "var(--line)"}`,
            }}>
              <span aria-hidden style={{ fontSize: "1rem", lineHeight: 1.3 }}>{it.feito ? "✅" : `${i + 1}️⃣`}</span>
              <span style={{ minWidth: 0 }}>
                <span style={{ display: "block", fontWeight: 700, fontSize: ".86rem", textDecoration: it.feito ? "line-through" : "none", opacity: it.feito ? 0.7 : 1 }}>{it.label}</span>
                <span style={{ display: "block", color: "var(--muted)", fontSize: ".76rem" }}>{it.desc}</span>
              </span>
            </a>
          ))}
        </div>
      </div>
    </article>
  );
}
