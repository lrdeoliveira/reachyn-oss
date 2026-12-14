"use client";

// 🎨 "Estilo do canal": usa o estilo extraído dos vídeos de referência (tela Paleta de cores) na
// geração. Uma escolha só para o navegador inteiro (localStorage), igual em vídeo, carrossel e capa.

import { useArmazenado } from "@/lib/navegador";
import { Palette } from "lucide-react";

const CHAVE = "reachyn.estiloDoCanal";

export function useEstiloDoCanal(): [boolean, () => void] {
  const [salvo, gravar] = useArmazenado(CHAVE);
  const ligado = salvo === "1";
  const alternar = () => gravar(ligado ? "0" : "1");
  return [ligado, alternar];
}

export function ChipEstiloDoCanal({ ligado, alternar, disabled, onde = "cada imagem" }: { ligado: boolean; alternar: () => void; disabled?: boolean; onde?: string }) {
  return (
    <button type="button" disabled={disabled} onClick={alternar} className={ligado ? "chip on" : "chip"} aria-pressed={ligado}
      title={`Ligado: o estilo extraído dos seus vídeos de referência (tela Paleta de cores) entra em ${onde}. Sem estilo extraído no perfil padrão, não muda nada.`}>
      <Palette size={14} /> Estilo do canal{ligado ? " ✓" : ""}
    </button>
  );
}
