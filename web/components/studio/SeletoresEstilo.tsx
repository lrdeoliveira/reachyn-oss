"use client";

import { emOrdem } from "@/lib/ordem";
import type { GrupoSeletor } from "@/lib/estilos";

// Famílias de persona ("🎨 Cor: Teal & Orange") e o seletor ÚNICO de Estilo moram em lib/estilos.ts.
// O catálogo de estilos é global (GET /api/estilos); as personas do cliente ficam ao lado.
// Estilo mostra só os itens da CATEGORIA escolhida ao lado (2026-12-07: a lista inteira, com ~40
// itens, ficou enorme). Técnica é outro seletor; aqui é só a direção.
export function EstiloSelect({ value, onChange, grupos, categoria, style, title, vazio, semNenhum }: {
  value: string; onChange: (v: string) => void; grupos: GrupoSeletor[]; categoria: string;
  style: React.CSSProperties; title: string; vazio: string; semNenhum?: boolean;
}) {
  const itens = grupos.find((g) => g.rotulo === categoria)?.itens ?? [];
  return (
    <select value={value} onChange={(e) => onChange(e.target.value)} style={style} title={title}>
      <option value="">{vazio}</option>
      {!semNenhum && <option value="none">Nenhum (pedido como escrevi)</option>}
      {emOrdem(itens, (i) => i.label).map((i) => <option key={i.value} value={i.value}>{i.label}</option>)}
      <option value="custom">✏️ Escrever o meu…</option>
    </select>
  );
}

export function CategoriaSelect({ value, onChange, grupos, style }: {
  value: string; onChange: (v: string) => void; grupos: GrupoSeletor[]; style: React.CSSProperties;
}) {
  return (
    <select value={value} onChange={(e) => onChange(e.target.value)} style={style} title="Escolha a categoria: o seletor Estilo, ao lado, mostra só os estilos dela.">
      {emOrdem(grupos, (g) => g.rotulo).map((g) => <option key={g.rotulo} value={g.rotulo}>{g.rotulo}</option>)}
    </select>
  );
}
