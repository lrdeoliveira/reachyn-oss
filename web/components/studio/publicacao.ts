// Regras puras da publicação do Estúdio (sem React, sem rede) — testadas em tests/components/studio.

export type PerfilZernio = { id: string; name: string; is_default: boolean; accounts: { platform: string; name: string }[] };
export type Conexoes = {
  accounts: { platform: string; name: string }[];
  manual: { platform: string; status: string }[];
  networks: { key: string; label: string; icon: string }[];
  profiles: PerfilZernio[];
};
export type ResultadoPublicacao = { platform: string; ok: boolean; profile?: string; skipped?: boolean; detail?: string };

/** Perfis-alvo por PADRÃO: só o perfil principal (is_default); sem principal, o primeiro. Os demais são opt-in. */
export function perfisPadrao(profiles: PerfilZernio[]): string[] {
  return profiles.filter((p) => p.is_default).map((p) => p.id).length
    ? profiles.filter((p) => p.is_default).map((p) => p.id)
    : profiles.slice(0, 1).map((p) => p.id);
}

/** Resumo do desfecho. Só diz "Publicado" quando TODAS as redes foram — antes a mensagem era
 *  "🚀 Publicado" mesmo com todas falhando. */
export function resumoPublicacao(results: ResultadoPublicacao[]): string {
  const linhas = results.map((x) => `${x.profile ? x.profile + " · " : ""}${x.platform} ${x.ok ? (x.skipped ? "✅ (já estava no ar)" : "✅") : "❌" + (x.detail ? ` (${x.detail})` : "")}`).join("  ");
  const ok = results.filter((x) => x.ok).length;
  if (ok === 0) return "❌ Não publicou: " + (linhas || "nenhuma rede elegível");
  if (ok < results.length) return "⚠️ Publicado em parte: " + linhas + " — publique de novo para tentar só as que falharam.";
  return "🚀 Publicado: " + linhas;
}

/** O alvo do Reddit lembrado inclui o prefixo (r/ ou u/). Valor antigo (sem prefixo) cai em r/, como antes. */
export function lerAlvoReddit(s: string): { alvo: "r" | "u" | null; nome: string } {
  const m = /^([ru])\/(.+)$/i.exec(s.trim());
  return m ? { alvo: m[1].toLowerCase() as "r" | "u", nome: m[2] } : { alvo: null, nome: s };
}
