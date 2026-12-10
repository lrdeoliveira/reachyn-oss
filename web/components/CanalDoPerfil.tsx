"use client";

// 📺 ARQUIVO DO CANAL de um perfil: link que vai na descrição, horários de publicação do lote,
// regras da checagem anti-estático e o backlog de temas (com o que a marca já produziu marcado,
// para não repetir assunto). Fica dentro do cartão do perfil na tela Conexões.

import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { type Canal, type ItemPauta, partirHorarios } from "@/lib/pacote";

export function CanalDoPerfil({ profileId }: { profileId: string }) {
  const [aberto, setAberto] = useState(false);
  const [canal, setCanal] = useState<Canal | null>(null);
  const [pauta, setPauta] = useState<{ itens: ItemPauta[]; proximo: string | null } | null>(null);
  const [link, setLink] = useState("");
  const [horarios, setHorarios] = useState("");
  const [fonte, setFonte] = useState(12);
  const [backlog, setBacklog] = useState("");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState("");

  function aplicar(c: Canal, p: { itens: ItemPauta[]; proximo: string | null }) {
    setCanal(c); setPauta(p);
    setLink(c.link_padrao); setHorarios(c.horarios.join(", ")); setFonte(c.tempo_max_fonte); setBacklog(c.backlog.join("\n"));
  }

  useEffect(() => {
    if (!aberto || canal) return;
    sfetch(`/api/profiles/${profileId}/canal`).then((r) => r.json()).then((j) => { if (j?.ok) aplicar(j.canal, j.pauta); else setMsg("❌ Não foi possível carregar o canal."); })
      .catch(() => setMsg("❌ Não foi possível carregar o canal."));
  }, [aberto, canal, profileId]);

  async function salvar() {
    const hs = partirHorarios(horarios);
    if (hs.length === 0) { setMsg("❌ Informe ao menos um horário, por exemplo 12:00, 19:00."); return; }
    setBusy(true); setMsg("");
    const corpo = { link_padrao: link.trim(), horarios: hs, tempo_max_fonte: fonte, backlog: backlog.split("\n").map((t) => t.trim()).filter(Boolean) };
    const r = await sfetch(`/api/profiles/${profileId}/canal`, { method: "PUT", headers: { "Content-Type": "application/json" }, body: JSON.stringify(corpo) }).catch(() => null);
    const j = r ? await r.json().catch(() => null) : null;
    setBusy(false);
    if (!j?.ok) { setMsg(`❌ ${j?.error || "Não foi possível salvar."}`); return; }
    aplicar(j.canal, j.pauta);
    setMsg("✅ Canal salvo.");
  }

  if (!aberto) {
    return <div style={{ marginTop: 10 }}><button className="btn edit sm" onClick={() => setAberto(true)}>📺 Arquivo do canal</button></div>;
  }
  return (
    <div style={{ marginTop: 12, borderTop: "1px solid var(--line)", paddingTop: 12, display: "flex", flexDirection: "column", gap: 10 }} aria-label="Arquivo do canal">
      <strong className="txt">📺 Arquivo do canal</strong>
      {!canal && !msg && <p className="txt" style={{ margin: 0, color: "var(--muted)" }}>Carregando…</p>}
      {canal && (
        <>
          <label style={{ display: "flex", flexDirection: "column", gap: 4 }}>
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Link padrão (vai na descrição de todo vídeo)</span>
            <input className="campo" value={link} placeholder="https://seusite.com.br" onChange={(e) => setLink(e.target.value)} />
          </label>
          <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(200px, 1fr))", gap: 10 }}>
            <label style={{ display: "flex", flexDirection: "column", gap: 4 }}>
              <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Horários do lote</span>
              <input className="campo" value={horarios} placeholder="12:00, 19:00" onChange={(e) => setHorarios(e.target.value)} />
            </label>
            <label style={{ display: "flex", flexDirection: "column", gap: 4 }}>
              <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Tempo máximo da mesma imagem (s)</span>
              <input className="campo" type="number" min={4} max={60} value={fonte} onChange={(e) => setFonte(Number(e.target.value) || 12)} />
            </label>
          </div>
          <label style={{ display: "flex", flexDirection: "column", gap: 4 }}>
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Temas para produzir (um por linha)</span>
            <textarea className="campo" rows={5} value={backlog} onChange={(e) => setBacklog(e.target.value)} />
          </label>
          {pauta && pauta.itens.length > 0 && (
            <ul style={{ margin: 0, paddingLeft: 18 }} className="txt" aria-label="Situação dos temas">
              {pauta.itens.map((it) => (
                <li key={it.tema} style={{ color: it.produzido ? "var(--muted)" : undefined }}>
                  {it.produzido ? "✔️ já produzido" : "🆕 livre"} — {it.tema}
                  {it.parecido_com && <span style={{ fontSize: ".82rem" }}> (parecido com “{it.parecido_com.tema}”)</span>}
                </li>
              ))}
            </ul>
          )}
          {pauta?.proximo && <p className="txt" style={{ margin: 0 }}>Próximo tema livre: <strong>{pauta.proximo}</strong></p>}
          <div style={{ display: "flex", gap: 8 }}>
            <button className="btn ok sm" disabled={busy} onClick={salvar}>{busy ? "Salvando…" : "Salvar canal"}</button>
            <button className="btn edit sm" onClick={() => setAberto(false)}>Fechar</button>
          </div>
        </>
      )}
      {msg && <p className="txt" role="status" style={{ margin: 0 }}>{msg}</p>}
    </div>
  );
}
