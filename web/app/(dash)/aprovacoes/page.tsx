"use client";

import { RichTextArea } from "@/components/RichTextArea";
import { confirmar } from "@/components/ui/Dialogo";
import { Modal } from "@/components/ui/Modal";
import { useToast } from "@/components/ui/Toast";
import { SkeletonCards } from "@/components/ui/Spinner";
import { sfetch } from "@/lib/api";
import { useEffect, useState } from "react";

type Approval = {
  id: number;
  keyword: string;
  preview_text: string;
  image_url: string;
  video_url: string;
  status: string;
};

export default function AprovacoesPage() {
  const [items, setItems] = useState<Approval[]>([]);
  const [err, setErr] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  // Peça aberta para visualização (texto completo + mídia ampliada).
  const [view, setView] = useState<Approval | null>(null);
  const [agindo, setAgindo] = useState<number | null>(null);
  const toast = useToast();

  async function load() {
    setLoading(true);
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
    load();
    const t = setInterval(load, 15000);
    return () => clearInterval(t);
  }, []);

  // Aprovar PUBLICA nas redes e rejeitar descarta: os dois pedem confirmação, travam o card
  // enquanto a chamada roda e só tiram a peça da fila se o servidor confirmou (antes a falha era
  // engolida e a peça sumia da tela como se tivesse dado certo).
  async function act(it: Approval, action: "approve" | "reject") {
    if (agindo) return;
    const nome = it.keyword || "esta peça";
    const ok = action === "approve"
      ? await confirmar(`Aprovar "${nome}"?\n\nA peça é publicada AGORA nas redes conectadas. Publicação não tem desfazer.`, { confirmar: "Aprovar e publicar" })
      : await confirmar(`Rejeitar "${nome}"?\n\nA peça sai da fila de aprovação.`, { perigo: true, confirmar: "Rejeitar" });
    if (!ok) return;
    setAgindo(it.id);
    try {
      const r = await sfetch(`/api/approvals/${it.id}/${action}`, { method: "POST" });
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
    <>
      <h1 className="h1">Aprovações</h1>
      <p className="sub">Peças prontas esperando seu OK. Aprove para publicar nas redes, ou rejeite.</p>

      {err && <div className="err">Não consegui carregar a fila: {err}.</div>}
      {loading && items.length === 0 && !err && <SkeletonCards n={3} />}
      {!loading && items.length === 0 && !err && (
        <div className="empty">Nenhuma peça na fila agora. Crie uma imagem ou um vídeo no menu Criar e envie para aprovação. ✨</div>
      )}

      <div className="grid">
        {items.map((it) => (
          <article key={it.id} className="card">
            {it.image_url ? (
              // eslint-disable-next-line @next/next/no-img-element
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

      {view && <EditModal item={view} onClose={() => setView(null)} onSaved={onSaved} />}
    </>
  );
}

// Modal de visualizar + editar uma peça pendente: mídia ampliada + tema + texto
// (editor rico). Salva via PATCH /api/approvals/{id} e devolve a versão atualizada.
function EditModal({ item, onClose, onSaved }: { item: Approval; onClose: () => void; onSaved: (a: Approval) => void }) {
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

  // S4: usa o <Modal> do kit — ganha Esc, foco preso e scroll lock de graça.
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

      <label className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", display: "block", marginBottom: 4 }}>Tema</label>
      <input value={keyword} onChange={(e) => setKeyword(e.target.value)} placeholder="tema da peça"
        style={{ background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px", fontSize: ".95rem", width: "100%", marginBottom: 12 }} />

      <label className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", display: "block", marginBottom: 4 }}>Texto</label>
      <RichTextArea value={text} onChange={setText} placeholder="Texto da peça…" />

      {msg && <p className="txt" style={{ marginTop: 12, fontSize: ".95rem" }}>{msg}</p>}
    </Modal>
  );
}
