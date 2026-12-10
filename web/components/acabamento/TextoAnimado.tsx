"use client";

// Texto animado: títulos e chamadas que entram e saem em momentos escolhidos do vídeo.

import { useMemo, useState } from "react";
import { Plus, Trash2 } from "lucide-react";
import { TEXTO_PADRAO, textoAnimado, type Animacao, type Posicao, type TextoAnimado as Item } from "@/lib/acabamento/camadas";
import { BarraMontagem, CaixaResultado, EscolherVideo, Previa, caixa, campo, grade, rotulo, useMontagem, type Clipe } from "./comum";

type Linha = Item & { id: number };
let proximo = 1;

const ANIMACOES: { id: Animacao; rotulo: string }[] = [
  { id: "subir", rotulo: "Sobe" }, { id: "surgir", rotulo: "Aparece" }, { id: "pop", rotulo: "Salta" }, { id: "digitar", rotulo: "Digita" },
];
const POSICOES: { id: Posicao; rotulo: string }[] = [{ id: "cima", rotulo: "Em cima" }, { id: "meio", rotulo: "No meio" }, { id: "baixo", rotulo: "Embaixo" }];

export function TextoAnimado() {
  const [clipe, setClipe] = useState<Clipe | null>(null);
  const [linhas, setLinhas] = useState<Linha[]>([{ ...TEXTO_PADRAO, id: proximo++ }]);
  const m = useMontagem();

  const validas = linhas.filter((l) => l.texto.trim());
  const camada = useMemo(() => (validas.length ? textoAnimado(validas) : null), [linhas]); // eslint-disable-line react-hooks/exhaustive-deps -- `validas` deriva de `linhas`

  const mudar = (id: number, parte: Partial<Item>) => { setLinhas(linhas.map((l) => (l.id === id ? { ...l, ...parte } : l))); m.limpar(); };
  const numero = (v: string, min: number, max: number) => Math.min(max, Math.max(min, Number(v.replace(",", ".")) || 0));
  const fim = clipe?.duracao ?? 600;

  return (
    <div style={grade}>
      <div style={caixa}>
        <EscolherVideo clipe={clipe} onEscolher={(c) => { setClipe(c); m.limpar(); }} />
        <div style={{ display: "grid", gap: 12, marginTop: 16 }}>
          {linhas.map((l, i) => (
            <div key={l.id} style={{ border: "1px solid var(--line2)", borderRadius: 10, padding: 12, background: "var(--bg2)" }}>
              <div style={{ display: "flex", gap: 8, alignItems: "start" }}>
                <textarea style={{ ...campo, minHeight: 44, resize: "vertical", background: "var(--panel)" }} placeholder={`Texto ${i + 1}`} value={l.texto} maxLength={200} onChange={(e) => mudar(l.id, { texto: e.target.value })} />
                {linhas.length > 1 && (
                  <button type="button" className="btn no auto sm icone" aria-label="Remover texto" onClick={() => { setLinhas(linhas.filter((x) => x.id !== l.id)); m.limpar(); }}><Trash2 size={14} /></button>
                )}
              </div>
              <div style={{ display: "flex", flexWrap: "wrap", gap: 10, marginTop: 10, alignItems: "end" }}>
                <label style={{ fontSize: ".76rem", color: "var(--muted)" }}>Entra em (s)
                  <input style={{ ...campo, width: 84, display: "block", background: "var(--panel)" }} type="number" min={0} max={fim} step={0.5} value={l.inicio} onChange={(e) => mudar(l.id, { inicio: numero(e.target.value, 0, fim) })} />
                </label>
                <label style={{ fontSize: ".76rem", color: "var(--muted)" }}>Fica por (s)
                  <input style={{ ...campo, width: 84, display: "block", background: "var(--panel)" }} type="number" min={0.5} max={60} step={0.5} value={l.duracao} onChange={(e) => mudar(l.id, { duracao: numero(e.target.value, 0.5, 60) })} />
                </label>
                <label style={{ fontSize: ".76rem", color: "var(--muted)" }}>Entrada
                  <select style={{ ...campo, width: 110, display: "block", background: "var(--panel)" }} value={l.animacao} onChange={(e) => mudar(l.id, { animacao: e.target.value as Animacao })}>
                    {ANIMACOES.map((a) => <option key={a.id} value={a.id}>{a.rotulo}</option>)}
                  </select>
                </label>
                <label style={{ fontSize: ".76rem", color: "var(--muted)" }}>Posição
                  <select style={{ ...campo, width: 110, display: "block", background: "var(--panel)" }} value={l.posicao} onChange={(e) => mudar(l.id, { posicao: e.target.value as Posicao })}>
                    {POSICOES.map((p) => <option key={p.id} value={p.id}>{p.rotulo}</option>)}
                  </select>
                </label>
                <label style={{ fontSize: ".76rem", color: "var(--muted)" }}>Tamanho
                  <input type="range" min={0.5} max={2} step={0.1} value={l.tamanho} onChange={(e) => mudar(l.id, { tamanho: Number(e.target.value) })} style={{ display: "block", width: 110 }} />
                </label>
                <label style={{ fontSize: ".76rem", color: "var(--muted)" }}>Cor
                  <input type="color" value={l.cor} onChange={(e) => mudar(l.id, { cor: e.target.value })} style={{ display: "block" }} />
                </label>
                <label style={{ fontSize: ".8rem", color: "var(--muted)", display: "flex", gap: 6, alignItems: "center" }}>
                  <input type="checkbox" checked={l.faixa} onChange={(e) => mudar(l.id, { faixa: e.target.checked })} /> Faixa escura
                </label>
              </div>
              {clipe && l.inicio >= clipe.duracao && <p style={{ margin: "8px 0 0", fontSize: ".78rem", color: "var(--peach)" }}>Este texto entra depois do fim do vídeo e não vai aparecer.</p>}
            </div>
          ))}
        </div>
        <button type="button" className="btn edit auto" style={{ marginTop: 12 }} onClick={() => { setLinhas([...linhas, { ...TEXTO_PADRAO, id: proximo++, inicio: Math.min(fim, (linhas[linhas.length - 1]?.inicio ?? 0) + (linhas[linhas.length - 1]?.duracao ?? 0)) }]); m.limpar(); }}>
          <Plus size={15} /> Outro texto
        </button>
        <span style={{ ...rotulo, marginTop: 12, marginBottom: 0 }}>O vídeo sai no mesmo formato em que entrou.</span>
        <BarraMontagem m={m} rotuloBotao="Gravar vídeo com texto" pode={!!clipe && !!camada}
          onMontar={() => clipe && camada && m.rodar([{ tipo: "clipe", arquivo: clipe.arquivo }], { largura: clipe.largura, altura: clipe.altura, camada })} />
      </div>
      <div>
        {clipe ? <Previa arquivo={clipe.arquivo} largura={clipe.largura} altura={clipe.altura} camada={camada} />
          : <p style={{ color: "var(--muted)", fontSize: ".9rem" }}>Escolha um vídeo. A prévia mostra o texto entrando no tempo marcado.</p>}
        {m.resultado && <CaixaResultado resultado={m.resultado} nome="Vídeo com texto" />}
      </div>
    </div>
  );
}
