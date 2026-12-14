"use client";

// 🗂️ Grade das peças desta sessão (passo Mídia): filtro por rede, barra de arquivar/atualizar/limpar
// e as ações de cada peça (melhorar, fundo, ajustes, vestir com a marca, cor, thumbnail, dublar, Assets).

import { AvisoAcabamento } from "@/components/AvisoAcabamento";
import { NET } from "@/components/NetworkPreview";
import { EASYAPPS, easyAppDe } from "@/lib/easyapps";
import { GRADE_OPTIONS } from "@/lib/effects";
import { imageStyleLabel } from "@/lib/imageStyles";
import { CARD as card, STYLE_LABELS, mediaNetsOf, tipoDaSecao, type Media, type Personagem, type SecaoMidia } from "./tipos";
import type { AcoesDaGaleria } from "./useAcoesDaGaleria";

export function GradeDeMidia({ secao, media, pubPlatforms, galleryFilter, setGalleryFilter, personagens, acoes, busy, anyBusy, draftId }: {
  draftId?: string | number | null;
  secao?: SecaoMidia;
  media: Media[];
  pubPlatforms: string[];
  galleryFilter: string;
  setGalleryFilter: (p: string) => void;
  personagens: Personagem[];
  acoes: AcoesDaGaleria;
  busy: string | null;
  anyBusy: boolean;
}) {
  const {
    editCosts, enhancing, ajuste, setAjuste, ajusteChar, setAjusteChar,
    upload, refreshMedia, limparMidia, dublar, excluirMidia, enhanceMidia, easyappMidia, salvarNosAssets, filtrarMidia, gerarThumb, abrirCompor,
  } = acoes;
  return (
    <>
      {/* Filtro da galeria por rede (só quando há redes com texto e mídia gerada) */}
      {media.length > 0 && pubPlatforms.length > 0 && (
        <div style={{ display: "flex", gap: 6, flexWrap: "wrap", alignItems: "center" }}>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", marginRight: 2 }}>Filtrar galeria:</span>
          {["", ...pubPlatforms].map((p) => {
            const on = galleryFilter === p;
            return (
              <button key={p || "all"} type="button" onClick={() => setGalleryFilter(p)} className={on ? "chip sm on" : "chip sm"}>
                {p ? (NET[p]?.name || p) : "Todas"}
              </button>
            );
          })}
        </div>
      )}
      {/* 🗂️ Barra da galeria desta sessão — arquivar um arquivo pronto, recarregar e limpar.
          Mora AQUI (colada na grade que ela manipula) e não no card de geração de Imagem. */}
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", marginRight: 2 }}>Mídias desta sessão:</span>
        <label className="btn edit sm" title="Envia um arquivo pronto do computador direto pra esta galeria — não gera nada.">+ Arquivar imagem<input type="file" accept="image/*" style={{ display: "none" }} onChange={(e) => e.target.files?.[0] && upload("image", e.target.files[0])} /></label>
        <label className="btn edit sm" title="Envia um vídeo pronto do computador direto pra esta galeria — não gera nada.">+ Arquivar vídeo<input type="file" accept="video/*" style={{ display: "none" }} onChange={(e) => e.target.files?.[0] && upload("video", e.target.files[0])} /></label>
        <button className="btn edit sm" onClick={refreshMedia}>↻ Atualizar</button>
        {media.length > 0 && <button className="btn no sm" onClick={limparMidia} title="Limpar as mídias desta sessão da galeria">🧹 Limpar</button>}
      </div>
      <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill,minmax(min(180px, 100%), 1fr))", gap: 14 }}>
        {media.length === 0 && <span className="txt" style={{ gridColumn: "1 / -1", color: "var(--muted)" }}>Nenhuma mídia. Gere com IA acima, ou use &quot;+ Arquivar&quot; pra subir um arquivo pronto.</span>}
        {/* Na aba Carrossel os slides já aparecem no próprio carrossel (com Refazer e Melhorar):
            repeti-los aqui embaixo fazia cada slide surgir duas vezes na mesma tela (2026-12-10). */}
        {media.filter((m) => tipoDaSecao(secao, m.kind)).filter((m) => !(secao === "carrossel" && m.style === "carrossel")).filter((m) => { if (!galleryFilter) return true; const ns = mediaNetsOf(m); return ns.length === 0 || ns.includes(galleryFilter); }).map((m) => (
          <div key={m.id} style={{ ...card, padding: 8, position: "relative" }}>
            <button className="sobre-midia" onClick={() => excluirMidia(m.id)} title="Excluir" style={{ position: "absolute", top: 6, right: 6, zIndex: 5 }}>✕</button>
            {m.kind === "image" ? <img src={m.url} alt="" style={{ width: "100%", borderRadius: 8, display: "block" }} /> : m.kind === "audio" ? <audio src={m.url} controls style={{ width: "100%", marginTop: 26 }} /> : <video src={m.url} controls preload="metadata" style={{ width: "100%", borderRadius: 8 }} />}
            {m.style && <div style={{ textAlign: "center", fontSize: ".72rem", color: "var(--muted)", marginTop: 5 }}>{STYLE_LABELS[m.style] || imageStyleLabel(m.style)}</div>}
            <AvisoAcabamento item={m} draftId={draftId} aoAtualizar={() => void refreshMedia()} />
            {/* Badge de destino: redes a que esta mídia se destina (ou "todas") */}
            <div style={{ display: "flex", flexWrap: "wrap", gap: 3, justifyContent: "center", marginTop: 5 }}>
              {mediaNetsOf(m).length === 0
                ? <span style={{ fontSize: ".64rem", color: "var(--muted)", border: "1px solid var(--line)", borderRadius: 10, padding: "0 7px", lineHeight: "16px" }}>🌐 todas as redes</span>
                : mediaNetsOf(m).map((p) => { const c = NET[p]?.color || "var(--red)"; return <span key={p} style={{ fontSize: ".64rem", color: c, border: "1px solid " + c, borderRadius: 10, padding: "0 7px", lineHeight: "16px", textTransform: "capitalize" }}>{NET[p]?.name || p}</span>; })}
            </div>
            {m.kind === "image" && (m.style !== "gif") && <div style={{ display: "flex", gap: 4, marginTop: 6 }}>
              <button className="btn edit xs" style={{ flex: 1 }} disabled={anyBusy} onClick={() => enhanceMidia(m, "upscale")} title="Dobra a resolução recriando detalhes (no Jetson, leva uns 4 minutos; não feche a página)">{enhancing === `upscale:${m.id}` ? "Melhorando… ~4 min" : `✨ Melhorar${editCosts.upscale != null ? ` ${editCosts.upscale}` : ""}`}</button>
              <button className="btn edit xs" style={{ flex: 1 }} disabled={anyBusy} onClick={() => enhanceMidia(m, "remove_bg")} title="Remove o fundo (PNG transparente)">{enhancing === `remove_bg:${m.id}` ? "…" : `✂️ Fundo${editCosts.remove_bg != null ? ` ${editCosts.remove_bg}` : ""}`}</button>
            </div>}
            {/* ⚡ EasyApps 1-clique (aba Rápido): reiluminar / trocar o fundo do produto (i2i, preserva o sujeito). */}
            {m.kind === "image" && (m.style !== "gif") && <div style={{ display: "flex", gap: 4, marginTop: 4 }}>
              {/* Um seletor no lugar de 2 botões fixos: a grade oferecia só relight e
                  product_bg, sem parâmetro, enquanto o Rápido tinha as 5 com parâmetro.
                  Agora as duas telas leem o MESMO catálogo (lib/easyapps). */}
              <select value="" disabled={anyBusy} onChange={(e) => { if (e.target.value) setAjuste({ id: m.id, kind: e.target.value, valor: "" }); }} style={{ flex: 1, padding: "5px 6px", fontSize: ".72rem", background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 8 }} title="Ajustes de 1 clique nesta imagem (reiluminar, trocar fundo, trocar roupa, detalhar rosto)">
                <option value="">{enhancing.endsWith(`:${m.id}`) ? "Processando…" : "🎛️ Ajustar…"}</option>
                {EASYAPPS.map((e) => <option key={e.kind} value={e.kind}>{e.label}</option>)}
              </select>
            </div>}
            {ajuste?.id === m.id && (() => {
              const cfg = easyAppDe(ajuste.kind);
              const faltaChar = Boolean(cfg?.precisaPersonagem) && !ajusteChar;
              return (
                <div style={{ display: "flex", flexDirection: "column", gap: 5, marginTop: 5, padding: 7, borderRadius: 8, border: "1px dashed var(--line)" }}>
                  <span className="txt" style={{ fontSize: ".72rem", color: "var(--peach)" }}>{cfg?.label}</span>
                  {cfg?.precisaPersonagem && (
                    <select value={ajusteChar} onChange={(e) => setAjusteChar(e.target.value)} style={{ padding: "4px 6px", fontSize: ".72rem", background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 6 }}>
                      <option value="">Escolha o personagem…</option>
                      {personagens.map((c) => <option key={c.id} value={String(c.id)}>{c.name}</option>)}
                    </select>
                  )}
                  {cfg?.paramKey && (
                    <input value={ajuste.valor} onChange={(e) => setAjuste({ ...ajuste, valor: e.target.value })} placeholder={cfg.paramLabel} style={{ padding: "4px 6px", fontSize: ".72rem", background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 6 }} />
                  )}
                  <div style={{ display: "flex", gap: 4 }}>
                    <button className="btn ok xs" style={{ flex: 1 }} disabled={anyBusy || faltaChar} title={faltaChar ? "Trocar roupa exige um personagem da sua biblioteca" : undefined}
                      onClick={() => { const a = ajuste; setAjuste(null); easyappMidia(m, a.kind, a.valor); }}>Aplicar</button>
                    <button className="btn edit xs" onClick={() => setAjuste(null)}>✕</button>
                  </div>
                </div>
              );
            })()}
            {m.kind === "image" && m.style !== "gif" && !m.composed && <button className="btn edit xs" style={{ width: "100%", marginTop: 4 }} onClick={() => abrirCompor(m)} title="Compõe título, logo e CTA sobre a imagem, no formato da rede">🎨 Vestir com a marca</button>}
            {/* 🎨 F2 — filtro Instagram na FOTO (2 créd): gera uma NOVA imagem filtrada na galeria. */}
            {/* Mesmo catálogo do 🎨 Cor do card, de propósito: é a MESMA cor. A diferença é
                QUANDO — lá entra junto da geração (incluso); aqui é uma operação nova sobre
                uma imagem pronta, gera outro arquivo e por isso cobra. O rótulo diz isso,
                senão parecem dois recursos diferentes com preços inexplicavelmente distintos. */}
            {m.kind === "image" && m.style !== "gif" && (
              <select value="" disabled={anyBusy} onChange={(e) => { if (e.target.value) filtrarMidia(m, e.target.value); }} style={{ width: "100%", marginTop: 4, padding: "5px 6px", fontSize: ".74rem", background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 8 }} title="Troca a cor DESTA imagem já pronta e salva como uma nova (a original fica). Na geração, a mesma cor sai inclusa pelo seletor 🎨 Cor.">
                <option value="">{enhancing === `filter:${m.id}` ? "Aplicando cor…" : "🎨 Trocar a cor…"}</option>
                {GRADE_OPTIONS.filter(([v]) => v !== "natural").map(([v, label]) => <option key={v} value={v}>{label}</option>)}
              </select>
            )}
            {m.kind === "video" && <button className="btn edit xs" style={{ width: "100%", marginTop: 6 }} disabled={anyBusy} onClick={() => gerarThumb(m.url)}>{busy === "thumb" ? "..." : "🖼️ Gerar thumbnail"}</button>}
            {m.kind === "video" && <div style={{ display: "flex", gap: 4, marginTop: 4 }}>
              <button className="btn edit xs" style={{ flex: 1 }} disabled={anyBusy} onClick={() => dublar(m.url, "en")} title="Dublar para inglês">🌎 EN</button>
              <button className="btn edit xs" style={{ flex: 1 }} disabled={anyBusy} onClick={() => dublar(m.url, "es")} title="Dublar para espanhol">🌎 ES</button>
            </div>}
            {(m.kind === "image" || m.kind === "video") && m.style !== "gif" && <button className="btn edit xs" style={{ width: "100%", marginTop: 4 }} disabled={anyBusy} onClick={() => salvarNosAssets(m)} title="Guardar no Hub Meus Assets pra reusar depois">⭐ Salvar nos Assets</button>}
          </div>
        ))}
      </div>
    </>
  );
}
