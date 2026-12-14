"use client";

// 💬 ESTILO DA LEGENDA QUEIMADA — painel restaurado da poda de 2026-07-23 (existia no Studio
// antigo; o engine nunca deixou de aceitar os campos, mas a UI e o repasse do console se
// perderam). Agora como componente próprio, com duas melhorias sobre o original:
//   1. PERSISTÊNCIA: o estilo escolhido fica no localStorage — configura uma vez, vale sempre.
//   2. Reutilizável: qualquer tela com legenda (Vídeo hoje, Montagem amanhã) usa o mesmo painel.
//      Desde 2026-12-10 o Estúdio (card de Vídeo) também usa esta peça, em vez de uma cópia dela;
//      a linha de animação da legenda, que só existe lá, entra pelo `children`.
//
// A prévia mostra SÓ a legenda (desde 2026-12-10, sem o quadro que imitava o vídeo), com a fonte na
// MESMA régua da legenda queimada no ffmpeg-service (FontSize sobre PlayRes 288).

import { useMemo } from "react";
import { lerArmazenado, useArmazenado } from "@/lib/navegador";
import { SEL_SM } from "@/components/ui/Etapas";

export type EstiloLegendaState = {
  pos: string;         // bottom | middle | top
  size: number;        // fonte 12..56 (régua PlayRes 288)
  color: string;       // cor do texto (#RRGGBB)
  border: number;      // espessura do contorno 1..10
  borderColor: string; // cor do contorno
  font: string;        // sans|serif|mono|dejavu|dejavu-serif|noto
  opacity: number;     // transparência do texto 0..90 (0 = opaco)
  bg: boolean;         // caixa atrás do texto
  bgColor: string;     // cor da caixa
  bgOpacity: number;   // opacidade da caixa 10..100
};

export const LEGENDA_DEFAULT: EstiloLegendaState = {
  pos: "bottom", size: 20, color: "#FFFFFF", border: 3, borderColor: "#000000",
  font: "sans", opacity: 0, bg: false, bgColor: "#000000", bgOpacity: 60,
};

const STORAGE_KEY = "foxassets.legenda.estilo";

function lerEstilo(): EstiloLegendaState {
  const raw = lerArmazenado(STORAGE_KEY);
  try { return raw ? { ...LEGENDA_DEFAULT, ...JSON.parse(raw) } : LEGENDA_DEFAULT; } catch { return LEGENDA_DEFAULT; }
}

/** Estado do estilo com persistência: carrega do localStorage na montagem e salva a cada ajuste. */
export function useEstiloLegenda(): [EstiloLegendaState, (patch: Partial<EstiloLegendaState>) => void] {
  const [raw, gravar] = useArmazenado(STORAGE_KEY);
  const estilo = useMemo<EstiloLegendaState>(() => {
    if (!raw) return LEGENDA_DEFAULT;
    // Merge sobre o default: um campo novo no futuro não quebra o salvo antigo.
    try { return { ...LEGENDA_DEFAULT, ...JSON.parse(raw) }; } catch { return LEGENDA_DEFAULT; } // corrompido → default
  }, [raw]);
  // Relê o salvo na hora (não o `estilo` da renderização): dois ajustes no mesmo clique somam.
  const patch = (p: Partial<EstiloLegendaState>) => gravar(JSON.stringify({ ...lerEstilo(), ...p }));
  return [estilo, patch];
}

/** Campos do payload do /generate/video — os MESMOS nomes que o engine lê (SubtitleStyle). */
export function legendaPayload(e: EstiloLegendaState) {
  return {
    subtitlePos: e.pos,
    subtitleSize: e.size,
    subtitleColor: e.color,
    subtitleBorder: e.border,
    subtitleBorderColor: e.borderColor,
    subtitleFont: e.font,
    subtitleOpacity: e.opacity,
    subtitleBg: e.bg,
    subtitleBgColor: e.bgColor,
    subtitleBgOpacity: e.bgOpacity,
  };
}

const mut: React.CSSProperties = { color: "var(--muted)" };

export function EstiloLegenda({ estilo, onChange, disabled, children }: {
  estilo: EstiloLegendaState;
  onChange: (patch: Partial<EstiloLegendaState>) => void;
  /** Proporção do vídeo. Ditava a moldura da prévia, que saiu em 2026-12-10; segue na assinatura para não mexer nos 4 chamadores. */
  aspect: string;
  disabled?: boolean;
  /** Controles extras da tela que usa o painel, entre a posição e a grade de fonte (ex.: a animação da legenda no Estúdio). */
  children?: React.ReactNode;
}) {
  const e = estilo;
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 10, padding: "12px 14px", border: "1px solid var(--line2)", borderRadius: 10, background: "var(--bg2)", opacity: disabled ? 0.6 : 1 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 6 }} title="Onde a legenda aparece no vídeo">
        <span style={{ ...mut, fontSize: ".82rem" }}>Legenda:</span>
        <div style={{ display: "flex", border: "1px solid var(--line2)", borderRadius: 16, overflow: "hidden" }}>
          {([["top", "⬆️ Em cima"], ["middle", "⏺️ Meio"], ["bottom", "⬇️ Embaixo"]] as const).map(([v, lbl]) => {
            const on = e.pos === v;
            return (
              <button key={v} type="button" disabled={disabled} onClick={() => onChange({ pos: v })}
                className={on ? "seg-item on" : "seg-item"}>
                {lbl}
              </button>
            );
          })}
        </div>
      </div>

      {children}

      {/* fonte · tamanho · cor · contorno (+cor) · transparência */}
      <div className="leg-grade">
        <label className="leg-campo" title="Fonte da legenda">
          <span style={mut}>Fonte</span>
          <select value={e.font} disabled={disabled} onChange={(ev) => onChange({ font: ev.target.value })}
            style={SEL_SM}>
            <option value="sans">Padrão</option>
            <option value="serif">Serifada</option>
            <option value="mono">Mono</option>
            <option value="dejavu">Suave</option>
            <option value="dejavu-serif">Clássica</option>
            <option value="noto">Universal</option>
          </select>
        </label>
        <label className="leg-campo" title="Tamanho da fonte da legenda">
          <span style={mut}>Tamanho</span>
          <input type="range" min={12} max={56} value={e.size} disabled={disabled} onChange={(ev) => onChange({ size: Number(ev.target.value) })} style={{ width: 100 }} />
          <span style={{ ...mut, minWidth: 24, textAlign: "right" }}>{e.size}</span>
        </label>
        <label className="leg-campo" title="Cor do texto da legenda">
          <span style={mut}>Cor</span>
          <input type="color" value={e.color} disabled={disabled} onChange={(ev) => onChange({ color: ev.target.value })} />
        </label>
        <label className="leg-campo" title="Espessura do contorno do texto (1..10)">
          <span style={mut}>Borda</span>
          <input type="range" min={1} max={10} value={e.border} disabled={disabled} onChange={(ev) => onChange({ border: Number(ev.target.value) })} style={{ width: 80 }} />
          <span style={{ ...mut, minWidth: 16, textAlign: "right" }}>{e.border}</span>
        </label>
        <label className="leg-campo" title="Cor do contorno da legenda">
          <span style={mut}>Cor borda</span>
          <input type="color" value={e.borderColor} disabled={disabled} onChange={(ev) => onChange({ borderColor: ev.target.value })} />
        </label>
        <label className="leg-campo" title="Transparência do texto (0 = opaco)">
          <span style={mut}>Transp.</span>
          <input type="range" min={0} max={90} value={e.opacity} disabled={disabled} onChange={(ev) => onChange({ opacity: Number(ev.target.value) })} style={{ width: 80 }} />
          <span style={{ ...mut, minWidth: 30, textAlign: "right" }}>{e.opacity}%</span>
        </label>
      </div>

      {/* caixa (fundo) atrás do texto + prévia em escala real */}
      <div className="leg-grade">
        <label className="leg-campo" title="Desenha uma caixa atrás do texto (melhora a leitura sobre fundos claros)">
          <input type="checkbox" checked={e.bg} disabled={disabled} onChange={(ev) => onChange({ bg: ev.target.checked })} />
          <span style={mut}>Fundo (caixa)</span>
        </label>
        {e.bg && (
          <>
            <label className="leg-campo" title="Cor da caixa">
              <span style={mut}>Cor fundo</span>
              <input type="color" value={e.bgColor} disabled={disabled} onChange={(ev) => onChange({ bgColor: ev.target.value })} />
            </label>
            <label className="leg-campo" title="Opacidade da caixa (100 = sólida)">
              <span style={mut}>Opacidade</span>
              <input type="range" min={10} max={100} value={e.bgOpacity} disabled={disabled} onChange={(ev) => onChange({ bgOpacity: Number(ev.target.value) })} style={{ width: 90 }} />
              <span style={{ ...mut, minWidth: 30, textAlign: "right" }}>{e.bgOpacity}%</span>
            </label>
          </>
        )}
        {/* Prévia só da LEGENDA (2026-12-10, pedido do dono): sem o quadro que imitava o vídeo.
            O tamanho da fonte continua na régua real (PlayRes 288); a posição está no seletor acima. */}
        <div
          style={{ gridColumn: "1 / -1", minHeight: 64, padding: "14px 12px", borderRadius: 10, border: "1px dashed var(--line2)", background: "repeating-conic-gradient(#2a2420 0% 25%, #231e1b 0% 50%) 50% / 16px 16px", display: "flex", alignItems: "center", justifyContent: "center" }}
          title="Como a legenda vai aparecer: fonte, tamanho, cor, borda e caixa"
        >
          <span style={{
            fontFamily: ({ sans: "sans-serif", serif: "serif", mono: "monospace", dejavu: "sans-serif", "dejavu-serif": "serif", noto: "sans-serif" } as Record<string, string>)[e.font] || "sans-serif",
            fontSize: e.size, lineHeight: 1.2, fontWeight: 700, textAlign: "center" as const,
            color: e.color, opacity: 1 - e.opacity / 100,
            WebkitTextStroke: `${Math.max(0.5, e.border * 0.7)}px ${e.borderColor}`,
            textShadow: "1px 1px 2px rgba(0,0,0,.55)",
            background: e.bg ? `${e.bgColor}${Math.round(e.bgOpacity * 2.55).toString(16).padStart(2, "0")}` : "transparent",
            padding: e.bg ? "2px 8px" : 0, borderRadius: 4,
            maxWidth: "94%",
          }}>
            SUA LEGENDA
          </span>
        </div>
      </div>
    </div>
  );
}
