"use client";

// Abas das telas do grupo Criar (Imagem · Vídeo · Áudio), todas com o mesmo visual. A aba fica
// lembrada por tela e o endereço aceita ?modo= — é assim que as rotas antigas (/carrossel,
// /motion, /cortes, /musica) caem direto na aba certa.

import { useState } from "react";
import { gravarArmazenado, useArmazenado, useParametroDaUrl } from "@/lib/navegador";

export type Aba<M extends string> = { id: M; rotulo: string; dica?: string };

export function useAba<M extends string>(tela: string, abas: Aba<M>[]): [M, (m: M) => void] {
  // Ordem: o clique desta visita, depois ?modo= da URL, depois a lembrada, depois a primeira.
  const [clicada, setClicada] = useState<M | null>(null);
  const pedida = useParametroDaUrl("modo");
  const [lembrada] = useArmazenado(`reachyn.${tela}.modo`);
  const valida = (v: string | null) => abas.find((a) => a.id === v)?.id;
  const aba = clicada ?? valida(pedida) ?? valida(lembrada) ?? abas[0].id;
  const trocar = (m: M) => {
    setClicada(m);
    gravarArmazenado(`reachyn.${tela}.modo`, m);
    const u = new URL(window.location.href);
    u.searchParams.set("modo", m);
    window.history.replaceState(null, "", u);
  };
  return [aba, trocar];
}

export function AbasCriar<M extends string>({ abas, aba, onTrocar }: { abas: Aba<M>[]; aba: M; onTrocar: (m: M) => void }) {
  return (
    <div role="tablist" className="abas-criar">
      {abas.map((a) => (
        <button className={aba === a.id ? "aba on" : "aba"} key={a.id} type="button" role="tab" aria-selected={aba === a.id} onClick={() => onTrocar(a.id)} title={a.dica}
>
          {a.rotulo}
        </button>
      ))}
    </div>
  );
}
