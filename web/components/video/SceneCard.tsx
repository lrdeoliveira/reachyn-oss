"use client";

// 🎴 CARTÃO DE CENA — o storyboard da aba /video com a MESMA cara do cartão da Montagem
// (aba /roteiro, components/roteiro/SceneNode.tsx): quadro/clipe em cima, texto no meio, botões
// no rodapé. pedido do dono (2026-08-05) por consistência entre as duas telas.
//
// REUSO x RÉPLICA — a decisão: o SceneNode NÃO foi importado. Ele é um nó do React Flow (recebe
// `NodeProps`, desenha `Handle`s de ligação, lê ações do `RoteiroCtx` e edita um `SceneData` do
// canvas) — usá-lo aqui obrigaria a montar meio canvas em volta de um storyboard que é uma lista.
// O que é de fato compartilhado (a casca visual: moldura, campo, botão, selo, altura da mídia)
// saiu do SceneNode pra `components/roteiro/cartaoCena.ts` e é IMPORTADO pelos dois — nada de CSS
// duplicado. A estrutura (cabeçalho → mídia → texto → rodapé) é replicada de propósito, porque os
// campos são outros: aqui manda a FRASE FALADA, com o contador de caracteres da régua de locução.

import { BarChart3, Check, Clapperboard, Download, Image as ImageIcon, Loader2, Undo2 } from "lucide-react";
import { cartaoBadge, cartaoBox, cartaoField, CARTAO_MIDIA_H } from "@/components/roteiro/cartaoCena";

/** Mesmo shape do beat da VideoStudio (a fonte é ela — aqui só se lê e edita). */
export type VoxBeat = {
  caption: string; script: string; image_prompt: string; image_prompt_b?: string;
  sfx?: string; clip_url?: string;
  // Estado do GERADOR ÚNICO de cena (gravado pelo servidor, nunca editado na tela): o quadro, a
  // aprovação dele (checkpoint obrigatório antes de animar) e a geração em curso.
  frame_url?: string; frame_b_url?: string; frame_ok?: boolean; pendente?: { tipo: "quadro" | "clip"; em: number } | null;
  // 🎞️ PAR de quadros (estilos que não são Vox): `image_prompt` é como a cena COMEÇA, `image_prompt_fim`
  // como ela TERMINA; o clipe é o movimento entre os dois. `frame_encadeado` = o início é o final da
  // cena anterior (continuidade), não uma imagem gerada à parte.
  image_prompt_fim?: string; frame_fim_url?: string; frame_encadeado?: boolean;
  // 🧊 CARD ANIMADO (fora do Vox): o roteiro marcou esta cena como dado desenhado ("grafico3d: ...",
  // "globo: A > B", "vidro: ..."). Sem quadro e sem aprovação: o clipe é o card, nas cores do canal.
  motion_dsl?: string;
};

const lblMini: React.CSSProperties = { fontSize: 10, color: "var(--muted)" };
// Selo sobre cada quadro do par (Início / Fim).
const rotuloQuadro: React.CSSProperties = {
  position: "absolute", left: 4, bottom: 4, fontSize: 9, padding: "1px 6px", borderRadius: 6,
  background: "rgba(0,0,0,.6)", color: "#fff", pointerEvents: "none", maxWidth: "calc(100% - 8px)",
};

export function SceneCard({
  beat, index, intervalo, maxChars, tamanho, travado, vox, encadeia = false, motorUsaFim = true, direto = false, onEditar, onQuadro, onAprovar, onAnimar,
}: {
  beat: VoxBeat;
  index: number;
  /** "00:00–00:06" — posição desta cena no filme. */
  intervalo: string;
  /** Teto de caracteres da fala (régua de locução) e o tamanho atual do script. */
  maxChars: number;
  tamanho: number;
  travado: boolean;
  /** Estilo Vox: a cena tem DUAS artes (cada metade da frase ganha a sua). Nos outros estilos a
   *  cena é UM plano só — mostrar dois campos ali prometeria uma densidade que não existe. */
  vox: boolean;
  /** Continuidade entre cenas ligada: o início das cenas 2+ é o final da anterior. */
  encadeia?: boolean;
  /** O motor de vídeo escolhido termina o clipe no quadro final? Falso = anima só do início (avisa no cartão). */
  motorUsaFim?: boolean;
  /** 🎭 "Direto do personagem": sem quadro, o clipe sai das imagens do personagem — anima sem aprovar. */
  direto?: boolean;
  onEditar: (campo: keyof VoxBeat, valor: string) => void;
  /** 1) gera (ou regera) o quadro  2) aprova/desfaz a aprovação  3) anima o quadro aprovado. */
  onQuadro: () => void;
  onAprovar: (aprovado: boolean) => void;
  onAnimar: () => void;
}) {
  const estourou = tamanho > maxChars;
  // PAR de quadros: só fora do Vox, só quando o roteiro trouxe como a cena termina e só quando o
  // motor de vídeo usa o quadro final (senão é quadro único, sem cobrar um fim que seria ignorado).
  const par = !vox && motorUsaFim && !!(beat.image_prompt_fim ?? "").trim();
  const continua = par && encadeia && index > 0;
  const gerando = !!beat.pendente;
  const geraQuadro = beat.pendente?.tipo === "quadro";
  const temQuadro = !!beat.frame_url;
  const temPar = temQuadro && !!beat.frame_fim_url;
  const aprovado = temQuadro && !!beat.frame_ok;
  const semQuadro = direto && !temQuadro;
  const card = !vox && !!(beat.motion_dsl ?? "").trim();
  // O botão do PRÓXIMO passo da cena fica em destaque: gerar o quadro → aprovar → animar. Com o
  // clipe pronto nada se destaca (a cena está feita; refazer é escolha, não o caminho).
  const proximo: "quadro" | "aprovar" | "animar" | "" = card ? (beat.clip_url ? "" : "animar") : semQuadro ? (beat.clip_url ? "" : "animar") : !temQuadro ? "quadro" : !aprovado ? "aprovar" : !beat.clip_url ? "animar" : "";
  const status = gerando ? "clip" : beat.clip_url ? "done" : "idle";
  const statusLabel = gerando
    ? (geraQuadro ? "gerando quadro…" : card ? "renderizando card…" : "animando…")
    : beat.clip_url ? "pronta" : card ? "card a gerar" : aprovado ? (par ? "quadros aprovados" : "quadro aprovado") : temQuadro ? (par && !temPar ? "falta o quadro final" : par ? "quadros a aprovar" : "quadro a aprovar") : semQuadro ? "direto do personagem" : "rascunho";

  return (
    <div style={{ ...cartaoBox, display: "flex", flexDirection: "column" }}>
      {/* cabeçalho — nº da cena, intervalo no filme e o estado da geração */}
      <div style={{ display: "flex", alignItems: "center", gap: 6, padding: "8px 10px", borderBottom: "1px solid var(--line)" }}>
        <strong style={{ fontSize: 12 }}>Cena {index + 1}</strong>
        <span style={lblMini} title="Posição desta cena no filme">{intervalo}</span>
        <span style={{ marginLeft: "auto", ...cartaoBadge(status) }}>{statusLabel}</span>
      </div>

      {/* mídia — o clipe desta cena quando existe; senão o QUADRO (o que será animado). */}
      <div style={{ position: "relative", height: CARTAO_MIDIA_H, background: "var(--bg)", display: "flex", alignItems: "center", justifyContent: "center" }}>
        {beat.clip_url && !gerando ? (
          <video src={beat.clip_url} controls preload="metadata"
            style={{ width: "100%", height: "100%", objectFit: "contain", background: "var(--bg)" }} />
        ) : temQuadro ? (
          <div style={{ display: "flex", gap: 2, width: "100%", height: "100%" }}>
            <div style={{ position: "relative", flex: 1, minWidth: 0, height: "100%" }}>
              <img src={beat.frame_url} alt={par ? `Quadro inicial da cena ${index + 1}` : `Quadro da cena ${index + 1}`}
                style={{ width: "100%", height: "100%", objectFit: "contain", background: "var(--bg)", outline: aprovado ? "2px solid var(--green)" : "none", outlineOffset: -2 }} />
              {par && <span style={rotuloQuadro} title={beat.frame_encadeado ? "O início é o quadro final da cena anterior." : undefined}>{beat.frame_encadeado ? "Início · continua da cena anterior" : "Início"}</span>}
            </div>
            {/* Quadro FINAL do par: como a cena termina; o clipe vai do início até aqui. */}
            {beat.frame_fim_url && (
              <div style={{ position: "relative", flex: 1, minWidth: 0, height: "100%" }}>
                <img src={beat.frame_fim_url} alt={`Quadro final da cena ${index + 1}`}
                  style={{ width: "100%", height: "100%", objectFit: "contain", background: "var(--bg)", outline: aprovado ? "2px solid var(--green)" : "none", outlineOffset: -2 }} />
                <span style={rotuloQuadro}>Fim</span>
              </div>
            )}
            {/* 2ª arte (Vox): narra a 2ª metade da frase; é aprovada junto com o quadro. */}
            {beat.frame_b_url && (
              <img src={beat.frame_b_url} alt={`2ª arte da cena ${index + 1}`} title="2ª arte: entra na 2ª metade da frase"
                style={{ flex: 1, minWidth: 0, height: "100%", objectFit: "contain", background: "var(--bg)", outline: aprovado ? "2px solid var(--green)" : "none", outlineOffset: -2 }} />
            )}
          </div>
        ) : card ? (
          <span style={{ color: "var(--muted)", fontSize: 11, padding: 12, textAlign: "center" }}>
            {gerando ? "" : <><BarChart3 size={18} style={{ display: "block", margin: "0 auto 4px" }} />Card animado: {beat.motion_dsl}</>}
          </span>
        ) : (
          <span style={{ color: "var(--muted)", fontSize: 11 }}>{gerando ? "" : "sem quadro — gere o quadro primeiro"}</span>
        )}
        {gerando && (
          <div style={{ position: "absolute", inset: 0, display: "grid", placeItems: "center", background: "rgba(0,0,0,.45)" }}>
            <Loader2 size={22} className="spin" style={{ color: "var(--peach)" }} />
          </div>
        )}
      </div>

      {/* texto da cena — título curto + a FRASE FALADA (com o contador da régua) + ilustrações */}
      <div style={{ display: "grid", gap: 6, padding: 10 }}>
        <input value={beat.caption} onChange={(e) => onEditar("caption", e.target.value)}
          placeholder="Título curto do capítulo (5-10 palavras)"
          style={{ ...cartaoField, color: "var(--muted)" }} />
        <textarea value={beat.script} onChange={(e) => onEditar("script", e.target.value)} rows={3}
          placeholder="A frase falada desta cena"
          // 🔴 Estourou o teto: a borda avisa no campo que está sendo editado, não só no contador.
          style={{ ...cartaoField, ...(estourou ? { borderColor: "var(--red)" } : {}) }} />
        <span
          style={{
            alignSelf: "flex-end", fontSize: 10,
            color: estourou ? "var(--red)" : "var(--muted)",
            fontWeight: estourou ? 600 : 400,
          }}
          title={`A frase é FALADA na cena. Acima de ${maxChars} caracteres não cabe e o áudio é cortado no meio.`}>
          {tamanho}/{maxChars}{estourou ? " · não cabe na cena" : ""}
        </span>
        {card && (
          <label style={{ display: "grid", gap: 2 }}>
            <span style={lblMini}>Card animado (apague para virar cena filmada)</span>
            <input value={beat.motion_dsl ?? ""} onChange={(e) => onEditar("motion_dsl", e.target.value)}
              placeholder="grafico3d: 2023 12, 2024 30 · globo: São Paulo > Lisboa · vidro: Tese | complemento"
              style={{ ...cartaoField, color: "var(--muted)" }} />
          </label>
        )}
        <details>
          <summary style={{ ...lblMini, cursor: "pointer" }}>{vox ? "ilustrações deste capítulo (2)" : par ? "quadros desta cena (início → fim)" : "imagem desta cena"}</summary>
          {continua ? (
            <span style={{ ...lblMini, display: "block", marginTop: 4 }}>Início: continua do quadro final da cena anterior.</span>
          ) : (
            <textarea value={beat.image_prompt} onChange={(e) => onEditar("image_prompt", e.target.value)} rows={2}
              placeholder={vox ? "1ª metade da frase" : par ? "Como a cena COMEÇA" : "O que aparece na tela nesta cena"}
              style={{ ...cartaoField, marginTop: 4, color: "var(--muted)" }} />
          )}
          {par && (
            <textarea value={beat.image_prompt_fim ?? ""} onChange={(e) => onEditar("image_prompt_fim", e.target.value)} rows={2}
              placeholder="Como a cena TERMINA depois da ação — mesmo cenário e personagem"
              style={{ ...cartaoField, marginTop: 4, color: "var(--muted)" }} />
          )}
          {vox && (
            <textarea value={beat.image_prompt_b ?? ""} onChange={(e) => onEditar("image_prompt_b", e.target.value)} rows={2}
              placeholder="2ª metade da frase — outra coisa, não a mesma cena variada"
              style={{ ...cartaoField, marginTop: 4, color: "var(--muted)" }} />
          )}
        </details>
      </div>


      {/* RODAPÉ — os 3 passos da cena, sempre na base do cartão: quadro → aprovar → animar. O
          "animar" só liga com o quadro aprovado (checkpoint obrigatório: o quadro custa pouco, o
          clipe custa caro). */}
      <div style={{ display: "flex", gap: 6, padding: 10, paddingTop: 0, marginTop: "auto", flexWrap: "wrap" }}>
        {card ? (
          <button type="button" className={proximo === "animar" ? "btn ok xs" : "btn edit xs"} style={{ flex: 2 }}
            disabled={travado || gerando} onClick={onAnimar}
            title="Renderiza o card desta cena nas cores do canal. Não usa IA de vídeo e não gasta crédito.">
            <BarChart3 size={13} /> {gerando ? "Renderizando…" : beat.clip_url ? "Refazer card" : "Gerar card"}
          </button>
        ) : (<>
        <button type="button" className={proximo === "quadro" ? "btn ok xs" : "btn edit xs"} style={{ flex: 1 }}
          disabled={travado || gerando} onClick={onQuadro}
          title={par
            ? (temQuadro ? "Refaz o início e o fim desta cena (derruba a aprovação e o clipe dela)." : continua ? "Gera o quadro final desta cena — o início é o final da anterior." : "Gera o início e o fim desta cena — barato; confira antes de animar.")
            : (temQuadro ? "Refaz SÓ o quadro desta cena (derruba a aprovação e o clipe dela)." : "Gera o quadro desta cena — barato; confira antes de animar.")}>
          <ImageIcon size={13} /> {geraQuadro ? "Gerando…" : temQuadro ? (par ? "Refazer quadros" : "Refazer quadro") : (par ? "Gerar quadros" : "Gerar quadro")}
        </button>
        {temQuadro && (
          <button type="button" className={proximo === "aprovar" ? "btn ok xs" : "btn edit xs"} style={{ flex: 1 }}
            disabled={travado || gerando} onClick={() => onAprovar(!aprovado)}
            title={aprovado ? "Tirar a aprovação (a animação desliga)." : par ? "Aprovar o par início → fim — libera a animação da cena." : "Aprovar este quadro — libera a animação da cena."}>
            {aprovado ? <><Undo2 size={13} /> Desaprovar</> : <><Check size={13} /> {par ? "Aprovar quadros" : "Aprovar quadro"}</>}
          </button>
        )}
        <button type="button" className={proximo === "animar" ? "btn ok xs" : "btn edit xs"} style={{ flex: 1 }}
          disabled={travado || gerando || (!aprovado && !semQuadro)} onClick={onAnimar}
          title={semQuadro
            ? "Gera o clipe direto das imagens do personagem, sem o quadro (1 clipe)."
            : !aprovado
            ? (par ? "Aprove os quadros antes de animar." : "Aprove o quadro antes de animar.")
            : beat.clip_url ? "Refaz SÓ o clipe desta cena, a partir do quadro aprovado." : "Anima o quadro aprovado (1 clipe)."}>
          <Clapperboard size={13} /> {gerando && !geraQuadro ? "Animando…" : beat.clip_url ? "Reanimar" : "Animar"}
        </button>
        </>)}
        {/* EXPORTAR = baixar o clipe desta cena (pra edição externa). */}
        {beat.clip_url ? (
          <a href={beat.clip_url} target="_blank" rel="noreferrer" download
            className="btn edit xs" style={{ flex: 1 }} title="Baixar o clipe desta cena">
            <Download size={13} /> Exportar
          </a>
        ) : (
          <span className="btn edit xs" style={{ flex: 1 }} title="Anime a cena antes de exportar">
            <Download size={13} /> Exportar
          </span>
        )}
      </div>
    </div>
  );
}
