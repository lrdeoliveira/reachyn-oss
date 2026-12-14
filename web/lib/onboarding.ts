// Checklist de primeiro uso: regras puras (testáveis sem tela).

export type PassosOnboarding = {
  researched?: boolean;
  connected: boolean;
  media: boolean;
  published: boolean;
  /** Só há tentativas de publicação e todas falharam. */
  publish_failed?: boolean;
};

export type RespostaOnboarding = {
  ok: boolean;
  user_id?: number | null;
  tenant_id?: number | null;
  steps: PassosOnboarding;
};

export type PassoOnboarding = { key: keyof PassosOnboarding; label: string; desc: string; href: string; feito: boolean };

/**
 * Chave da dispensa: uma por usuário E por marca. `null` enquanto não se sabe quem é (não grava
 * nem lê nada — evita dispensar "para todos" por engano).
 */
export function chaveDispensaOnboarding(userId: number | null | undefined, tenantId: number | null | undefined): string | null {
  if (userId == null || tenantId == null) return null;
  return `reachyn.onboarding.dismissed.u${userId}.t${tenantId}`;
}

/**
 * Ordem dos passos: a primeira ação é a grátis (pesquisar e resumir, a promessa da landing); só
 * depois pede a conexão de rede social. "Publicou" só marca com entrega real; com apenas falhas
 * o passo vira "Resolver publicação" e leva ao histórico.
 */
export function montarPassos(s: PassosOnboarding): PassoOnboarding[] {
  const soFalhas = !s.published && !!s.publish_failed;
  return [
    { key: "researched", label: "Pesquise e resuma um tema", desc: "grátis: a IA lê as fontes e monta o resumo", href: "/", feito: !!s.researched },
    { key: "connected", label: "Conecte uma rede social", desc: "é onde seu conteúdo vai ser publicado", href: "/conexoes", feito: s.connected },
    { key: "media", label: "Gere sua primeira mídia", desc: "uma imagem ou vídeo na aba Mídia", href: "/midia", feito: s.media },
    soFalhas
      ? { key: "published", label: "Resolver publicação", desc: "a tentativa falhou: veja o motivo e tente de novo", href: "/publicacoes", feito: false }
      : { key: "published", label: "Aprove e publique", desc: "revise a peça e mande pras redes", href: "/aprovar", feito: s.published },
  ];
}
