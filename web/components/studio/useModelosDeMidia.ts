import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { ehModeloPremium, padraoVideoCatalogo } from "@/lib/premium";
import type { ImageModel, VideoModel } from "./tipos";

/**
 * Catálogo de modelos de vídeo e de imagem do Estúdio, com o modelo e a qualidade escolhidos.
 * O mesmo estado serve os cards de Imagem, Vídeo, GIF e Motion: trocar num é trocar nos outros.
 */
export function useModelosDeMidia() {
  // Catálogo de MODELOS de vídeo (o padrão vem do back-end, sem min_plan; o Veo premium fica no toggle ⭐).
  // Cada modelo tem custo em créditos próprio (cobrança por modelo). Vazio = back-end usa o default.
  const [videoModels, setVideoModels] = useState<VideoModel[]>([]);
  // 🎞️ GIF (2026-12-10): motor que anima o quadro. "" = padrão do servidor (Grok).
  const [gifVideoModel, setGifVideoModel] = useState("");
  const [videoModel, setVideoModel] = useState("");
  const [videoQuality, setVideoQuality] = useState(""); // v2: resolução escolhida (key da quality)
  useEffect(() => {
    sfetch("/api/gen-models?kind=video").then((r) => r.json()).then((j) => {
      const list = (Array.isArray(j) ? j : j?.data ?? []).filter((m: { min_plan?: string | null; slug?: string; premium?: boolean }) => !m.min_plan && !ehModeloPremium(m));
      setVideoModels(list);
      const padrao = padraoVideoCatalogo(list);
      if (padrao) setVideoModel((cur) => cur || padrao.slug);
    }).catch(() => {});
  }, []);
  // v2: ao trocar de modelo, reseta a qualidade pra default do modelo (ou 1ª). Sem qualidades → "".
  // Trocou o modelo (ou o catálogo): a resolução volta à padrão dele. Comparado na renderização.
  const [videoVisto, setVideoVisto] = useState({ videoModel, videoModels });
  if (videoVisto.videoModel !== videoModel || videoVisto.videoModels !== videoModels) {
    setVideoVisto({ videoModel, videoModels });
    const m = videoModels.find((x) => x.slug === videoModel);
    setVideoQuality(m?.qualities?.length ? (m.default_quality || m.qualities[0].key) : "");
  }
  // Catálogo de MODELOS de imagem (text-to-image). Cada um com custo próprio. Vazio = back-end default.
  const [imageModels, setImageModels] = useState<ImageModel[]>([]);
  const [imageModel, setImageModel] = useState("");
  const [imageQuality, setImageQuality] = useState(""); // qualidade (resolução) da imagem
  useEffect(() => {
    sfetch("/api/gen-models?kind=image").then((r) => r.json()).then((j) => {
      const list = (Array.isArray(j) ? j : j?.data ?? []).filter((m: { subtype?: string }) => m.subtype === "text_to_image");
      setImageModels(list);
      // Default = o MAIS BARATO, não o primeiro da lista. `list[0]` era posicional: reordenar o
      // catálogo no Filament trocava, em silêncio, o modelo padrão e o CUSTO de toda geração de
      // mídia. Aqui se gera em volume, então barato é o default certo; empate resolve pela ordem
      // do catálogo. (Personagens usa outro default de propósito — lá a base é a âncora de
      // identidade do personagem inteiro e vale pagar por qualidade; ver Personagens.tsx.)
      const barato = [...list].sort((a: ImageModel, b: ImageModel) =>
        (a.cost_credits ?? Number.MAX_SAFE_INTEGER) - (b.cost_credits ?? Number.MAX_SAFE_INTEGER))[0];
      if (barato) setImageModel((cur) => cur || barato.slug);
    }).catch(() => {});
  }, []);
  // Ao trocar de modelo de imagem, reseta a qualidade pra default (ou 1ª); sem qualidades → "".
  const [imagemVisto, setImagemVisto] = useState({ imageModel, imageModels });
  if (imagemVisto.imageModel !== imageModel || imagemVisto.imageModels !== imageModels) {
    setImagemVisto({ imageModel, imageModels });
    const m = imageModels.find((x) => x.slug === imageModel);
    setImageQuality(m?.qualities?.length ? (m.default_quality || m.qualities[0].key) : "");
  }

  return {
    videoModels, videoModel, setVideoModel, videoQuality, setVideoQuality, gifVideoModel, setGifVideoModel,
    imageModels, imageModel, setImageModel, imageQuality, setImageQuality,
  };
}

export type ModelosDeMidia = ReturnType<typeof useModelosDeMidia>;
