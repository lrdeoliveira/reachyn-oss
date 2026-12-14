import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useArmazenado } from "@/lib/navegador";
import { sfetch } from "@/lib/api";
import { confirmar } from "@/components/ui/Dialogo";
import { consultarEnvioIncerto, destinosDaSelecao, estadoCompleto, outraTentativa, lerAlvoReddit, lerEntregas, perfisPadrao, planoDeEnvio, resumoPublicacao, type Conexoes, type Entrega } from "./publicacao";
import type { Step } from "./tipos";

type Params = {
  step: Step;
  draftId: string | null;
  keyword: string;
  texts: Record<string, string>;
  /** Redes com texto pronto (sem o blog legado). */
  pubPlatforms: string[];
  setBusy: (b: string | null) => void;
  setMsg: (m: string | null) => void;
};

// Fora do componente: relógio lido em evento (não na renderização).
const agora = () => Date.now();
/** Id de uma tentativa de envio: o servidor reconhece o reenvio do mesmo id e não publica de novo. */
const novaTentativa = () => (globalThis.crypto?.randomUUID?.() ?? `t-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`);

/**
 * Alvo e formato do Reddit lembrados no navegador (o último envio). O valor lembrado inclui o
 * prefixo (r/ ou u/) — separa na volta pra que o select e o campo mostrem exatamente a última
 * escolha; valor antigo (sem prefixo) cai em r/, como antes. O que o cliente mexe nesta visita
 * vale por cima do lembrado (sem setState em efeito — revisão 6).
 */
export function useRedditLembrado() {
  const [alvoSalvo] = useArmazenado("reachyn_reddit_subreddit");
  const [formatoSalvo] = useArmazenado("reachyn_reddit_formato");
  const lembrado = useMemo(() => (alvoSalvo ? lerAlvoReddit(alvoSalvo) : null), [alvoSalvo]);
  const [sub, setRedditSubreddit] = useState<string | null>(null);
  const [alvo, setRedditAlvo] = useState<"r" | "u" | null>(null);
  const [formato, setRedditFormato] = useState<"texto" | "imagem" | null>(null);
  return {
    redditSubreddit: sub ?? lembrado?.nome ?? "",
    setRedditSubreddit: (v: string) => setRedditSubreddit(v),
    redditAlvo: alvo ?? lembrado?.alvo ?? "r",
    setRedditAlvo: (v: "r" | "u") => setRedditAlvo(v),
    redditFormato: formato ?? (formatoSalvo === "texto" || formatoSalvo === "imagem" ? formatoSalvo : "imagem"),
    setRedditFormato: (v: "texto" | "imagem") => setRedditFormato(v),
  };
}

/** Estado e ações do passo Publicar: redes, perfis, Reddit, título do YouTube, selo de IA e agendamento. */
export function usePublicacao({ step, draftId, keyword, texts, pubPlatforms, setBusy, setMsg }: Params) {
  // #5: redes selecionadas pra publicar (null = todas com texto, default). Subconjunto de pubPlatforms.
  const [pubSel, setPubSel] = useState<string[] | null>(null);
  // Perfis (profiles Zernio) selecionados p/ publicar (null = todos com contas, default). Multi-perfil.
  const [pubProfiles, setPubProfiles] = useState<string[] | null>(null);
  // Comunidade do Reddit (subreddit) — o Reddit publica numa comunidade. Lembrado entre publicações.
  /** Id do envio cuja resposta se perdeu e não foi confirmada (ver resolverEnvioIncerto). */
  const envioIncerto = useRef<string | null>(null);
  // r/ = comunidade · u/ = perfil do próprio usuário (no Reddit, o perfil é o "subreddit" u_<nome>).
  // FORMATO do post: no Reddit um post é de um tipo só. "imagem" (default) põe a foto no feed com
  // o título e publica o texto completo no 1º COMENTÁRIO (POST /v1/inbox/comments); "texto" publica
  // o corpo no próprio post e deixa a imagem como link.
  const { redditSubreddit, setRedditSubreddit, redditAlvo, setRedditAlvo, redditFormato, setRedditFormato } = useRedditLembrado();
  // TÍTULO do post. No formato imagem é o ÚNICO texto que acompanha a foto (300 chars) — por isso
  // fica à vista e editável, em vez de derivado em silêncio da 1ª linha. Vazio = 1ª linha.
  const [redditTitulo, setRedditTitulo] = useState("");
  // ♻️ O que JÁ foi entregue, por perfil + rede. O servidor não reenvia pra esses destinos —
  // repetir exige o "publicar de novo" explícito (`republicar`), que vale só pra próxima tentativa
  // e só pros destinos que já receberam (ver planoDeEnvio).
  const [entregas, setEntregas] = useState<Entrega[]>([]);
  const [republicar, setRepublicar] = useState(false);
  // 🤖 Selo "gerado por IA" nas redes que aceitam (PublishService::avisoIa). Marcado por padrão:
  // a mídia do Reachyn sai de IA; o cliente desmarca quando a mídia é dele (foto, gravação).
  const [seloIa, setSeloIa] = useState(true);
  // 🎯 Título do YouTube (vazio = o tema da peça, como sempre foi) e a nota dele, calculada no
  // servidor por régua fixa — a tela não repete a regra.
  const [youtubeTitulo, setYoutubeTitulo] = useState("");
  const [tituloNota, setTituloNota] = useState<{ pontos: number; tamanho: number; itens: { criterio: string; pontos: number; max: number; dica: string }[] } | null>(null);
  // 🗓️ Agendamento: instante já marcado no servidor (ISO) e o valor do campo de data/hora.
  const [agendadoPara, setAgendadoPara] = useState<string | null>(null);
  const [agendarEm, setAgendarEm] = useState("");
  // Conexões Zernio do tenant (carregadas nos passos Aprovar/Publicar p/ casar texto×conta).
  const [conns, setConns] = useState<Conexoes>({ accounts: [], manual: [], networks: [], profiles: [] });

  /** O rascunho carregou: traz o que já foi publicado, o título do YouTube e o agendamento. */
  const carregarDoRascunho = useCallback((draft: { published_deliveries?: unknown; youtube_title?: unknown; scheduled_at?: string | null }) => {
    setEntregas(lerEntregas(draft.published_deliveries));
    setYoutubeTitulo(typeof draft.youtube_title === "string" ? draft.youtube_title : "");
    setAgendadoPara(draft.scheduled_at || null);
  }, [setEntregas, setYoutubeTitulo, setAgendadoPara]);

  // 🎯 Nota do título do YouTube, recalculada enquanto o cliente digita (régua fixa no servidor,
  // sem IA e sem custo). Campo vazio = vai o tema, então é o tema que recebe a nota.
  const youtubeNaPeca = !!texts.youtube?.trim() && (pubSel === null || pubSel.includes("youtube"));
  useEffect(() => {
    if (step !== "publish" || !draftId || !youtubeNaPeca) return;
    const t = setTimeout(() => {
      sfetch("/api/studio/title-score", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ title: youtubeTitulo.trim() || keyword, draftId }) })
        .then((r) => r.json()).then((d) => { if (d?.ok) setTituloNota(d.score); }).catch(() => {});
    }, 350);
    return () => clearTimeout(t);
  }, [step, draftId, youtubeNaPeca, youtubeTitulo, keyword]);

  // Nos passos de revisão/publicação, busca as contas conectadas (Zernio) e blog.
  useEffect(() => {
    if (step !== "approve" && step !== "publish") return;
    sfetch("/api/connections").then((r) => r.json()).then((d) => {
      if (d?.ok) setConns({ accounts: d.accounts || [], manual: d.connections || [], networks: d.networks || [], profiles: d.profiles || [] });
    }).catch(() => {});
  }, [step]);

  // Alvo da publicação (redes, perfis, Reddit, título do YouTube). O MESMO corpo serve a
  // "publicar agora" e a "agendar" — o servidor valida os dois com a mesma regra.
  function alvoPublicacao(): Record<string, unknown> | null {
    // #5: publica só as redes selecionadas (∩ redes com texto). null = todas com texto.
    const withText = Object.keys(texts).filter((p) => texts[p]?.trim());
    const platforms = (pubSel ?? withText).filter((p) => withText.includes(p));
    // Perfis-alvo (multi-perfil): selecionados, ou só o perfil PRINCIPAL por padrão (extras = opt-in).
    const profs = pubProfiles ?? perfisPadrao(conns.profiles);
    // 👽 A comunidade do Reddit é obrigatória (o servidor recusa sem ela): sem comunidade
    // escolhida o post ia pro "padrão da conta" — uma comunidade que ninguém escolheu. Barrar
    // aqui evita a viagem até o 422 e diz onde está o campo.
    if (platforms.includes("reddit") && !redditSubreddit.trim()) {
      setMsg(`❌ Escreva o alvo do Reddit (${redditAlvo}/…) antes de publicar.`);
      return null;
    }
    const redditTarget = redditSubreddit.trim() ? `${redditAlvo}/${redditSubreddit.trim()}` : "";
    if (redditTarget) localStorage.setItem("reachyn_reddit_subreddit", redditTarget);
    localStorage.setItem("reachyn_reddit_formato", redditFormato);
    // Sem nenhum perfil cadastrado o campo é OMITIDO (= perfil padrão). Havendo perfis, vai a escolha
    // do cliente — inclusive vazia, que o servidor recusa em vez de cair no padrão.
    const corpo: Record<string, unknown> = { draftId, platforms, reddit_subreddit: redditTarget, reddit_formato: redditFormato, reddit_title: redditTitulo.trim(), youtube_title: youtubeTitulo.trim(), ai_label: seloIa };
    if (conns.profiles.length > 0) corpo.profiles = profs;
    // A autorização de repetir vai SÓ para os destinos que já receberam a peça e que o cliente marcou.
    corpo.republish_destinos = plano.republishDestinos;
    return corpo;
  }
  /** Aplica o desfecho final de um envio (concluído ou falho) na tela. */
  function fecharEnvio(sd: { publish?: { state?: string; results?: Parameters<typeof resumoPublicacao>[0]; error?: string } | null; published_deliveries?: unknown }) {
    const p = sd.publish;
    setBusy(null);
    setRepublicar(false); // o consentimento pra repetir vale por UMA tentativa
    if (Array.isArray(sd.published_deliveries)) setEntregas(lerEntregas(sd.published_deliveries));
    setMsg(p?.state === "done" ? resumoPublicacao(p.results || []) : "❌ Falha na publicação: " + (p?.error || ""));
  }
  const AVISO_OUTRA = "⚠️ Há outra publicação desta peça (de outra aba ou do agendamento). Acompanhe em Publicações antes de tentar de novo, para não postar duas vezes.";
  // Acompanha o worker por polling do status até fechar — SÓ a tentativa `tentativaId`: estado de
  // outra tentativa (em andamento, concluída ou falha) não é tomado como o desfecho desta.
  function acompanhar(tentativaId: string) {
    let consultas = 0;
    const poll = async () => {
      // Teto de ~6 min: sem ele a consulta rodava para sempre (mesmo fora da tela) se o estado nunca fechasse.
      if (++consultas > 120) { setBusy(null); setMsg("⏳ A publicação ainda não confirmou. Acompanhe em Publicações antes de tentar de novo, para não postar duas vezes."); return; }
      try {
        const sr = await sfetch(`/api/studio/publish-status?draftId=${draftId}`);
        const sd = sr.ok ? await sr.json().catch(() => null) : null;
        if (estadoCompleto(sd)) {
          const p = sd.publish;
          if (outraTentativa(p, tentativaId)) { setBusy(null); setMsg(AVISO_OUTRA); return; }
          if (p?.state === "done" || p?.state === "failed") return fecharEnvio(sd);
        }
      } catch { /* segue tentando */ }
      setTimeout(poll, 3000);
    };
    setTimeout(poll, 3000);
  }
  // A resposta do envio se perdeu (queda de rede, 5xx de gateway): o servidor pode ter aceitado.
  // Pergunta o estado do rascunho ANTES de liberar o botão — não oferece nova tentativa às cegas.
  async function resolverEnvioIncerto(enviadoEm: number, tentativaId: string) {
    setMsg("⏳ A conexão falhou durante o envio. Conferindo se a publicação saiu…");
    const { desfecho, estado } = await consultarEnvioIncerto(
      async () => {
        const r = await sfetch(`/api/studio/publish-status?draftId=${draftId}`);
        return { status: r.status, corpo: await r.json().catch(() => null) };
      },
      (ms) => new Promise((ok) => setTimeout(ok, ms)),
      enviadoEm,
      tentativaId,
    );
    // Sem confirmação, o envio segue INCERTO: o próximo clique reusa o mesmo id e o servidor não repete.
    // `outra`: este envio pode não ter chegado; reusar o mesmo id no próximo clique é seguro.
    envioIncerto.current = desfecho === "sem-resposta" || desfecho === "outra" ? tentativaId : null;
    if (desfecho === "outra") { setBusy(null); return setMsg(AVISO_OUTRA); }
    if (desfecho === "andamento") { setMsg("⏳ A conexão caiu, mas a publicação está em andamento… (pode levar até ~1 min por rede)"); return acompanhar(tentativaId); }
    if (desfecho === "concluida" || desfecho === "falhou") return fecharEnvio(estado as Parameters<typeof fecharEnvio>[0]);
    setBusy(null);
    setMsg(desfecho === "nao-saiu"
      ? "A conexão caiu e a publicação não chegou ao servidor — nada foi publicado. Pode tentar de novo."
      : "⚠️ A conexão caiu e não consegui confirmar se a publicação saiu. Se publicar de novo, o Reachyn reconhece este mesmo envio e não posta duas vezes.");
  }
  async function publicar() {
    const body = alvoPublicacao();
    if (!body) return;
    const redes = Array.isArray(body.platforms) ? (body.platforms as string[]).join(", ") : "";
    if (!(await confirmar(`Publicar agora${redes ? ` em ${redes}` : ""}?\n\nO post vai ao ar em seguida. Publicação não tem desfazer.`, { confirmar: "Publicar" }))) return;
    setBusy("submit");
    const enviadoEm = agora();
    const tentativaId = envioIncerto.current ?? novaTentativa();
    let d: { ok?: boolean; error?: string; message?: string; platforms?: string[] };
    try {
      const r = await sfetch("/api/studio/submit", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ ...body, attempt_id: tentativaId }) });
      // 5xx de gateway/proxy (502/503/504) não diz se o servidor aceitou: trata como resposta perdida.
      if (r.status >= 500) return await resolverEnvioIncerto(enviadoEm, tentativaId);
      d = await r.json().catch(() => ({}));
    } catch {
      // Falha de transporte: o fetch rejeitou, a resposta pode ter se perdido depois de o servidor aceitar.
      return await resolverEnvioIncerto(enviadoEm, tentativaId);
    }
    envioIncerto.current = null;
    if (!d.ok) { setBusy(null); return setMsg("❌ " + (d.error || d.message || "falha ao publicar")); }
    setAgendadoPara(null); // publicar agora substitui o agendamento que houvesse
    // Publish assíncrono: acompanha o worker por polling do status.
    setMsg("⏳ Publicando em " + (d.platforms || []).join(", ") + "… (pode levar até ~1 min por rede)");
    acompanhar(tentativaId);
  }
  // 🗓️ Agendar: grava a intenção; quem publica na hora é o mesmo worker do "publicar agora".
  async function agendar() {
    const at = agendarEm ? new Date(agendarEm) : null;
    if (!at || Number.isNaN(at.getTime())) return setMsg("❌ Escolha a data e a hora da publicação.");
    const body = alvoPublicacao();
    if (!body) return;
    setBusy("schedule");
    try {
      const r = await sfetch("/api/studio/schedule", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ ...body, scheduledAt: at.toISOString() }) });
      const d = await r.json().catch(() => ({}));
      if (!d.ok) return setMsg("❌ " + (d.error || d.message || "não foi possível agendar"));
      setAgendadoPara(d.scheduled_at || at.toISOString());
      setMsg("🗓️ Agendado para " + at.toLocaleString("pt-BR", { dateStyle: "short", timeStyle: "short" }) + " em " + (d.platforms || []).join(", ") + ".");
    } catch { setMsg("❌ Falha de rede ao agendar."); }
    finally { setBusy(null); }
  }
  async function desagendar() {
    setBusy("schedule");
    try {
      const r = await sfetch("/api/studio/unschedule", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId }) });
      const d = await r.json().catch(() => ({}));
      if (!d.ok) return setMsg("❌ " + (d.error || d.message || "não foi possível cancelar o agendamento"));
      setAgendadoPara(null); setMsg("Agendamento cancelado.");
    } catch { setMsg("❌ Falha de rede ao cancelar."); }
    finally { setBusy(null); }
  }

  // Perfis-alvo da publicação. PADRÃO = só o perfil PRINCIPAL (is_default) — os demais perfis são
  // OPT-IN (o usuário marca quando quiser), pra não publicar em perfis extras sem intenção.
  // Multi-perfil: uma rede é "conectada" se QUALQUER perfil selecionado a tiver.
  const defaultProfileSel = perfisPadrao(conns.profiles);
  const selectedProfiles = (pubProfiles ?? defaultProfileSel);
  const selProfileObjs = conns.profiles.filter((p) => selectedProfiles.includes(p.id));
  const toggleProfile = (id: string) => setPubProfiles((cur) => { const base = cur ?? defaultProfileSel; return base.includes(id) ? base.filter((x) => x !== id) : [...base, id]; });
  const isConnected = (p: string) => selProfileObjs.some((prof) => prof.accounts.some((a) => a.platform === p));
  const netMeta = (p: string) => conns.networks.find((n) => n.key === p);
  // #5: seleção efetiva pra publicar (null = todas com texto, default) + toggle por rede.
  const selectedPubs = (pubSel ?? pubPlatforms).filter((p) => pubPlatforms.includes(p));
  // Destinos (perfil + rede) da seleção e o que cada um precisa: pendente (nunca recebeu) ou
  // atendido (já recebeu; só repete com o "publicar de novo"). O número do botão conta as REDES
  // que realmente vão receber envio agora — contar as já publicadas prometeria um envio que o
  // servidor não faz.
  const destinos = destinosDaSelecao(conns.profiles, selectedProfiles, selectedPubs);
  const plano = planoDeEnvio(destinos, entregas, republicar);
  const aEnviar = [...new Set(plano.enviar.map((d) => d.platform))];
  /** Destinos já atendidos da seleção (o "publicar de novo" só vale para estes). */
  const atendidos = plano.atendidos;
  /** Rede com entrega em TODOS os perfis marcados que a têm / em alguns: rótulo do selo "já publicado". */
  const entregueNaRede = (p: string) => {
    const dest = destinos.filter((d) => d.platform === p);
    const feitos = dest.filter((d) => plano.atendidos.includes(d));
    return { todos: dest.length > 0 && feitos.length === dest.length, perfis: feitos.map((d) => d.profile) };
  };
  const togglePub = (p: string) => setPubSel((cur) => { const base = (cur ?? pubPlatforms); return base.includes(p) ? base.filter((x) => x !== p) : [...base, p]; });

  return {
    setPubSel, redditSubreddit, setRedditSubreddit, redditAlvo, setRedditAlvo, redditFormato, setRedditFormato,
    redditTitulo, setRedditTitulo, atendidos, entregueNaRede, republicar, setRepublicar, seloIa, setSeloIa,
    youtubeTitulo, setYoutubeTitulo, tituloNota, agendadoPara, agendarEm, setAgendarEm, conns,
    carregarDoRascunho, publicar, agendar, desagendar,
    selectedProfiles, toggleProfile, isConnected, netMeta, selectedPubs, aEnviar, togglePub,
  };
}

export type Publicacao = ReturnType<typeof usePublicacao>;
