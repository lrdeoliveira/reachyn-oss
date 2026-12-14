"use client";

// Abas "Semana A", "Semana B"… acima da grade de dias do piloto: até 4 variações que se revezam por
// semana do calendário. Só apresentação: quem guarda a lista é a tela do piloto.

import { Copy, Plus, Trash2 } from "lucide-react";
import { MAX_VARIACOES, avisoDoRodizio, nomeDaVariacao } from "./variacoes";

export function VariacoesDaSemana({ total, ativa, atual, proxima, onSelecionar, onAdicionar, onDuplicar, onRemover }: {
  total: number;
  ativa: number;
  /** Variação que vale nesta semana e na próxima. */
  atual: number;
  proxima: number;
  onSelecionar: (i: number) => void;
  onAdicionar: () => void;
  onDuplicar: () => void;
  onRemover: () => void;
}) {
  const noLimite = total >= MAX_VARIACOES;
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
      <div style={{ display: "flex", gap: 6, flexWrap: "wrap", alignItems: "center" }}>
        <div role="tablist" aria-label="Variações da semana" style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
          {Array.from({ length: total }, (_, i) => (
            <button key={i} type="button" role="tab" aria-selected={i === ativa} className={i === ativa ? "chip on" : "chip"} onClick={() => onSelecionar(i)}>
              {nomeDaVariacao(i)}
            </button>
          ))}
        </div>
        {!noLimite && (
          <button type="button" className="chip" onClick={onAdicionar} title="Cria uma semana nova, sem dias marcados"><Plus size={14} /> Variação</button>
        )}
        {!noLimite && (
          <button type="button" className="chip" onClick={onDuplicar} title={`Cria uma semana nova com os dias e ajustes da ${nomeDaVariacao(ativa)}`}><Copy size={14} /> Duplicar esta</button>
        )}
        <button type="button" className="chip" onClick={onRemover} disabled={total <= 1} title={total <= 1 ? "A última semana não pode ser removida" : `Remove a ${nomeDaVariacao(ativa)}`}><Trash2 size={14} /> Remover</button>
      </div>
      {total > 1 ? (
        <div className="txt" role="status" style={{ background: "var(--panel2)", border: "1px solid var(--line2)", borderRadius: 10, padding: "8px 12px", fontSize: ".82rem", display: "flex", flexDirection: "column", gap: 2 }}>
          <strong>{avisoDoRodizio(atual, proxima)}</strong>
          <span style={{ color: "var(--muted)", fontSize: ".76rem" }}>
            As semanas se revezam na ordem das abas, de segunda a domingo (horário de Brasília). A peça nasce com a semana da data em que vai ao ar. Ao salvar com outro número de semanas, o rodízio recomeça na Semana A.
          </span>
        </div>
      ) : (
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
          Toda semana é igual. Crie variações (até {MAX_VARIACOES}) para alternar dias e estilos de uma semana para a outra.
        </span>
      )}
    </div>
  );
}
