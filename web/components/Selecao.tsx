"use client";

// Lista suspensa com ÍCONE (Font Awesome). O <select> do navegador só aceita texto nas opções;
// para ter ícone de verdade a lista precisa ser nossa. Mesmo contrato de um select controlado
// (value + onChange), com opção de agrupar e de mostrar um detalhe à direita (custo, por exemplo).
//
// Teclado: Enter/Espaço/seta abre; setas andam; Enter escolhe; Esc fecha. Clique fora fecha.
import { useEffect, useMemo, useRef, useState } from "react";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import type { IconDefinition } from "@fortawesome/fontawesome-svg-core";
import { faCheck, faChevronDown } from "@fortawesome/free-solid-svg-icons";

export type OpcaoSelecao = {
  value: string;
  label: string;
  icon?: IconDefinition;
  /** texto discreto à direita (ex.: "2 créd", "grátis") */
  detalhe?: string;
  /** título do grupo; opções do mesmo grupo ficam juntas, na ordem em que o grupo aparece */
  grupo?: string;
};

export function Selecao({ value, onChange, opcoes, placeholder = "Escolher…", title, disabled, style, larguraMinima = 190, compacto = false }: {
  value: string;
  onChange: (value: string) => void;
  opcoes: OpcaoSelecao[];
  placeholder?: string;
  title?: string;
  disabled?: boolean;
  style?: React.CSSProperties;
  larguraMinima?: number;
  /** Compacto = altura dos botões pequenos dos cards; normal = altura dos campos de formulário. */
  compacto?: boolean;
}) {
  const [aberto, setAberto] = useState(false);
  const [foco, setFoco] = useState(-1);
  const raiz = useRef<HTMLDivElement | null>(null);
  const atual = opcoes.find((o) => o.value === value);

  // Ordem de exibição: agrupa mantendo a ordem de chegada dos grupos e das opções.
  const linhas = useMemo(() => {
    const grupos: string[] = [];
    for (const o of opcoes) { const g = o.grupo ?? ""; if (!grupos.includes(g)) grupos.push(g); }
    return grupos.flatMap((g) => opcoes.filter((o) => (o.grupo ?? "") === g));
  }, [opcoes]);

  useEffect(() => {
    if (!aberto) return;
    const fora = (e: MouseEvent) => { if (raiz.current && !raiz.current.contains(e.target as Node)) setAberto(false); };
    document.addEventListener("mousedown", fora);
    return () => document.removeEventListener("mousedown", fora);
  }, [aberto]);

  function abrir() {
    if (disabled) return;
    setFoco(Math.max(0, linhas.findIndex((o) => o.value === value)));
    setAberto(true);
  }
  function escolher(v: string) { onChange(v); setAberto(false); }

  function tecla(e: React.KeyboardEvent) {
    if (disabled) return;
    if (!aberto) {
      if (["Enter", " ", "ArrowDown", "ArrowUp"].includes(e.key)) { e.preventDefault(); abrir(); }
      return;
    }
    if (e.key === "Escape") { e.preventDefault(); setAberto(false); }
    else if (e.key === "ArrowDown") { e.preventDefault(); setFoco((f) => Math.min(linhas.length - 1, f + 1)); }
    else if (e.key === "ArrowUp") { e.preventDefault(); setFoco((f) => Math.max(0, f - 1)); }
    else if (e.key === "Enter" || e.key === " ") { e.preventDefault(); if (linhas[foco]) escolher(linhas[foco].value); }
    else if (e.key === "Tab") setAberto(false);
  }

  return (
    <div ref={raiz} style={{ position: "relative", display: "inline-block", minWidth: larguraMinima, maxWidth: "100%", ...style }}>
      <button type="button" role="combobox" aria-haspopup="listbox" aria-expanded={aberto} aria-controls={undefined}
        title={title} disabled={disabled} onClick={() => (aberto ? setAberto(false) : abrir())} onKeyDown={tecla}
        style={{
          width: "100%", display: "flex", alignItems: "center", gap: 9, textAlign: "left",
          background: compacto ? "var(--panel2)" : "var(--bg2)", color: atual ? "var(--text)" : "var(--muted)",
          // Contorno no padrão dos campos do app (2026-12-09): --line, vermelho quando aberto/em foco.
          border: `1px solid ${aberto ? "var(--red)" : compacto ? "var(--line2)" : "var(--line)"}`, borderRadius: 10,
          padding: compacto ? "0 12px" : "10px 12px", height: compacto ? 36 : undefined, boxSizing: "border-box",
          fontSize: compacto ? ".85rem" : ".95rem", fontFamily: "inherit",
          cursor: disabled ? "not-allowed" : "pointer", opacity: disabled ? 0.55 : 1,
        }}>
        {atual?.icon && <FontAwesomeIcon icon={atual.icon} fixedWidth style={{ color: "var(--peach)", fontSize: ".9em" }} />}
        <span style={{ flex: 1, minWidth: 0, overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{atual?.label ?? placeholder}</span>
        {atual?.detalhe && <span style={{ color: "var(--muted)", fontSize: ".78em", whiteSpace: "nowrap" }}>{atual.detalhe}</span>}
        <FontAwesomeIcon icon={faChevronDown} style={{ color: "var(--muted)", fontSize: ".7em", transform: aberto ? "rotate(180deg)" : undefined, transition: "transform .12s" }} />
      </button>

      {aberto && (
        <div role="listbox" style={{
          position: "absolute", zIndex: 60, top: "calc(100% + 4px)", left: 0, minWidth: "100%", width: "max-content", maxWidth: "min(420px, 90vw)",
          maxHeight: 340, overflowY: "auto", background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 10,
          boxShadow: "0 12px 32px rgba(0,0,0,.45)", padding: 5,
        }}>
          {linhas.map((o, i) => {
            const novoGrupo = (o.grupo ?? "") !== (linhas[i - 1]?.grupo ?? "") && !!o.grupo;
            const marcado = o.value === value;
            return (
              <div key={o.value || `vazio-${i}`}>
                {novoGrupo && (
                  <div style={{ padding: "8px 10px 4px", fontSize: ".68rem", letterSpacing: ".06em", textTransform: "uppercase", color: "var(--muted)" }}>{o.grupo}</div>
                )}
                <div role="option" aria-selected={marcado} onMouseEnter={() => setFoco(i)} onClick={() => escolher(o.value)}
                  style={{
                    display: "flex", alignItems: "center", gap: 9, padding: "7px 10px", borderRadius: 7, cursor: "pointer", fontSize: ".86rem",
                    background: i === foco ? "rgba(255,255,255,.07)" : "transparent", color: "var(--text)",
                  }}>
                  <span style={{ width: 18, display: "inline-flex", justifyContent: "center", color: marcado ? "var(--peach)" : "var(--muted)" }}>
                    {o.icon && <FontAwesomeIcon icon={o.icon} fixedWidth />}
                  </span>
                  <span style={{ flex: 1, minWidth: 0 }}>{o.label}</span>
                  {o.detalhe && <span style={{ color: "var(--muted)", fontSize: ".78em", whiteSpace: "nowrap" }}>{o.detalhe}</span>}
                  <span style={{ width: 14, display: "inline-flex", justifyContent: "center" }}>
                    {marcado && <FontAwesomeIcon icon={faCheck} style={{ color: "var(--peach)", fontSize: ".75em" }} />}
                  </span>
                </div>
              </div>
            );
          })}
          {linhas.length === 0 && <div style={{ padding: "8px 10px", color: "var(--muted)", fontSize: ".84rem" }}>Nada para escolher.</div>}
        </div>
      )}
    </div>
  );
}
