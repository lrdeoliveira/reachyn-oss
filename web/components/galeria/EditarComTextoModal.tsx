"use client";

// ✏️ EDITAR COM TEXTO — "tire o poste", "troque o fundo por uma praia". A imagem da galeria vai
// como referência (i2i) e o texto é a ORDEM de mudança. Morava na aba Imagem até 2026-12-05;
// veio pra Galeria porque editar é coisa de peça que JÁ existe (a aba Imagem só cria).
//
// O resultado entra como mídia NOVA no mesmo rascunho da original (via /api/studio/adopt) — a
// original fica. `anchorIdentity` fica FORA de propósito: em edição o usuário quer justamente
// alterar o sujeito, e travar a identidade brigaria com o pedido.

import { useEffect, useState } from "react";
import { Console, Engine, sfetch, type GenModelInfo } from "@/lib/api";
import { marcaMotor, nomeModelo, rotuloModelo } from "@/lib/motor";
import { useFecharComEsc } from "@/components/ui/Modal";

const ASPECTS: [string, string][] = [
  ["1:1", "Quadrado 1:1"], ["4:5", "Retrato 4:5"], ["9:16", "Retrato 9:16"], ["3:4", "Retrato 3:4"],
  ["16:9", "Paisagem 16:9"], ["4:3", "Paisagem 4:3"],
];

const campo: React.CSSProperties = {
  background: "var(--bg)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 10,
  padding: "9px 10px", fontSize: ".86rem", fontFamily: "inherit",
};

export function EditarComTextoModal({ url, draftId, onClose, onDone }: {
  url: string;
  draftId: number;
  onClose: () => void;
  onDone: () => void;
}) {
  useFecharComEsc(onClose);
  const [ordem, setOrdem] = useState("");
  const [aspect, setAspect] = useState("1:1");
  const [modelos, setModelos] = useState<GenModelInfo[]>([]);
  const [modelo, setModelo] = useState("");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState("");

  // Só modelo que ACEITA referência sabe editar (`refs_max >= 1`). O catálogo já vem filtrado pela
  // chave "Onde rodar" (cabeçalho X-Maquina).
  useEffect(() => {
    Console.imageModels()
      .then((r) => {
        const ok = (r.data ?? []).filter((m) => (m.refs_max ?? 0) >= 1)
          .sort((a, b) => (a.cost_credits ?? 0) - (b.cost_credits ?? 0));
        setModelos(ok);
        if (ok[0]) setModelo(ok[0].slug);
      })
      .catch(() => {});
  }, []);

  async function enviar() {
    const t = ordem.trim();
    if (!t) return setMsg("Diga o que mudar na imagem.");
    if (!modelo) return setMsg("Nenhum motor de edição disponível no catálogo.");
    setBusy(true);
    setMsg("");
    try {
      const d = await Engine.image({ prompt: t, aspect, model: modelo, imageUrls: [url] });
      const nova = (d as { url?: string })?.url ?? "";
      if (!nova) throw new Error("O motor não devolveu imagem.");
      const r = await sfetch("/api/studio/adopt", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ url: nova, draftId }),
      });
      const a = await r.json().catch(() => null);
      if (!r.ok || !a?.ok) throw new Error("Editei, mas não consegui salvar na galeria.");
      onDone();
      onClose();
    } catch (e) {
      setMsg(e instanceof Error ? e.message : "Erro ao editar a imagem.");
      setBusy(false);
    }
  }

  return (
    <div onClick={onClose}
      style={{ position: "fixed", inset: 0, zIndex: 1100, background: "rgba(0,0,0,.86)", display: "flex", alignItems: "center", justifyContent: "center", padding: 16 }}>
      <div onClick={(e) => e.stopPropagation()}
        style={{ background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 14, padding: 18, width: "min(560px, 100%)", display: "flex", flexDirection: "column", gap: 12, maxHeight: "90vh", overflow: "auto" }}>
        <strong style={{ fontSize: "1rem" }}>✏️ Editar com texto</strong>
        <p className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", margin: 0 }}>
          Diga o que mudar. A versão editada entra na galeria ao lado da original, que fica guardada.
        </p>
        <img src={url} alt="" style={{ width: "100%", maxHeight: 260, objectFit: "contain", borderRadius: 10, background: "var(--bg)" }} />
        <textarea value={ordem} onChange={(e) => setOrdem(e.target.value)} rows={3} disabled={busy}
          placeholder="Ex.: tire o poste do fundo e deixe o céu azul"
          style={{ ...campo, width: "100%", resize: "vertical" }} />
        <div style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
          <label className="txt" style={{ display: "flex", flexDirection: "column", gap: 4, fontSize: ".78rem" }}>
            Motor
            <select value={modelo} onChange={(e) => setModelo(e.target.value)} disabled={busy} style={campo}>
              {modelos.length === 0 && <option value="">Nenhum motor de edição</option>}
              {modelos.map((m) => (
                <option key={m.slug} value={m.slug}>
                  {rotuloModelo(m)}{m.cost_credits != null ? ` · ${m.cost_credits} créd` : ""}
                </option>
              ))}
            </select>
          </label>
          <label className="txt" style={{ display: "flex", flexDirection: "column", gap: 4, fontSize: ".78rem" }}>
            Proporção
            <select value={aspect} onChange={(e) => setAspect(e.target.value)} disabled={busy} style={campo}>
              {ASPECTS.map(([v, r]) => <option key={v} value={v}>{r}</option>)}
            </select>
          </label>
        </div>
        {msg && <div className="err" style={{ margin: 0 }}>{msg}</div>}
        <div style={{ display: "flex", gap: 8, justifyContent: "flex-end" }}>
          <button type="button" className="btn" onClick={onClose} disabled={busy}>Cancelar</button>
          <button type="button" className="btn ok" onClick={enviar} disabled={busy || !modelo}>
            {busy ? "Editando…" : "Editar"}
          </button>
        </div>
      </div>
    </div>
  );
}
