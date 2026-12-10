"use client";

// Nesta edição há um único servidor ComfyUI (variável COMFY_URL do engine). Não existe seleção
// de máquina: este módulo mantém só a superfície mínima usada pelas telas de modelos.

export type Maquina = "local";
export type Alvo = Maquina;

type Ctx = {
  maquina: Maquina;
  ligadas: Alvo[];
  ligadasChave: string;
};

const PADRAO: Ctx = { maquina: "local", ligadas: [], ligadasChave: "" };

/** Sem filtro por máquina: devolve a lista como veio. */
export function daMaquina<T>(modelos: T[], _ligadas?: unknown): T[] {
  return modelos;
}

export function MaquinaProvider({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}

export function useMaquina(): Ctx {
  return PADRAO;
}
