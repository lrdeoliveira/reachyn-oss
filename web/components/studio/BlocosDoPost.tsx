"use client";

// Blocos pequenos do passo Mídia do Estúdio: guia "Quando usar", referência da pesquisa, aviso de
// para onde vai a peça, textos das publicações, destino da próxima mídia e "Adicionar mídia a este post".

import { NET } from "@/components/NetworkPreview";
import { INP } from "@/components/ui/Etapas";
import { AutoTextarea } from "./AutoTextarea";
import { CARD as card, KEY, type Research } from "./tipos";

/** Guia de navegação da Mídia do post: o que se gera AQUI. */
export function QuandoUsar() {
  return (
    <div style={{ display: "flex", alignItems: "center", gap: 10, padding: "9px 14px", background: "rgba(226,74,49,.06)", border: "1px solid var(--line2)", borderRadius: 12 }}>
      <span style={{ fontSize: ".62rem", fontWeight: 800, letterSpacing: ".08em", textTransform: "uppercase", color: "var(--peach)", background: "rgba(226,74,49,.14)", border: "1px solid var(--red2)", padding: "3px 9px", borderRadius: 999, whiteSpace: "nowrap", flex: "none" }}>Quando usar</span>
      <span className="txt" style={{ fontSize: ".85rem", color: "var(--muted)" }}>Mídia <strong style={{ color: "var(--text)" }}>da publicação atual</strong> — imagem, clipe curto, GIF, logo ou música.</span>
    </div>
  );
}

// Card de Referência (resumo da pesquisa, editável) — reusado em Conteúdo e Mídia.
// Versão COMPACTA da referência pra aba Mídia: colapsada (caixa pequena) e expansível, pra
// não empurrar os controles de geração. Mesma edição (editRef/refDraft/salvarResumo).
export function ReferenciaCompacta({ research, editRef, setEditRef, refDraft, setRefDraft, refOpen, setRefOpen, busy, anyBusy, regerarResumo, salvarResumo }: {
  research: Research | null;
  editRef: boolean;
  setEditRef: (v: boolean) => void;
  refDraft: string;
  setRefDraft: (v: string) => void;
  refOpen: boolean;
  setRefOpen: React.Dispatch<React.SetStateAction<boolean>>;
  busy: string | null;
  anyBusy: boolean;
  regerarResumo: () => void;
  salvarResumo: () => void;
}) {
  if (!(research && (research.summary || research.answer))) return null;
  const inp = INP;
  return (
    <div style={card}>
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8 }}>
        <strong style={{ fontSize: ".9rem" }}>📋 Referência da pesquisa</strong>
        <div style={{ display: "flex", gap: 8 }}>
          {!editRef ? (<>
            <button className="btn edit xs" onClick={() => setRefOpen((o) => !o)}>{refOpen ? "Recolher" : "Expandir"}</button>
            {/* "Regerar resumo" vivia SÓ no card do step "content", que nenhuma rota renderiza —
                a feature existe no backend (/api/studio/resummarize) mas ficou inalcançável na UI.
                Ao remover o step morto, ela volta aqui em vez de ser apagada junto. */}
            {(research?.results?.length ?? 0) > 0 && (
              <button className="btn edit xs" disabled={anyBusy} onClick={regerarResumo}
                title="Regera o resumo com o roteirista escolhido no seletor, reusando as fontes já pesquisadas">
                {busy === "resum" ? "Regerando…" : "↻ Regerar"}
              </button>
            )}
            <button className="btn edit xs" onClick={() => { setRefDraft(research?.summary || research?.answer || ""); setEditRef(true); setRefOpen(true); }}>✏️ Editar</button>
          </>) : (<>
            <button className="btn edit xs" onClick={() => setEditRef(false)}>Cancelar</button>
            <button className="btn ok xs" disabled={anyBusy} onClick={salvarResumo}>{busy === "ref" ? "Salvando…" : "Salvar"}</button>
          </>)}
        </div>
      </div>
      {editRef ? (
        <AutoTextarea value={refDraft} onChange={setRefDraft} minHeight={140} style={{ ...inp, lineHeight: 1.55, fontFamily: "inherit", marginTop: 8 }} />
      ) : refOpen ? (
        // Texto SÓ quando expandido — colapsado mostra apenas o cabeçalho (a prévia cortada com
        // gradiente parecia "quebrada"; feedback do operador 2026-07-08).
        <p className="txt" style={{ whiteSpace: "pre-wrap", margin: "8px 0 0", color: "var(--muted)", fontSize: ".85rem" }}>{research?.summary || research?.answer}</p>
      ) : null}
    </div>
  );
}

/** Nas abas Criar: diz se a peça entra no post aberto ou só na Galeria. */
export function AvisoDestinoDaPeca({ draftId, keyword }: { draftId: string | null; keyword: string }) {
  return (
    <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap", padding: "9px 14px", border: "1px solid var(--line2)", borderRadius: 12, background: "var(--bg2)", fontSize: ".84rem" }}>
      {draftId && keyword
        ? <>📌 O que você criar aqui entra na galeria e no post <strong>{keyword}</strong>.
            <button type="button" className="btn edit xs"
              title="Criar sem ligar a nenhum post — a peça vai só pra galeria"
              onClick={() => { localStorage.removeItem(KEY); window.location.reload(); }}>Criar avulso</button></>
        : <>🗂️ O que você criar aqui vai para a <a href="/galeria">Galeria</a>. Para ligar a um post, abra o post na <a href="/esteira">Esteira</a>.</>}
    </div>
  );
}

/** O que vai ser publicado — textos gerados por rede (guia pra a mídia combinar com o post). */
export function TextosDasPublicacoes({ pubPlatforms, texts, textMeta, langOf }: {
  pubPlatforms: string[];
  texts: Record<string, string>;
  textMeta: Record<string, { grounding: number; rank?: number; flags: string[] }>;
  langOf: (p: string) => string;
}) {
  return (
    <div style={card}>
      <strong style={{ fontSize: ".9rem" }}>📝 Textos das publicações</strong>
      <p className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", margin: "4px 0 10px" }}>O que será publicado em cada rede — guia pra a mídia combinar com o post. Edite em <a href="/editar" style={{ color: "var(--peach)" }}>Conteúdo</a>.</p>
      <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
        {pubPlatforms.map((p) => (
          <details key={p} style={{ border: "1px solid var(--line)", borderRadius: 8, padding: "8px 12px", background: "var(--bg2)" }}>
            <summary style={{ cursor: "pointer", display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, fontSize: ".85rem" }}>
              <span style={{ display: "flex", alignItems: "center", gap: 6, textTransform: "capitalize", color: NET[p]?.color || "var(--text)" }}>
                {NET[p]?.name || p}
                <span style={{ fontSize: ".62rem", color: "var(--muted)", border: "1px solid var(--line)", borderRadius: 8, padding: "0 6px", lineHeight: "15px", textTransform: "none" }}>{langOf(p) === "en-US" ? "EN" : "PT"}</span>
              </span>
              {typeof textMeta[p]?.rank === "number" && (textMeta[p].rank as number) > 0 && (() => { const rk = textMeta[p].rank as number; const c = rk >= 0.5 ? "#22c55e" : rk >= 0.3 ? "#f59e0b" : "#ef4444"; return <span title="Aderência ao resumo (rank) — prioriza este texto nos prompts de mídia" style={{ fontSize: ".72rem", color: c, border: "1px solid " + c, borderRadius: 12, padding: "1px 8px" }}>rank {Math.round(rk * 100)}%</span>; })()}
            </summary>
            <p className="txt" style={{ whiteSpace: "pre-wrap", margin: "8px 0 0", fontSize: ".85rem" }}>{texts[p]}</p>
          </details>
        ))}
      </div>
    </div>
  );
}

/** 🎯 Destino da mídia — para quais redes a próxima geração se destina (vazio = todas). */
export function DestinoDaMidia({ pubPlatforms, mediaNets, setMediaNets, toggleMediaNet }: {
  pubPlatforms: string[];
  mediaNets: string[];
  setMediaNets: (v: string[]) => void;
  toggleMediaNet: (p: string) => void;
}) {
  return (
    <div style={card}>
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
        <strong style={{ fontSize: ".9rem" }}>🎯 Para quais redes é a próxima mídia?</strong>
        {mediaNets.length > 0 && (
          <button className="btn edit xs" onClick={() => setMediaNets([])}>Limpar (todas)</button>
        )}
      </div>
      <p className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", margin: "4px 0 10px" }}>
        A mídia gerada a seguir é anexada só às redes marcadas. Sem marcar nenhuma, ela serve <strong>todas</strong> as redes.
      </p>
      {pubPlatforms.length === 0 ? (
        <p className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", margin: 0 }}>Gere o texto das redes em <a href="/editar" style={{ color: "var(--peach)" }}>Conteúdo</a> para destinar mídia por rede. Por ora, toda mídia serve todas as redes.</p>
      ) : (
        <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
          {pubPlatforms.map((p) => {
            const on = mediaNets.includes(p);
            const c = NET[p]?.color || "var(--red)";
            return (
              <button key={p} type="button" onClick={() => toggleMediaNet(p)} className={on ? "chip sm on" : "chip sm"}>
                {NET[p]?.name || p}{on ? " ✓" : ""}
              </button>
            );
          })}
        </div>
      )}
    </div>
  );
}

/** MÍDIA DO POST (2026-12-05): aqui não se gera nada — junta-se ao post o que já foi criado
 *  nas abas do grupo Criar (tudo cai na Galeria). */
export function AdicionarMidiaAoPost({ draftId, onEscolher }: { draftId: string | null; onEscolher: () => void }) {
  return (
    <div style={card}>
      <strong style={{ fontSize: ".95rem" }}>➕ Adicionar mídia a este post</strong>
      <p className="txt" style={{ color: "var(--muted)", fontSize: ".8rem", margin: "4px 0 10px" }}>
        Escolha algo que já está na Galeria, suba um arquivo pronto ou crie uma peça nova — o que você criar com este post aberto já entra nele.
      </p>
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
        <button type="button" className="btn ok sm" disabled={!draftId}
          title={draftId ? "Pegar uma imagem ou vídeo da Galeria" : "Abra um post primeiro (Esteira ou Pesquisar)"}
          onClick={onEscolher}>🗂️ Escolher da Galeria</button>
        {([["/imagem", "🖼️ Imagem"], ["/imagem?modo=carrossel", "🎠 Carrossel"], ["/video", "🎬 Vídeo"], ["/video?modo=motion", "🎞️ Animar foto"], ["/video?modo=cortes", "✂️ Cortes"], ["/audio", "🎙️ Áudio"]] as const).map(([href, rot]) => (
          <a key={href} href={href} className="btn edit sm">{rot}</a>
        ))}
      </div>
    </div>
  );
}
