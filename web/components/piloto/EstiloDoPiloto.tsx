"use client";

// Seletor de estilo do piloto no padrão do Estúdio: Categoria + Estilo. A lista inteira num
// seletor só (dezenas de itens em grupos) ficava enorme; aqui o segundo seletor mostra só os
// estilos da categoria escolhida. Usado no padrão da semana e na aprovação do roteiro.

import { useState } from "react";
import { SEL_SM } from "@/components/ui/Etapas";
import type { GrupoDeEstilo } from "./tipos";

export function EstiloDoPiloto({ catalogo, valor, nomeAtual, onMudar, rotulo }: {
  catalogo: GrupoDeEstilo[]; valor: string; nomeAtual: string; onMudar: (id: string) => void; rotulo: string;
}) {
  // Categoria escolhida à mão; sem escolha, é a do estilo atual. Sem estilo, os dois ficam em
  // branco: o seletor não escolhe por você.
  const [categoria, setCategoria] = useState("");
  const atual = categoria || catalogo.find((g) => g.itens.some((i) => i.id === valor))?.familia || "";
  const itens = catalogo.find((g) => g.familia === atual)?.itens ?? [];
  const naLista = itens.some((i) => i.id === valor);
  return (
    <>
      <select style={{ ...SEL_SM, width: 170, maxWidth: "100%" }} aria-label={`Categoria do estilo de ${rotulo}`} value={atual}
        onChange={(e) => { setCategoria(e.target.value); onMudar(""); }}>
        <option value="">Categoria</option>
        {catalogo.map((g) => <option key={g.familia} value={g.familia}>{g.familia}</option>)}
      </select>
      <select style={{ ...SEL_SM, width: 220, maxWidth: "100%" }} aria-label={`Estilo de ${rotulo}`} value={valor} disabled={!atual && !valor} onChange={(e) => onMudar(e.target.value)}>
        <option value="">Estilo</option>
        {valor && !naLista && <option value={valor}>{nomeAtual}</option>}
        {itens.map((i) => <option key={i.id} value={i.id}>{i.titulo}</option>)}
      </select>
    </>
  );
}
