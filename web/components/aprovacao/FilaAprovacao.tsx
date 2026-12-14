"use client";

// ⏳ FILA DE APROVAÇÃO — peças prontas que chegaram pela API (POST /api/approvals) esperando o OK.
// Era a tela /aprovacoes; desde 2026-12-10 mora no fim de /aprovar, junto da revisão do rascunho
// aberto, para haver UMA tela de aprovação só. /aprovacoes redireciona para /aprovar.
//
// Diferença para a revisão do rascunho (Studio step="approve"): a peça da fila é um retrato já
// fechado (tema, texto, uma imagem ou um vídeo). Aprovar publica NA HORA nas redes conectadas;
// redes, perfis e agendamento são escolhidos em /publicar, que só vale para rascunho.

import { useEffect, useState } from "react";
import { RichTextArea } from "@/components/RichTextArea";
import { confirmar, pedirTexto } from "@/components/ui/Dialogo";
import { Modal } from "@/components/ui/Modal";
import { useToast } from "@/components/ui/Toast";
import { SkeletonCards } from "@/components/ui/Spinner";
import { INP } from "@/components/ui/Etapas";
import { sfetch } from "@/lib/api";
import { emSeguida } from "@/lib/navegador";

export type Approval = {
  id: number;
  keyword: string;
  preview_text: string;
  image_url: string;
  video_url: string;
  status: string;
};

export function FilaAprovacao() {
  const [items, setItems] = useState<Approval[]>([]);
  const [err, setErr] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  // Peça aberta para visualização (texto completo + mídia ampliada).
  const [view, setView] = useState<Approval | null>(null);
  const [agindo, setAgindo] = useState<number | null>(null);
  const toast = useToast();

  async function load() {
    try {
      const r = await sfetch("/api/approvals");
      if (!r.ok) throw new Error(`o servidor respondeu ${r.status}`);
      const d = await r.json();
      setItems(Array.isArray(d) ? d.filter((a: Approval) => a.status === "pendente") : []);
      setErr(null);
    } catch (e) {
      setErr((e as Error).message);
    }
    setLoading(false);
  }

  useEffect(() => {
    void emSeguida(load);
    const t = setInterval(load, 15000);
    return () => clearInterval(t);
  }, []);

  // Link do e-mail diário (/aprovar#fila): a fila chega depois da primeira busca, então o
  // navegador não acha a âncora sozinho. Rola até ela quando a lista aparece.
  useEffect(() => {
    if (!loading && window.location.hash === "#fila") document.getElementById("fila")?.scrollIntoView?.({ block: "start" });
  }, [loading]);

  // Aprovar PUBLICA nas redes e rejeitar descarta: os dois pedem confirmação, travam o card
  // enquanto a chamada roda e só tiram a peça da fila se o servidor confirmou.
  async function act(it: Approval, action: "approve" | "reject") {
    if (agindo) return;
    const nome = it.keyword || "esta peça";
    let motivo = "";
    if (action === "approve") {
      if (!(await confirmar(`Aprovar "${nome}"?\n\nA peça é publicada AGORA nas redes conectadas. Publicação não tem desfazer.`, { confirmar: "Aprovar e publicar" }))) return;
    } else {
      // O motivo é opcional e vira nota em "O que o piloto aprendeu" (a marca decide se vira regra).
      const m = await pedirTexto("Por quê? (opcional; o Reachyn aprende com isso)", { titulo: `Rejeitar "${nome}"? A peça sai da fila de aprovação.`, placeholder: "ex.: tom muito formal, assunto repetido", confirmar: "Rejeitar", obrigatorio: false });
      if (m === null) return;
      motivo = m.trim().slice(0, 300);
    }
    setAgindo(it.id);
    try {
      const r = await sfetch(`/api/approvals/${it.id}/${action}`, { method: "POST", ...(motivo ? { headers: { "Content-Type": "application/json" }, body: JSON.stringify({ motivo }) } : {}) });
      if (!r.ok) throw new Error(String(r.status));
      setItems((prev) => prev.filter((i) => i.id !== it.id));
      toast.ok(action === "approve" ? "Peça aprovada." : "Peça rejeitada.");
    } catch {
      toast.err(action === "approve" ? "Não foi possível aprovar. A peça continua na fila; tente de novo." : "Não foi possível rejeitar. Tente de novo.");
    } finally {
      setAgindo(null);
    }
  }

  // Reflete a edição salva na lista (e no modal aberto), sem recarregar tudo.
  function onSaved(updated: Approval) {
    setItems((prev) => prev.map((i) => (i.id === updated.id ? { ...i, ...updated } : i)));
    setView((v) => (v && v.id === updated.id ? { ...v, ...updated } : v));
  }

  return (
    <section id="fila" aria-labelledby="fila-titulo" style={{ marginTop: 32, paddingTop: 20, borderTop: "1px solid var(--line)" }}>
      <h2 id="fila-titulo" className="pc-bloco-titulo" style={{ margin: "0 0 4px" }}>
        Fila de aprovação{items.length > 0 ? ` (${items.length})` : ""}
      </h2>
      <p className="txt" style={{ color: "var(--muted)", fontSize: ".85rem", margin: "0 0 14px" }}>
        Peças prontas que chegaram por automação. Aprovar publica agora nas redes conectadas; rejeitar tira da fila.
      </p>

      {err && <div className="err">Não consegui carregar a fila: {err}.</div>}
      {loading && items.length === 0 && !err && <SkeletonCards n={2} />}
      {!loading && items.length === 0 && !err && (
        <p className="txt" style={{ color: "var(--muted)", fontSize: ".85rem", margin: 0 }}>Nenhuma peça na fila agora.</p>
      )}

      <div className="grid">
        {items.map((it) => (
          <article key={it.id} className="card">
            {it.image_url ? (
              <img className="media" src={it.image_url} alt={it.keyword} />
            ) : (
              <div className="media" />
            )}
            <div className="body">
              <span className="title">{it.keyword || "(sem tema)"}</span>
              <span className="badge">⏳ pendente</span>
              {it.preview_text && (
                <p className="txt" style={{ whiteSpace: "pre-wrap", maxHeight: 96, overflow: "hidden", maskImage: "linear-gradient(180deg,#000 60%,transparent)", WebkitMaskImage: "linear-gradient(180deg,#000 60%,transparent)" }}>{it.preview_text}</p>
              )}
              <button className="btn edit xs" style={{ alignSelf: "flex-start", marginTop: 2 }} onClick={() => setView(it)}>👁 Visualizar / editar</button>
            </div>
            <div className="acts">
              <button className="btn ok" disabled={agindo !== null} onClick={() => act(it, "approve")}>{agindo === it.id ? "Enviando…" : "Aprovar"}</button>
              <button className="btn no" disabled={agindo !== null} onClick={() => act(it, "reject")}>Rejeitar</button>
            </div>
          </article>
        ))}
      </div>

      {view && <EditarPeca item={view} onClose={() => setView(null)} onSaved={onSaved} />}
    </section>
  );
}

// Visualizar + editar uma peça pendente: mídia ampliada + tema + texto (editor rico). Salva via
// PATCH /api/approvals/{id} (só texto: a mídia não muda, AUD-013) e devolve a versão atualizada.
function EditarPeca({ item, onClose, onSaved }: { item: Approval; onClose: () => void; onSaved: (a: Approval) => void }) {
  const [keyword, setKeyword] = useState(item.keyword || "");
  const [text, setText] = useState(item.preview_text || "");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  const dirty = keyword !== (item.keyword || "") || text !== (item.preview_text || "");

  async function salvar() {
    setBusy(true); setMsg(null);
    try {
      const r = await sfetch(`/api/approvals/${item.id}`, {
        method: "PATCH",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ keyword, preview_text: text }),
      });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.message || "não foi possível salvar")); setBusy(false); return; }
      onSaved(d.approval as Approval);
      setMsg("✅ Alterações salvas.");
    } catch {
      setMsg("❌ não foi possível salvar agora.");
    }
    setBusy(false);
  }

  return (
    <Modal onClose={onClose} label="Revisar peça" maxWidth={720}>
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", marginBottom: 12, gap: 10 }}>
        <strong style={{ fontSize: "1.05rem", color: "var(--peach)" }}>Revisar peça</strong>
        <div style={{ display: "flex", gap: 8 }}>
          <button className="btn ok sm" disabled={busy || !dirty} onClick={salvar}>{busy ? "Salvando…" : "💾 Salvar"}</button>
          <button className="btn edit sm" onClick={onClose}>Fechar</button>
        </div>
      </div>

      {item.image_url && <img src={item.image_url} alt={keyword} style={{ width: "100%", borderRadius: 10, marginBottom: 14, display: "block" }} />}
      {item.video_url && <video src={item.video_url} controls style={{ width: "100%", borderRadius: 10, marginBottom: 14 }} />}

      <label htmlFor="fila-tema" className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", display: "block", marginBottom: 4 }}>Tema</label>
      <input id="fila-tema" value={keyword} onChange={(e) => setKeyword(e.target.value)} placeholder="tema da peça" style={{ ...INP, marginBottom: 12 }} />

      <label className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", display: "block", marginBottom: 4 }}>Texto</label>
      <RichTextArea value={text} onChange={setText} placeholder="Texto da peça…" />

      {msg && <p className="txt" style={{ marginTop: 12, fontSize: ".95rem" }}>{msg}</p>}
    </Modal>
  );
}
