"use client";

import { VideoStudio } from "@/components/video/VideoStudio";
import { useEffect } from "react";
import { useRouter } from "next/navigation";
import { MontadorClipes } from "@/components/video/MontadorClipes";
import { ApresentadorStudio } from "@/components/video/ApresentadorStudio";
import { TeleprompterStudio } from "@/components/video/TeleprompterStudio";
import { PrevizStudio } from "@/components/video/PrevizStudio";
import { Studio } from "@/components/Studio";
import { AbasCriar, useAba, type Aba } from "@/components/AbasCriar";

// 🎬 VÍDEO (grupo Criar): Filme (Estilo e direção → Roteiro → Storyboard → Montar vídeo → Filme) ·
// Biblioteca (Personagens, Cenários, Elementos) · Clipe rápido (texto ou imagem → um clipe) · Animar
// foto (o antigo Motion) · Cortes (vídeo longo → cortes). Reorganizada em 2026-12-07
// (docs/PROPOSTA-ABA-VIDEO.md): /escaleta, /roteiro, /personagens, /cenarios e /elementos agora
// redirecionam para cá; /motion e /cortes já redirecionavam.
type ModoVideo = "filme" | "montar" | "previa" | "gravar" | "apresentador" | "rapido" | "motion" | "cortes";
const ABAS_VIDEO: Aba<ModoVideo>[] = [
  { id: "filme", rotulo: "Filme", dica: "Roteiro → storyboard → vídeo montado" },
  // Clipes feitos FORA (ex.: Google Flow) → filme com voz, legenda e trilha. Separado do Filme
  // para a tela não ter dois "Montar vídeo" fazendo coisas diferentes (pedido de 2026-12-08).
  { id: "montar", rotulo: "Montar clipes", dica: "Seus clipes prontos → um filme" },
  // Prévia em blocos (2026-12-11): planeja a câmera de graça antes de gastar crédito no vídeo.
  { id: "previa", rotulo: "Prévia 3D", dica: "Câmera planejada em blocos, antes de gastar crédito" },
  { id: "gravar", rotulo: "Gravar aula", dica: "Câmera + slides com teleprompter invisível" },
  { id: "apresentador", rotulo: "Apresentador", dica: "Avatar ou foto falando com lip sync" },
  { id: "rapido", rotulo: "Clipe rápido", dica: "Texto ou imagem → um clipe" },
  { id: "motion", rotulo: "Animar foto", dica: "Dá movimento a uma imagem" },
  { id: "cortes", rotulo: "Cortes", dica: "Vídeo longo → cortes curtos" },
];

export default function Page() {
  // A Biblioteca saiu daqui (2026-12-10): link antigo ?modo=biblioteca vai para /biblioteca.
  const router = useRouter();
  useEffect(() => {
    const q = new URLSearchParams(window.location.search);
    if (q.get("modo") === "biblioteca") router.replace(`/biblioteca${q.get("sec") ? `?sec=${q.get("sec")}` : ""}`);
  }, [router]);
  const [modo, trocar] = useAba("video", ABAS_VIDEO);
  return (
    <>
      <AbasCriar abas={ABAS_VIDEO} aba={modo} onTrocar={trocar} />
      {modo === "filme" ? <VideoStudio />
        : modo === "montar" ? <MontadorClipes />
        : modo === "previa" ? <PrevizStudio />
        : modo === "gravar" ? <TeleprompterStudio />
        : modo === "apresentador" ? <ApresentadorStudio />
        : <Studio step="media" secao={modo === "rapido" ? "video" : modo} />}
    </>
  );
}
