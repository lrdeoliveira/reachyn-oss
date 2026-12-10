"use client";

// Redimensionar: o mesmo vídeo em outro formato (vertical, quadrado, retrato, horizontal).

import { useState } from "react";
import { FORMATOS, type Encaixe, type FormatoId } from "@/lib/acabamento/motor";
import { BarraMontagem, CaixaResultado, EscolherVideo, Opcoes, SeletorFormato, caixa, rotulo, useMontagem, type Clipe } from "./comum";

export function Redimensionar() {
  const [clipe, setClipe] = useState<Clipe | null>(null);
  const [formato, setFormato] = useState<FormatoId>("9:16");
  const [encaixe, setEncaixe] = useState<Encaixe>("preencher");
  const [fundo, setFundo] = useState<"desfocado" | "preto">("desfocado");
  const m = useMontagem();
  const f = FORMATOS.find((x) => x.id === formato)!;

  return (
    <div style={{ maxWidth: 720 }}>
      <div style={caixa}>
        <EscolherVideo clipe={clipe} onEscolher={(c) => { setClipe(c); m.limpar(); }} />
        <div style={{ marginTop: 16 }}>
          <span style={rotulo}>Formato de saída</span>
          <SeletorFormato valor={formato} onTrocar={setFormato} />
        </div>
        <div style={{ marginTop: 16 }}>
          <span style={rotulo}>Como encaixar</span>
          <Opcoes valor={encaixe} onTrocar={setEncaixe} opcoes={[
            { id: "preencher", rotulo: "Preencher a tela (corta as sobras)" },
            { id: "caber", rotulo: "Mostrar inteiro" },
          ]} />
        </div>
        {encaixe === "caber" && (
          <div style={{ marginTop: 16 }}>
            <span style={rotulo}>O que vai nas sobras</span>
            <Opcoes valor={fundo} onTrocar={setFundo} opcoes={[{ id: "desfocado", rotulo: "O próprio vídeo desfocado" }, { id: "preto", rotulo: "Preto" }]} />
          </div>
        )}
        <BarraMontagem m={m} rotuloBotao={`Gerar em ${f.rotulo}`} pode={!!clipe}
          onMontar={() => clipe && m.rodar([{ tipo: "clipe", arquivo: clipe.arquivo }], { largura: f.largura, altura: f.altura, encaixe, fundo: fundo === "desfocado" ? "desfocado" : "#000000" })} />
      </div>
      {m.resultado && <CaixaResultado resultado={m.resultado} nome={`Redimensionado ${formato}`} />}
    </div>
  );
}
