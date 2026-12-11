// 📊 O QUE CADA MODELO FAZ — texto da página /modelos (tabela de comparação, 2026-12-05).
// O catálogo (/api/gen-models) dá nome, custo, onde roda e se aceita referência; aqui fica só o
// que o catálogo não sabe: para que serve e o tempo MEDIDO (nunca estimado — sem medição, fica
// vazio). Modelo novo no catálogo aparece na tabela mesmo sem linha aqui.

export type InfoModelo = {
  /** para que serve / ponto forte */
  uso: string;
  /** limite ou cuidado que vale saber antes de escolher */
  limite?: string;
  /** tempo medido de uma geração, com a data/condição da medida */
  tempo?: string;
};

export const INFO_MODELOS: Record<string, InfoModelo> = {
  // ——— Texto ———
  "txt-rapido": { uso: "Roteiros, legendas, ideias e resumos. É o texto padrão do Reachyn.", limite: "Pela sua assinatura; sem custo extra por pedido." },

  // ——— Imagem ———
  "img-mmx-h3": {
    uso: "Imagem padrão do Reachyn: 2K, formato livre e edição por texto a partir de uma imagem (aceita 1 referência). A de maior qualidade da MiniMax.",
    limite: "Vai pela fila.",
    tempo: "~13 s de geração (teste de 05/12, 9:16 em 1536×2720)",
  },
  "img-api-h3": {
    uso: "Imagem padrão do Reachyn: 2K, formato livre (qualquer proporção entre 1:3 e 3:1) e edição por texto a partir de imagens de referência. Pela API oficial da MiniMax.",
    limite: "Vai pela fila.",
  },
  "img-api-h3-rapido": {
    uso: "A mesma imagem H3 em versão rápida: mesma qualidade de formato e mesmos recursos, resposta mais veloz.",
    limite: "Custa um pouco mais que a imagem comum. Vai pela fila.",
  },
  "img-api-h3-ref": {
    uso: "Ancorar a imagem em fotos de referência (i2i): a imagem inteira serve de base para pose, cenário, personagem ou estilo.",
    limite: "Vai pela fila.",
  },
  "img-referencia": {
    uso: "Ancorar a imagem numa foto de referência (i2i): mantém pose, cenário ou estilo da foto.",
    limite: "Custa 3× a imagem comum. Vai pela fila.",
  },

  // ——— Vídeo ———
  "vid-mmx-cli": {
    uso: "Clipe com movimento humano e física realista, a partir de texto ou de uma imagem.",
    limite: "A assinatura atual dá poucos clipes por dia.",
    tempo: "~3 min (194 s, teste de 05/12)",
  },
  "vid-heygen-video": { uso: "Cena fotorrealista, de 5 ou 10 segundos, em 768p.", limite: "Cobrado por segundo de vídeo." },
  "vid-heygen-avatar": { uso: "Apresentador falando para a câmera, com a boca sincronizada à narração.", limite: "Substituído pelo Avatar 6." },
  "vid-heygen-avatar-6-turbo": { uso: "Apresentador principal: fala para a câmera com a boca sincronizada, até 2K.", limite: "Cobrado por segundo de fala." },
  "vid-heygen-avatar-6-pro": { uso: "Apresentador com mais qualidade de rosto, em 2K.", limite: "O dobro do Turbo por segundo." },
  "audio-heygen-voice-1": { uso: "Narração com vozes em português e inglês.", limite: "Cobrada por caractere; use as vozes da lista do modelo." },
  "audio-heygen-voice-1-turbo": { uso: "Narração mais rápida e barata, vozes em português e inglês.", limite: "Cobrada por caractere; use as vozes da lista do modelo." },

  // ——— Áudio ———
  "audio-narracao-v3": { uso: "Narração mais expressiva: a emoção do roteiro vira entonação.", limite: "Só no seu plano. A conta cobra por caractere.", tempo: "poucos segundos (teste de 05/12)" },
  "audio-narracao": { uso: "Voz HD estável, boa para narração longa.", limite: "Só no seu plano. A conta cobra por caractere.", tempo: "poucos segundos (teste de 05/12)" },
  "audio-mmx-tts": { uso: "Narração rápida pela assinatura.", limite: "Usa só as vozes da MiniMax." },
};
