"use client";

// ✅ Passo Aprovar do Estúdio: abas por rede com o editor do texto ativo e a mídia daquela rede.

import { NET } from "@/components/NetworkPreview";
import { RichTextArea } from "@/components/RichTextArea";
import { TextModelSelect } from "@/components/TextModelSelect";
import { CARD as card, mediaNetsOf, type Media } from "./tipos";

export function PainelAprovar({ pubPlatforms, texts, media, previewNet, setPreviewNet, langOf, roteiristaSelect, textModel, setTextModel, busy, anyBusy, gerarTexto, salvarTexto, go, descartar }: {
  pubPlatforms: string[];
  texts: Record<string, string>;
  media: Media[];
  previewNet: string;
  setPreviewNet: (p: string) => void;
  /** Idioma efetivo de uma rede (escolha da rede ou padrão da conta). */
  langOf: (p: string) => string;
  /** Seletor "🎬 Roteirista do post" (ou null sem roteiristas). */
  roteiristaSelect: React.ReactNode;
  textModel: string;
  setTextModel: (v: string) => void;
  busy: string | null;
  anyBusy: boolean;
  gerarTexto: (p: string) => void;
  salvarTexto: (p: string, text: string) => void;
  go: (path: string) => void;
  /** Pergunta e descarta o rascunho. */
  descartar: () => void;
}) {
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 14, marginTop: 14 }}>
      <p className="sub">Revise e faça os ajustes finais antes de publicar. Veja ao lado como fica em cada rede. Selecione um trecho e use <strong>B</strong> pra deixar em negrito (ou <em>I</em> pra itálico).</p>
      {pubPlatforms.length === 0 ? (
        /* Sem legenda não há abas de rede — mas o rascunho pode ter mídia. Mostrar o vídeo/imagem
           AQUI é o que separa "falta o texto" de "carregou o rascunho errado / quebrou": sem isso
           a página vinha 100% vazia e parecia bug (era o caminho do Estúdio de Animação → Aprovar). */
        <div className="empty" style={{ ...card, color: "var(--muted)", textAlign: "center", lineHeight: 1.6 }}>
          Nenhum texto pra revisar ainda — um post precisa de <strong>legenda por rede</strong>.<br />Gere/escreva em <a href="/editar" style={{ color: "var(--peach)" }}>Texto e legendas</a>.
          {(() => {
            const m = media.filter((x) => !x.scene)[0];
            if (!m) return null;
            return (
              <div style={{ marginTop: 14 }}>
                <p style={{ fontSize: ".8rem", marginBottom: 8 }}>A mídia deste rascunho já está aqui — falta só a legenda:</p>
                {m.kind === "video"
                  ? <video controls src={m.url} style={{ width: "100%", maxWidth: 320, maxHeight: "46vh", objectFit: "contain", background: "#000", borderRadius: 12, display: "block", margin: "0 auto" }} />
                  /* eslint-disable-next-line @next/next/no-img-element */
                  : <img src={m.url} alt="" style={{ width: "100%", maxWidth: 320, borderRadius: 12, display: "block", margin: "0 auto" }} />}
              </div>
            );
          })()}
        </div>
      ) : (() => {
        const cur = previewNet && pubPlatforms.includes(previewNet) ? previewNet : pubPlatforms[0];
        // #4: mídia destinada à rede ATIVA (platforms vazio/ausente = serve todas).
        // Exclui as CENAS intermediárias da história (campo `scene`) — só o vídeo final entra.
        const curMedia = media.filter((m) => { if (m.scene) return false; const ns = mediaNetsOf(m); return ns.length === 0 || ns.includes(cur); });
        return (
          <div style={{ display: "flex", flexDirection: "column", gap: 14 }}>
            {/* abas de rede + editor da ativa (as próprias abas já são a pré-visualização por rede) */}
            <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
              <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
                {pubPlatforms.map((p) => {
                  const active = p === cur;
                  const hasText = !!(texts[p] && texts[p].trim());
                  return (
                    <button className={active ? "rede on" : "rede"} key={p} onClick={() => setPreviewNet(p)} title={"Editar " + p}
                      style={{ ["--rede" as string]: NET[p]?.color || "var(--line)" }}>
                      {hasText ? "● " : ""}{p}
                    </button>
                  );
                })}
              </div>
              <div style={card}>
                <div style={{ display: "flex", alignItems: "center", gap: 8, marginBottom: 8, flexWrap: "wrap" }}>
                  <strong style={{ textTransform: "capitalize" }}>{cur}</strong>
                  {/* #4: badge de idioma da rede (da #3) */}
                  <span style={{ fontSize: ".66rem", color: "var(--muted)", border: "1px solid var(--line)", borderRadius: 8, padding: "0 7px", lineHeight: "16px" }}>{langOf(cur) === "en-US" ? "EN" : "PT"}</span>
                  <div style={{ marginLeft: "auto", display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
                    {roteiristaSelect}
                    <TextModelSelect value={textModel} onChange={setTextModel} />
                    <button className="btn edit sm" disabled={anyBusy} onClick={() => gerarTexto(cur)}
                      title="Regera SÓ o texto desta rede com o roteirista escolhido — as outras redes ficam como estão">
                      {busy === "t-" + cur ? "Regerando…" : "↻ Regerar esta rede"}
                    </button>
                  </div>
                </div>
                <RichTextArea value={texts[cur] || ""} onChange={(v) => salvarTexto(cur, v)} placeholder="Ajuste o texto aqui..." />
              </div>
            </div>
            {/* #4: mídia DESTA rede (não toda a galeria) — é o que vai ao ar nesta rede */}
            {media.length > 0 && (
              <div style={card}>
                <strong style={{ fontSize: ".9rem", textTransform: "capitalize" }}>Mídia de {NET[cur]?.name || cur} ({curMedia.length})</strong>
                {curMedia.length === 0 ? (
                  <p className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", margin: "8px 0 0" }}>Nenhuma mídia destinada a esta rede. Defina o destino na aba <a href="/midia" style={{ color: "var(--peach)" }}>Mídia</a> (sem destino = serve todas).</p>
                ) : (
                  <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill,minmax(min(90px, 100%), 1fr))", gap: 6, marginTop: 8 }}>
                    {curMedia.map((m) => (
                      <div key={m.id} style={{ position: "relative" }}>
                        {m.kind === "image"
                          ? <img src={m.url} alt="" style={{ width: "100%", borderRadius: 6, display: "block" }} />
                          : <video src={m.url} style={{ width: "100%", borderRadius: 6 }} />}
                        {mediaNetsOf(m).length === 0 && <span style={{ position: "absolute", top: 3, left: 3, fontSize: ".58rem", color: "#fff", background: "rgba(0,0,0,.6)", borderRadius: 6, padding: "0 5px", lineHeight: "14px" }}>🌐 todas</span>}
                      </div>
                    ))}
                  </div>
                )}
              </div>
            )}
          </div>
        );
      })()}
      <div style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
        <button className="btn ok auto" onClick={() => go("/publicar")}>Aprovar e ir pra Publicar →</button>
        <button className="btn edit auto" onClick={() => go("/editar")}>✏️ Editar no editor completo</button>
        <button className="btn no auto" onClick={descartar}>✕ Rejeitar / descartar</button>
      </div>
    </div>
  );
}
