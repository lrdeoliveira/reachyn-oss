// 🎥 CÂMERA E LENTE (2026-12-10, pedido do dono, inspirado no Cinema Studio do Open Generative
// AI, MIT). Cada escolha vira uma frase em inglês somada ao pedido do modelo; não muda o motor nem
// o custo. Diferente de lá, sem "8K/ultra-detailed/professional photography": esse vocabulário
// puxa o visual polido de IA que o Reachyn evita.

export type CameraLente = { camera: string; lente: string; focal: string; abertura: string };
export const CAMERA_LENTE_VAZIA: CameraLente = { camera: "", lente: "", focal: "", abertura: "" };

type Opcao = { v: string; rotulo: string; en: string };

export const CAMERAS: Opcao[] = [
  { v: "cine-digital", rotulo: "Cinema digital (full frame)", en: "shot on a full-frame digital cinema camera, natural color science, high dynamic range" },
  { v: "s35", rotulo: "Digital Super 35", en: "shot on a Super 35 digital cinema camera" },
  { v: "filme-35", rotulo: "Película 35 mm", en: "shot on 35mm motion picture film, fine organic grain, soft halation" },
  { v: "filme-16", rotulo: "Película 16 mm", en: "shot on classic 16mm film, visible grain, slightly soft, documentary texture" },
  { v: "filme-70", rotulo: "Grande formato 70 mm", en: "shot on grand format 70mm film, immense detail, rich tonality" },
  { v: "celular", rotulo: "Celular", en: "shot on a smartphone camera, handheld, natural everyday look" },
];

export const LENTES: Opcao[] = [
  { v: "prime-moderna", rotulo: "Prime moderna (nítida)", en: "premium modern prime lens, crisp and clean" },
  { v: "prime-vintage", rotulo: "Prime vintage (anos 70)", en: "1970s vintage cinema prime lens, gentle contrast, warm rendering" },
  { v: "anamorfica", rotulo: "Anamórfica", en: "classic anamorphic lens, horizontal lens flares, oval bokeh, widescreen feel" },
  { v: "bokeh-espiral", rotulo: "Retrato com bokeh em espiral", en: "swirl bokeh portrait lens" },
  { v: "macro", rotulo: "Macro", en: "extreme macro lens, tiny details filling the frame" },
  { v: "tilt", rotulo: "Tilt-shift (miniatura)", en: "tilt-shift lens, selective focus plane, miniature effect" },
  { v: "difusao", rotulo: "Filtro de difusão", en: "halation diffusion filter, soft glowing highlights" },
];

export const FOCAIS: Opcao[] = [
  { v: "14", rotulo: "14 mm · ultra-angular", en: "14mm ultra-wide perspective" },
  { v: "24", rotulo: "24 mm · angular", en: "24mm wide-angle perspective" },
  { v: "35", rotulo: "35 mm · natural", en: "35mm natural cinematic perspective" },
  { v: "50", rotulo: "50 mm · padrão", en: "50mm standard perspective" },
  { v: "85", rotulo: "85 mm · retrato", en: "85mm classic portrait perspective, flattering compression" },
  { v: "135", rotulo: "135 mm · tele", en: "135mm telephoto compression, distant background pulled close" },
];

export const ABERTURAS: Opcao[] = [
  { v: "f1.4", rotulo: "f/1.4 · fundo bem desfocado", en: "aperture f/1.4, shallow depth of field, creamy bokeh" },
  { v: "f4", rotulo: "f/4 · equilibrado", en: "aperture f/4, balanced depth of field" },
  { v: "f11", rotulo: "f/11 · tudo em foco", en: "aperture f/11, deep focus, sharp from foreground to background" },
];

const achar = (lista: Opcao[], v: string) => lista.find((o) => o.v === v)?.en;

/** Frase em inglês para somar ao pedido. Vazio quando nada foi escolhido. */
export function textoCameraLente(c: CameraLente): string {
  const partes = [achar(CAMERAS, c.camera), achar(LENTES, c.lente), achar(FOCAIS, c.focal), achar(ABERTURAS, c.abertura)].filter(Boolean);
  return partes.length ? `Camera and lens: ${partes.join("; ")}.` : "";
}

/** Soma a câmera/lente ao pedido do usuário (ou devolve o pedido intacto). */
export function comCameraLente(prompt: string, c: CameraLente): string {
  const t = textoCameraLente(c);
  return t ? `${prompt.trim()}\n\n${t}` : prompt;
}
