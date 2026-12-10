"use client";

// ✂️ Shorts Clipper do Estúdio: vídeo longo → vários shorts legendados.

import { useState } from "react";
import { Film, Layers } from "lucide-react";
import { Campo, Etapa, GRADE, ICONE_CARD, RODAPE, SEL, INP } from "@/components/ui/Etapas";
import { sfetch } from "@/lib/api";
import { CARD as card, type ContextoMidia } from "./tipos";

export function CardCortes({ ctx, busy, anyBusy }: { ctx: ContextoMidia; busy: string | null; anyBusy: boolean }) {
  const { draftId, media, setMedia, adotarDraft, setBusy, setMsg, intervalo, jobs } = ctx;
  const [clipUrl, setClipUrl] = useState("");
  const [clipN, setClipN] = useState(3);
  async function clipar() {
    if (!clipUrl.trim()) return setMsg("❌ Cole a URL do vídeo longo (MP4) ou faça upload acima.");
    setBusy("clip"); setMsg(null);
    const before = media.length;
    const r = await sfetch("/api/studio/clip", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, videoUrl: clipUrl.trim(), n: clipN }) });
    const d = await r.json(); setBusy(null);
    if (!d.ok) return setMsg("❌ " + d.error);
    setMsg("✂️ " + d.message);
    // Sem post aberto o servidor cria um rascunho "cortes" — adota pra grade e o polling acharem.
    if (Array.isArray(d.media)) setMedia(d.media);
    const did = d.draftId || draftId; adotarDraft(d.draftId ? String(d.draftId) : undefined);
    const jobId = jobs.registerJob({ type: "draft-media", draftId: Number(did), baseline: before, href: "/galeria", label: `✂️ Clipes do vídeo longo` });
    let n = 0;
    let encerrado = false;
    const iv = intervalo(async () => {
      n++;
      const rr = await sfetch(`/api/studio/draft?id=${did}`).then((x) => x.json()).catch(() => null);
      if (encerrado) return;
      if (rr?.ok) { setMedia(rr.draft.media || []); if ((rr.draft.media || []).length > before) { encerrado = true; setMsg(`✅ ${(rr.draft.media || []).length - before} short(s) prontos na galeria!`); clearInterval(iv); return; } }
      if (n > 30) { encerrado = true; clearInterval(iv); }
    }, 18000, { jobId, onCancel: () => { encerrado = true; setMsg("Tarefa cancelada."); } });
  }
  return (
    <div style={{ ...card, borderColor: "rgba(124,58,237,.4)", display: "flex", flexDirection: "column", gap: 18 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
        <span style={{ ...ICONE_CARD, background: "rgba(124,58,237,.18)", color: "#a78bfa" }}><Film size={18} /></span>
        <strong style={{ fontSize: "1.02rem" }}>Cortes</strong>
      </div>
      <Etapa n={1} icone={Film} titulo="Vídeo longo" ajuda="Cole o endereço de um MP4, ou envie o arquivo em “+ Arquivar vídeo”, na barra abaixo">
        <input style={INP} placeholder="https://.../video-longo.mp4" value={clipUrl} onChange={(e) => setClipUrl(e.target.value)} />
      </Etapa>
      <Etapa n={2} icone={Layers} titulo="Quantos cortes" ajuda="A IA transcreve, acha os melhores trechos e corta em vertical">
        <div style={GRADE}>
          <Campo icone={Layers} rotulo="Cortes">
            <select value={clipN} onChange={(e) => setClipN(Number(e.target.value))} style={SEL}>
              {[1, 2, 3, 4, 5].map((k) => <option key={k} value={k}>{k} corte{k > 1 ? "s" : ""}</option>)}
            </select>
          </Campo>
        </div>
      </Etapa>
      <div style={RODAPE}>
        <button className="btn ok auto" disabled={anyBusy} onClick={clipar}><Film size={16} /> {busy === "clip" ? "Cortando…" : "Gerar cortes"}</button>
      </div>
    </div>
  );
}
