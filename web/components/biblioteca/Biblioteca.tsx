"use client";

// 📚 BIBLIOTECA do Vídeo — Personagens, Cenários e Elementos num lugar só (antes eram três itens do
// grupo "Filme" no menu). É de onde saem a trava de identidade e as referências de cada cena do
// Storyboard. As rotas antigas (/personagens, /cenarios, /elementos) redirecionam para cá.
import { useState } from "react";
import { useParametroDaUrl } from "@/lib/navegador";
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
  const [clicada, setClicada] = useState<Sec | null>(null);
  const p = useParametroDaUrl("sec");
  const sec: Sec = clicada ?? (p === "personagens" || p === "cenarios" || p === "elementos" || p === "banco-livre" ? p : "personagens");
  const trocar = (s: Sec) => {
    setClicada(s);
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
