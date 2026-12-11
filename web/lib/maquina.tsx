"use client";

// Nesta edição há um único servidor ComfyUI (variável COMFY_URL do engine). Não existe seleção
// de máquina. O que este módulo acrescenta é o status do ComfyUI no Google Colab, quando o
// controle (scripts/comfy-colab/controle.py) está configurado: o botão ☁️ Colab da barra lateral
// liga e desliga a sessão, e as telas que listam modelos recarregam o catálogo quando ela fica
// pronta ou cai (`ligadasChave`). Guia: docs/COMFYUI-NO-COLAB.md.
//
// Só o operador consulta: o console responde "não configurado" para os outros, e aqui nem se pergunta.
// Consulta a cada 8 s em transição (o Colab leva minutos para subir) e a cada 30 s parado.

import { createContext, useCallback, useContext, useEffect, useMemo, useState } from "react";
import { sfetch } from "@/lib/api";

export type Maquina = "local";
export type Alvo = Maquina;

export type StatusColab = {
  configured: boolean;
  reachable: boolean;
  service: string; // active | inactive | activating | deactivating | failed | external | unknown
  ready: boolean;
  checkpoints?: string[];
  gpu?: string; // placa da sessão (L4, G4...)
  units?: number; // saldo de unidades de computação (`colab usage`)
  units_rate?: number; // gasto por hora agora
};

type Ctx = {
  maquina: Maquina;
  ligadas: Alvo[];
  ligadasChave: string;
  /** status do controle do Colab; null = ainda consultando (ou não é operador) */
  colab: StatusColab | null;
  atualizar: () => void;
  ligar: (acao: "start" | "stop", gpu?: string) => Promise<void>;
  comando: "" | "start" | "stop";
};

const PADRAO: Ctx = {
  maquina: "local", ligadas: [], ligadasChave: "", colab: null,
  atualizar: () => {}, ligar: async () => {}, comando: "",
};
const MaquinaCtx = createContext<Ctx | null>(null);

/** O ComfyUI do Colab está pronto para gerar? */
export function colabPronto(s: StatusColab | null): boolean {
  return !!s && s.service === "active" && s.ready;
}

/** Ligando ou desligando: pede consulta mais frequente. */
export function colabEmTransicao(s: StatusColab | null): boolean {
  if (!s || !s.reachable) return false;
  return s.service === "activating" || s.service === "deactivating" || (s.service === "active" && !s.ready);
}

/** Sem filtro por máquina: devolve a lista como veio. */
export function daMaquina<T>(modelos: T[], _ligadas?: unknown): T[] {
  return modelos;
}

export function MaquinaProvider({ operador, children }: { operador: boolean; children: React.ReactNode }) {
  const [colab, setColab] = useState<StatusColab | null>(null);
  const [comando, setComando] = useState<"" | "start" | "stop">("");

  const atualizar = useCallback(() => {
    if (!operador) return;
    sfetch("/api/comfy/server").then((r) => r.json()).then((d) => setColab(d as StatusColab))
      .catch(() => setColab({ configured: true, reachable: false, service: "unknown", ready: false }));
  }, [operador]);

  useEffect(() => { atualizar(); }, [atualizar]);
  useEffect(() => {
    // Sem controle configurado não há o que acompanhar: uma consulta basta.
    if (!operador || (colab && !colab.configured)) return;
    const t = setTimeout(atualizar, comando || colabEmTransicao(colab) ? 8000 : 30000);
    return () => clearTimeout(t);
  }, [operador, colab, comando, atualizar]);

  const ligar = useCallback(async (acao: "start" | "stop", gpu?: string) => {
    setComando(acao);
    try {
      const q = acao === "start" && gpu ? `?gpu=${encodeURIComponent(gpu)}` : "";
      const r = await sfetch(`/api/comfy/server/${acao}${q}`, { method: "POST" });
      const d = await r.json().catch(() => ({}));
      if (!r.ok || d?.ok === false) throw new Error(d?.error || "O Colab não respondeu ao comando.");
      setColab(d as StatusColab);
    } finally {
      setComando("");
    }
  }, []);

  const ligadasChave = colabPronto(colab) ? "local" : "";
  const ligadas = useMemo(() => (ligadasChave ? ["local"] : []) as Alvo[], [ligadasChave]);
  const v = useMemo<Ctx>(() => ({ maquina: "local", ligadas, ligadasChave, colab, atualizar, ligar, comando }),
    [ligadas, ligadasChave, colab, atualizar, ligar, comando]);
  return <MaquinaCtx.Provider value={v}>{children}</MaquinaCtx.Provider>;
}

/** Fora do provider devolve um padrão inerte: nunca quebra a tela. */
export function useMaquina(): Ctx {
  return useContext(MaquinaCtx) ?? PADRAO;
}
