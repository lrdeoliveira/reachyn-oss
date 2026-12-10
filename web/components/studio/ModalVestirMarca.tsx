"use client";

// 🎨 "Vestir com a marca": compõe título, logo e CTA sobre uma imagem da galeria (next/og).

import { useFecharComEsc } from "@/components/ui/Modal";
import { INP } from "@/components/ui/Etapas";
import { CARD as card } from "./tipos";
import type { AcoesDaGaleria } from "./useAcoesDaGaleria";

/** Só é montado com uma imagem escolhida (`acoes.composeSrc`). */
export function ModalVestirMarca({ acoes, anyBusy }: { acoes: AcoesDaGaleria; anyBusy: boolean }) {
  const { composeSrc, setComposeSrc, composing, cForm, setCForm, cCarousel, setCCarousel, vestirMarca } = acoes;
  useFecharComEsc(() => { if (!composing) setComposeSrc(null); }, !!composeSrc);
  if (!composeSrc) return null;
  const inp = INP;
  return (
    <div onClick={() => !composing && setComposeSrc(null)} style={{ position: "fixed", inset: 0, background: "rgba(0,0,0,.6)", display: "flex", alignItems: "center", justifyContent: "center", zIndex: 50, padding: 16 }}>
      <div onClick={(e) => e.stopPropagation()} style={{ ...card, width: "100%", maxWidth: 520, display: "flex", flexDirection: "column", gap: 10 }}>
        <div style={{ display: "flex", gap: 12 }}>
          <img src={composeSrc.url} alt="" style={{ width: 96, height: 96, objectFit: "cover", borderRadius: 8 }} />
          <div style={{ flex: 1 }}>
            <strong>🎨 Vestir com a marca</strong>
            <p className="txt" style={{ margin: "4px 0 0", fontSize: ".8rem" }}>Compõe título, logo e CTA sobre esta imagem, no formato da rede — com a identidade da sua marca.</p>
          </div>
        </div>
        <select value={cForm.format} onChange={(e) => setCForm({ ...cForm, format: e.target.value })} style={inp}>
          <option value="feed">Feed 1:1 · Instagram/Facebook</option>
          <option value="retrato">Retrato 4:5 · Instagram/Pinterest</option>
          <option value="story">Story 9:16 · Reels/TikTok</option>
          <option value="paisagem">Paisagem 16:9 · YouTube/LinkedIn/X</option>
        </select>
        <label className="txt" style={{ display: "flex", alignItems: "center", gap: 8, fontSize: ".84rem" }}>
          <input type="checkbox" checked={cCarousel} onChange={(e) => setCCarousel(e.target.checked)} /> Carrossel — uma linha do título = um slide (pager 1/N, CTA no último)
        </label>
        <input placeholder="Etiqueta (ex: Oferta da semana)" value={cForm.kicker} onChange={(e) => setCForm({ ...cForm, kicker: e.target.value })} style={inp} maxLength={40} />
        <textarea placeholder={cCarousel ? "Um título por linha — cada linha vira um slide do carrossel" : "Título do post *"} value={cForm.titulo} onChange={(e) => setCForm({ ...cForm, titulo: e.target.value })} style={{ ...inp, minHeight: cCarousel ? 110 : 60, resize: "vertical" }} maxLength={cCarousel ? 1200 : 200} />
        <input placeholder="Subtítulo (opcional)" value={cForm.subtitulo} onChange={(e) => setCForm({ ...cForm, subtitulo: e.target.value })} style={inp} maxLength={300} />
        <input placeholder="Botão / CTA (ex: Peça agora)" value={cForm.cta} onChange={(e) => setCForm({ ...cForm, cta: e.target.value })} style={inp} maxLength={40} />
        <div style={{ display: "flex", gap: 8, justifyContent: "flex-end", marginTop: 4 }}>
          <button className="btn" onClick={() => setComposeSrc(null)} disabled={composing}>Cancelar</button>
          <button className="btn ok" onClick={vestirMarca} disabled={anyBusy || !cForm.titulo.trim()}>{composing ? "Compondo…" : "Compor post"}</button>
        </div>
      </div>
    </div>
  );
}
