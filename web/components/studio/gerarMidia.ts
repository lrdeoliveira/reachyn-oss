// Geração de mídia do Estúdio (imagem, GIF, logo e vídeo): monta o pedido, envia e acompanha a
// galeria até a peça aparecer. Saiu do Studio.tsx em 2026-12-10 sem mudar o fluxo.

import { volumeDaTrilhaSalvo } from "@/components/VolumeDaTrilha";
import { sfetch } from "@/lib/api";
import { comCameraLente } from "@/lib/cameraLente";
import { resolverEstilo } from "@/lib/estilos";
import { legendaPayload } from "@/components/EstiloLegenda";
import type { ContextoMidia } from "./tipos";
import type { ModelosDeMidia } from "./useModelosDeMidia";
import { modeloEscolhido } from "@/components/Modelo";
import type { EstilosDeMidia } from "./useEstilosDeMidia";
import type { Referencias } from "./useReferencias";
import type { FormImagem, FormVideo } from "./useFormularios";

export type OpcoesGerarMidia = {
  imageUrl?: string;
  video?: {
    scenes: number; duration: string; narration: boolean; subtitles: boolean;
    music: boolean; premium: boolean; voice_id?: string; lang: string; style: string;
  };
};

export type DepsGerarMidia = {
  ctx: ContextoMidia;
  modelos: ModelosDeMidia;
  estilos: EstilosDeMidia;
  refs: Referencias;
  img: FormImagem;
  vid: FormVideo;
  grade: string;
  genChar: string;
};

/** Rótulo curto para a Central de tarefas: usa o tema do rascunho ou, quando vazio (Clipe rápido), o começo do pedido. */
export function tituloTarefa(keyword?: string | null, prompt?: string | null, max = 48): string {
  const base = (keyword?.trim() || prompt?.trim() || "").replace(/\s+/g, " ");
  if (!base) return "sem título";
  return base.length > max ? `${base.slice(0, max - 1).trimEnd()}…` : base;
}

// gerarMidia: geração por texto (padrão) OU a partir de uma imagem de input (i2i/i2v).
// opts.imageUrl, quando presente, vai no body → o engine transforma/anima/usa-a como base.
// Para kind "video", o painel unificado envia as opções combináveis em opts.video
// (cenas, duração, narração, legenda, música, premium, voz, idioma, estilo).
export async function gerarMidia(
  deps: DepsGerarMidia,
  kind: "image" | "video" | "logo" | "gif",
  opts?: OpcoesGerarMidia,
) {
  const { draftId, keyword, media, setMedia, mediaNets, adotarDraft, setBusy, setMsg, intervalo, jobs } = deps.ctx;
  const { imageModel, imageQuality, gifVideoModel, videoModel, videoQuality } = deps.modelos;
  const { estiloSel, estilosImg, personaText, corId, vidEstiloSel, estilosVid, vidPersonaText } = deps.estilos;
  const { refsExtra, refRole } = deps.refs;
  const { imagePrompt, imgAspect, imgStyle, logoPreset, camLente } = deps.img;
  const { videoPrompt, vidAspect, vidStyle, grain, scenes, duration, narration, subtitles, music, premium, voice, lang, legenda, subtitleAnim, subtitleAccentColor } = deps.vid;
  const { grade, genChar } = deps;
  setBusy(kind);
  setMsg(null);
  const imageUrl = opts?.imageUrl ?? "";
  const before = media.length;
  // LOGO — imagem t2i com scaffold de logotipo (preset). Síncrono, como a imagem.
  if (kind === "logo") {
    const body: Record<string, unknown> = {
      draftId, kind: "logo", prompt: imagePrompt || keyword, aspect: imgAspect, style: imgStyle,
      preset: logoPreset, platforms: mediaNets, model: imageModel || undefined, quality: imageQuality || undefined,
    };
    const r = await sfetch("/api/studio/media", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    const d = await r.json();
    if (!d.ok) { setBusy(null); return setMsg("❌ " + d.error); }
    if (d.media) setMedia(d.media);
    adotarDraft(d.draftId);
    setBusy(null);
    return;
  }
  // GIF — loop curto animado (clipe → conversão .gif). Job longo → poll da galeria até aparecer.
  if (kind === "gif") {
    const body: Record<string, unknown> = {
      draftId, kind: "gif", prompt: comCameraLente(imagePrompt || keyword, camLente), aspect: imgAspect, style: imgStyle, platforms: mediaNets,
      // Sem imagem, o servidor gera o QUADRO com este modelo de imagem e anima com o motor abaixo.
      model: imageModel || undefined, quality: imageQuality || undefined, videoModel: gifVideoModel || undefined,
    };
    if (imageUrl) {
      // Multi-referência POR PAPEL: o backend aceita até 3 em `imageUrls` e usa `imageRoles`
      // pra dizer ao modelo o que aproveitar de cada uma. Uma ref só continua indo no
      // `imageUrl` singular (retrocompatível com quem não manda papel).
      const extras = refsExtra.filter((r) => r.url);
      if (extras.length) {
        body.imageUrls = [imageUrl, ...extras.map((r) => r.url)];
        body.imageRoles = [refRole, ...extras.map((r) => r.role)];
      } else {
        body.imageUrl = imageUrl;
        body.imageRoles = [refRole];
      }
    } // i2v: anima a partir de uma imagem-base
    const r = await sfetch("/api/studio/media", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    const d = await r.json();
    if (!d.ok) { setBusy(null); return setMsg("❌ " + d.error); }
    setMsg("✨ " + (d.message || "Gerando GIF… leva alguns instantes."));
    const did = d.draftId || draftId; adotarDraft(d.draftId);
    // Central de Tarefas (S1): acompanhamento sobrevive à navegação
    const jobId = jobs.registerJob({ type: "draft-media", draftId: Number(did), baseline: before, href: "/galeria", label: `✨ GIF — ${tituloTarefa(keyword, imagePrompt)}` });
    const t0 = Date.now();
    let n = 0;
    let encerrado = false;
    const iv = intervalo(async () => {
      n++;
      const rr = await sfetch(`/api/studio/draft?id=${did}`).then((x) => x.json()).catch(() => null);
      if (encerrado) return;
      if (rr?.ok) {
        setMedia(rr.draft.media || []);
        if ((rr.draft.media || []).length > before) { encerrado = true; setMsg("✅ GIF pronto na galeria!"); clearInterval(iv); setBusy(null); return; }
      }
      const secs = Math.round((Date.now() - t0) / 1000);
      setMsg(`✨ Gerando GIF… ${secs}s`);
      if (n > 45) { encerrado = true; clearInterval(iv); setBusy(null); setMsg("⏳ O GIF está demorando — a Central de Tarefas (🔔 no topo) avisa quando ficar pronto, mesmo se você sair desta tela."); }
    }, 4000, { jobId, onCancel: () => { encerrado = true; setBusy(null); setMsg("Tarefa cancelada."); } });
    return;
  }
  if (kind === "image") {
    const estImg = resolverEstilo(estiloSel, estilosImg, "realista");
    const body: Record<string, unknown> = {
      draftId, kind, prompt: comCameraLente(imagePrompt || keyword, camLente), aspect: imgAspect, style: imgStyle,
      platforms: mediaNets, // #2: redes-alvo desta mídia (vazio = todas)
      // modelo de imagem escolhido (só t2i; i2i = transformar imagem roda no nano-banana).
      model: !imageUrl && imageModel ? imageModel : undefined,
      quality: !imageUrl ? imageQuality || undefined : undefined, // resolução (só t2i)
      // ESTILO ÚNICO: `estiloId` = item do catálogo global (o servidor resolve direção E técnica pelo id);
      // `personaId` = persona do próprio cliente; `persona` = texto digitado em "escrever o meu".
      estiloId: estImg.estiloId,
      personaId: estImg.personaId,
      semPersona: estImg.semPersona ? true : undefined, // "Nenhum"/"só a técnica": sem a direção de fotografia automática
      persona: estImg.custom && personaText.trim() ? personaText.trim() : undefined,
      corPersonaId: corId || undefined, // persona de Cor (seletor 🎨 Cor), anexada depois da direção do estilo
      grade, // 🎨 cor: acabamento determinístico por cima da geração (embutido, sem custo extra)
      // Personagem da biblioteca → o servidor injeta o IDENTITY LOCK no prompt.
      charIds: genChar ? [Number(genChar)] : undefined,
    };
    if (imageUrl) body.imageUrl = imageUrl;
    const r = await sfetch("/api/studio/media", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    const d = await r.json();
    if (!d.ok) { setBusy(null); return setMsg("❌ " + d.error); }
    // Síncrono ou assíncrono, decidido PELA RESPOSTA (`item` presente = já ficou pronta), não
    // por adivinhar pelo tipo de pedido. Antes o teste era `if (imageUrl)`, o que quebrou
    // quando o motor `cursor` (t2i, sem imageUrl) passou a ser assíncrono por ser lento
    // demais pro limite de ~100s do Cloudflare. Assim, motor lento novo só precisa vir
    // marcado como async no catálogo — o front não muda.
    if (d.item) {
      if (d.media) setMedia(d.media);
      adotarDraft(d.draftId);
      setBusy(null);
      // O back-end troca o motor quando o escolhido não vale pro plano (de propósito, pra não
      // travar a geração). Antes trocava calado — o usuário pedia um e recebia outro.
      if (d.aviso) setMsg("⚠️ " + d.aviso);
      return;
    }
    // Job longo → MANTÉM o botão travado durante o polling (evita gerações duplicadas).
    const ehI2i = Boolean(imageUrl);
    setMsg((d.aviso ? "⚠️ " + d.aviso + " " : "🎨 ") + (d.message || (ehI2i ? "Transformando imagem… leva alguns instantes." : "Gerando imagem… leva alguns instantes.")));
    const did = d.draftId || draftId; adotarDraft(d.draftId);
    const jobId = jobs.registerJob({ type: "draft-media", draftId: Number(did), baseline: before, href: "/galeria", label: `🎨 Imagem${ehI2i ? " (i2i)" : ""} — ${tituloTarefa(keyword, imagePrompt)}` });
    // Poll de 4s (era 18s): o botão trava durante a geração pra evitar duplicata, então tem de
    // LIBERAR rápido assim que a imagem fica pronta — com 18s o botão ficava preso ~18s a mais
    // depois do fim ("travado, não deixa gerar outra"). O contador de segundos mostra que está
    // vivo (a geração leva ~30-40s), pra não parecer congelado.
    const t0 = Date.now();
    let n = 0;
    let encerrado = false;
    const iv = intervalo(async () => {
      n++;
      const rr = await sfetch(`/api/studio/draft?id=${did}`).then((x) => x.json()).catch(() => null);
      if (encerrado) return;
      if (rr?.ok) {
        setMedia(rr.draft.media || []);
        if ((rr.draft.media || []).length > before) { encerrado = true; setMsg("✅ Pronto na galeria!"); clearInterval(iv); setBusy(null); return; }
      }
      const secs = Math.round((Date.now() - t0) / 1000);
      setMsg(`${ehI2i ? "🎨 Transformando imagem…" : "🎨 Gerando imagem…"} ${secs}s (costuma levar ~30-40s)`);
      if (n > 45) { encerrado = true; clearInterval(iv); setBusy(null); setMsg("⏳ Está demorando — a Central de Tarefas (🔔 no topo) avisa quando a imagem ficar pronta, mesmo se você sair desta tela."); }
    }, 4000, { jobId, onCancel: () => { encerrado = true; setBusy(null); setMsg("Tarefa cancelada."); } });
    return;
  }
  // kind === "video": painel unificado. Monta o body com as opções combináveis.
  const v = opts?.video ?? { scenes, duration, narration, subtitles, music, premium, voice_id: narration ? voice : undefined, lang, style: vidStyle };
  const estVid = resolverEstilo(vidEstiloSel, estilosVid, "cinematografico");
  const body: Record<string, unknown> = {
    draftId,
    kind: "video",
    prompt: videoPrompt || keyword,
    aspect: vidAspect,
    style: v.style,
    scenes: v.scenes,
    duration: v.duration,
    narration: v.narration,
    subtitles: v.subtitles,
    music: v.music,
    musicVolume: volumeDaTrilhaSalvo(),
    premium: v.premium,
    // modelo de vídeo escolhido (só no modo padrão; o premium roteia pro Veo via a flag acima).
    model: !v.premium && videoModel ? videoModel : undefined,
    lang: v.lang,
    platforms: mediaNets, // #2: redes-alvo desta mídia (vazio = todas)
    // persona de vídeo (estilo): id da salva, ou o texto digitado na hora.
    estiloId: estVid.estiloId,
    personaId: estVid.personaId,
    persona: estVid.custom && vidPersonaText.trim() ? vidPersonaText.trim() : undefined,
    // Mesmo personagem escolhido no card de Imagem: a identidade atravessa as duas peças.
    charIds: genChar ? [Number(genChar)] : undefined,
  };
  // v2: qualidade (resolução) escolhida — define o preço e a resolução da geração.
  if (!v.premium && videoQuality) body.quality = videoQuality;
  if (v.narration && v.voice_id) body.voice_id = v.voice_id;
  // 🎙️ Modelo de voz escolhido no narrador (vazio = o servidor usa o padrão, como antes).
  if (v.narration && modeloEscolhido("audio")) body.audioModel = modeloEscolhido("audio");
  // Legenda ligada (modo Padrão) → manda o estilo escolhido; o vídeo já sai com a legenda certa.
  if (v.subtitles && !v.premium) {
    // Mesmos nomes de campo do EstiloLegenda (legendaPayload), na mesma ordem.
    Object.assign(body, legendaPayload(legenda));
    if (subtitleAnim) {
      body.subtitleAnim = subtitleAnim; // 🎞️ legenda animada (overlay); vazio = queimada
      body.subtitleAccentColor = subtitleAccentColor;
    }
  }
  if (imageUrl) body.imageUrl = imageUrl;
  if (!v.premium) { body.grade = grade; body.grain = grain; }
  const r = await sfetch("/api/studio/media", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
  const d = await r.json();
  if (!d.ok) { setBusy(null); return setMsg("❌ " + d.error); }
  // Vídeo é job longo. MANTÉM o botão travado (busy="video") durante TODO o polling,
  // pra não disparar várias gerações em paralelo. Só libera quando o vídeo fica pronto
  // (aparece na galeria) ou no timeout — aí o botão volta a "🎬 Gerar vídeo".
  setMsg("🎬 " + (d.message || "Gerando vídeo… leva alguns minutos. Pode navegar à vontade — a Central de Tarefas avisa quando ficar pronto."));
  const did = d.draftId || draftId; adotarDraft(d.draftId);
  const jobId = jobs.registerJob({ type: "draft-media", draftId: Number(did), baseline: before, href: "/galeria", label: `🎬 Vídeo — ${tituloTarefa(keyword, videoPrompt)}` });
  let n = 0;
  let encerrado = false;
  const iv = intervalo(async () => {
    n++;
    const rr = await sfetch(`/api/studio/draft?id=${did}`).then((x) => x.json()).catch(() => null);
    if (encerrado) return;
    if (rr?.ok) {
      setMedia(rr.draft.media || []);
      if ((rr.draft.media || []).length > before) { encerrado = true; setMsg("✅ Vídeo pronto na galeria!"); clearInterval(iv); setBusy(null); return; }
    }
    // Para de atualizar a tela, mas o job segue registrado na Central de Tarefas: ela continua
    // o polling (mesmo se sair daqui) e avisa quando ficar pronto. Não é abandono.
    if (n > 60) { encerrado = true; clearInterval(iv); setBusy(null); setMsg("⏳ O vídeo está demorando mais que o normal — a Central de Tarefas (🔔 no topo) avisa quando ficar pronto, mesmo se você sair desta tela."); }
  }, 18000, { jobId, onCancel: () => { encerrado = true; setBusy(null); setMsg("Tarefa cancelada."); } });
}
