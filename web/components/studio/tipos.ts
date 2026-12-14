// Tipos, constantes e o contexto compartilhado pelas peças do Estúdio (components/Studio.tsx).
// Saíram do Studio.tsx em 2026-12-10, quando o componente foi quebrado em peças (docs/PLANO-REVISAO-2026-12.md).

import type { useJobs } from "@/lib/jobs";
import type { MotorLugar } from "@/lib/motor";
import type { IntervaloFn } from "./useIntervalos";
// TÉCNICA da imagem (do que ela é feita) — catálogo único em lib/imageStyles, compartilhado
// com Personagens. A COR mora no seletor 🎨 Cor (GRADE_OPTIONS), como no painel de vídeo.
import { IMAGE_STYLES as STYLES } from "@/lib/imageStyles";

// 📰 O card VOX morava aqui e virou ABA PRÓPRIA (hoje /video, estilo "vox" — components/video/VideoStudio.tsx) em
// 2026-08-05: storyboard revisável, presets de roteiro/estilo/direção e montador de clipes.
export type Research = { answer: string; brief: string; summary: string; results: { title: string; url: string; source?: string }[] };
export type Media = { id: string; kind: string; url: string; style?: string; platforms?: string[]; scene?: number; composed?: boolean; pendente?: string[] | null; aviso?: string | null };
// v2: qualidade (resolução) com preço por duração (p5=5s, p10=10s), já com margem.
export type VQuality = { key: string; label: string; p5: number | null; p10: number | null; p?: number | null };
// `runs_on`/`origem` vêm do MESMO GenModelResource que as abas Imagem/Vídeo já liam (a Mídia
// chama /gen-models sem `all=1`, mas o recurso é o mesmo) — só não estavam declarados aqui, então
// o dado chegava e era jogado fora. São eles que dizem ONDE a peça vai ser gerada (☁️ nuvem que
// cobra crédito · 🎛️ ComfyUI que depende do servidor de pé · 💻 este Mac por assinatura), que é a
// informação que muda a decisão ANTES do clique. Ver lib/motor.ts.
type MotorFields = { runs_on?: MotorLugar; origem?: string };
export type VideoModel = { slug: string; display_name: string; cost_credits: number | null; real_name?: string; qualities?: VQuality[]; default_quality?: string } & MotorFields;
export type ImageModel = { slug: string; display_name: string; cost_credits: number | null; real_name?: string; qualities?: VQuality[]; default_quality?: string } & MotorFields;

// Papéis da referência i2i — o que APROVEITAR de cada imagem. Espelha StudioController::REF_ROLES.
export type RefRole = "identidade" | "composicao" | "estilo";
export const REF_ROLES: [RefRole, string, string][] = [
  ["identidade", "🎭 Identidade", "Copia o assunto exatamente — mesma pessoa, produto ou personagem."],
  ["composicao", "🖼️ Composição", "Copia o enquadramento e o ângulo. Ignora o assunto e as cores."],
  ["estilo", "🎨 Direção de arte", "Copia paleta, luz e textura. Ignora o assunto e o enquadramento."],
];

export const VIDEO_STYLES: [string, string][] = [
  ["cinematografico", "🎬 Cinematográfico"], ["dinamico", "⚡ Dinâmico"], ["documental", "📹 Documental"],
  ["timelapse", "⏱️ Timelapse"], ["anime", "🎌 Anime"], ["3d", "🧸 3D animado"],
  ["noir", "🎞️ Noir"], ["vintage", "📺 Vintage"], ["aereo", "🚁 Aéreo"],
  ["slowmotion", "🐢 Slow-motion"], ["cyberpunk", "🌃 Cyberpunk"], ["vlog", "🎙️ Vlog"],
];
// Presets de LOGOTIPO (o look; o subject vem do prompt). Texto em IA é fraco → presets são icônicos.
export const LOGO_PRESETS: [string, string][] = [
  ["minimalista", "◻️ Minimalista (vetor flat)"], ["mascote", "🦊 Mascote"], ["emblema", "🛡️ Emblema / Badge"],
  ["moderno", "✨ Moderno (app icon)"], ["lettering", "🔤 Lettering / Monograma"],
];
export const STYLE_LABELS: Record<string, string> = { ...Object.fromEntries(STYLES), ...Object.fromEntries(VIDEO_STYLES), viral: "✨ Viral", logo: "🏷️ Logo", gif: "✨ GIF" };
export type Step = "research" | "content" | "media" | "approve" | "publish";
export const KEY = "reachyn_draft";
// Opções de duração do vídeo direto (o provider gera 5s ou 10s por clipe).
export const DURATIONS: [string, string][] = [["5", "5s"], ["10", "10s"]];
// Formatos: imagem aceita os 4; vídeo só vertical (9:16) ou horizontal (16:9).
export const IMG_ASPECTS: [string, string][] = [["9:16", "9:16 vertical"], ["1:1", "1:1 quadrado"], ["16:9", "16:9 horizontal"], ["4:5", "4:5 retrato"]];
export const VID_ASPECTS: [string, string][] = [["9:16", "9:16 vertical"], ["16:9", "16:9 horizontal"]];
// Teto de duração total do vídeo: 5 min (300s). nº máx de cenas = 300 / duração-do-clipe.
const MAX_VIDEO_SECONDS = 300;
export const maxScenesFor = (dur: string) => Math.floor(MAX_VIDEO_SECONDS / (dur === "10" ? 10 : 5)); // 300/5=60; 300/10=30
// Idioma da narração — vale para o vídeo sincronizado E para o Vídeo Premium (Veo).
export const LANGS: [string, string][] = [["pt-BR", "Português (BR)"], ["en-US", "Inglês (US)"]];

/** SEÇÃO do passo "media" (reorganização 2026-12-05: uma aba por tipo de peça). Sem seção = a
 *  tela inteira antiga. "post" = a Mídia do post (textos, destino, mídia do post e "adicionar da
 *  galeria" — não gera nada); as outras = só o bloco daquele tipo + a grade das peças daquele tipo. */
export type SecaoMidia = "post" | "imagem" | "video" | "musica" | "carrossel" | "motion" | "cortes";

// `gerar` restringe os botões da seção de imagem a uma peça só: Criar > Imagem tem as abas
// Imagem, GIF, Logo e Carrossel (2026-12-07, pedido do dono) e cada aba mostra só o seu botão.
// Sem `gerar` (ex.: Mídia do post) aparecem os três, como antes.
export type GerarPeca = "image" | "gif" | "logo";

/** A grade de cada aba Criar mostra só as peças do seu tipo. */
export function tipoDaSecao(secao: SecaoMidia | undefined, kind: string): boolean {
  switch (secao) {
    case "imagem": case "carrossel": return kind === "image";
    case "video": case "motion": case "cortes": return kind === "video";
    case "musica": return kind === "audio";
    default: return true;
  }
}

/** Redes a que um item de mídia se destina ([] / ausente = todas, retrocompat). */
export const mediaNetsOf = (m: Media) => (Array.isArray(m.platforms) ? m.platforms : []);

/** Moldura padrão dos cards do Estúdio. */
export const CARD = { background: "var(--panel)", border: "1px solid var(--line)", borderRadius: 12, padding: 16 } as const;

export type Personagem = { id: number; name: string };

/**
 * O que toda ação de geração do Estúdio precisa: o rascunho, a lista de mídia, a trava `busy`,
 * a mensagem de rodapé, os acompanhamentos por intervalo da tela e a Central de Tarefas.
 * Montado uma vez por render no Studio.tsx e passado às peças.
 */
export type ContextoMidia = {
  draftId: string | null;
  keyword: string;
  media: Media[];
  setMedia: React.Dispatch<React.SetStateAction<Media[]>>;
  mediaNets: string[];
  adotarDraft: (id?: string) => void;
  setBusy: (b: string | null) => void;
  setMsg: (m: string | null) => void;
  intervalo: IntervaloFn;
  jobs: ReturnType<typeof useJobs>;
};
