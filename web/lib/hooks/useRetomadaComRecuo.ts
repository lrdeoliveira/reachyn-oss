"use client";

// Tenta de novo, com recuo, enquanto uma carga estiver falhando (A6, revisão 7).
//
// `falhas` = quantas leituras seguidas falharam (0 = tudo certo). Quem carrega sobe o contador
// quando a leitura falha e zera quando volta ao normal; este hook agenda a próxima tentativa a
// cada mudança do contador, com atraso crescente. Nada de setState aqui dentro do efeito.
import { useEffect, useEffectEvent } from "react";
import { atrasoDoRecuo } from "@/lib/recuo";

export function useRetomadaComRecuo(falhas: number, tentar: () => unknown): void {
  const rodar = useEffectEvent(tentar);
  useEffect(() => {
    if (falhas <= 0) return;
    const t = setTimeout(() => { void rodar(); }, atrasoDoRecuo(falhas));
    return () => clearTimeout(t);
  }, [falhas]);
}
