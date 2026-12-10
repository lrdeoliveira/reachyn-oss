"use client";

// Abas das telas do grupo Criar (Imagem · Vídeo · Áudio), todas com o mesmo visual. A aba fica
// lembrada por tela e o endereço aceita ?modo= — é assim que as rotas antigas (/carrossel,
// /motion, /cortes, /musica) caem direto na aba certa.

import { useEffect, useState } from "react";

export type Aba<M extends string> = { id: M; rotulo: string; dica?: string };

export function useAba<M extends string>(tela: string, abas: Aba<M>[]): [M, (m: M) => void] {
  const [aba, setAba] = useState<M>(abas[0].id);
  useEffect(() => {
    const pedida = new URLSearchParams(window.location.search).get("modo");
    const lembrada = localStorage.getItem(`reachyn.${tela}.modo`);
    const valida = (v: string | null) => abas.find((a) => a.id === v)?.id;
    const escolha = valida(pedida) ?? valida(lembrada);
    if (escolha) setAba(escolha);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- só na entrada da tela
  }, []);
  const trocar = (m: M) => {
    setAba(m);
    localStorage.setItem(`reachyn.${tela}.modo`, m);
    const u = new URL(window.location.href);
    u.searchParams.set("modo", m);
    window.history.replaceState(null, "", u);
  };
  return [aba, trocar];
}

export function AbasCriar<M extends string>({ abas, aba, onTrocar }: { abas: Aba<M>[]; aba: M; onTrocar: (m: M) => void }) {
  return (
    <div role="tablist" style={{ display: "inline-flex", flexWrap: "wrap", gap: 2, padding: 3, border: "1px solid var(--line2)", borderRadius: 10, background: "var(--bg2)", marginBottom: 14 }}>
      {abas.map((a) => (
        <button key={a.id} type="button" role="tab" aria-selected={aba === a.id} onClick={() => onTrocar(a.id)} title={a.dica}
          style={{ padding: "6px 14px", borderRadius: 8, border: "none", cursor: "pointer", font: "inherit", fontSize: ".84rem",
            background: aba === a.id ? "var(--panel2)" : "transparent", color: aba === a.id ? "var(--text)" : "var(--muted)", fontWeight: aba === a.id ? 700 : 400 }}>
          {a.rotulo}
        </button>
      ))}
    </div>
  );
}
