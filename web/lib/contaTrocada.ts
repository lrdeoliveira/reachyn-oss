// Troca de conta externa no Histórico (C5, revisão 9).
//
// O servidor (PublicationController::contaTrocada) recusa retry/republish/repost com 422
// `precisa_confirmar_conta` quando a conta conectada à rede não é a da publicação original. A
// pessoa precisa ver a conta anterior e a nova e confirmar; a confirmação vai como
// `confirmar_conta: <id exato da conta nova>` e o servidor revalida antes de enviar. Se a conta já
// virou outra enquanto o diálogo estava aberto, ele devolve 422 de novo com os dados novos e o
// diálogo reabre com eles (nunca se confirma uma conta que a pessoa não viu).
//
// Consulta de contas que falhou volta 503 `conta_inconclusiva`: nada foi enviado e a mensagem do
// servidor ("Não deu para conferir a conta agora; tente de novo.") é mostrada como está.

import { confirmar } from "@/components/ui/Dialogo";

export type TrocaDeConta = {
  platform: string;
  profile_id: number;
  profile: string;
  conta_anterior: string;
  conta_nova: string;
  conta_nova_nome?: string;
};

const NOME_DA_REDE: Record<string, string> = {
  instagram: "Instagram", facebook: "Facebook", linkedin: "LinkedIn", tiktok: "TikTok", youtube: "YouTube",
  twitter: "X", threads: "Threads", pinterest: "Pinterest", reddit: "Reddit", bluesky: "Bluesky", googlebusiness: "Google Business",
};

/** Texto do diálogo: por destino, a conta anterior e a nova (nome quando o servidor resolveu). */
export function textoDaTroca(trocas: TrocaDeConta[]): string {
  const linhas = trocas.map((t) => {
    const rede = NOME_DA_REDE[t.platform] ?? t.platform;
    const nova = t.conta_nova_nome ? `${t.conta_nova_nome} (${t.conta_nova})` : t.conta_nova;
    return `• ${rede}${t.profile ? ` · ${t.profile}` : ""}\n   Antes: ${t.conta_anterior}\n   Agora: ${nova}`;
  });
  return `A conta conectada ${trocas.length > 1 ? "a estes destinos mudou" : "a este destino mudou"} desde a publicação original.\n\n${linhas.join("\n")}\n\nPublicar na conta nova? Nada foi enviado ainda.`;
}

export function confirmarTrocaDeConta(trocas: TrocaDeConta[]): Promise<boolean> {
  return confirmar(textoDaTroca(trocas), { confirmar: "Publicar na conta nova" });
}

export type CorpoDoHistorico = {
  ok?: boolean; error?: string;
  precisa_perfil?: boolean; perfis?: { id: number; name: string }[];
  precisa_confirmar_conta?: boolean; contas?: TrocaDeConta[]; conta_inconclusiva?: boolean;
  reposted_ok?: number; reposted_fail?: number;
};
export type RespostaDoHistorico = { r: Response; d: CorpoDoHistorico; cancelado: boolean };

/**
 * Faz a chamada e, se o servidor pedir confirmação de conta, mostra o diálogo e repete com o id
 * exato da conta nova. Até 3 rodadas: uma conta que muda sem parar acaba em erro, não em loop.
 */
export async function enviarComConfirmacaoDeConta(
  chamar: (extra: { confirmar_conta?: string | string[] }) => Promise<Response>,
  pedir: (trocas: TrocaDeConta[]) => Promise<boolean> = confirmarTrocaDeConta,
): Promise<RespostaDoHistorico> {
  let extra: { confirmar_conta?: string | string[] } = {};
  for (let rodada = 0; ; rodada++) {
    const r = await chamar(extra);
    const d = (await r.json().catch(() => ({}))) as CorpoDoHistorico;
    const trocas = d.contas;
    if (r.status === 422 && d.precisa_confirmar_conta && Array.isArray(trocas) && trocas.length > 0 && rodada < 2) {
      if (!(await pedir(trocas))) return { r, d, cancelado: true };
      const ids = [...new Set(trocas.map((t) => t.conta_nova))];
      extra = { confirmar_conta: ids.length === 1 ? ids[0] : ids };
      continue;
    }
    return { r, d, cancelado: false };
  }
}
