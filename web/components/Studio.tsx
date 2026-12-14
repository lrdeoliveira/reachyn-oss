"use client";

// 🧭 ESTÚDIO — orquestrador dos passos Pesquisar, Mídia (e abas Criar), Aprovar e Publicar.
// Em 2026-12-10 o componente (2.796 linhas) foi quebrado em peças em components/studio/: aqui fica
// o estado do rascunho, a trava global (`busy`), a mensagem de rodapé e a costura entre as peças.
// Cada card/painel mora no próprio arquivo; o estado de cada domínio, num hook `useXxx`.

import Link from "next/link";
import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { useRedeDeProtecao } from "@/lib/hooks/useRedeDeProtecao";
import { modeloEscolhido } from "@/components/Modelo";
import { GalleryPicker } from "@/components/GalleryPicker";
import { PromptPicker } from "@/components/PromptPicker";
import { Carrossel } from "@/components/Carrossel";
import { sfetch } from "@/lib/api";
import { esquecerEntradas, useParametroDeEntrada } from "@/lib/navegador";
import { useDialogo } from "@/components/ui/Dialogo";
import { useJobs } from "@/lib/jobs";
import { useComfy } from "@/components/ComfyStatus";
import { INP } from "@/components/ui/Etapas";
import { CARD as card, KEY, type Media, type Personagem, type Research, type SecaoMidia, type GerarPeca, type Step, type ContextoMidia } from "@/components/studio/tipos";
import { useIntervalos } from "@/components/studio/useIntervalos";
import { useModelosDeMidia } from "@/components/studio/useModelosDeMidia";
import { useEstilosDeMidia } from "@/components/studio/useEstilosDeMidia";
import { useReferencias } from "@/components/studio/useReferencias";
import { isOwnMedia } from "@/lib/media";
import { useFormImagem, useFormVideo } from "@/components/studio/useFormularios";
import { usePublicacao } from "@/components/studio/usePublicacao";
import { useAcoesDaGaleria } from "@/components/studio/useAcoesDaGaleria";
import { useMusica } from "@/components/studio/useMusica";
import { gerarMidia as gerarMidiaCom, type OpcoesGerarMidia } from "@/components/studio/gerarMidia";
import { PainelPesquisa } from "@/components/studio/PainelPesquisa";
import { PainelAprovar } from "@/components/studio/PainelAprovar";
import { PainelPublicar } from "@/components/studio/PainelPublicar";
import { AdicionarMidiaAoPost, AvisoDestinoDaPeca, DestinoDaMidia, QuandoUsar, ReferenciaCompacta, TextosDasPublicacoes } from "@/components/studio/BlocosDoPost";
import { CardImagem } from "@/components/studio/CardImagem";
import { CardVideo } from "@/components/studio/CardVideo";
import { CardMusica } from "@/components/studio/CardMusica";
import { CardMotion } from "@/components/studio/CardMotion";
import { CardCortes } from "@/components/studio/CardCortes";
import { GradeDeMidia } from "@/components/studio/GradeDeMidia";
import { ModalVestirMarca } from "@/components/studio/ModalVestirMarca";

export type { SecaoMidia, GerarPeca };

/** Redes marcadas em "🎯 Para quais redes é a próxima mídia?" para um post (vazio = todas). */
function lerNetsDoPost(draftId: string): string[] {
  try {
    const v = JSON.parse(localStorage.getItem(`reachyn.mediaNets.${draftId}`) || "[]");
    return Array.isArray(v) ? v.filter((x): x is string => typeof x === "string") : [];
  } catch {
    return [];
  }
}

export function Studio({ step, secao, gerar }: { step: Step; secao?: SecaoMidia; gerar?: GerarPeca }) {
  // Mostra o bloco? Sem `secao` mostra tudo (comportamento antigo).
  const ver = (...qual: SecaoMidia[]) => !secao || qual.includes(secao);
  const jobs = useJobs();
  const router = useRouter();
  const [draftId, setDraftId] = useState<string | null>(null);
  const [keyword, setKeyword] = useState("");
  const [textModel, setTextModel] = useState(""); // seletor de modelo de texto (resumo)
  const [sources, setSources] = useState<string[]>(["web"]);
  const [research, setResearch] = useState<Research | null>(null);
  const [texts, setTexts] = useState<Record<string, string>>({});
  const [textMeta, setTextMeta] = useState<Record<string, { grounding: number; rank?: number; flags: string[] }>>({});
  // #3 idioma por rede: 'pt-BR' | 'en-US' por plataforma + padrão da conta (vem de /api/usage).
  const [textLangs, setTextLangs] = useState<Record<string, string>>({});
  const [defaultLang, setDefaultLang] = useState("pt-BR");
  const [editRef, setEditRef] = useState(false);
  const [refDraft, setRefDraft] = useState("");
  // 🎬 Roteirista do post (aba Prompts "🎬 Roteirista: …") — craft/voz de TODO texto gerado
  // (posts por rede E regeração do resumo). "" = redator padrão do engine.
  const [roteiristas, setRoteiristas] = useState<{ name: string; content: string }[]>([]);
  const [roteirista, setRoteirista] = useState("");
  const [refOpen, setRefOpen] = useState(false); // Mídia: referência colapsada por padrão (expansível)
  const [media, setMedia] = useState<Media[]>([]);
  // #2 mídia por rede: redes-alvo da PRÓXIMA mídia gerada (vazio = serve todas as redes).
  // Fica guardada POR POST no navegador: trocar de aba (Imagem → Carrossel → Vídeo) recarrega a
  // tela, e a escolha sumia — o cliente marcava as redes de novo a cada aba (2026-12-12).
  const [netsSalvas, setNetsSalvas] = useState<{ id: string | null; v: string[] }>({ id: null, v: [] });
  const mediaNets = draftId && netsSalvas.id !== draftId ? lerNetsDoPost(draftId) : netsSalvas.v;
  const setMediaNets = (v: string[] | ((a: string[]) => string[])) => {
    const novo = typeof v === "function" ? v(mediaNets) : v;
    if (draftId) localStorage.setItem(`reachyn.mediaNets.${draftId}`, JSON.stringify(novo));
    setNetsSalvas({ id: draftId, v: novo });
  };
  // Filtro da galeria por rede ("" = todas).
  const [galleryFilter, setGalleryFilter] = useState("");
  // 🟢 Luz do ComfyUI: conta se o servidor de geração está de pé ANTES de gastar o clique num
  // modelo 🎛️. Sem ela, estúdio caído só aparecia como timeout depois de minutos esperando.
  const comfy = useComfy();
  // PERSONAGEM da geração (IDENTITY LOCK): o engine resolve o `lock` do id e injeta no prompt.
  // Um só estado pros dois cards — a mídia do post é do MESMO personagem, e escolher a Mel na
  // imagem e esquecer no clipe era justamente como a identidade se perdia entre as duas peças.
  const [genChar, setGenChar] = useState("");
  const [personagens, setPersonagens] = useState<Personagem[]>([]);
  useEffect(() => {
    sfetch("/api/characters").then((r) => r.json()).then((j) => {
      setPersonagens((Array.isArray(j) ? j : j?.data ?? []).map((c: { id: number; name?: string }) => ({ id: c.id, name: c.name || `#${c.id}` })));
    }).catch(() => {});
  }, []);
  const [promptTarget, setPromptTarget] = useState<"" | "image" | "video">(""); // qual campo o PromptPicker carrega
  // 🎨 Cor (color grade): a mesma escolha vale para a imagem e para a montagem do vídeo (Sprint B).
  const [grade, setGrade] = useState("natural");
  const [myVoice, setMyVoice] = useState<string | null>(null);
  const modelos = useModelosDeMidia();
  const estilos = useEstilosDeMidia();
  const refs = useReferencias();
  // ⏭️ Veio da Galeria por "Continuar a cena": o último quadro do vídeo já entra como imagem de
  // partida do clipe. Só aceita mídia do nosso acervo (o servidor confere de novo ao gerar).
  const quadroDeEntrada = useParametroDeEntrada("quadro");
  const continuacao = secao === "video" && !!quadroDeEntrada && isOwnMedia(quadroDeEntrada);
  useEffect(() => {
    if (secao !== "video" || !quadroDeEntrada) return;
    const u = new URL(window.location.href);
    u.searchParams.delete("quadro");
    window.history.replaceState(null, "", u);
    if (isOwnMedia(quadroDeEntrada)) refs.escolherDaGaleria(quadroDeEntrada);
    return () => esquecerEntradas("quadro");
    // eslint-disable-next-line react-hooks/exhaustive-deps -- só na entrada da tela
  }, [secao, quadroDeEntrada]);
  const img = useFormImagem();
  const vid = useFormVideo();
  useEffect(() => { sfetch("/api/usage").then((r) => r.json()).then((j) => { if (j?.ok) { setMyVoice(j.voice_id || null); if (j.content_lang) setDefaultLang(j.content_lang); } }).catch(() => {}); }, []);
  const [busy, setBusy] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  // Acompanhamentos por intervalo desta tela: todos param ao sair dela (ver studio/useIntervalos).
  const intervalo = useIntervalos();
  // Ação que estoura sem tratamento (502, rede, sessão) solta a trava e explica (lib/hooks/useRedeDeProtecao).
  useRedeDeProtecao((m) => { setBusy(null); setMsg("❌ " + m); });
  // Diálogos no visual do site (ver components/ui/Dialogo) — o confirm/prompt nativo destoava.
  const { perguntar, dialogo } = useDialogo();
  const [loaded, setLoaded] = useState(false);
  // Rede ativa na pré-visualização (Aprovar/Publicar). "" = usa a 1ª com texto.
  const [previewNet, setPreviewNet] = useState("");
  // Mídia do post → "Escolher da Galeria": anexa ao post uma peça que já existe (sem gerar nada).
  const [anexarOpen, setAnexarOpen] = useState(false);
  // Plataformas com texto pronto (blog descontinuado como rede — filtra rascunhos legados).
  const pubPlatforms = Object.keys(texts).filter((p) => texts[p]?.trim() && p !== "blog");
  const pub = usePublicacao({ step, draftId, keyword, texts, pubPlatforms, setBusy, setMsg });

  // Mídia gerada sem pesquisa cria um rascunho no servidor — adota o id retornado pra galeria/aprovação fluírem.
  const adotarDraft = (id?: string) => { if (id && id !== draftId) { setDraftId(id); localStorage.setItem(KEY, id); } };
  const ctx: ContextoMidia = { draftId, keyword, media, setMedia, mediaNets, adotarDraft, setBusy, setMsg, intervalo, jobs };
  const galeria = useAcoesDaGaleria({ ctx, perguntar, imgAspect: img.imgAspect });
  const musica = useMusica(ctx);
  // Trava GLOBAL de execução: enquanto QUALQUER geração/ação estiver rodando
  // (busy = gerações/publicação, enhancing = melhorar/fundo/filtro, composing = compor post),
  // todos os botões de execução ficam desabilitados — evita duplo-clique e execuções concorrentes.
  const anyBusy = busy !== null || !!galeria.enhancing || galeria.composing;

  const { carregarDoRascunho } = pub;
  // Carrega o rascunho atual (localStorage) ao montar — estado compartilhado entre os itens da sidebar.
  useEffect(() => {
    const id = typeof window !== "undefined" ? localStorage.getItem(KEY) : null;
    // Sem rascunho salvo, a cadeia resolve com null e marca "carregado" no mesmo lugar que a
    // busca — nada de setState síncrono no efeito (revisão 6).
    const busca = id ? sfetch(`/api/studio/draft?id=${id}`).then((r) => r.json()) : Promise.resolve(null);
    busca.then((d) => {
      if (d?.ok) {
        setDraftId(d.draft.id); setKeyword(d.draft.keyword || "");
        setResearch(d.draft.research || null); setTexts(d.draft.texts || {});
        if (d.draft.texts_meta && typeof d.draft.texts_meta === "object") {
          setTextMeta(d.draft.texts_meta);
          // #3: recupera o idioma já escolhido por rede (texts_meta[p].lang).
          const langs: Record<string, string> = {};
          for (const [p, m] of Object.entries(d.draft.texts_meta as Record<string, { lang?: string }>)) { if (m?.lang) langs[p] = m.lang; }
          if (Object.keys(langs).length) setTextLangs(langs);
        }
        setMedia(d.draft.media || []);
        carregarDoRascunho(d.draft);
      } else if (id) localStorage.removeItem(KEY);
      setLoaded(true);
    }).catch(() => setLoaded(true));
  }, [carregarDoRascunho]);

  // #2: alterna a rede-alvo da próxima mídia gerada (vazio = todas).
  const toggleMediaNet = (v: string) => setMediaNets((a) => (a.includes(v) ? a.filter((x) => x !== v) : [...a, v]));
  // #3: idioma efetivo de uma rede = escolha da rede OU padrão da conta.
  const langOf = (p: string) => textLangs[p] ?? defaultLang;
  const go = (path: string) => { router.push(path); };
  // Geração de imagem, GIF, logo e vídeo (studio/gerarMidia.ts).
  const gerarMidia = (kind: "image" | "video" | "logo" | "gif", opts?: OpcoesGerarMidia) =>
    gerarMidiaCom({ ctx, modelos, estilos, refs, img, vid, grade, genChar }, kind, opts);

  const { imgAspect, setImagePrompt } = img;
  const { vidAspect, duration, setVideoPrompt } = vid;
  // Gera o prompt do tipo escolhido (imagem OU vídeo), SOB DEMANDA (clique) e JÁ condizente
  // com o formato/duração selecionados — o prompt nunca é gerado automaticamente nem toca o
  // texto da publicação. Sobrescreve só o prompt do tipo pedido.
  async function gerarPrompt(kind: "image" | "video") {
    if (!draftId) { setMsg("❌ Faça a pesquisa primeiro (ou abra um rascunho)."); return; }
    setBusy(kind === "image" ? "imgprompt" : "vidprompt"); setMsg(null);
    try {
      const body = { draftId, kind, aspect: kind === "image" ? imgAspect : vidAspect, duration, textModel: modeloEscolhido("text") || undefined };
      const r = await sfetch("/api/studio/mediaprompts", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
      const d = await r.json();
      if (!d.ok) { setMsg("❌ " + (d.error || "não foi possível sugerir")); return; }
      if (kind === "image" && d.imagePrompt) setImagePrompt(d.imagePrompt);
      if (kind === "video" && d.videoPrompt) setVideoPrompt(d.videoPrompt);
    } catch {
      setMsg("❌ não foi possível sugerir agora — tente de novo.");
    } finally {
      setBusy(null);
    }
  }
  // Biblioteca de prompts (aba Prompts): salvar o campo atual / carregar um salvo.
  async function salvarPrompt(content: string, defaultName: string) {
    if (!content.trim()) { setMsg("❌ O campo está vazio."); return; }
    const resp = await perguntar({ titulo: "Salvar na aba Prompts", confirmar: "Salvar", campos: [{ label: "Nome do prompt", placeholder: defaultName }] });
    const nome = resp?.[0] ?? null;
    if (nome === null) return;
    const r = await sfetch("/api/prompts", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ title: nome || defaultName, content }) });
    const d = await r.json();
    setMsg(d?.ok ? "✅ Salvo na aba Prompts." : "❌ não foi possível salvar.");
  }
  function aplicarPrompt(content: string) {
    if (promptTarget === "image") setImagePrompt(content);
    else if (promptTarget === "video") setVideoPrompt(content);
    setPromptTarget(""); setMsg("✅ Prompt carregado.");
  }

  // Roteiristas da aba Prompts ("🎬 Roteirista: <nome>") — populam o seletor de craft do post.
  useEffect(() => {
    sfetch("/api/prompts").then((r) => r.json()).then((d) => {
      if (Array.isArray(d)) {
        setRoteiristas(d
          .filter((p: { title?: string }) => (p.title || "").startsWith("🎬 Roteirista:"))
          .map((p: { title: string; content: string }) => ({ name: p.title.replace("🎬 Roteirista:", "").trim(), content: p.content || "" })));
      }
    }).catch(() => {});
  }, []);

  async function pesquisar() {
    setBusy("research"); setMsg(null);
    const r = await sfetch("/api/studio/research", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ keyword, sources, textModel: textModel || modeloEscolhido("text") || undefined }) });
    const d = await r.json(); setBusy(null);
    if (!d.ok) return setMsg("❌ " + d.error);
    setDraftId(d.draftId); setResearch(d.research); localStorage.setItem(KEY, d.draftId);
    // Prompt NÃO é gerado aqui: ele é opt-in na etapa de Mídia, depois de escolher tipo/formato/duração.
  }
  async function pesquisaProfunda() {
    setBusy("deep"); setMsg("🔬 Pesquisa profunda em andamento (pode levar 1-2 min)...");
    const r = await sfetch("/api/studio/deepsearch", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ keyword }) });
    const d = await r.json(); setBusy(null);
    if (!d.ok) return setMsg("❌ " + (d.error || "falha"));
    setDraftId(d.draftId); setResearch(d.research); localStorage.setItem(KEY, d.draftId); setMsg(null);
    // Prompt NÃO é gerado aqui: opt-in na etapa de Mídia, depois de escolher tipo/formato/duração.
  }
  // Cria um rascunho EM BRANCO (sem pesquisa) e abre o editor direto. O tema é
  // OPCIONAL — sem tema, abre um rascunho "Novo conteúdo" pra escrever/gerar do zero.
  async function criarSemPesquisa() {
    setBusy("blank"); setMsg(null);
    try {
      const r = await sfetch("/api/studio/draft", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ keyword: keyword.trim() || "Novo conteúdo" }) });
      const d = await r.json();
      if (!d.ok) { setBusy(null); return setMsg("❌ " + (d.error || "não foi possível criar")); }
      localStorage.setItem(KEY, String(d.draftId));
      router.push("/editar");
    } catch {
      setBusy(null); setMsg("❌ não foi possível criar agora — tente de novo.");
    }
  }
  async function gerarTexto(p: string) {
    setBusy("t-" + p);
    const r = await sfetch("/api/studio/text", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, platform: p, persona: roteirista, textModel: textModel || modeloEscolhido("text") || undefined }) });
    const d = await r.json(); setBusy(null);
    if (d.ok) { setTexts((t) => ({ ...t, [p]: d.post })); setTextMeta((m) => ({ ...m, [p]: { grounding: d.grounding || 0, rank: d.rank_summary || 0, flags: d.flags || [] } })); }
  }
  async function salvarResumo() {
    setBusy("ref");
    const r = await sfetch("/api/studio/research", { method: "PATCH", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, summary: refDraft }) });
    const d = await r.json(); setBusy(null);
    if (d.ok) { setResearch((x) => (x ? { ...x, summary: refDraft } : x)); setEditRef(false); }
  }
  // ↻ Regera o RESUMO da pesquisa com o roteirista escolhido (ex.: 📄 Resumidor Executivo),
  // reusando as fontes já coletadas no rascunho — sem nova pesquisa, sem custo de busca.
  async function regerarResumo() {
    setBusy("resum"); setMsg(null);
    const r = await sfetch("/api/studio/resummarize", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, persona: roteirista, textModel: textModel || modeloEscolhido("text") || undefined }) });
    const d = await r.json(); setBusy(null);
    if (!d.ok) return setMsg("❌ " + (d.error || "não foi possível regerar o resumo"));
    setResearch(d.research); setMsg("✅ Resumo regenerado" + (roteirista ? " com o roteirista escolhido." : "."));
  }
  function salvarTexto(p: string, text: string) {
    setTexts((t) => ({ ...t, [p]: text }));
    sfetch("/api/studio/text", { method: "PATCH", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, platform: p, text }) }).catch(() => {});
  }
  // Upload de uma imagem do PC pra usar como INPUT (não entra na galeria do rascunho como item final;
  // reusa o mesmo endpoint /api/studio/upload e adota a URL retornada como imagem de input).
  async function uploadInput(file: File) {
    setBusy("up-input"); setMsg(null);
    const fd = new FormData(); fd.append("file", file); fd.append("draftId", draftId || ""); fd.append("kind", "image");
    const r = await sfetch("/api/studio/upload", { method: "POST", body: fd });
    const d = await r.json(); setBusy(null);
    if (!d.ok) return setMsg("❌ " + d.error);
    adotarDraft(d.draftId);
    if (Array.isArray(d.media)) setMedia(d.media);
    // a URL recém-enviada é o item mais recente do tipo imagem.
    const url = d.url || (Array.isArray(d.media) ? [...d.media].reverse().find((m: Media) => m.kind === "image")?.url : "");
    if (!url) return setMsg("❌ Não foi possível obter a URL da imagem enviada.");
    refs.usarEnviada(url);
  }
  async function anexarDaGaleria(url: string) {
    setAnexarOpen(false);
    if (!draftId) return;
    const r = await sfetch("/api/studio/adopt", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ url, draftId }) });
    const d = await r.json().catch(() => null);
    if (d?.ok) { await galeria.refreshMedia(); setMsg("✅ Adicionado ao post."); } else setMsg("❌ " + (d?.error || "não foi possível adicionar."));
  }
  async function clonarVoz(file: File) {
    setBusy("voice"); setMsg(null);
    const fd = new FormData(); fd.append("file", file);
    const r = await sfetch("/api/studio/voice-clone", { method: "POST", body: fd });
    const d = await r.json(); setBusy(null);
    if (d.ok) { setMyVoice(d.voice_id); vid.setVoice(d.voice_id); setMsg("✅ Sua voz foi clonada! Já dá pra usar nos vídeos."); } else setMsg("❌ " + d.error);
  }
  // "+ Novo": começar do zero. Em Publicar/Aprovar = abrir o COMPOSITOR da aba Publicar
  // (?novo=1 → NovoPost: mídia própria + textos por rede + publicar direto — substituiu a
  // aba /postar em 2026-08-05). Na Pesquisa (já estamos em "/"), router.push("/") era NO-OP
  // e não limpava nada — então aqui RESETAMOS o estado do formulário na mão.
  function novo() {
    localStorage.removeItem(KEY);
    if (step === "publish" || step === "approve") { router.push("/publicar?novo=1"); return; }
    setDraftId(null); setResearch(null); setKeyword(""); setSources(["web"]);
    setTexts({}); setTextMeta({}); setRefDraft(""); setMsg(null);
    if (step !== "research") router.push("/");
  }
  async function descartar() {
    if (!(await perguntar({ titulo: "Descartar este rascunho?", mensagem: "Ele não será publicado.", confirmar: "Descartar", perigo: true }))) return;
    setDraftId(null); setResearch(null); setTexts({}); setMedia([]);
    localStorage.removeItem(KEY);
    setMsg("Rascunho rejeitado e descartado.");
    go("/");
  }

  const inp = INP;
  const titles: Record<Step, string> = { research: "Pesquisar", content: "Conteúdo", media: "Mídia", approve: "Aprovar", publish: "Publicar" };
  // Subtítulo explicativo de cada etapa (padrão do app: todo h1 tem um .sub dizendo o que fazer aqui).
  const subs: Record<Step, string> = {
    research: "Passo 1 — pesquise o tema (ou crie sem pesquisa): o resumo com fontes alimenta o conteúdo e a mídia.",
    content: "Escreva ou gere a legenda de cada rede — o texto publicado nasce aqui.",
    media: "Gere a imagem, o vídeo ou a música da publicação — ancorados no resumo e no conteúdo.",
    approve: "Revise texto + mídia por rede e aprove o que vai ao ar.",
    publish: "Escolha as redes conectadas e publique (ou agende) a peça aprovada.",
  };
  // Seletor "🎬 Roteirista do post" — craft/voz aplicada aos textos por rede E à regeração do
  // resumo (o 📄 Resumidor Executivo é o "roteirista de resumos"). Editável na aba Prompts.
  const roteiristaSelect = roteiristas.length > 0 ? (
    <select value={roteirista} onChange={(e) => setRoteirista(e.target.value)} style={{ ...inp, width: "auto", padding: "7px 11px", maxWidth: "min(300px, 100%)", fontSize: ".82rem" }}
      title="Muda COMO os textos são escritos (mesmos roteiristas das Histórias — aba Prompts '🎬 Roteirista: …')">
      <option value="">🎬 Roteirista padrão</option>
      {roteiristas.filter((rt) => !rt.name.toLowerCase().startsWith("geral")).map((rt, i) => <option key={i} value={rt.content}>{rt.name}</option>)}
    </select>
  ) : null;
  // Mídia funciona avulsa (sem pesquisa): gera "qualquer imagem" e cria o rascunho na hora. Os demais passos ainda exigem rascunho.
  const needDraft = step !== "research" && step !== "media" && !draftId;
  // Abas do grupo Criar (seções do passo media): título e uma linha só — layout enxuto.
  const SECOES: Record<SecaoMidia, [string, string]> = {
    post: ["Mídia do post", "Junte ao post o que você já criou: escolha da Galeria, suba um arquivo ou crie uma peça nova."],
    imagem: ["Imagem", "Descreva a imagem e gere. Ela vai para a Galeria."],
    video: ["Vídeo", "Clipe rápido a partir de um texto ou de uma imagem. Ele vai para a Galeria."],
    musica: ["Música", "Descreva o estilo e o clima. A música vai para a Galeria."],
    carrossel: ["Carrossel", "Monte o plano dos slides, revise e gere as imagens. Elas vão para a Galeria."],
    motion: ["Motion", "Crie uma tela, aprove e transforme em vídeo animado. Ele vai para a Galeria."],
    cortes: ["Cortes", "Transforme um vídeo longo em vários vídeos curtos legendados."],
  };
  const titulo = secao ? SECOES[secao][0] : titles[step];
  const subtitulo = secao ? SECOES[secao][1] : subs[step];
  const temResumo = !!(research?.summary || research?.answer);

  if (!loaded) return <p className="sub">Carregando rascunho...</p>;

  return (
    <>
      {dialogo}
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
        <h1 className="h1" style={{ marginBottom: 4 }}>{titulo}{keyword && (!secao || secao === "post") ? <span style={{ color: "var(--muted)", fontWeight: 400, fontSize: "1rem" }}> · {keyword}</span> : ""}</h1>
        {(!secao || secao === "post") && <button className="btn edit sm" onClick={novo}>+ Novo</button>}
      </div>
      <p className="sub" style={{ marginBottom: 8 }}>{subtitulo}</p>

      {needDraft && <div className="empty">Nenhum rascunho ativo. Comece em <Link href="/" style={{ color: "var(--peach)" }}>Pesquisar</Link>.</div>}

      {/* PESQUISAR */}
      {step === "research" && (
        <PainelPesquisa keyword={keyword} setKeyword={setKeyword} sources={sources} setSources={setSources} research={research}
          busy={busy} anyBusy={anyBusy} pesquisar={pesquisar} pesquisaProfunda={pesquisaProfunda} criarSemPesquisa={criarSemPesquisa} go={go} />
      )}

      {/* MÍDIA */}
      {step === "media" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 16, marginTop: 14 }}>
          {/* Guia de navegação: o que se gera AQUI. */}
          {ver("post") && <QuandoUsar />}
          <ReferenciaCompacta research={research} editRef={editRef} setEditRef={setEditRef} refDraft={refDraft} setRefDraft={setRefDraft}
            refOpen={refOpen} setRefOpen={setRefOpen} busy={busy} anyBusy={anyBusy} regerarResumo={regerarResumo} salvarResumo={salvarResumo} />
          {secao && secao !== "post" && <AvisoDestinoDaPeca draftId={draftId} keyword={keyword} />}

          {/* O que vai ser publicado — textos gerados por rede (guia pra a mídia combinar com o post) */}
          {ver("post") && pubPlatforms.length > 0 && <TextosDasPublicacoes pubPlatforms={pubPlatforms} texts={texts} textMeta={textMeta} langOf={langOf} />}

          {/* 🎯 Destino da mídia — para quais redes a próxima geração se destina (vazio = todas).
              Só nas abas que GERAM (Imagem, Vídeo, Carrossel) e com um post aberto. Saiu da tela
              Mídia do post (2026-12-12): lá nada é gerado, a escolha não valia pra nada e o
              cliente marcava as redes ali e de novo ao chegar no Carrossel. */}
          {(!secao || ((secao === "imagem" || secao === "video" || secao === "carrossel") && pubPlatforms.length > 0)) &&
            <DestinoDaMidia pubPlatforms={pubPlatforms} mediaNets={mediaNets} setMediaNets={setMediaNets} toggleMediaNet={toggleMediaNet} />}

          {/* 🖼️ IMAGEM — formato + prompt (sob demanda) + estilo + gerar */}
          {ver("imagem") && (
            <CardImagem modelos={modelos} estilos={estilos} refs={refs} img={img} grade={grade} setGrade={setGrade}
              personagens={personagens} genChar={genChar} setGenChar={setGenChar} comfy={comfy} gerar={gerar}
              busy={busy} anyBusy={anyBusy} draftId={draftId} temResumo={temResumo} uploadInput={uploadInput}
              onCarregarPrompt={() => setPromptTarget("image")} salvarPrompt={salvarPrompt} gerarPrompt={() => gerarPrompt("image")}
              gerarMidia={gerarMidia} setMsg={setMsg} perguntar={perguntar} />
          )}

          {/* O card "Partir de uma imagem" que ficava aqui virou o bloco tracejado DENTRO do card
              🖼️ Imagem (junto do botão que o consome). O painel de vídeo abaixo tem controles
              próprios pro mesmo `inputImageUrl`, então o i2v continua igual.

              🎬 VÍDEO DE VOLTA (2026-08-01): a geração de vídeo saíra daqui em 2026-07-23 sob a
              tese de que vídeo era só do Estúdio. Na prática partiu a Mídia em duas telas — quem
              monta um post precisava sair pra outra aba pra gerar o clipe do MESMO rascunho. Os
              endpoints nunca foram removidos (só a UI), então isto é a restauração do painel, não
              uma feature nova: Mídia volta a gerar imagem, GIF, logo, música E vídeo do post. */}

          {continuacao && refs.inputImageUrl && ver("video") && (
            <p className="txt" role="status" style={{ margin: "0 0 12px", padding: "10px 12px", borderRadius: 10, border: "1px solid var(--line2)", fontSize: ".84rem" }}>
              Continuando a cena: o último quadro do vídeo já é a imagem de partida. Descreva o que acontece em seguida e gere o clipe com um modelo que aceite imagem.
            </p>
          )}
          {/* 🎬 GERAR VÍDEO — painel unificado com opções combináveis */}
          {ver("video") && (
            <CardVideo secao={secao} modelos={modelos} estilos={estilos} refs={refs} vid={vid} grade={grade} setGrade={setGrade}
              personagens={personagens} genChar={genChar} setGenChar={setGenChar} comfy={comfy}
              busy={busy} anyBusy={anyBusy} draftId={draftId} temResumo={temResumo} myVoice={myVoice} clonarVoz={clonarVoz} uploadInput={uploadInput}
              onCarregarPrompt={() => setPromptTarget("video")} salvarPrompt={salvarPrompt} gerarPrompt={() => gerarPrompt("video")}
              gerarMidia={gerarMidia} />
          )}

          {/* 🎵 Gerar música (RedFox AI · Música) */}
          {ver("musica") && <CardMusica musica={musica} busy={busy} anyBusy={anyBusy} />}

          {/* 🎠 CARROSSEL — plano editorial revisável e só depois o render dos slides.
              Vive em componente próprio porque tem estado e polling próprios: o plano é uma
              geração de texto e o render é uma fila de N imagens com a capa na frente. */}
          {ver("carrossel") && <Carrossel
            draftId={draftId}
            platforms={mediaNets}
            card={card}
            onDraft={adotarDraft}
            onMedia={async () => {
              // O carrossel anexa cada slide à galeria; recarrega pra aparecer aqui embaixo.
              const rr = await sfetch(`/api/studio/draft?id=${draftId}`).then((x) => x.json()).catch(() => null);
              if (rr?.ok) setMedia(rr.draft.media || []);
            }}
          />}

          {/* 🎞️ MOTION — tela estática → aprovação → MP4 de motion graphics. */}
          {ver("motion") && <CardMotion ctx={ctx} modelos={modelos} busy={busy} anyBusy={anyBusy} />}

          {/* ✂️ Shorts Clipper: vídeo longo → vários shorts */}
          {ver("cortes") && <CardCortes ctx={ctx} busy={busy} anyBusy={anyBusy} />}

          {/* MÍDIA DO POST (2026-12-05): aqui não se gera nada — junta-se ao post o que já foi criado
              nas abas do grupo Criar (tudo cai na Galeria). */}
          {secao === "post" && <AdicionarMidiaAoPost draftId={draftId} onEscolher={() => setAnexarOpen(true)} />}
          {anexarOpen && <GalleryPicker kind="all" onPick={anexarDaGaleria} onClose={() => setAnexarOpen(false)} />}

          <GradeDeMidia secao={secao} media={media} pubPlatforms={pubPlatforms} galleryFilter={galleryFilter} setGalleryFilter={setGalleryFilter}
            personagens={personagens} acoes={galeria} busy={busy} anyBusy={anyBusy} draftId={draftId} />
          {ver("post") && <button className="btn ok" style={{ maxWidth: 150 }} onClick={() => go("/aprovar")}>Ir pra Aprovar →</button>}

          {refs.pickerOpen && <GalleryPicker onPick={refs.escolherDaGaleria} onClose={() => refs.setPickerOpen(false)} />}
          {promptTarget && <PromptPicker onPick={aplicarPrompt} onClose={() => setPromptTarget("")} />}
          <ModalVestirMarca acoes={galeria} anyBusy={anyBusy} />
        </div>
      )}

      {/* APROVAR (revisão + ajustes finais) — editor à esquerda, pré-visualização por rede à direita */}
      {step === "approve" && draftId && (
        <PainelAprovar pubPlatforms={pubPlatforms} texts={texts} media={media} previewNet={previewNet} setPreviewNet={setPreviewNet}
          langOf={langOf} roteiristaSelect={roteiristaSelect} textModel={textModel} setTextModel={setTextModel}
          busy={busy} anyBusy={anyBusy} gerarTexto={gerarTexto} salvarTexto={salvarTexto} go={go} descartar={descartar} />
      )}

      {/* PUBLICAR */}
      {step === "publish" && draftId && (
        <PainelPublicar pub={pub} keyword={keyword} texts={texts} media={media} pubPlatforms={pubPlatforms}
          previewNet={previewNet} setPreviewNet={setPreviewNet} anyBusy={anyBusy} busy={busy} go={go} />
      )}

      {msg && <p className="txt" style={{ marginTop: 18, fontSize: "1rem" }}>{msg}</p>}
    </>
  );
}
