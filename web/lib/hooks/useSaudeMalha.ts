"use client";

// Estado do gerador de malha para a tela: lê /api/mesh-health ao montar e, se a leitura falhar
// (5xx/rede) ou o console disser `estado: "indisponivel"`, tenta de novo com recuo. Enquanto
// falha, `indisponivel` fica true e os demais campos mantêm o último valor lido (nada de
// "gerador desligado" por causa de um erro). `desligado` (decisão do ambiente) NÃO tenta de novo.
import { useCallback, useEffect, useState } from "react";
import { emSeguida } from "@/lib/navegador";
import { lerSaudeMalha } from "@/lib/saudeMalha";
import { useRetomadaComRecuo } from "@/lib/hooks/useRetomadaComRecuo";

export function useSaudeMalha() {
  const [saude, setSaude] = useState({ gerador: false, render: false, nuvem: [] as string[], desligado: false });
  const [falhas, setFalhas] = useState(0);

  const carregar = useCallback(async () => {
    const s = await lerSaudeMalha();
    if (s.falhou || s.estado === "indisponivel") {
      setFalhas((n) => n + 1);
      return;
    }
    setSaude({ gerador: s.gerador, render: s.render, nuvem: s.nuvem, desligado: s.estado === "desligado" });
    setFalhas(0);
  }, []);

  useEffect(() => {
    void emSeguida(carregar);
  }, [carregar]);
  useRetomadaComRecuo(falhas, carregar);

  return { ...saude, indisponivel: falhas > 0, desligado: saude.desligado && falhas === 0 };
}
