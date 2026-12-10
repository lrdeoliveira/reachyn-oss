"use client";

import { Studio } from "@/components/Studio";
import { AbasCriar, useAba, type Aba } from "@/components/AbasCriar";
import { Narracao } from "@/components/Narracao";

// 🎙️ ÁUDIO (grupo Criar, 2026-12-05): Narração (texto → voz) · Música. /musica redireciona.
type ModoAudio = "narracao" | "musica";
const ABAS_AUDIO: Aba<ModoAudio>[] = [
  { id: "narracao", rotulo: "Narração", dica: "Texto → voz" },
  { id: "musica", rotulo: "Música", dica: "Trilha a partir de uma descrição" },
];

export default function Page() {
  const [modo, trocar] = useAba("audio", ABAS_AUDIO);
  return (
    <>
      <AbasCriar abas={ABAS_AUDIO} aba={modo} onTrocar={trocar} />
      {modo === "musica" ? <Studio step="media" secao="musica" /> : <Narracao />}
    </>
  );
}
