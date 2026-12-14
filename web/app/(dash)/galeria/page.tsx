"use client";

import { maisNovosPrimeiro, versoesAnteriores } from "@/lib/galeriaProntos";
import { sfetch } from "@/lib/api";
import { AvisoAcabamento } from "@/components/AvisoAcabamento";
// Só o nosso storage carrega; o resto (fal.media expirado, storage antigo) costuma estar morto.
// Marcamos esses como "indisponível" pra orientar a limpeza, mas mantemos o card com o excluir.
import { isOwnMedia } from "@/lib/media";
import { SkeletonCards } from "@/components/ui/Spinner";
import { useToast } from "@/components/ui/Toast";
// 🩹 CONSERTO PONTUAL (inpaint) — a modal existia desde a fusão FoxAssets (2026-08-01) com o
// endpoint pronto e gated, mas NENHUMA tela a renderizava: feature paga, inalcançável pelo
// cliente. A galeria é o lugar natural (é onde a imagem "quase boa" é vista).
import { InpaintModal } from "@/components/InpaintModal";
// ✨/🎞️ Mesma história do inpaint: endpoints prontos e gated desde a fusão FoxAssets, sem tela
// nenhuma até a auditoria de 2026-08-07. Refino = imagem; quadro-para-base = vídeo.
import { RefinarModal } from "@/components/galeria/RefinarModal";
import { EditarComTextoModal } from "@/components/galeria/EditarComTextoModal";
import { QuadroParaBaseModal } from "@/components/galeria/QuadroParaBaseModal";
import { Download, Trash2, Maximize2, X, Box, Wand2, Sparkles, UserSquare2, Pencil, StepForward, Scissors } from "lucide-react";
import { useEffect, useState } from "react";
import { confirmar } from "@/components/ui/Dialogo";
import { LixeiraDaGaleria } from "@/components/LixeiraDaGaleria";

// Item da galeria: o backend (GET /api/media/list) já devolve a URL completa da mídia
// e a origem (keyword/draft). Multi-tenant: o endpoint filtra por tenant_id no banco
// (+ global scope do trait BelongsToTenant), então só vem mídia do tenant logado.
type Item = {
  id: string;
  kind: string;
  url: string;
  style: string | null;
  scene?: number | null; // cena N de uma história = peça intermediária (não é a história final)
  // Ficha técnica — só existe em mídia gerada a partir de 2026-07-20. Item antigo vem null e o
  // card simplesmente não mostra a linha (não inventamos dimensão nem motor).
  model?: string | null;
  // Filme montado: `model` é o motor dos clipes e `image_model` o dos quadros das cenas.
  image_model?: string | null;
  origin?: string | null; // "upload" = arquivo enviado pronto, sem motor nosso
  w?: number | null;
  h?: number | null;
  bytes?: number | null;
  dur?: number | null;
  fps?: number | null;
  pendente?: string[] | null; // acabamento que não terminou: a original está salva
  aviso?: string | null;
  draft_id: number;
  keyword: string | null;
  date: string;
  refazendo?: boolean | null;
};

/** Proporção legível a partir das dimensões — é o que o usuário reconhece ("16:9"), não 1.78.
 *  Casa com o formato conhecido mais próximo; sem match, mostra a razão crua. */
function proporcao(w?: number | null, h?: number | null): string {
  if (!w || !h) return "";
  const alvos: [string, number][] = [["1:1", 1], ["16:9", 16 / 9], ["9:16", 9 / 16], ["4:5", 0.8], ["4:3", 4 / 3], ["3:4", 0.75], ["3:2", 1.5], ["2:3", 2 / 3]];
  const r = w / h;
  const [nome, val] = alvos.reduce((a, b) => (Math.abs(b[1] - r) < Math.abs(a[1] - r) ? b : a));
  return Math.abs(val - r) / r < 0.04 ? nome : `${r.toFixed(2)}:1`;
}

const etiqueta: React.CSSProperties = {
  display: "inline-block", fontSize: ".7rem", padding: "3px 8px", borderRadius: 999,
  background: "var(--bg2)", color: "var(--muted)", border: "1px solid var(--line)",
  whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis", maxWidth: "100%",
};

/** "05/12 17:06" a partir do updated_at do rascunho; vazio se não der pra ler. */
function dataCurta(iso?: string | null): string {
  if (!iso) return "";
  const d = new Date(iso.replace(" ", "T"));
  if (isNaN(d.getTime())) return "";
  const p = (n: number) => String(n).padStart(2, "0");
  return `${p(d.getDate())}/${p(d.getMonth() + 1)} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

/** Ícone de onde o modelo rodou, pelo nome que o catálogo grava ("… (máquina local)", "… (GPU pequena)") ou que o comfy-galeria envia ("… (servidor remoto)"). */
function maquinaDoModelo(_nome: string): string {
  return "⚙️";
}

/** Duração legível: "46 s" ou "1:32". */
function duracao(s?: number | null): string {
  if (!s || s <= 0) return "";
  const t = Math.round(s);
  return t < 60 ? `${t} s` : `${Math.floor(t / 60)}:${String(t % 60).padStart(2, "0")}`;
}

function peso(b?: number | null): string {
  if (!b) return "";
  return b >= 1 << 20 ? `${(b / (1 << 20)).toFixed(1)} MB` : `${Math.round(b / 1024)} KB`;
}

// Malha 3D (.glb): kind PRÓPRIO, porque não é imagem, nem áudio, nem vídeo. Sem esta exceção
// o `isVideo` abaixo a classificaria como vídeo e o .glb cairia dentro de um <video> — card
// quebrado, que parece mídia morta em vez de formato que o browser não toca inline.
const isMesh = (kind: string) => kind === "mesh3d";
// Vídeo = qualquer kind que não seja imagem, áudio nem malha (video/veo/short/mp4...).
const isVideo = (kind: string) => kind !== "image" && kind !== "audio" && !isMesh(kind);
// Categoria do item para o filtro/seção. Considera o STYLE além do kind: GIF e Logo são
// kind=image (style gif/logo); História é o Short final (kind=video, style=historia).
const catOf = (it: Item) => {
  const s = (it.style || "").toLowerCase();
  // Cena N de uma história = peça INTERMEDIÁRIA (clipe/imagem/narração de 5s, muda) → entra pelo
  // TIPO BASE (o clipe de cena vai pra Vídeos), NUNCA como História/GIF/Logo. A História é só o
  // vídeo FINAL montado (grande, com áudio narração+música), que NÃO tem scene.
  if (it.scene != null) return it.kind === "audio" ? "audio" : it.kind === "image" ? "image" : "video";
  if (s === "logo") return "logo";
  if (s === "gif") return "gif";
  if (s === "historia" || s === "história") return "story";
  if (s === "filme" || s === "aventura") return "filme"; // final da aba Filme / filmão da aba Aventuras
  // 📰 Vox — jornalismo explicativo animado. Aba PRÓPRIA e não "Vídeos": é uma peça editorial
  // acabada (voz conduzindo + colagem de papel), não um clipe solto. Misturada com os clipes
  // simples, a peça que dá mais trabalho some no meio da lista.
  if (s === "vox") return "vox";
  // Carrossel virado vídeo — mesma razão: peça acabada, não clipe.
  if (s === "carrossel-video") return "vox";
  if (isMesh(it.kind)) return "mesh3d";
  if (it.kind === "audio") return "audio";
  if (it.kind === "image") return "image";
  return "video";
};
// GIF/Logo animam/renderizam como imagem; História é vídeo (Short final) → abrem no visualizador.
const isImageLike = (it: Item) => catOf(it) === "image" || catOf(it) === "gif" || catOf(it) === "logo";
const isVideoLike = (it: Item) => catOf(it) === "video" || catOf(it) === "story" || catOf(it) === "filme" || catOf(it) === "vox";
// 🎬 Vídeo PRONTO = a peça montada (história, filme, Vox), não o clipe de cena nem o clipe solto.
const ehPronto = (it: Item) => { const c = catOf(it); return c === "story" || c === "filme" || c === "vox"; };
// O filtro ativo: "prontos" atravessa as categorias; os outros são uma categoria só.
const passaNoFiltro = (it: Item, filtro: string) => (filtro === "" ? true : filtro === "prontos" ? ehPronto(it) : catOf(it) === filtro);
const CATS: { k: string; lbl: string }[] = [
  { k: "", lbl: "Tudo" },
  { k: "prontos", lbl: "Vídeos prontos" },
  { k: "image", lbl: "Imagens" },
  { k: "gif", lbl: "GIFs" },
  { k: "logo", lbl: "Logos" },
  { k: "story", lbl: "Histórias" },
  { k: "filme", lbl: "Filmes" },
  { k: "vox", lbl: "Vox" },
  { k: "video", lbl: "Vídeos" },
  { k: "audio", lbl: "Áudios" },
  { k: "mesh3d", lbl: "3D" },
];

// Placeholder visual quando a mídia não carrega — no estilo do tema (sem ícone do browser).
function Broken() {
  return (
    <div
      style={{
        width: "100%",
        height: "100%",
        display: "flex",
        flexDirection: "column",
        alignItems: "center",
        justifyContent: "center",
        gap: 8,
        color: "var(--muted)",
        background: "var(--bg2)",
      }}
    >
      <Trash2 size={22} strokeWidth={1.6} style={{ opacity: 0.6 }} />
      <span style={{ fontSize: ".78rem" }}>mídia indisponível</span>
    </div>
  );
}

export default function GaleriaPage() {
  const toast = useToast();
  const [items, setItems] = useState<Item[]>([]);
  const [loading, setLoading] = useState(true);
  const [erroCarga, setErroCarga] = useState(false);
  const [tentativa, setTentativa] = useState(0);
  // ids (draft_id-item.id) cuja mídia não carregou → mostramos o placeholder.
  const [broken, setBroken] = useState<Set<string>>(new Set());
  // ids em processo de exclusão (desabilita o botão).
  const [deleting, setDeleting] = useState<Set<string>>(new Set());
  // estado do "Limpar quebradas" em massa (desabilita o botão durante a chamada).
  const [cleaning, setCleaning] = useState(false);
  // 🗑️ Lixeira: o que é apagado fica 30 dias e pode voltar. ?lixeira=1 já abre nela.
  const [lixeiraAberta, setLixeiraAberta] = useState(() => typeof window !== "undefined" && new URLSearchParams(window.location.search).get("lixeira") === "1");
  const [naLixeira, setNaLixeira] = useState<number | null>(null);
  useEffect(() => { sfetch("/api/media/lixeira").then((r) => r.json()).then((d) => { if (d?.ok) setNaLixeira((d.items ?? []).length); }).catch(() => {}); }, []);
  // filtro por TIPO de criação: "" (tudo) | image | gif | logo | story | video | audio.
  // /galeria?tipo=prontos abre direto nos vídeos prontos. Lido na criação do estado: o filtro só
  // aparece depois que a lista carrega, então o HTML inicial não depende dele.
  const [kindFilter, setKindFilter] = useState(() => {
    if (typeof window === "undefined") return "";
    const tipo = new URLSearchParams(window.location.search).get("tipo") || "";
    return CATS.some((c) => c.k === tipo) ? tipo : "";
  });
  // item aberto no visualizador em tela cheia (clicar pra ver maior). null = fechado.
  const [viewer, setViewer] = useState<Item | null>(null);
  // custo (créditos) de cada operação de PÓS-PROCESSAMENTO, vindo do catálogo (kind='edit').
  // Mostrado nos botões — o cliente vê quanto custa antes de clicar.
  const [editCosts, setEditCosts] = useState<Record<string, number | null>>({});
  // operação de enhance em andamento no viewer (upscale|upscale_pro|remove_bg|relight) ou null.
  const [enhancing, setEnhancing] = useState<string | null>(null);
  const [enhanceMsg, setEnhanceMsg] = useState("");
  // REILUMINAR: painel aberto? e os ajustes de luz escolhidos.
  //
  // O padrão "fml" (frente, altura do rosto, esquerda) é o de retrato clássico — luz de janela.
  // Vale como default porque é o que quase nunca estraga a foto; direções de contraluz ("b…")
  // são bonitas, mas escurecem o assunto e precisam de escolha consciente.
  const [luzAberta, setLuzAberta] = useState(false);
  const [luz, setLuz] = useState({
    light_source: "fml",
    light_quality: "soft",
    brightness: 50,
    color: "neutral",
  });
  // SELEÇÃO MÚLTIPLA (checkbox nos cards) → excluir várias de uma vez.
  const [selected, setSelected] = useState<Set<string>>(new Set());
  // 🩹 Item aberto no conserto pontual (inpaint). null = modal fechada.
  const [consertando, setConsertando] = useState<Item | null>(null);
  // ✨ Item aberto no refino local (imagem) e 🎞️ no quadro-para-base (vídeo).
  const [refinando, setRefinando] = useState<Item | null>(null);
  // ✏️ Editar com texto (i2i) — veio da aba Imagem em 2026-12-05: editar é coisa da Galeria.
  const [editando, setEditando] = useState<Item | null>(null);
  const [congelando, setCongelando] = useState<Item | null>(null);

  /** Recarrega o acervo. Inpaint e refino entram na fila e devolvem mídia NOVA — sem isto o
   *  resultado só apareceria no F5, e o cliente acharia que não funcionou. */
  function recarregar() {
    sfetch("/api/media/list")
      .then((r) => r.json())
      .then((d) => setItems(d.items ?? []))
      .catch(() => {});
  }

  useEffect(() => {
    sfetch("/api/media/list")
      .then((r) => { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
      .then((d) => { setItems(d.items ?? []); setErroCarga(false); })
      // Falha de carga NÃO é galeria vazia: antes a rede caída mostrava "Nenhuma mídia ainda".
      .catch(() => setErroCarga(true))
      .finally(() => setLoading(false));
  }, [tentativa]);

  // Custos das operações de pós-processamento (upscale / remover fundo). Mapeia slug do catálogo → op.
  useEffect(() => {
    // Duas fontes porque a pós-produção mora em dois lugares: o bucket `edit` (herança do
    // agregador) e os modelos de imagem marcados como pós-produção, onde entrou a reiluminação.
    // Buscar só `kind=edit` deixaria o botão de Reiluminar sem preço — e um botão que não diz
    // quanto custa é o tipo de detalhe que só aparece na fatura.
    Promise.all([
      sfetch("/api/gen-models?kind=edit").then((r) => r.json()).catch(() => ({})),
      sfetch("/api/gen-models?uso=postproducao").then((r) => r.json()).catch(() => ({})),
    ])
      .then(([edit, pos]) => {
        const map: Record<string, number | null> = {};
        for (const m of edit.data ?? []) {
          const op = m.slug === "edit-upscale" ? "upscale" : m.slug === "edit-upscale-pro" ? "upscale_pro" : m.slug === "edit-remove-bg" ? "remove_bg" : null;
          if (op) map[op] = m.cost_credits;
        }
        for (const m of pos.data ?? []) {
          // ✨ Melhorar no GPU pequena (SeedVR2, grátis) toma o lugar do upscale de nuvem quando ativo.
          if (m.slug === "edit-local-seedvr2") map.upscale = m.cost_credits;
          if (m.slug === "edit-local-rosto-mao") map.rosto_mao = m.cost_credits;
          if (m.slug === "relight" || m.capabilities?.task_types?.includes("Relight")) map.relight = m.cost_credits;
        }
        setEditCosts(map);
      })
      .catch(() => {});
  }, []);

  // Limpa a mensagem de erro do enhance ao trocar/abrir outro item no viewer.
  // (Ajuste na renderização: guarda o id anterior e compara, sem efeito.)
  const [viewerVisto, setViewerVisto] = useState(viewer?.id);
  if (viewerVisto !== viewer?.id) {
    setViewerVisto(viewer?.id);
    setEnhanceMsg("");
  }

  // Fecha o visualizador com Esc.
  useEffect(() => {
    if (!viewer) return;
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") setViewer(null); };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [viewer]);

  const key = (it: Item) => `${it.draft_id}-${it.id}`;

  const markBroken = (it: Item) =>
    setBroken((prev) => {
      const next = new Set(prev);
      next.add(key(it));
      return next;
    });

  function toggleSelect(it: Item) {
    const k = key(it);
    setSelected((prev) => {
      const next = new Set(prev);
      if (next.has(k)) next.delete(k); else next.add(k);
      return next;
    });
  }

  // Exclusão EM MASSA das selecionadas (sequencial — o endpoint é por item; falha de uma não
  // trava as demais). Confirmação única com a contagem.
  async function removeSelected() {
    if (selected.size === 0 || cleaning) return;
    if (!(await confirmar(`Excluir ${selected.size} mídia(s) selecionada(s)? Elas vão para a lixeira e podem ser restauradas por 30 dias.`, { perigo: true, confirmar: "Excluir" }))) return;
    setCleaning(true);
    try {
      const alvo = items.filter((x) => selected.has(key(x)));
      // Só sai da tela o que o servidor confirmou que apagou; o que falhou continua selecionado.
      const apagadas = new Set<string>();
      for (const it of alvo) {
        const r = await sfetch("/api/media/item", { method: "DELETE", body: JSON.stringify({ draft_id: it.draft_id, id: it.id }) }).catch(() => null);
        if (r?.ok) apagadas.add(key(it));
      }
      setItems((prev) => prev.filter((x) => !apagadas.has(key(x))));
      setSelected((prev) => new Set([...prev].filter((k) => !apagadas.has(k))));
      const falhas = alvo.length - apagadas.size;
      if (falhas > 0) toast.err(`${falhas} mídia(s) não foram excluídas e continuam selecionadas. Tente de novo.`);
      else toast.ok(`${apagadas.size} mídia(s) na lixeira. Dá para restaurar por 30 dias.`);
      setNaLixeira((n) => (n ?? 0) + apagadas.size);
    } finally {
      setCleaning(false);
    }
  }

  // ⏭️ CONTINUAR A CENA: guarda o último quadro do vídeo na Galeria e abre o Clipe rápido já com
  // ele como imagem de partida, para o clipe novo começar onde este parou. Extrair não gasta crédito.
  const [continuando, setContinuando] = useState<string | null>(null);
  async function continuar(it: Item) {
    if (continuando) return;
    setContinuando(key(it));
    try {
      const r = await sfetch("/api/media/ultimo-quadro", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ url: it.url, draft_id: it.draft_id }) });
      const d = await r.json().catch(() => null);
      if (!r.ok || !d?.ok || !d.url) throw new Error(d?.error || "");
      window.location.href = new URL(`/video?modo=rapido&quadro=${encodeURIComponent(d.url)}`, window.location.origin).href;
    } catch (e) {
      toast.err((e as Error).message || "Não foi possível pegar o último quadro deste vídeo.");
      setContinuando(null);
    }
  }

  // ✂️ LIMPAR GRAVAÇÃO: corte bruto pela fala. Tira pausas longas, "hã"/"hum" e a tomada que a
  // pessoa recomeçou. O vídeo limpo entra na Galeria como item novo; o original fica.
  const [limpando, setLimpando] = useState<string | null>(null);
  async function limpar(it: Item) {
    if (limpando) return;
    if (!(await confirmar("Limpar esta gravação?\n\nA IA ouve a fala e tira as pausas longas, os \"hã\" e as tomadas que você recomeçou. O vídeo limpo aparece aqui como um item novo e o original fica intacto. Gasta uma transcrição.", { confirmar: "Limpar" }))) return;
    setLimpando(key(it));
    try {
      const r = await sfetch("/api/acabamento/limpar-gravacao", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ url: it.url, draft_id: it.draft_id }) });
      const d = await r.json().catch(() => null);
      if (!r.ok || !d?.ok) throw new Error(d?.error || d?.message || "");
      const seg = Math.round(Number(d.removido) || 0);
      toast.ok(`Cortando ${seg} s de pausas${d.retomadas ? ` e ${d.retomadas} ${d.retomadas === 1 ? "tomada repetida" : "tomadas repetidas"}` : ""}. O vídeo limpo aparece na Galeria em alguns minutos.`);
    } catch (e) {
      toast.err((e as Error).message || "Não foi possível limpar esta gravação.");
    } finally {
      setLimpando(null);
    }
  }

  async function remove(it: Item) {
    if (!(await confirmar("Excluir esta mídia? Ela vai para a lixeira e pode ser restaurada por 30 dias.", { perigo: true, confirmar: "Excluir" }))) return;
    const k = key(it);
    setDeleting((prev) => new Set(prev).add(k));
    try {
      const r = await sfetch("/api/media/item", {
        method: "DELETE",
        body: JSON.stringify({ draft_id: it.draft_id, id: it.id }),
      });
      if (!r.ok) throw new Error("falha ao excluir");
      // Sucesso: remove o card do estado local (sem recarregar tudo).
      setItems((prev) => prev.filter((x) => key(x) !== k));
      setNaLixeira((n) => (n ?? 0) + 1);
      toast.ok("Foi para a lixeira. Dá para restaurar por 30 dias.");
    } catch {
      toast.err("Não foi possível excluir a mídia. Tente novamente.");
    } finally {
      setDeleting((prev) => {
        const next = new Set(prev);
        next.delete(k);
        return next;
      });
    }
  }

  // Baixa a mídia (imagem/vídeo/áudio). A URL é cross-origin (Scality) — buscamos o blob e
  // disparamos o download com nome de arquivo do próprio path; se o CORS bloquear, abre numa aba.
  async function download(it: Item) {
    try {
      const res = await fetch(it.url);
      if (!res.ok) throw new Error("fetch falhou");
      const blob = await res.blob();
      const obj = URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = obj;
      a.download = it.url.split("/").pop() || `${it.kind}-${it.id}`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(obj);
    } catch {
      window.open(it.url, "_blank");
    }
  }

  // Pós-processamento só faz sentido em IMAGEM ESTÁTICA do nosso storage (imagem/logo). GIF (animado),
  // vídeo e áudio ficam de fora — os modelos de edição processam um quadro só.
  const canEnhance = (it: Item) => isOwnMedia(it.url) && (catOf(it) === "image" || catOf(it) === "logo");

  // reformat — a MESMA arte em outra proporção, via /api/studio/reformat. Não é geração: é
  // reenquadramento (GD no servidor), então NÃO consome crédito e o resultado é idêntico entre
  // formatos — ao contrário de gerar de novo, que sorteia uma imagem diferente a cada vez.
  const FORMATOS: [string, string, string][] = [
    ["feed", "1:1", "Feed do Instagram/Facebook"],
    ["retrato", "4:5", "Retrato — ocupa mais feed"],
    ["story", "9:16", "Story/Reels/TikTok"],
    ["paisagem", "16:9", "YouTube/LinkedIn/X"],
  ];

  async function reformat(it: Item, format: string) {
    if (enhancing) return;
    setEnhancing(`fmt-${format}`);
    setEnhanceMsg("");
    try {
      const r = await sfetch("/api/studio/reformat", {
        method: "POST",
        body: JSON.stringify({ imageUrl: it.url, formats: [format], draftId: it.draft_id }),
      });
      const d = await r.json().catch(() => ({}));
      const v = Array.isArray(d?.variants) ? d.variants[0] : null;
      if (!r.ok || !d.ok || !v?.url) throw new Error(d.error || "Não foi possível adaptar o formato.");
      // Mantém quem criou e o tamanho da variante (o servidor também grava no rascunho).
      const nit: Item = {
        id: v.item?.id ? String(v.item.id) : `fmt-${format}-${v.url}`,
        kind: "image",
        url: v.url,
        style: it.style ?? null,
        model: it.model,
        w: v.w,
        h: v.h,
        scene: null,
        draft_id: it.draft_id,
        keyword: it.keyword,
        date: "",
      };
      setItems((prev) => [nit, ...prev]);
      setViewer(nit);
    } catch (e) {
      setEnhanceMsg(e instanceof Error ? e.message : "Não foi possível adaptar o formato.");
    } finally {
      setEnhancing(null);
    }
  }

  // enhance — PÓS-PROCESSA a imagem aberta no viewer (upscale / remover fundo) via /api/studio/enhance.
  // Síncrono (o processamento leva alguns segundos); ao terminar, o resultado entra na galeria e o
  // viewer passa a mostrá-lo. Cobra créditos no backend (estorna se falhar).
  async function enhance(it: Item, op: "upscale" | "upscale_pro" | "remove_bg" | "relight" | "rosto_mao") {
    if (enhancing) return;
    setEnhancing(op);
    setEnhanceMsg("");
    try {
      const r = await sfetch("/api/studio/enhance", {
        method: "POST",
        // Reiluminar manda a direção da luz junto; as demais operações ignoram esses campos.
        body: JSON.stringify(
          op === "relight"
            ? { draftId: it.draft_id, imageUrl: it.url, op, ...luz }
            : { draftId: it.draft_id, imageUrl: it.url, op },
        ),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d.ok || !d.item) throw new Error(d.error || "Não foi possível processar a imagem.");
      const nit: Item = {
        id: String(d.item.id),
        kind: d.item.kind,
        url: d.item.url,
        style: d.item.style ?? null,
        model: d.item.model ?? it.model,
        w: d.item.w,
        h: d.item.h,
        scene: null,
        draft_id: d.draftId ?? it.draft_id,
        keyword: it.keyword,
        date: "",
      };
      setItems((prev) => [nit, ...prev]); // resultado no topo da galeria
      setViewer(nit); // mostra o resultado no viewer
    } catch (e) {
      setEnhanceMsg(e instanceof Error ? e.message : "Não foi possível processar a imagem.");
    } finally {
      setEnhancing(null);
    }
  }

  // Mídias mortas = URL fora do nosso storage (fal.media expirado, storage antigo).
  // É a mesma marca "indisponível" que o front já mostra em cada card.
  const brokenCount = items.filter((it) => !isOwnMedia(it.url)).length;

  // Itens VISÍVEIS = os que a aba ativa mostra. "Selecionar todos" tem de seguir o filtro: marcar
  // o que está fora da vista seria seleção invisível — e o botão vizinho apaga de verdade.
  // Em "Vídeos prontos" a ordem é a do próprio vídeo (o mais novo primeiro); nas outras abas
  // segue a do rascunho, como sempre foi.
  const filtrados = items.filter((it) => passaNoFiltro(it, kindFilter));
  const visiveis = kindFilter === "prontos" ? maisNovosPrimeiro(filtrados) : filtrados;
  // Remontou o vídeo? O anterior continua na galeria, mas leva o aviso de versão anterior.
  const anteriores = versoesAnteriores(items.filter(ehPronto));
  const todosMarcados = visiveis.length > 0 && visiveis.every((it) => selected.has(key(it)));
  const toggleTodos = () =>
    setSelected((prev) => {
      const next = new Set(prev);
      // Desmarca só os visíveis: o que foi selecionado em outra aba continua selecionado.
      visiveis.forEach((it) => (todosMarcados ? next.delete(key(it)) : next.add(key(it))));
      return next;
    });

  async function cleanBroken() {
    if (brokenCount === 0 || cleaning) return;
    if (!(await confirmar(`Remover ${brokenCount} mídias indisponíveis?`, { perigo: true, confirmar: "Remover" }))) return;
    setCleaning(true);
    try {
      const r = await sfetch("/api/media/clean-broken", { method: "POST" });
      if (!r.ok) throw new Error("falha ao limpar");
      const d = await r.json();
      // Sucesso: tira do estado local os itens mortos (sem recarregar tudo).
      setItems((prev) => prev.filter((x) => isOwnMedia(x.url)));
      toast.ok(`${d.removed ?? brokenCount} mídias removidas.`);
    } catch {
      toast.err("Não foi possível limpar as mídias indisponíveis. Tente novamente.");
    } finally {
      setCleaning(false);
    }
  }

  return (
    <>
      <div style={{ display: "flex", alignItems: "flex-start", justifyContent: "space-between", gap: 16, flexWrap: "wrap" }}>
        <div>
          <h1 className="h1">Galeria</h1>
          <p className="sub">Toda a mídia gerada do seu workspace.</p>
        </div>
        <div style={{ display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap" }}>
          {visiveis.length > 0 && (
            <button
              type="button"
              onClick={toggleTodos}
              className="btn"
              title={todosMarcados ? "Desmarcar as mídias desta aba" : "Selecionar todas as mídias desta aba"}
              style={{ flex: "0 0 auto" }}
            >
              {todosMarcados ? "Desmarcar todos" : `Selecionar todos (${visiveis.length})`}
            </button>
          )}
          {selected.size > 0 && (
            <>
              <button type="button" onClick={removeSelected} disabled={cleaning} title="Excluir todas as mídias selecionadas" className="btn no" style={{ flex: "0 0 auto", display: "inline-flex", alignItems: "center", gap: 8 }}>
                <Trash2 size={15} strokeWidth={1.8} />
                {cleaning ? "Excluindo…" : `Excluir selecionadas (${selected.size})`}
              </button>
              <button type="button" onClick={() => setSelected(new Set())} className="btn" style={{ flex: "0 0 auto" }}>Limpar seleção</button>
            </>
          )}
          <button type="button" onClick={() => setLixeiraAberta((v) => !v)} className={lixeiraAberta ? "btn edit" : "btn"} aria-pressed={lixeiraAberta} style={{ flex: "0 0 auto", display: "inline-flex", alignItems: "center", gap: 8 }}>
            <Trash2 size={15} strokeWidth={1.8} />
            {lixeiraAberta ? "Fechar a lixeira" : `Lixeira${naLixeira ? ` (${naLixeira})` : ""}`}
          </button>
          {brokenCount > 0 && (
            <button
              type="button"
              onClick={cleanBroken}
              disabled={cleaning}
              title="Remover todas as mídias indisponíveis"
              className="btn no"
              style={{ flex: "0 0 auto", display: "inline-flex", alignItems: "center", gap: 8 }}
            >
              <Trash2 size={15} strokeWidth={1.8} />
              {cleaning ? "Limpando…" : `Limpar quebradas (${brokenCount})`}
            </button>
          )}
        </div>
      </div>

      {lixeiraAberta && <LixeiraDaGaleria onMudou={recarregar} onQuantos={setNaLixeira} />}

      {/* Filtro por TIPO de criação — itens diferentes (imagens, vídeos, áudios) separados. */}
      {items.length > 0 && (
        <div style={{ display: "flex", gap: 10, flexWrap: "wrap", marginTop: 16, marginBottom: 22 }}>
          {CATS.map(({ k, lbl }) => {
            const n = items.filter((it) => passaNoFiltro(it, k)).length;
            const on = kindFilter === k;
            return (
              <button key={k || "all"} type="button" onClick={() => setKindFilter(k)} className={on ? "chip on" : "chip"}>
                {lbl} ({n})
              </button>
            );
          })}
        </div>
      )}

      {loading ? (
        <SkeletonCards n={8} mediaH={150} />
      ) : erroCarga ? (
        <div className="err" style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap" }}>
          <span>Não consegui carregar a galeria agora. Suas mídias continuam guardadas.</span>
          <button type="button" className="btn edit sm" onClick={() => { setLoading(true); setTentativa((n) => n + 1); }}>Tentar de novo</button>
        </div>
      ) : items.length === 0 ? (
        <div className="empty">Nenhuma mídia ainda. Gere uma imagem ou um vídeo no menu Criar.</div>
      ) : (
        <div
          style={{
            display: "grid",
            gap: 16,
            gridTemplateColumns: "repeat(auto-fill, minmax(min(220px, 100%), 1fr))",
          }}
        >
          {visiveis.map((it) => {
            const k = key(it);
            const isBroken = broken.has(k);
            const unavailable = !isOwnMedia(it.url); // provavelmente morta
            return (
              <div key={k} className="card">
                <div style={{ position: "relative", aspectRatio: "1 / 1", background: "var(--bg2)", display: "flex", alignItems: "center", justifyContent: "center", overflow: "hidden" }}>
                  {/* checkbox de SELEÇÃO MÚLTIPLA (excluir várias de uma vez) */}
                  <input
                    type="checkbox"
                    checked={selected.has(k)}
                    onChange={() => toggleSelect(it)}
                    onClick={(e) => e.stopPropagation()}
                    title="Selecionar pra exclusão em massa"
                    style={{ position: "absolute", top: 8, left: 8, zIndex: 4, width: 18, height: 18, cursor: "pointer", accentColor: "var(--red)" }}
                  />
                  {anteriores.has(k) && (
                    <span title="Este rascunho tem um vídeo mais novo no mesmo formato. Este é a montagem anterior."
                      style={{ position: "absolute", bottom: 8, left: 8, zIndex: 3, background: "rgba(0,0,0,.72)", color: "#fff", fontSize: ".68rem", padding: "2px 8px", borderRadius: 999 }}>
                      versão anterior
                    </span>
                  )}
                  {unavailable && !isBroken && (
                    <span
                      style={{
                        position: "absolute",
                        top: 8,
                        left: 34,
                        zIndex: 2,
                        background: "rgba(0,0,0,.65)",
                        color: "#ff9b8a",
                        fontSize: ".68rem",
                        fontWeight: 700,
                        letterSpacing: ".04em",
                        textTransform: "uppercase",
                        padding: "3px 7px",
                        borderRadius: 7,
                      }}
                    >
                      indisponível
                    </span>
                  )}
                  {!isBroken && !unavailable && (isImageLike(it) || isVideoLike(it)) && (
                    <button className="sobre-midia"
                      type="button"
                      onClick={() => setViewer(it)}
                      title="Ver maior"
                      aria-label="Ver maior"
                      style={{ position: "absolute", top: 8, right: 8, zIndex: 3 }}
>
                      <Maximize2 size={15} strokeWidth={1.8} />
                    </button>
                  )}
                  {isBroken ? (
                    <Broken />
                  ) : it.kind === "image" ? (
                    <img
                      src={it.url}
                      loading="lazy"
                      alt={it.keyword ?? "mídia"}
                      onError={() => markBroken(it)}
                      onClick={() => setViewer(it)}
                      title="Ver maior"
                      style={{ width: "100%", height: "100%", objectFit: "cover", cursor: "zoom-in" }}
                    />
                  ) : it.kind === "audio" ? (
                    <audio
                      src={it.url}
                      controls
                      preload="metadata"
                      onError={() => markBroken(it)}
                      style={{ width: "90%" }}
                    />
                  ) : isMesh(it.kind) ? (
                    // Malha não tem preview inline no browser (o viewer 3D vive na aba /3d, com o
                    // three.js). Card honesto: diz o que é e leva pro lugar que sabe mostrar —
                    // melhor que um <video> vazio fingindo que a mídia quebrou.
                    <a
                      href="/3d"
                      title="Abrir no visualizador 3D"
                      style={{ display: "flex", flexDirection: "column", alignItems: "center", justifyContent: "center", gap: 6, width: "100%", height: "100%", color: "var(--peach)", textDecoration: "none" }}
                    >
                      <Box size={34} strokeWidth={1.4} />
                      <span style={{ fontSize: ".78rem", color: "var(--muted)" }}>malha 3D (.glb)</span>
                    </a>
                  ) : isVideo(it.kind) ? (
                    <video
                      src={it.url}
                      controls
                      preload="metadata"
                      onError={() => markBroken(it)}
                      style={{ width: "100%", height: "100%", objectFit: "cover" }}
                    />
                  ) : (
                    <span style={{ color: "var(--muted)", fontSize: ".8rem" }}>sem preview</span>
                  )}
                </div>
                <div style={{ padding: "12px 14px 14px", display: "flex", flexDirection: "column", gap: 10, borderTop: "1px solid var(--line)" }}>
                  {/* 1) título + data */}
                  <div style={{ display: "flex", alignItems: "baseline", gap: 8 }}>
                    <span style={{ fontWeight: 600, fontSize: ".9rem", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap", flex: 1, minWidth: 0 }} title={it.keyword || ""}>
                      {it.keyword || "(sem tema)"}
                    </span>
                    {dataCurta(it.date) && <span className="txt" style={{ color: "var(--muted)", fontSize: ".7rem", flex: "none" }}>{dataCurta(it.date)}</span>}
                  </div>
                  <AvisoAcabamento item={it} aoAtualizar={recarregar} />
                  {/* 2) detalhes em etiquetas: tipo/estilo · modelo · tamanho · proporção · peso. Só o
                      que o item tem (mídia antiga não tem ficha técnica — não inventa valor). */}
                  <div style={{ display: "flex", flexWrap: "wrap", gap: 5 }}>
                    <span style={{ ...etiqueta, background: "var(--red)1f", color: "var(--peach)", border: "1px solid var(--red)55", textTransform: "uppercase", letterSpacing: ".04em", fontWeight: 700 }} title={it.style || it.kind || "mídia"}>
                      {it.style || it.kind || "mídia"}
                    </span>
                    {/* Filme montado tem DOIS motores (quadros + clipes): cada um com o seu rótulo.
                        Nos demais itens o motor é um só e segue como sempre foi. */}
                    {it.image_model && <span style={etiqueta} title={`Modelo de imagem (quadros das cenas): ${it.image_model}`}>🖼️ {it.image_model}</span>}
                    {it.model && (it.image_model
                      ? <span style={etiqueta} title={`Modelo de vídeo (clipes das cenas): ${it.model}`}>🎬 {it.model}</span>
                      : <span style={etiqueta} title={`Modelo: ${it.model}`}>{maquinaDoModelo(it.model)} {it.model}</span>)}
                    {!it.model && !it.image_model && it.origin === "upload" && <span style={etiqueta} title="Arquivo enviado por você (não foi gerado aqui)">📤 enviado</span>}
                    {duracao(it.dur) && <span style={etiqueta} title="Duração">{duracao(it.dur)}</span>}
                    {it.w && it.h && <span style={etiqueta} title="Largura × altura em pixels">{it.w}×{it.h}</span>}
                    {proporcao(it.w, it.h) && <span style={etiqueta} title="Proporção">{proporcao(it.w, it.h)}</span>}
                    {peso(it.bytes) && <span style={etiqueta} title="Tamanho do arquivo">{peso(it.bytes)}</span>}
                  </div>
                  {/* 3) ações numa linha própria; excluir separado, à direita */}
                  <div style={{ display: "flex", alignItems: "center", gap: 6, paddingTop: 8, borderTop: "1px dashed var(--line)" }}>
                    <div style={{ display: "flex", alignItems: "center", gap: 6, flex: 1, flexWrap: "wrap" }}>
                      {/* 🩹 Consertar: só IMAGEM nossa e viva — o inpaint pinta sobre o arquivo,
                          então vídeo, áudio, malha e link morto ficam de fora. */}
                      {!isBroken && !unavailable && it.kind === "image" && (
                        <button
                          type="button"
                          onClick={() => setConsertando(it)}
                          title="Consertar um trecho da imagem"
                          aria-label="Consertar um trecho da imagem"
                          className="btn sm"
                        >
                          <Wand2 size={15} strokeWidth={1.8} />
                        </button>
                      )}
                      {/* ✏️ Editar com texto: a ordem de mudança vira uma versão nova (i2i). */}
                      {!isBroken && !unavailable && it.kind === "image" && (
                        <button
                          type="button"
                          onClick={() => setEditando(it)}
                          title="Editar com texto (ex.: tire o poste, troque o fundo)"
                          aria-label="Editar com texto"
                          className="btn sm"
                        >
                          <Pencil size={15} strokeWidth={1.8} />
                        </button>
                      )}
                      {/* ✨ Refinar: acabamento na imagem inteira, no motor local (sem crédito). */}
                      {!isBroken && !unavailable && it.kind === "image" && (
                        <button
                          type="button"
                          onClick={() => setRefinando(it)}
                          title="Refinar a imagem no estúdio local"
                          aria-label="Refinar a imagem no estúdio local"
                          className="btn sm"
                        >
                          <Sparkles size={15} strokeWidth={1.8} />
                        </button>
                      )}
                      {/* 🎞️ Quadro → base: só VÍDEO (o isVideo já tira áudio e malha 3D, que não
                          têm quadro pra congelar). */}
                      {!isBroken && !unavailable && isVideo(it.kind) && (
                        <button
                          type="button"
                          onClick={() => setCongelando(it)}
                          title="Usar um quadro como base de personagem ou cenário"
                          aria-label="Usar um quadro como base de personagem ou cenário"
                          className="btn sm"
                        >
                          <UserSquare2 size={15} strokeWidth={1.8} />
                        </button>
                      )}
                      {!isBroken && !unavailable && isVideo(it.kind) && (
                        <button
                          type="button"
                          onClick={() => continuar(it)}
                          disabled={continuando !== null}
                          title="Continuar a cena: cria um clipe novo a partir do último quadro deste vídeo"
                          aria-label="Continuar a cena a partir do último quadro"
                          className={continuando === key(it) ? "btn sm ocupado" : "btn sm"}
                        >
                          <StepForward size={15} strokeWidth={1.8} />
                        </button>
                      )}
                      {!isBroken && !unavailable && isVideo(it.kind) && (
                        <button
                          type="button"
                          onClick={() => limpar(it)}
                          disabled={limpando !== null}
                          title="Limpar gravação: tira pausas longas, hesitações e tomadas repetidas"
                          aria-label="Limpar gravação"
                          className={limpando === key(it) ? "btn sm ocupado" : "btn sm"}
                        >
                          <Scissors size={15} strokeWidth={1.8} />
                        </button>
                      )}
                      {!isBroken && !unavailable && (
                        <button
                          type="button"
                          onClick={() => download(it)}
                          title="Baixar mídia"
                          aria-label="Baixar mídia"
                          className="btn sm"
                        >
                          <Download size={15} strokeWidth={1.8} />
                        </button>
                      )}
                    </div>
                      <button
                        type="button"
                        onClick={() => remove(it)}
                        disabled={deleting.has(k)}
                        title="Excluir mídia"
                        aria-label="Excluir mídia"
                        className="btn no sm"
                      >
                        <Trash2 size={15} strokeWidth={1.8} />
                      </button>
                  </div>
                </div>
              </div>
            );
          })}
        </div>
      )}
      {viewer && (
        <div onClick={() => setViewer(null)} style={{ position: "fixed", inset: 0, zIndex: 1000, background: "rgba(0,0,0,.92)", display: "flex", flexDirection: "column" }}>
          <div onClick={(e) => e.stopPropagation()} style={{ display: "flex", alignItems: "center", gap: 8, padding: "12px 16px", flexWrap: "wrap" }}>
            <strong style={{ color: "#fff", flex: 1, minWidth: 120, fontSize: ".95rem", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{viewer.keyword || viewer.style || viewer.kind || "mídia"}</strong>
            {enhanceMsg && <span style={{ color: "#ff9b8a", fontSize: ".8rem", flex: "0 0 auto" }}>{enhanceMsg}</span>}
            {canEnhance(viewer) && (
              <>
                <button type="button" className="btn sm" disabled={!!enhancing} onClick={() => enhance(viewer, "upscale")} title="Dobra a resolução recriando poros, fios e texturas (SeedVR2 no GPU pequena, ~4 min)">
                  {enhancing === "upscale" ? "Ampliando… (~4 min)" : `✨ Melhorar${editCosts.upscale === 0 ? " 2× (grátis)" : editCosts.upscale != null ? ` (${editCosts.upscale} créd)` : ""}`}
                </button>
                {"rosto_mao" in editCosts && (
                  <button type="button" className="btn sm" disabled={!!enhancing} onClick={() => enhance(viewer, "rosto_mao")} title="Acha o rosto e as mãos e refaz só essas partes; o resto da imagem fica idêntico (GPU pequena, ~3 min)">
                    {enhancing === "rosto_mao" ? "Corrigindo… (~3 min)" : `🖐️ Rosto e mãos${editCosts.rosto_mao === 0 ? " (grátis)" : editCosts.rosto_mao != null ? ` (${editCosts.rosto_mao} créd)` : ""}`}
                  </button>
                )}
                {/* Só com o motor no catálogo: sem ele a operação devolvia 404 (geral de 2026-12-11). */}
                {"upscale_pro" in editCosts && (
                  <button type="button" className="btn sm" disabled={!!enhancing} onClick={() => enhance(viewer, "upscale_pro")} title="Upscale premium — resultado mais nítido">
                    {enhancing === "upscale_pro" ? "Processando…" : `🔍 Pro${editCosts.upscale_pro != null ? ` (${editCosts.upscale_pro} créd)` : ""}`}
                  </button>
                )}
                <button type="button" className="btn sm" disabled={!!enhancing} onClick={() => enhance(viewer, "remove_bg")} title="Remove o fundo (PNG transparente)">
                  {enhancing === "remove_bg" ? "Processando…" : `✂️ Remover fundo${editCosts.remove_bg != null ? ` (${editCosts.remove_bg} créd)` : ""}`}
                </button>
                {/* REILUMINAR: só exibe se houver modelo ativo de reiluminação */}
                {"relight" in editCosts && (
                  <button type="button" className="btn sm" disabled={!!enhancing} onClick={() => setLuzAberta((v) => !v)} title="Refaz a iluminação da foto mantendo a pessoa/objeto">
                    {enhancing === "relight" ? "Reiluminando…" : `💡 Reiluminar${editCosts.relight != null ? ` (${editCosts.relight} créd)` : ""}`}
                  </button>
                )}
                {/* Adaptar formato: mesma arte, outra proporção. Sem crédito — é reenquadramento,
                    não geração; e por isso as versões ficam idênticas entre si. */}
                <span style={{ display: "inline-flex", alignItems: "center", gap: 4, padding: "3px 8px", borderRadius: 999, border: "1px solid rgba(255,255,255,.22)" }}>
                  <span style={{ color: "rgba(255,255,255,.6)", fontSize: ".72rem" }} title="Reenquadra a MESMA imagem — sem gerar de novo e sem gastar crédito">🖼️ formato</span>
                  {FORMATOS.map(([key, rotulo, ajuda]) => (
                    <button
                      key={key}
                      type="button"
                      className="btn xs"
                      disabled={!!enhancing}
                      onClick={() => reformat(viewer, key)}
                      title={`${ajuda} — sem crédito`}
                    >{enhancing === `fmt-${key}` ? "…" : rotulo}</button>
                  ))}
                </span>
              </>
            )}
            {/* Painel de REILUMINAÇÃO. A grade 3x3 é a posição da luz vista de frente para o
                assunto: a coluna escolhe o lado, a linha escolhe a altura, e as três abas de
                profundidade dizem se a luz vem da frente, do lado ou de trás. É o mesmo
                vocabulário de um set de fotografia — mais direto que expor os códigos "fdl".  */}
            {luzAberta && "relight" in editCosts && viewer.kind === "image" && (
              <div style={{ flexBasis: "100%", marginTop: 10, padding: 12, borderRadius: 10, border: "1px solid rgba(255,255,255,.18)", background: "rgba(255,255,255,.04)", display: "flex", flexWrap: "wrap", gap: 18, alignItems: "flex-start" }}>
                <div>
                  <div style={{ fontSize: ".72rem", color: "rgba(255,255,255,.6)", marginBottom: 6 }}>De onde vem a luz</div>
                  <div style={{ display: "flex", gap: 4, marginBottom: 6 }}>
                    {([["f", "Frente"], ["m", "Lateral"], ["b", "Contraluz"]] as const).map(([p, rotulo]) => (
                      <button
                        key={p}
                        type="button"
                        className="btn xs"
                        onClick={() => setLuz((l) => ({ ...l, light_source: p + l.light_source.slice(1) }))}
                        style={{ opacity: luz.light_source[0] === p ? 1 : 0.5 }}
                      >{rotulo}</button>
                    ))}
                  </div>
                  <div style={{ display: "grid", gridTemplateColumns: "repeat(3, 30px)", gap: 3 }}>
                    {(["u", "m", "d"] as const).map((altura) =>
                      (["l", "m", "r"] as const).map((lado) => {
                        const codigo = luz.light_source[0] + altura + lado;
                        const ativo = luz.light_source === codigo;
                        return (
                          <button className={ativo ? "celula on" : "celula"}
                            key={codigo}
                            type="button"
                            onClick={() => setLuz((l) => ({ ...l, light_source: codigo }))}
                            title={`${altura === "u" ? "alta" : altura === "d" ? "baixa" : "na altura do rosto"}, ${lado === "l" ? "pela esquerda" : lado === "r" ? "pela direita" : "central"}`}
>{ativo ? "☀" : ""}</button>
                        );
                      }),
                    )}
                  </div>
                </div>
                <div>
                  <div style={{ fontSize: ".72rem", color: "rgba(255,255,255,.6)", marginBottom: 6 }}>Tipo de luz</div>
                  {([["soft", "Suave"], ["sharp", "Definida"], ["hard", "Dura"]] as const).map(([q, rotulo]) => (
                    <button
                      key={q}
                      type="button"
                      className="btn xs"
                      onClick={() => setLuz((l) => ({ ...l, light_quality: q }))}
                      style={{ marginRight: 4, opacity: luz.light_quality === q ? 1 : 0.5 }}
                    >{rotulo}</button>
                  ))}
                  <div style={{ fontSize: ".72rem", color: "rgba(255,255,255,.6)", margin: "10px 0 6px" }}>Temperatura</div>
                  {([["warm", "Quente"], ["neutral", "Neutra"], ["cool", "Fria"]] as const).map(([c, rotulo]) => (
                    <button
                      key={c}
                      type="button"
                      className="btn xs"
                      onClick={() => setLuz((l) => ({ ...l, color: c }))}
                      style={{ marginRight: 4, opacity: luz.color === c ? 1 : 0.5 }}
                    >{rotulo}</button>
                  ))}
                </div>
                <div style={{ minWidth: 150 }}>
                  <div style={{ fontSize: ".72rem", color: "rgba(255,255,255,.6)", marginBottom: 6 }}>Intensidade: {luz.brightness}</div>
                  <input
                    type="range" min={0} max={100} step={5} value={luz.brightness}
                    onChange={(e) => setLuz((l) => ({ ...l, brightness: Number(e.target.value) }))}
                    style={{ width: "100%" }}
                  />
                  <button
                    type="button"
                    className="btn ok sm"
                    disabled={!!enhancing}
                    onClick={() => enhance(viewer, "relight")}
                    style={{ marginTop: 10 }}
                  >{enhancing === "relight" ? "Reiluminando…" : "💡 Aplicar"}</button>
                </div>
              </div>
            )}
            {/* PUBLICAR a partir da galeria: ativa o rascunho DESTA mídia e abre a aba Aprovar
                (o fluxo de publicação opera por rascunho). Peças intermediárias de cena ficam fora. */}
            {viewer.scene == null && (
              <button type="button" className="btn ok sm" onClick={() => { localStorage.setItem("reachyn_draft", String(viewer.draft_id)); window.location.href = new URL("/aprovar", window.location.origin).href; }} title="Carrega o rascunho desta mídia na aba Aprovar para escolher redes, texto e publicar">
                📣 Publicar
              </button>
            )}
            <button type="button" className="btn sm" onClick={() => download(viewer)}><Download size={15} strokeWidth={1.8} /> Baixar</button>
            <a className="btn sm" href={viewer.url} target="_blank" rel="noreferrer">↗ Abrir</a>
            <button type="button" className="btn no sm" onClick={() => setViewer(null)}><X size={15} strokeWidth={1.8} /> Fechar</button>
          </div>
          <div onClick={() => setViewer(null)} style={{ flex: 1, display: "flex", alignItems: "center", justifyContent: "center", padding: "0 16px 16px", overflow: "auto" }}>
            {isVideoLike(viewer) ? (
              <video src={viewer.url} controls autoPlay onClick={(e) => e.stopPropagation()} style={{ maxWidth: "100%", maxHeight: "100%", borderRadius: 8 }} />
            ) : (
              <img src={viewer.url} alt={viewer.keyword ?? "mídia"} onClick={(e) => e.stopPropagation()} style={{ maxWidth: "100%", maxHeight: "100%", objectFit: "contain", borderRadius: 8 }} />
            )}
          </div>
        </div>
      )}

      {/* 🩹 Conserto pontual (inpaint). O job é assíncrono: a imagem corrigida entra como mídia
          NOVA no mesmo rascunho, então avisamos e recarregamos a lista — a original fica. */}
      {consertando && (
        <InpaintModal
          url={consertando.url}
          draftId={consertando.draft_id}
          onClose={() => setConsertando(null)}
          onQueued={() => {
            toast.ok("Conserto na fila — a imagem corrigida aparece aqui em ~2 minutos.");
            recarregar();
          }}
        />
      )}

      {/* ✨ Refino local: assíncrono como o inpaint — entra como mídia NOVA, a original fica. */}
      {refinando && (
        <RefinarModal
          url={refinando.url}
          draftId={refinando.draft_id}
          onClose={() => setRefinando(null)}
          onQueued={() => {
            toast.ok("Refino na fila — a versão polida aparece aqui em ~2 minutos.");
            recarregar();
          }}
        />
      )}

      {/* ✏️ Editar com texto: síncrono (i2i), a versão nova entra no mesmo rascunho da original. */}
      {editando && (
        <EditarComTextoModal
          url={editando.url}
          draftId={editando.draft_id}
          onClose={() => setEditando(null)}
          onDone={() => {
            toast.ok("Imagem editada — a versão nova está na galeria.");
            recarregar();
          }}
        />
      )}

      {/* 🎞️ Quadro → base: SÍNCRONO (só congela e grava na ficha), então a mensagem já é o fato. */}
      {congelando && (
        <QuadroParaBaseModal
          url={congelando.url}
          onClose={() => setCongelando(null)}
          onDone={(m) => toast.ok(m)}
        />
      )}
    </>
  );
}
