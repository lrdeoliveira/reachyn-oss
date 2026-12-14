import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { confirmar, type useDialogo } from "@/components/ui/Dialogo";
import { easyAppDe, easyAppParams } from "@/lib/easyapps";
import type { ContextoMidia, Media } from "./tipos";

type Params = {
  ctx: ContextoMidia;
  perguntar: ReturnType<typeof useDialogo>["perguntar"];
  /** Formato da imagem escolhido no card de Imagem: define o formato inicial do "Vestir com a marca". */
  imgAspect: string;
};

/**
 * Ações sobre as peças da grade desta sessão (excluir, melhorar, ajustes, cor, thumbnail, dublagem,
 * Assets, arquivar, limpar) e o compositor "Vestir com a marca". `enhancing` e `composing` entram
 * na trava global do Estúdio.
 */
export function useAcoesDaGaleria({ ctx, perguntar, imgAspect }: Params) {
  const { draftId, keyword, media, setMedia, adotarDraft, setBusy, setMsg, intervalo, jobs } = ctx;
  // Pós-processamento (Melhorar/Remover fundo) nos itens de imagem da Mídia — custo por op (kind='edit').
  const [editCosts, setEditCosts] = useState<Record<string, number | null>>({});
  const [enhancing, setEnhancing] = useState(""); // "op:mediaId" em processo
  // Ajuste (EasyApp) escolhido numa imagem da grade: abre um campo pro parâmetro antes de aplicar,
  // porque "reiluminar" sem dizer o clima da luz é o backend adivinhando.
  const [ajuste, setAjuste] = useState<{ id: string; kind: string; valor: string } | null>(null);
  const [ajusteChar, setAjusteChar] = useState(""); // personagem, só p/ trocar roupa
  // Compositor de posts (next/og): veste a imagem crua com a identidade da marca.
  const [composeSrc, setComposeSrc] = useState<Media | null>(null);
  const [composing, setComposing] = useState(false);
  const [cForm, setCForm] = useState({ format: "feed", kicker: "", titulo: "", subtitulo: "", cta: "" });
  const [cCarousel, setCCarousel] = useState(false); // modo carrossel: cada linha do título = 1 slide

  // Custos do pós-processamento (Melhorar/Remover fundo) — pros botões na Mídia mostrarem os créditos.
  useEffect(() => {
    sfetch("/api/gen-models?kind=edit").then((r) => r.json()).then((d) => {
      const map: Record<string, number | null> = {};
      for (const m of (Array.isArray(d) ? d : d?.data ?? [])) {
        const op = m.slug === "edit-upscale" ? "upscale" : m.slug === "edit-upscale-pro" ? "upscale_pro" : m.slug === "edit-remove-bg" ? "remove_bg" : null;
        if (op) map[op] = m.cost_credits;
      }
      setEditCosts(map);
    }).catch(() => {});
  }, []);

  async function upload(kind: "image" | "video", file: File) {
    setBusy("up-" + kind);
    const fd = new FormData(); fd.append("file", file); fd.append("draftId", draftId || ""); fd.append("kind", kind);
    const r = await sfetch("/api/studio/upload", { method: "POST", body: fd });
    const d = await r.json(); setBusy(null);
    if (d.ok) { setMedia(d.media); adotarDraft(d.draftId); } else setMsg("❌ " + d.error);
  }
  async function refreshMedia() {
    if (!draftId) return;
    const r = await sfetch(`/api/studio/draft?id=${draftId}`);
    const d = await r.json(); if (d.ok) setMedia(d.draft.media || []);
  }
  // Limpa TODA a mídia desta sessão (rascunho atual) da galeria — desafoga sem trocar de rascunho.
  // Só tira as referências deste rascunho; não apaga arquivos já publicados.
  async function limparMidia() {
    if (!draftId || media.length === 0) return;
    if (!(await perguntar({ titulo: `Limpar ${media.length} mídias desta sessão?`, mensagem: "Somem da galeria desta sessão. Não apaga o que já foi publicado.", confirmar: "Limpar", perigo: true }))) return;
    const r = await sfetch("/api/studio/media-clear", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId }) });
    const d = await r.json();
    if (d.ok) { setMedia([]); setMsg("🧹 Galeria da sessão limpa."); } else setMsg("❌ " + (d.error || "não foi possível limpar"));
  }
  async function dublar(videoUrl: string, lang: string) {
    setBusy("dub"); setMsg(null);
    const before = media.length;
    const r = await sfetch("/api/studio/dub", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, videoUrl, lang }) });
    const d = await r.json(); setBusy(null);
    if (!d.ok) return setMsg("❌ " + d.error);
    setMsg("🌎 " + d.message);
    const jobId = jobs.registerJob({ type: "draft-media", draftId: Number(draftId), baseline: before, href: "/galeria", label: `🌎 Dublagem (${lang})` });
    let n = 0;
    let encerrado = false;
    const iv = intervalo(async () => {
      n++;
      const rr = await sfetch(`/api/studio/draft?id=${draftId}`).then((x) => x.json()).catch(() => null);
      if (encerrado) return;
      if (rr?.ok) { setMedia(rr.draft.media || []); if ((rr.draft.media || []).length > before) { encerrado = true; setMsg("✅ Versão dublada pronta na galeria!"); clearInterval(iv); return; } }
      if (n > 70) { encerrado = true; clearInterval(iv); }
    }, 18000, { jobId, onCancel: () => { encerrado = true; setMsg("Tarefa cancelada."); } });
  }
  async function excluirMidia(id: string) {
    if (!(await confirmar("Excluir esta mídia?", { perigo: true, confirmar: "Excluir" }))) return;
    const r = await sfetch("/api/studio/media", { method: "DELETE", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, id }) });
    const d = await r.json(); if (d.ok) setMedia(d.media); else setMsg("❌ " + (d.error ?? "Não foi possível excluir a mídia."));
  }
  // Pós-processa uma imagem da Mídia (upscale / remover fundo). O resultado entra na galeria.
  async function enhanceMidia(m: Media, op: "upscale" | "upscale_pro" | "remove_bg") {
    if (enhancing) return;
    setEnhancing(`${op}:${m.id}`); setMsg(null);
    try {
      const r = await sfetch("/api/studio/enhance", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, imageUrl: m.url, op }) });
      const d = await r.json().catch(() => ({}));
      if (!d.ok || !d.media) throw new Error(d.error || "falha");
      setMedia(d.media); adotarDraft(d.draftId); setMsg("✅ Imagem processada — na galeria.");
    } catch (e) { setMsg("❌ " + (e instanceof Error ? e.message : "não foi possível processar")); }
    finally { setEnhancing(""); }
  }
  // ⚡ EasyApp 1-clique (aba Rápido): relight (reiluminar) / product_bg (trocar fundo do produto).
  // Faz i2i preservando o sujeito e anexa o resultado como NOVA imagem da galeria (como o enhance).
  async function easyappMidia(m: Media, kind: string, valor = "") {
    if (enhancing) return;
    setEnhancing(`${kind}:${m.id}`); setMsg(null);
    try {
      // `params` e `aspect` iam faltando aqui: a grade mandava só {draftId,imageUrl,kind}, então
      // "Reiluminar" nunca recebia o clima da luz e o backend caía no default. Ver lib/easyapps.
      const body: Record<string, unknown> = { draftId, imageUrl: m.url, kind, params: easyAppParams(kind, valor) };
      if (easyAppDe(kind)?.precisaPersonagem && ajusteChar) body.characterId = ajusteChar;
      const r = await sfetch("/api/studio/easyapp", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
      const d = await r.json().catch(() => ({}));
      if (!d.ok || !d.media) throw new Error(d.error || "falha");
      setMedia(d.media); adotarDraft(d.draftId); setMsg("✅ Imagem processada — na galeria.");
    } catch (e) { setMsg("❌ " + (e instanceof Error ? e.message : "não foi possível processar")); }
    finally { setEnhancing(""); }
  }
  // ⭐ Guarda a mídia no Hub "Meus Assets" (org_assets) pra reusar em outro projeto. Sem custo.
  async function salvarNosAssets(m: Media) {
    try {
      const r = await sfetch("/api/studio/assets", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ url: m.url, kind: m.kind === "video" ? "video" : "image", source: "generation", meta: { draft_id: draftId } }) });
      const j = await r.json();
      setMsg(j.ok ? (j.deduped ? "✅ Já estava nos seus Assets." : "✅ Salvo nos seus Assets.") : "❌ " + (j.error || "falha ao salvar"));
    } catch { setMsg("❌ não foi possível salvar nos Assets"); }
  }
  // 🎨 F2 — filtro Instagram na foto (2 créd, síncrono): o resultado vira NOVA imagem da galeria.
  async function filtrarMidia(m: Media, grade: string) {
    if (enhancing) return;
    setEnhancing(`filter:${m.id}`); setMsg(null);
    try {
      const r = await sfetch("/api/studio/image-filter", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, imageUrl: m.url, grade }) });
      const d = await r.json().catch(() => ({}));
      if (!d.ok) throw new Error(d.error || "falha");
      setMsg("✅ Filtro aplicado — nova imagem na galeria.");
      await refreshMedia();
    } catch (e) { setMsg("❌ " + (e instanceof Error ? e.message : "não foi possível aplicar o filtro")); }
    finally { setEnhancing(""); }
  }
  async function gerarThumb(videoUrl: string) {
    setBusy("thumb"); setMsg(null);
    const r = await sfetch("/api/studio/thumbnail", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, videoUrl, ...(localStorage.getItem("reachyn.estiloDoCanal") === "1" ? { estilo_do_canal: true } : {}) }) });
    const d = await r.json(); setBusy(null);
    if (d.ok) { setMedia(d.media); setMsg("✅ Thumbnail gerada na galeria!"); } else setMsg("❌ " + d.error);
  }
  // Abre o compositor pra uma imagem: pré-preenche formato (pelo aspecto da geração) e título (tema).
  function abrirCompor(m: Media) {
    const fmt = imgAspect === "9:16" ? "story" : imgAspect === "16:9" ? "paisagem" : imgAspect === "4:5" ? "retrato" : "feed";
    setCForm({ format: fmt, kicker: "", titulo: keyword || "", subtitulo: "", cta: "" });
    setCCarousel(false);
    setComposeSrc(m);
  }
  // Compõe o post de marca (console → web next/og → S3 → nova mídia do draft).
  async function vestirMarca() {
    if (!composeSrc || !cForm.titulo.trim()) { setMsg("❌ Informe o título do post."); return; }
    setComposing(true); setMsg(null);
    try {
      const lines = cForm.titulo.split("\n").map((s) => s.trim()).filter(Boolean);
      const carousel = cCarousel && lines.length > 1;
      const body = { draftId, imageUrl: composeSrc.url, format: cForm.format, kicker: cForm.kicker, subtitulo: cForm.subtitulo, cta: cForm.cta, platforms: composeSrc.platforms || [], ...(carousel ? { slides: lines } : { titulo: cForm.titulo }) };
      const r = await sfetch("/api/studio/compose", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
      const d = await r.json().catch(() => ({}));
      if (!d.ok || !d.media) throw new Error(d.error || "falha");
      const n = Array.isArray(d.items) ? d.items.length : 1;
      setMedia(d.media); adotarDraft(d.draftId); setComposeSrc(null);
      setMsg(`✅ ${n > 1 ? n + " slides do carrossel gerados" : "Post de marca gerado"} — na galeria.`);
    } catch (e) { setMsg("❌ " + (e instanceof Error ? e.message : "não foi possível compor")); }
    finally { setComposing(false); }
  }

  return {
    editCosts, enhancing, ajuste, setAjuste, ajusteChar, setAjusteChar,
    composeSrc, setComposeSrc, composing, cForm, setCForm, cCarousel, setCCarousel,
    upload, refreshMedia, limparMidia, dublar, excluirMidia, enhanceMidia, easyappMidia, salvarNosAssets, filtrarMidia, gerarThumb,
    abrirCompor, vestirMarca,
  };
}

export type AcoesDaGaleria = ReturnType<typeof useAcoesDaGaleria>;
