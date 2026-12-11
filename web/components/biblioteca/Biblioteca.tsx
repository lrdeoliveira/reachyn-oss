"use client";

// 📚 BIBLIOTECA do Vídeo — Personagens, Cenários e Elementos num lugar só (antes eram três itens do
// grupo "Filme" no menu). É de onde saem a trava de identidade e as referências de cada cena do
// Storyboard. As rotas antigas (/personagens, /cenarios, /elementos) redirecionam para cá.
import { useEffect, useState } from "react";
import { Personagens } from "@/components/Personagens";
import { Cenarios } from "@/components/biblioteca/Cenarios";
import { Elementos } from "@/components/biblioteca/Elementos";
import { BancoLivre } from "@/components/biblioteca/BancoLivre";
import { AbasCriar, type Aba } from "@/components/AbasCriar";

type Sec = "personagens" | "cenarios" | "elementos" | "banco-livre";
const SECOES: Aba<Sec>[] = [
  { id: "personagens", rotulo: "Personagens", dica: "Quem aparece nas cenas — com ficha e trava de identidade" },
  { id: "cenarios", rotulo: "Cenários", dica: "Os lugares do filme" },
  { id: "elementos", rotulo: "Elementos", dica: "Objetos e props recorrentes" },
  { id: "banco-livre", rotulo: "Banco de mídia", dica: "Pixabay, Adobe Stock, Pinterest e Behance" },
];

export function Biblioteca() {
  const [sec, setSec] = useState<Sec>("personagens");
  useEffect(() => {
    const p = new URLSearchParams(window.location.search).get("sec");
    if (p === "personagens" || p === "cenarios" || p === "elementos" || p === "banco-livre") setSec(p);
  }, []);
  const trocar = (s: Sec) => {
    setSec(s);
    const u = new URL(window.location.href);
    u.searchParams.set("sec", s);
    window.history.replaceState(null, "", u);
  };
  return (
    <div className="biblioteca-larga">
      <p className="sub">Personagens, cenários e elementos do seu filme. O que você cadastra aqui entra nas cenas do Storyboard como referência de imagem e trava de identidade.</p>
      <AbasCriar abas={SECOES} aba={sec} onTrocar={trocar} />
      {sec === "personagens" ? <Personagens /> : sec === "cenarios" ? <Cenarios /> : sec === "elementos" ? <Elementos /> : <BancoLivre />}
    </div>
  );
}
