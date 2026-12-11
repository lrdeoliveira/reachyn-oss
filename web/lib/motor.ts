// ONDE cada motor roda — vocabulário ÚNICO do FoxAssets (definido em 2026-07-30).
//
// O problema que isto resolve: a tela misturava três coisas muito diferentes sob nomes que não
// diziam nada. "Econômico" e "Estúdio Local" apareciam lado a lado no mesmo seletor, sem contar
// que um cobra por peça e o outro depende de um servidor estar de pé. Pior: "Estúdio LOCAL"
// mentia — o ComfyUI costuma estar no servidor remoto, que de local não tem nada.
//
// Três lugares, e a diferença entre eles é o que muda a decisão ANTES do clique:
//   ☁️ Nuvem     — o serviço de geração. Sempre disponível, cobra crédito por peça.
//   🎛️ Estúdio   — o SEU ComfyUI, esteja ele nesta máquina ou num servidor remoto. Não cobra crédito por
//                  peça (gasta tempo de GPU), mas só funciona com o servidor de pé.
//   💻 Este máquina local  — o que roda nesta máquina por bridge: a CLI de imagem e o Blender.
//                  Usa assinatura/CPU-GPU daqui, não crédito.
//
// White-label (#6): tudo aqui fala de LUGAR, nunca de provedor. Nenhum rótulo pode virar o nome
// de uma empresa de IA.

export type MotorLugar = "nuvem" | "estudio" | "mac";

export const MOTORES: Record<MotorLugar, { icone: string; nome: string; ajuda: string }> = {
  nuvem: {
    icone: "☁️",
    nome: "Nuvem",
    ajuda: "Roda no serviço de geração: sempre disponível e cobra crédito por peça.",
  },
  estudio: {
    icone: "🎛️",
    nome: "Estúdio",
    ajuda:
      "Roda no SEU servidor de geração (nesta máquina ou no servidor remoto): não cobra crédito por peça, " +
      "gasta tempo de GPU — e só funciona com o servidor de pé.",
  },
  mac: {
    icone: "💻",
    nome: "Este máquina local",
    ajuda: "Roda nesta máquina (CLI de imagem, Blender): usa sua assinatura e o hardware daqui, não crédito.",
  },
};

/** Lugar de um modelo do catálogo. Sem a flag (catálogo antigo) assume nuvem: é o que era antes
 *  de existir motor próprio, e errar pra "nuvem" é o erro seguro — no máximo o rótulo some. */
export function lugarDe(m?: { runs_on?: MotorLugar } | null): MotorLugar {
  return m?.runs_on ?? "nuvem";
}

// ─── ORIGEM (só operador) ────────────────────────────────────────────────────
//
// O `runs_on` acima é o vocabulário do CLIENTE e continua valendo. Mas pra ORGANIZAR A CRIAÇÃO
// ele é grosso demais: KIE, MiniMax e Google viram todos "☁️ Nuvem", e Higgsfield e mmx viram os
// dois "💻 Este máquina local" — sendo que cada um consome uma CONTA diferente, e é a conta que acaba.
// (2026-07-20: o saldo do KIE zerou e o sintoma chegou como "geração falhando".)
//
// Por isso o backend manda `origem` com o nome da origem — e SÓ pro operador (mesmo tratamento do
// `real_name`; o cliente não recebe o campo e continua vendo só o lugar). White-label (#6) segue
// intacto: quem não é operador nunca lê estes nomes.

/** Origem em TEXTO puro ("VPS", "máquina local", "GPU pequena", "API HeyGen"), sem emoji (2026-12-07: o 🟩
 *  do GPU pequena ficou feio). Ícone de verdade (SVG) não renderiza dentro de <option> nativo. */
type ComOrigem = { runs_on?: MotorLugar; origem?: string } | null | undefined;

/** Nome da origem quando o backend mandou (só operador); senão null. */
export function origemDe(m?: ComOrigem): string | null {
  const o = m?.origem?.trim();

  return o ? o : null;
}

/** Marca de onde roda — SÓ para o operador ("VPS", "GPU pequena", "API HeyGen"). Para o
 *  cliente devolve "" : ele vê só o nome do modelo, sem localização (pedido de 2026-12-07). */
export function marcaMotor(m?: ComOrigem): string {
  const o = origemDe(m);

  return o ?? "";
}

/** Mesmo que marcaMotor (mantido para os chips/badges). */
export function rotuloMotor(m?: ComOrigem): string {
  return marcaMotor(m);
}

/** Nome para seletor e badge: "VPS · Grok Imagine…" para o operador, só o nome para o cliente. */
export function rotuloModelo(m?: ComOrigem & ModelLike): string {
  const marca = marcaMotor(m);
  const nome = nomeModelo(m);

  return marca ? `${marca} · ${nome}` : nome;
}

/** Dica (tooltip): para o operador diz onde roda; para o cliente, nada de localização. */
export function ajudaMotor(m?: ComOrigem): string {
  const o = origemDe(m);

  return o ? `Roda em: ${o}.` : "";
}

export type ModelLike = {
  slug?: string;
  real_name?: string;
  display_name?: string;
  origem?: string;
} | null | undefined;

/**
 * Rótulos descritivos e autoexplicativos para os selects de modelos.
 * Mapeia slug ou provider_model_id para um rótulo que diz claramente
 * o modelo e a sua vocação principal (qualidade máxima, consistência de personagem, rascunho rápido, etc.).
 */
const NOMES_DESCRITIVOS: Record<string, string> = {
  // Imagem
  "img-google-nano2": "Nano Banana (Econômico · aceita referência)",
  // gemini-2.5-flash-image é o Nano Banana 1 (estava rotulado como "Nano Banana 2" por engano).
  "gemini-2.5-flash-image": "Nano Banana (Econômico · aceita referência)",
  // Google direto, cadastrados em 2026-12-09 (migration nano_banana_google_direto).
  "gemini-nano-banana-3": "Nano Banana 3 (Imagem padrão · aceita referência)",
  "gemini-nano-banana-2.1": "Nano Banana 2.1 (Rápido · aceita referência)",
  "gemini-3.1-flash-image": "Nano Banana 2 (Qualidade · aceita referência)",
  "gemini-3.1-flash-lite-image": "Nano Banana 2 Lite (Econômico · aceita referência)",
  "gemini-3-pro-image": "Nano Banana Pro (Máxima qualidade · aceita referência)",
  "nano-banana-2": "Nano Banana 2 (Qualidade Máxima · Fotorrealismo)",
  "img-cli-mmx": "MiniMax (Consistência de Personagem)",
  "img-mmx-h3": "MiniMax H3 Image (2K · Formato livre · Edição)",
  "img-api-h3": "MiniMax H3 Image (2K · Formato livre)",
  "img-api-h3-rapido": "MiniMax H3 Image Rápido (2K · Formato livre)",
  "img-api-h3-ref": "MiniMax H3 Âncora (Referência i2i)",
  "MiniMax-H3-Image": "MiniMax H3 Image (2K · Formato livre)",
  "MiniMax-H3-Image-Highspeed": "MiniMax H3 Image Rápido (2K · Formato livre)",
  "img-cli-cursor": "Cursor (Rascunho Rápido · Assinatura)",
  "img-referencia": "Nano Banana (Âncora de personagem · Referência i2i)",
  "img-padrao": "MiniMax API (Contingência)",
  "img-realista": "Seedream 4.5 (Model Sheet)",

  // Vídeo
  "vid-premium": "Veo 3.1 (Cinematográfico + Áudio Nativo)",
  "veo": "Veo 3.1 (Cinematográfico + Áudio Nativo)",
  "vid-mmx-cli": "Hailuo 2.3 (Movimento Humano · Físicas)",
  "mmx-hailuo": "Hailuo 2.3 (Movimento Humano · Físicas)",
  "vid-simples": "Hailuo 2.3 API (Contingência)",
  "vid-api-h3": "MiniMax H3 Vídeo (768P · 4-15 s)",
  "MiniMax-H3": "MiniMax H3 Vídeo (768P · 4-15 s)",
  "MiniMax-Hailuo-2.3": "Hailuo 2.3 API (Contingência)",
  "vid-lipsync": "OmniHuman 1.5 (Fala Sincronizada · Lip Sync)",
  "omni-human-1-5": "OmniHuman 1.5 (Fala Sincronizada · Lip Sync)",
  "vid-cinema-pro": "Kling 3.0 (Cinema Pro · Continuidade)",
  "kling-3.0": "Kling 3.0 (Cinema Pro · Continuidade)",
  "kling-3.0/video": "Kling 3.0 (Cinema Pro · Continuidade)",
  "vid-heygen-video": "HeyGen Video 1 (Cena · Fotorrealismo)",
  "heygen-video-1": "HeyGen Video 1 (Cena · Fotorrealismo)",
  "vid-heygen-avatar": "HeyGen Avatar (Apresentador · Lip Sync)",
  "heygen-avatar": "HeyGen Avatar (Apresentador · Lip Sync)",
  "vid-heygen-avatar-6-turbo": "HeyGen Avatar 6 Turbo (Apresentador · até 2K)",
  "heygen-avatar-6-turbo": "HeyGen Avatar 6 Turbo (Apresentador · até 2K)",
  "vid-heygen-avatar-6-pro": "HeyGen Avatar 6 (Apresentador · 2K)",
  "heygen-avatar-6": "HeyGen Avatar 6 (Apresentador · 2K)",
  "audio-heygen-voice-1": "HeyGen Voice 1 (Narração · PT e EN)",
  "heygen-voice-1": "HeyGen Voice 1 (Narração · PT e EN)",
  "audio-heygen-voice-1-turbo": "HeyGen Voice 1 Turbo (Narração · PT e EN · Rápida)",
  "heygen-voice-1-turbo": "HeyGen Voice 1 Turbo (Narração · PT e EN · Rápida)",

  // Modelos KIE.ai (Vídeo & Lip Sync)
  "vid-kie-kling-3-pro": "Kling 3.0 Pro (Cinema · Multi-Shots & 1080p)",
  "kling/v3-turbo-text-to-video": "Kling 3.0 Pro (Cinema · Multi-Shots & 1080p)",
  "kling/v3-turbo-image-to-video": "Kling 3.0 Pro (Cinema · Multi-Shots & 1080p)",
  "vid-kie-kling-26": "Kling 2.6 (Movimento Cinemático & Físicas)",
  "kling-v2-6-pro": "Kling 2.6 (Movimento Cinemático & Físicas)",
  "vid-kie-seedance-2": "Seedance 2.0 (Movimento Fluido & Alta Dinâmica)",
  "bytedance/seedance-2": "Seedance 2.0 (Movimento Fluido & Alta Dinâmica)",
  "vid-kie-seedance-pro": "Seedance 1.5 Pro (Equilibrado · Custo-Benefício)",
  "bytedance/seedance-1.5-pro": "Seedance 1.5 Pro (Equilibrado · Custo-Benefício)",
  "vid-kie-wan-27": "Wan 2.7 (Render Fino & Detalhes Suaves)",
  "wan/2-7-text-to-video": "Wan 2.7 (Render Fino & Detalhes Suaves)",
  "wan/2-7-image-to-video": "Wan 2.7 (Render Fino & Detalhes Suaves)",
  "vid-kie-hailuo-turbo": "Hailuo 2.3 Turbo (Expressão Facial & Físicas KIE)",
  "minimax/hailuo-02": "Hailuo 2.3 Turbo (Expressão Facial & Físicas KIE)",
  "vid-kie-omnihuman": "OmniHuman 1.5 (Apresentador · Lip Sync KIE)",

  // Modelos KIE.ai (Imagem & Edição)
  "img-kie-ideogram-2": "Ideogram 2.0 (Design Gráfico & Tipografia)",
  "ideogram/v2": "Ideogram 2.0 (Design Gráfico & Tipografia)",
  "img-kie-flux-pro": "FLUX 1.1 Pro (Fotorrealismo Ultra & Detalhes)",
  "black-forest-labs/flux-1.1-pro": "FLUX 1.1 Pro (Fotorrealismo Ultra & Detalhes)",
  "img-kie-imagen-3": "Imagen 3.0 (Iluminação Rica & Composição)",
  "google/imagen-3": "Imagen 3.0 (Iluminação Rica & Composição)",
  "edit-kie-upscale": "Topaz 4K HDR (Restauração e Super-Resolução)",
  "topaz/image-upscale": "Topaz 4K HDR (Restauração e Super-Resolução)",
  "edit-kie-remove-bg": "Remove Background Ultra (Recorte & Transparência KIE)",
  "bria/remove-background": "Remove Background Ultra (Recorte & Transparência KIE)",

  // Texto
  "txt-google-flash": "Gemini 3.8 Flash (Roteiro e Pesquisa Profunda)",
  "gemini-3.8-flash": "Gemini 3.8 Flash (Roteiro e Pesquisa Profunda)",
  "txt-cursor": "Cursor Agent (Criação de Conteúdo · Roteiro)",
  "txt-rapido": "MiniMax (Texto Rápido · Síntese)",

  // Áudio
  "audio-narracao": "ElevenLabs (Voz HD · Emoção)",
  "eleven_multilingual_v2": "ElevenLabs (Voz HD · Emoção)",
  "eleven_v3": "ElevenLabs v3 (Narração expressiva)",
  "audio-mmx-tts": "MiniMax TTS (Voz Rápida · Assinatura)",
  "mmx-tts": "MiniMax TTS (Voz Rápida · Assinatura)",
};

/** Tira o " (Origem)" do fim do nome. A origem é texto livre do cadastro: entra escapada na
 *  expressão regular (um "(" solto derrubava a tela inteira com SyntaxError). */
function semOrigemNoFim(nome: string, origem: string): string {
  const literal = origem.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
  return nome.replace(new RegExp(`\\s*\\(${literal}\\)\\s*$`, "i"), "").trim() || nome;
}

/**
 * Nome do modelo pra mostrar no select DEPOIS da origem, sem repetir a origem.
 * Prioriza rótulos descritivos com vocação técnica ("Nano Banana 2 (Qualidade Máxima · Fotorrealismo)"),
 * permitindo ao operador escolher o motor exato para cada necessidade.
 */
export function nomeModelo(m?: ModelLike): string {
  if (!m) return "";

  const slug = m.slug?.trim() ?? "";
  const real = m.real_name?.trim() ?? "";
  const exibicao = m.display_name?.trim() ?? "";
  const origem = m.origem?.trim() ?? "";

  // White-label (#6): a tabela nomeia provedores. Só o operador recebe real_name do
  // GenModelResource, então sem ele (cliente) fica o display_name escrito no admin.
  if (real === "") return exibicao || slug;

  // 1. Se tem mapeamento explícito por slug ou provider_model_id, usa o rótulo descritivo
  if (slug && NOMES_DESCRITIVOS[slug]) {
    return NOMES_DESCRITIVOS[slug];
  }
  if (real && NOMES_DESCRITIVOS[real]) {
    return NOMES_DESCRITIVOS[real];
  }

  // 2. Se o display_name já traz uma descrição informativa própria
  if (exibicao && (exibicao.includes("·") || exibicao.includes("("))) {
    return origem === "" ? exibicao : semOrigemNoFim(exibicao, origem);
  }

  // 3. Fallback inteligente
  const redundante = origem !== "" && real.toLowerCase().startsWith(origem.toLowerCase());
  const nome = redundante || real === "" ? exibicao : real;

  return origem === "" ? nome : semOrigemNoFim(nome, origem);
}
