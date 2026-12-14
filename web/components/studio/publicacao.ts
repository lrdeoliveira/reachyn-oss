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

// ── Destinos: perfil + rede ───────────────────────────────────────────────────────────────────
// "Instagram já publicado" não diz em QUAL perfil. Publicar no perfil A não pode bloquear o primeiro
// envio ao perfil B, e a autorização de repetir não pode alcançar o A por tabela. O servidor devolve
// as entregas por perfil + rede (`published_deliveries`); daqui sai o que ainda falta enviar.

/** Uma entrega registrada pelo servidor. `profile_id` nulo = registro antigo sem vínculo com um perfil de hoje. */
export type Entrega = { profile_id: number | null; profile?: string | null; platform: string };
export type Destino = { profileId: string; profile: string; platform: string };

/** Lê `published_deliveries` de uma resposta do servidor, ignorando lixo. */
export function lerEntregas(v: unknown): Entrega[] {
  if (!Array.isArray(v)) return [];
  return v.filter((e): e is Entrega => !!e && typeof e === "object" && typeof (e as Entrega).platform === "string");
}

/** Destinos da seleção atual: cada perfil marcado × cada rede marcada que ele tem conectada. */
export function destinosDaSelecao(perfis: PerfilZernio[], perfisMarcados: string[], redesMarcadas: string[]): Destino[] {
  const out: Destino[] = [];
  for (const perfil of perfis) {
    if (!perfisMarcados.includes(perfil.id)) continue;
    for (const rede of redesMarcadas) {
      if (perfil.accounts.some((a) => a.platform === rede)) out.push({ profileId: perfil.id, profile: perfil.name, platform: rede });
    }
  }
  return out;
}

/** Este destino já recebeu a peça? Pelo id do perfil; registro antigo sem id, pelo nome. */
export function foiEntregue(d: Destino, entregas: Entrega[]): boolean {
  return entregas.some((e) => e.platform === d.platform && (e.profile_id != null ? String(e.profile_id) === d.profileId : !!e.profile && e.profile === d.profile));
}

/**
 * O que o envio faz agora. `pendentes` = destinos que nunca receberam a peça (sempre vão).
 * `atendidos` = os que já receberam: só repetem se o cliente marcou "publicar de novo", e a
 * autorização sai SÓ com esses (`autorizados`) — nunca com destino pendente nem de outro perfil.
 */
export function planoDeEnvio(destinos: Destino[], entregas: Entrega[], republicar: boolean) {
  const pendentes = destinos.filter((d) => !foiEntregue(d, entregas));
  const atendidos = destinos.filter((d) => foiEntregue(d, entregas));
  const autorizados = republicar ? atendidos : [];
  return {
    pendentes,
    atendidos,
    autorizados,
    enviar: [...pendentes, ...autorizados],
    /** Corpo de `republish_destinos` para o servidor. */
    republishDestinos: autorizados.map((d) => ({ profile_id: Number(d.profileId), platform: d.platform })),
  };
}

// ── Queda de rede no envio ────────────────────────────────────────────────────────────────────
// Se a conexão cai DEPOIS de o servidor aceitar, a resposta se perde e a tela não sabe se saiu.
// Antes de oferecer nova tentativa, pergunta ao servidor.

export type EstadoDoEnvio = { ok?: boolean; publish?: { state?: string; finished_at?: string; error?: string; attempt_id?: string | null; results?: ResultadoPublicacao[] } | null };
export type DesfechoIncerto = "andamento" | "concluida" | "falhou" | "nao-saiu" | "outra" | "sem-resposta";
/** Resposta crua da consulta: o código HTTP decide se o corpo pode ser lido como estado. */
export type RespostaDaConsulta = { status: number; corpo: EstadoDoEnvio | null };

/** Espera antes da próxima consulta: cresce a cada tentativa, e um 429 espera mais. */
export function esperaDaConsulta(tentativa: number, status: number, baseMs = 2000): number {
  const ms = baseMs * 2 ** tentativa;
  return Math.min(status === 429 ? ms * 2 : ms, 30_000);
}

/**
 * A resposta da consulta é um estado de verdade? Precisa de `ok: true` e do campo `publish`
 * (objeto, ou null = nunca publicado). Um 200 com `{}` ou corpo pela metade NÃO diz que nada
 * saiu — é inconclusivo (revisão 6, achado 05).
 */
export function estadoCompleto(e: EstadoDoEnvio | null | undefined): e is EstadoDoEnvio & { ok: true } {
  if (!e || typeof e !== "object" || e.ok !== true || !("publish" in e)) return false;
  const p = e.publish;
  return p === null || (typeof p === "object" && !Array.isArray(p));
}

/**
 * O estado do servidor é de OUTRA tentativa (outra aba, outro clique)? Só quando os dois ids
 * existem e diferem; estado sem id (registro antigo, agendamento) não é julgado por aqui
 * (revisão 6, achado 06).
 */
export function outraTentativa(p: EstadoDoEnvio["publish"], tentativaId?: string | null): boolean {
  return !!tentativaId && !!p?.attempt_id && p.attempt_id !== tentativaId;
}

/**
 * Consulta o estado do rascunho depois de uma resposta perdida.
 * - Só uma resposta 2xx com estado completo (ver estadoCompleto) conclui alguma coisa. 429, 5xx, corpo ilegível ou queda de rede
 *   são INCONCLUSIVOS: consulta de novo, esperando mais a cada vez; esgotadas as tentativas,
 *   `sem-resposta` (a tela não afirma nada). Antes, um 429 ou 503 com corpo JSON virava
 *   "nada foi publicado" e liberava reenvio na hora (revisão de 2026-12-13).
 * - `tentativaId` amarra o desfecho a ESTE envio: se o servidor guarda outro id (ou nenhum) e não
 *   está publicando, este envio não chegou. Estado sem id (registro antigo) cai na regra do
 *   relógio: `enviadoEm` (ms) com tolerância de 60 s. Publicação EM ANDAMENTO com outro id é
 *   `outra`: a tela não a acompanha como se fosse esta.
 */
export async function consultarEnvioIncerto(
  consultar: () => Promise<RespostaDaConsulta>,
  esperar: (ms: number) => Promise<void>,
  enviadoEm: number,
  tentativaId?: string,
  tentativas = 5,
  baseMs = 2000,
): Promise<{ desfecho: DesfechoIncerto; estado?: EstadoDoEnvio }> {
  for (let i = 0; i < tentativas; i++) {
    let status = 0;
    try {
      const r = await consultar();
      status = r.status;
      const estado = r.corpo;
      if (status >= 200 && status < 300 && estadoCompleto(estado)) {
        const p = estado.publish;
        const deste = !!tentativaId && p?.attempt_id === tentativaId;
        if (p?.state === "running") return { desfecho: outraTentativa(p, tentativaId) ? "outra" : "andamento", estado };
        if (p?.state === "done" || p?.state === "failed") {
          if (deste) return { desfecho: p.state === "done" ? "concluida" : "falhou", estado };
          if (!p.attempt_id) {
            const fim = p.finished_at ? Date.parse(p.finished_at) : NaN;
            // Sem data legível, assume que é desta tentativa (o servidor protege contra repetir o que já foi).
            if (Number.isNaN(fim) || fim >= enviadoEm - 60_000) return { desfecho: p.state === "done" ? "concluida" : "falhou", estado };
          }
        }
        return { desfecho: "nao-saiu", estado };
      }
    } catch {
      /* queda de rede na consulta: inconclusivo */
    }
    if (i < tentativas - 1) await esperar(esperaDaConsulta(i, status, baseMs));
  }
  return { desfecho: "sem-resposta" };
}
