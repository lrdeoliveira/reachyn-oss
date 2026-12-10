import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { confirmar } from "@/components/ui/Dialogo";
import { lerAlvoReddit, perfisPadrao, resumoPublicacao, type Conexoes } from "./publicacao";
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

/** Estado e ações do passo Publicar: redes, perfis, Reddit, título do YouTube, selo de IA e agendamento. */
export function usePublicacao({ step, draftId, keyword, texts, pubPlatforms, setBusy, setMsg }: Params) {
  // #5: redes selecionadas pra publicar (null = todas com texto, default). Subconjunto de pubPlatforms.
  const [pubSel, setPubSel] = useState<string[] | null>(null);
  // Perfis (profiles Zernio) selecionados p/ publicar (null = todos com contas, default). Multi-perfil.
  const [pubProfiles, setPubProfiles] = useState<string[] | null>(null);
  // Comunidade do Reddit (subreddit) — o Reddit publica numa comunidade. Lembrado entre publicações.
  const [redditSubreddit, setRedditSubreddit] = useState("");
  // r/ = comunidade · u/ = perfil do próprio usuário (no Reddit, o perfil é o "subreddit" u_<nome>).
  const [redditAlvo, setRedditAlvo] = useState<"r" | "u">("r");
  // FORMATO do post: no Reddit um post é de um tipo só. "imagem" (default) põe a foto no feed com
  // o título e publica o texto completo no 1º COMENTÁRIO (POST /v1/inbox/comments); "texto" publica
  // o corpo no próprio post e deixa a imagem como link.
  const [redditFormato, setRedditFormato] = useState<"texto" | "imagem">("imagem");
  // TÍTULO do post. No formato imagem é o ÚNICO texto que acompanha a foto (300 chars) — por isso
  // fica à vista e editável, em vez de derivado em silêncio da 1ª linha. Vazio = 1ª linha.
  const [redditTitulo, setRedditTitulo] = useState("");
  // ♻️ Redes que JÁ receberam esta peça. O servidor não reenvia pra elas — repetir exige o
  // "publicar de novo" explícito (`republicar`), que vale só pra próxima tentativa.
  const [jaPublicadas, setJaPublicadas] = useState<string[]>([]);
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
  // O valor lembrado passou a incluir o prefixo (r/ ou u/) — separa na volta pra que o select e o
  // campo mostrem exatamente a última escolha. Valor antigo (sem prefixo) cai em r/, como antes.
  useEffect(() => {
    const s = typeof window !== "undefined" ? localStorage.getItem("reachyn_reddit_subreddit") : null;
    if (!s) return;
    const { alvo, nome } = lerAlvoReddit(s);
    if (alvo) setRedditAlvo(alvo);
    setRedditSubreddit(nome);
    const f = localStorage.getItem("reachyn_reddit_formato");
    if (f === "imagem" || f === "texto") setRedditFormato(f);
  }, []);
  // Conexões Zernio do tenant (carregadas nos passos Aprovar/Publicar p/ casar texto×conta).
  const [conns, setConns] = useState<Conexoes>({ accounts: [], manual: [], networks: [], profiles: [] });

  /** O rascunho carregou: traz o que já foi publicado, o título do YouTube e o agendamento. */
  function carregarDoRascunho(draft: { published_platforms?: unknown; youtube_title?: unknown; scheduled_at?: string | null }) {
    setJaPublicadas(Array.isArray(draft.published_platforms) ? draft.published_platforms : []);
    setYoutubeTitulo(typeof draft.youtube_title === "string" ? draft.youtube_title : "");
    setAgendadoPara(draft.scheduled_at || null);
  }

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
    return { draftId, platforms, profiles: profs, reddit_subreddit: redditTarget, reddit_formato: redditFormato, reddit_title: redditTitulo.trim(), youtube_title: youtubeTitulo.trim(), republish: republicar, ai_label: seloIa };
  }
  async function publicar() {
    const body = alvoPublicacao();
    if (!body) return;
    const redes = Array.isArray(body.platforms) ? (body.platforms as string[]).join(", ") : "";
    if (!(await confirmar(`Publicar agora${redes ? ` em ${redes}` : ""}?\n\nO post vai ao ar em seguida. Publicação não tem desfazer.`, { confirmar: "Publicar" }))) return;
    setBusy("submit");
    const r = await sfetch("/api/studio/submit", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    const d = await r.json().catch(() => ({}));
    if (!d.ok) { setBusy(null); return setMsg("❌ " + (d.error || d.message || "falha ao publicar")); }
    setAgendadoPara(null); // publicar agora substitui o agendamento que houvesse
    // Publish assíncrono: acompanha o worker por polling do status.
    setMsg("⏳ Publicando em " + (d.platforms || []).join(", ") + "… (pode levar até ~1 min por rede)");
    let consultas = 0;
    const poll = async () => {
      // Teto de ~6 min: sem ele a consulta rodava para sempre (mesmo fora da tela) se o estado nunca fechasse.
      if (++consultas > 120) { setBusy(null); setMsg("⏳ A publicação ainda não confirmou. Acompanhe em Publicações antes de tentar de novo, para não postar duas vezes."); return; }
      try {
        const sr = await sfetch(`/api/studio/publish-status?draftId=${draftId}`);
        const sd = await sr.json();
        const p = sd.publish;
        if (p?.state === "done" || p?.state === "failed") {
          setBusy(null);
          setRepublicar(false); // o consentimento pra repetir vale por UMA tentativa
          if (Array.isArray(sd.published_platforms)) setJaPublicadas(sd.published_platforms);
          setMsg(p.state === "done" ? resumoPublicacao(p.results || []) : "❌ Falha na publicação: " + (p.error || ""));
          return;
        }
      } catch { /* segue tentando */ }
      setTimeout(poll, 3000);
    };
    setTimeout(poll, 3000);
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
  // Redes que REALMENTE vão receber envio agora: selecionadas, conectadas e — sem o "publicar
  // de novo" — que ainda não receberam a peça. É o número do botão; contar as já publicadas
  // prometeria um envio que o servidor não faz.
  const aEnviar = selectedPubs.filter((p) => isConnected(p) && (republicar || !jaPublicadas.includes(p)));
  const togglePub = (p: string) => setPubSel((cur) => { const base = (cur ?? pubPlatforms); return base.includes(p) ? base.filter((x) => x !== p) : [...base, p]; });

  return {
    setPubSel, redditSubreddit, setRedditSubreddit, redditAlvo, setRedditAlvo, redditFormato, setRedditFormato,
    redditTitulo, setRedditTitulo, jaPublicadas, republicar, setRepublicar, seloIa, setSeloIa,
    youtubeTitulo, setYoutubeTitulo, tituloNota, agendadoPara, agendarEm, setAgendarEm, conns,
    carregarDoRascunho, publicar, agendar, desagendar,
    selectedProfiles, toggleProfile, isConnected, netMeta, selectedPubs, aEnviar, togglePub,
  };
}

export type Publicacao = ReturnType<typeof usePublicacao>;
