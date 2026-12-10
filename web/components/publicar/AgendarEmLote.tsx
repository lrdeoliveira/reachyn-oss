"use client";

// 🗓️ AGENDAR EM LOTE — escolhe peças prontas da esteira e o servidor espalha nos horários do
// perfil (padrão 12h e 19h), uma por horário, sem repetir rede num horário já ocupado.
// Cada peça vira um agendamento comum: cancela-se pela própria peça, como sempre.

import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { partirHorarios, quandoCurto } from "@/lib/pacote";

type Item = { id: number; keyword: string; etapa: string; redes_com_texto: string[] };
type Resultado = { agendados: { draftId: number; keyword: string; scheduled_at: string; platforms: string[] }[]; pulados: { draftId: number; keyword?: string; motivo: string }[] };

export function AgendarEmLote() {
  const [aberto, setAberto] = useState(false);
  const [prontas, setProntas] = useState<Item[]>([]);
  const [marcadas, setMarcadas] = useState<number[]>([]);
  const [horarios, setHorarios] = useState("");
  const [busy, setBusy] = useState(false);
  const [res, setRes] = useState<Resultado | null>(null);
  const [msg, setMsg] = useState("");

  useEffect(() => {
    if (!aberto) return;
    sfetch("/api/studio/pipeline?limit=300").then((r) => r.json()).then((j) => {
      const lista: Item[] = (j?.itens ?? []).filter((i: Item) => i.etapa === "pronto");
      setProntas(lista); setMarcadas(lista.map((i) => i.id));
    }).catch(() => setMsg("❌ Não foi possível carregar a esteira."));
  }, [aberto]);

  async function agendar() {
    if (marcadas.length === 0) { setMsg("Marque ao menos uma peça."); return; }
    setBusy(true); setMsg(""); setRes(null);
    const corpo: Record<string, unknown> = { draftIds: marcadas, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone };
    const hs = partirHorarios(horarios);
    if (hs.length > 0) corpo.horarios = hs;
    const r = await sfetch("/api/studio/schedule-batch", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(corpo) }).catch(() => null);
    const j = r ? await r.json().catch(() => null) : null;
    setBusy(false);
    if (!j || (!j.agendados && j.error)) { setMsg(`❌ ${j?.error || "Não foi possível agendar."}`); return; }
    setRes(j);
    window.dispatchEvent(new Event("reachyn:esteira-recarregar"));
  }

  if (!aberto) return <button className="btn edit sm" onClick={() => setAberto(true)}>🗓️ Agendar em lote</button>;

  return (
    <section className="card" style={{ padding: 16, display: "flex", flexDirection: "column", gap: 10 }} aria-label="Agendar em lote">
      <strong>🗓️ Agendar em lote</strong>
      <p className="txt" style={{ margin: 0, color: "var(--muted)" }}>Uma peça por horário, nos horários do perfil (padrão 12:00 e 19:00), a partir de agora. A mesma rede nunca sai duas vezes no mesmo horário.</p>
      {prontas.length === 0
        ? <p className="txt" style={{ margin: 0 }}>Nenhuma peça pronta para publicar na esteira.</p>
        : (
          <ul style={{ listStyle: "none", padding: 0, margin: 0, display: "flex", flexDirection: "column", gap: 4 }}>
            {prontas.map((p) => (
              <li key={p.id}>
                <label className="txt" style={{ display: "flex", gap: 8, alignItems: "center" }}>
                  <input type="checkbox" checked={marcadas.includes(p.id)} onChange={(e) => setMarcadas((m) => (e.target.checked ? [...m, p.id] : m.filter((x) => x !== p.id)))} />
                  {p.keyword || `Peça ${p.id}`} <span style={{ color: "var(--muted)", fontSize: ".82rem" }}>· {p.redes_com_texto.join(", ")}</span>
                </label>
              </li>
            ))}
          </ul>
        )}
      <label style={{ display: "flex", flexDirection: "column", gap: 4, maxWidth: 320 }}>
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Horários (vazio = os do perfil)</span>
        <input className="campo sm" value={horarios} placeholder="12:00, 19:00" onChange={(e) => setHorarios(e.target.value)} />
      </label>
      <div style={{ display: "flex", gap: 8 }}>
        <button className="btn ok sm" disabled={busy || prontas.length === 0} onClick={agendar}>{busy ? "Agendando…" : `Agendar ${marcadas.length} peça${marcadas.length === 1 ? "" : "s"}`}</button>
        <button className="btn edit sm" onClick={() => { setAberto(false); setRes(null); }}>Fechar</button>
      </div>
      {res && (
        <div className="txt" role="status">
          {res.agendados.length > 0 && <p style={{ margin: "4px 0" }}>✅ {res.agendados.length} agendada{res.agendados.length === 1 ? "" : "s"}:</p>}
          <ul style={{ margin: 0, paddingLeft: 18 }}>
            {res.agendados.map((a) => <li key={a.draftId}>{quandoCurto(a.scheduled_at)} — {a.keyword} ({a.platforms.join(", ")})</li>)}
            {res.pulados.map((p) => <li key={`p${p.draftId}`} style={{ color: "var(--muted)" }}>Ficou de fora: {p.keyword || `peça ${p.draftId}`} — {p.motivo}</li>)}
          </ul>
        </div>
      )}
      {msg && <p className="txt" role="status" style={{ margin: 0 }}>{msg}</p>}
    </section>
  );
}
