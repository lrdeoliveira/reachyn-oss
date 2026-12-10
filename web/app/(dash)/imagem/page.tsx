"use client";

// 🖼️ IMAGEM (grupo Criar): Imagem · GIF · Logo · Carrossel. Desde 2026-12-05 o carrossel mora
// aqui; GIF e Logo viraram abas próprias em 2026-12-07 (antes eram botões dentro da aba Imagem).
//
// O modo "Simples" (descreve e gera, sem as outras opções) foi REMOVIDO em 2026-12-07, a pedido do
// Dono: "o simples não faz sentido, vamos deixar o avançado como imagem e o carrossel". O que
// era "Avançado" passou a ser a aba Imagem. O id continua `completo`, então o endereço
// ?modo=completo e a aba lembrada no navegador seguem valendo; quem tinha "rapido" lembrado cai
// na primeira aba.

import { Studio } from "@/components/Studio";
import { AbasCriar, useAba, type Aba } from "@/components/AbasCriar";

type ModoImagem = "completo" | "gif" | "logo" | "carrossel";
const ABAS_IMAGEM: Aba<ModoImagem>[] = [
  { id: "completo", rotulo: "Imagem", dica: "Persona, cor, personagem, referências e qualidade" },
  { id: "gif", rotulo: "GIF", dica: "Loop curto animado" },
  { id: "logo", rotulo: "Logo", dica: "Logotipo a partir do texto" },
  { id: "carrossel", rotulo: "Carrossel", dica: "Vários slides sobre um tema" },
];

export default function ImagemPage() {
  const [modo, trocar] = useAba("imagem", ABAS_IMAGEM);
  return (
    <>
      <AbasCriar abas={ABAS_IMAGEM} aba={modo} onTrocar={trocar} />
      {modo === "carrossel" ? <Studio step="media" secao="carrossel" />
        : <Studio step="media" secao="imagem" gerar={modo === "gif" ? "gif" : modo === "logo" ? "logo" : "image"} />}
    </>
  );
}
