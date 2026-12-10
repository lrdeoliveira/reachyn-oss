import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { CAMERA_LENTE_VAZIA, type CameraLente } from "@/lib/cameraLente";
import { LEGENDA_DEFAULT, type EstiloLegendaState } from "@/components/EstiloLegenda";

/** Campos do card de Imagem (também lidos pelo GIF, pelo logo e pelo "Vestir com a marca"). */
export function useFormImagem() {
  const [imagePrompt, setImagePrompt] = useState("");
  const [imgStyle, setImgStyle] = useState("realista");
  // 🎥 Câmera e lente da imagem/GIF (lib/cameraLente.ts): vira frase somada ao pedido.
  const [camLente, setCamLente] = useState<CameraLente>(CAMERA_LENTE_VAZIA);
  const [logoPreset, setLogoPreset] = useState("minimalista"); // preset do logotipo (Gerar imagem → Logo)
  const [imgAspect, setImgAspect] = useState("9:16"); // formato da imagem: 9:16|1:1|16:9|4:5
  return { imagePrompt, setImagePrompt, imgStyle, setImgStyle, camLente, setCamLente, logoPreset, setLogoPreset, imgAspect, setImgAspect };
}
export type FormImagem = ReturnType<typeof useFormImagem>;

/** Campos do painel unificado "Gerar vídeo": opções combináveis, voz e estilo da legenda. */
export function useFormVideo() {
  const [videoPrompt, setVideoPrompt] = useState("");
  const [vidStyle, setVidStyle] = useState("cinematografico");
  // 🎨 Acabamento Hollywood (Sprint B) — grain da montagem (o color grade é compartilhado com a imagem).
  const [grain, setGrain] = useState(false);
  const [duration, setDuration] = useState("5"); // duração de cada clipe (s) — provider: 5/10
  const [scenes, setScenes] = useState(5); // nº de cenas do vídeo sincronizado (input manual)
  const [vidAspect, setVidAspect] = useState("9:16"); // formato do vídeo: 9:16|16:9
  const [voice, setVoice] = useState("Ey5AWb48tVX1IOcikcht"); // voz default
  const [lang, setLang] = useState("pt-BR"); // idioma da narração: vale p/ sincronizado E Vídeo Premium (Veo)
  // Painel unificado "Gerar vídeo": opções combináveis.
  const [narration, setNarration] = useState(false); // narração com voz (mostra voz+idioma)
  const [subtitles, setSubtitles] = useState(false);  // legenda na tela (permitida sem narração)
  // Estilo da legenda QUEIMADA (mesmo do Histórias e do EstiloLegenda): começa no padrão a cada
  // abertura do Estúdio — aqui não é lembrado entre visitas, como sempre foi.
  const [legenda, setLegenda] = useState<EstiloLegendaState>(LEGENDA_DEFAULT);
  const ajustarLegenda = (p: Partial<EstiloLegendaState>) => setLegenda((prev) => ({ ...prev, ...p }));
  // 🎞️ Legenda ANIMADA (overlay Remotion): "" = queimada (padrão) | pop | karaoke | bounce.
  const [subtitleAnim, setSubtitleAnim] = useState("");        // preset da animação da legenda
  const [subtitleAccentColor, setSubtitleAccentColor] = useState("#FFD700"); // realce da palavra ativa
  const [music, setMusic] = useState(false);          // trilha musical de fundo
  const [premium, setPremium] = useState(false);      // qualidade Premium (Veo): 1 cena, áudio nativo
  const [veoNarration, setVeoNarration] = useState(false); // Veo: troca o áudio nativo pela narração própria (voz do tenant) + legenda
  // Vozes de narração vêm da conta do provedor (dinâmico) — não mais hardcoded. Se a voz
  // selecionada não estiver na lista carregada, cai na primeira disponível. A lista em si é do
  // NarradorSeletor; aqui só se garante que a voz escolhida existe na conta.
  useEffect(() => {
    sfetch("/api/studio/voices").then((r) => r.json()).then((j) => {
      const vs = (j?.ok && Array.isArray(j.voices)) ? j.voices : [];
      if (vs.length) setVoice((cur) => (vs.some((v: { id: string }) => v.id === cur) ? cur : vs[0].id));
    }).catch(() => {});
  }, []);
  return {
    videoPrompt, setVideoPrompt, vidStyle, setVidStyle, grain, setGrain, duration, setDuration, scenes, setScenes,
    vidAspect, setVidAspect, voice, setVoice, lang, setLang, narration, setNarration, subtitles, setSubtitles,
    legenda, ajustarLegenda, subtitleAnim, setSubtitleAnim, subtitleAccentColor, setSubtitleAccentColor,
    music, setMusic, premium, setPremium, veoNarration, setVeoNarration,
  };
}
export type FormVideo = ReturnType<typeof useFormVideo>;
