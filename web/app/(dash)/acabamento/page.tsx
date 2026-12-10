"use client";

// ✂️ ACABAMENTO — finaliza um vídeo que já existe, sem gerar nada: outro formato, clipes juntados,
// legenda e texto animado. Tudo é gravado no computador de quem usa (lib/acabamento/motor.ts), por
// isso não gasta crédito; só a transcrição da aba Legendar passa pelo servidor.

import { useEffect, useState } from "react";
import { AbasCriar, useAba, type Aba } from "@/components/AbasCriar";
import { Redimensionar } from "@/components/acabamento/Redimensionar";
import { Juntar } from "@/components/acabamento/Juntar";
import { Legendar } from "@/components/acabamento/Legendar";
import { TextoAnimado } from "@/components/acabamento/TextoAnimado";
import { DublarVideo } from "@/components/acabamento/DublarVideo";
import { verificarSuporte, type Suporte } from "@/lib/acabamento/suporte";

type Modo = "redimensionar" | "juntar" | "legendar" | "texto" | "dublar";
const ABAS: Aba<Modo>[] = [
  { id: "redimensionar", rotulo: "Redimensionar", dica: "O mesmo vídeo em outro formato" },
  { id: "juntar", rotulo: "Juntar clipes", dica: "Vários vídeos e cartelas num só" },
  { id: "legendar", rotulo: "Legendar", dica: "Legenda palavra por palavra" },
  { id: "texto", rotulo: "Texto animado", dica: "Títulos que entram e saem" },
  { id: "dublar", rotulo: "Dublar", dica: "Traduz vídeo com sincronia labial" },
];

export default function Page() {
  const [modo, trocar] = useAba("acabamento", ABAS);
  const [suporte, setSuporte] = useState<Suporte | null>(null);
  useEffect(() => { verificarSuporte().then(setSuporte); }, []);

  return (
    <>
      <h1 className="h1">Acabamento</h1>
      <p className="sub" style={{ marginBottom: 18 }}>Ajuste um vídeo pronto antes de publicar. A gravação acontece no seu computador e não usa crédito.</p>
      {suporte && !suporte.ok && <div className="err">{suporte.motivo}</div>}
      <AbasCriar abas={ABAS} aba={modo} onTrocar={trocar} />
      <div style={{ display: modo === "redimensionar" ? "block" : "none" }}><Redimensionar /></div>
      <div style={{ display: modo === "juntar" ? "block" : "none" }}><Juntar /></div>
      <div style={{ display: modo === "legendar" ? "block" : "none" }}><Legendar /></div>
      <div style={{ display: modo === "texto" ? "block" : "none" }}><TextoAnimado /></div>
      {modo === "dublar" && <DublarVideo />}
    </>
  );
}
