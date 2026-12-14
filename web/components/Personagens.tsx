"use client";

import { gruposDeModelo } from "@/lib/gruposModelo";
import { useRedeDeProtecao } from "@/lib/hooks/useRedeDeProtecao";
import { Selecao } from "@/components/Selecao";
import { nomeModelo } from "@/lib/motor";
import { useMaquina } from "@/lib/maquina";
import type { IconDefinition } from "@fortawesome/fontawesome-svg-core";
import { faChild, faChildDress, faCloud, faCube, faIdCard, faLaptop, faMars, faMicrochip, faPalette, faPaw, faPerson, faPersonDress, faShapes, faVenus, faWandMagicSparkles } from "@fortawesome/free-solid-svg-icons";
import { sfetch } from "@/lib/api";
import { fichaMudou, respostaPerdida } from "@/lib/fichaExtraida";
import { TextModelSelect } from "@/components/TextModelSelect";
import { PromptPicker } from "@/components/PromptPicker";
import { FichaPersonagem } from "@/components/FichaPersonagem";
import { HistoricoDeVersoes } from "@/components/HistoricoDeVersoes";
import { useDialogo } from "@/components/ui/Dialogo";
import { useJobs } from "@/lib/jobs";
import { useEffect, useRef, useState } from "react";
import { INP } from "@/components/ui/Etapas";

// Biblioteca de PERSONAGENS reutilizáveis. Cada personagem é uma BASE: descrição + estilo →
// imagem-base (retrato frontal, âncora i2i) → MODEL SHEET híbrido (turnaround + bíblia: lock
// canônico + paleta/traços/acessórios/expressões). Reutilizável em Histórias e Mídia.

type Swatch = { hex: string; label: string };
// O bible carrega DOIS conjuntos: a bíblia VISUAL do model sheet (palette/traits/accessories/
// expressões) e a FICHA metodológica (desejo/conflito/arco… — editada em FichaPersonagem). A
// index signature deixa os dois coexistirem no mesmo JSON.
type Bible = { palette?: Swatch[]; traits?: string[]; accessories?: string[]; expressions?: string[]; [k: string]: unknown };
type Sheet = { kind: string; url: string; id?: string; label?: string }; // v3: angles|head|poses|palette + outfit (figurino, id/label próprios)
type Character = {
  id: number;
  name: string;
  description: string;
  style: string;
  image_model?: string | null; // modelo de imagem SALVO do personagem (regenerar reusa)
  text_model?: string | null;  // modelo de texto SALVO (bíblia do model sheet)
  base_url?: string | null;
  sheet_url?: string | null;
  sheets?: Sheet[] | null; // pranchas do model sheet v3 (angles + head + poses + palette) + figurinos (outfit)
  lock?: string | null;
  // MALHA (GLB): é dela que sai a âncora no ângulo exato de cada plano da decupagem.
  mesh_url?: string | null;
  // Estado da geração ASSÍNCRONA da malha: "gerando" | "erro" | "aviso" | null. A malha leva ~5min
  // de GPU — segurar isso numa requisição HTTP dava HTTP 499 (o navegador fechava a conexão antes
  // do fim). Agora o POST só enfileira e este campo, lido por polling, é quem diz que terminou.
  mesh_status?: string | null;
  // O motivo por trás do status: ressalva do juiz ('aviso') ou causa da falha ('erro').
  mesh_msg?: string | null;
  bible?: Bible | null;
  archetype?: string | null; // F1: papel/arquétipo (heroi|mentor|…)
  logline?: string | null;   // F1: "quem quer o quê, contra o quê"
  status?: string; // ''=pronto | base|sheet|edit = gerando
  updated_at?: string;
};

// Prompts RECONSTRUÍDOS (não persistidos) da base + de cada shot do model sheet — pra copiar e
// usar numa ferramenta externa sem API quando o Reachyn não consegue gerar (ex: agregador sem
// saldo). GET /api/characters/{id}/prompts — determinístico, sem custo.
type CharPromptShot = { label: string; prompt: string };
type CharPromptPanel = { kind: string; title: string; subtitle: string; shots: CharPromptShot[] };
type CharPrompts = { base: string | null; lock: string | null; style: string; sheets: CharPromptPanel[] };

// Kinds que dá pra subir manualmente como prancha do model sheet (o bundle canônico + os 2 opt-in).
const UPLOAD_KINDS: [string, string][] = [
  ["angles", "🧭 Turnaround (ângulos)"], ["head", "😀 Cabeça & expressões"], ["poses", "🤸 Poses"],
  ["accessories", "👗 Acessórios & vestimenta"], ["palette", "🎨 Paleta de cores"],
  ["shots", "🎬 Planos de câmera"], ["lighting", "💡 Testes de iluminação"],
];

// Rótulo amigável de cada prancha do model sheet (v3 + legado v2). PANEL_ORDER = ordem canônica na
// galeria; kinds que o backend regenera/remove são os 4 do v3 (angles|head|poses|palette).
const SHEET_LABELS: Record<string, string> = {
  angles: "🧭 Turnaround (ângulos)",
  head: "😀 Cabeça & expressões",
  poses: "🤸 Poses",
  accessories: "👗 Acessórios & vestimenta",
  palette: "🎨 Paleta de cores",
  shots: "🎬 Planos de câmera",
  lighting: "💡 Testes de iluminação",
  outfit: "👕 Figurino",
  // legado v2 (personagens gerados antes):
  turnaround: "🔄 Turnaround (8 vistas)",
  expressions: "😀 Expressões & cabeça",
};
// Ícone e rótulo do MOLDE. Os títulos vêm da aba Prompts com emoji na frente ("🧍 Molde: Homem");
// na lista aparece só o nome, com um ícone Font Awesome por categoria.
const rotuloMolde = (titulo: string) => titulo.replace(/^.*Molde:\s*/, "");
function iconeMolde(titulo: string): IconDefinition {
  const t = rotuloMolde(titulo).toLowerCase();
  if (t.includes("animal")) return t.includes("macho") ? faMars : t.includes("fêmea") || t.includes("femea") ? faVenus : faPaw;
  if (t.includes("mulher")) return faPersonDress;
  if (t.includes("homem")) return faPerson;
  if (t.includes("menina")) return faChildDress;
  if (t.includes("menino")) return faChild;
  if (t.includes("objeto")) return faCube;
  return faShapes;
}
const ICONE_GRUPO: Record<string, IconDefinition> = {
  "Assinatura": faIdCard, "API (crédito avulso)": faCloud, "Local · GPU pequena": faMicrochip, "Local · máquina local": faLaptop, "Local · servidor remoto": faCloud, "GPU grande": faCloud,
};

// Seletor "Modelo da base" organizado por ONDE o modelo roda: agrupamento em lib/gruposModelo.ts,
// hoje usado por todos os seletores de imagem e vídeo.
type ModeloImg = { slug: string; display_name: string; cost_credits: number | null; real_name?: string; own_account?: boolean; origem?: string; maquina?: string };
const gruposDeModeloImg = (list: ModeloImg[]) => gruposDeModelo(list, nomeModelo);

const PANEL_ORDER = ["angles", "head", "poses", "accessories", "palette", "shots", "lighting", "turnaround", "expressions", "outfit"];
// Todos os kinds (menos figurino manual) são regeneráveis — os LEGADO regeneram como o grupo novo
// equivalente (backend mapeia turnaround→angles, expressions→head e substitui a folha antiga).
const REGENERABLE = new Set(["angles", "head", "poses", "accessories", "palette", "shots", "lighting", "turnaround", "expressions"]);
const sheetLabel = (k: string) => SHEET_LABELS[k] ?? "📋 Prancha";

// Técnica da imagem — MESMO catálogo da Mídia (lib/imageStyles, espelho do engine). Antes esta
// tela tinha uma cópia com 11 das 19 opções: um personagem não podia nascer em épico, macro,
// livro infantil, arquitetura, editorial nem claymation, que a Mídia já oferecia. E ainda listava
// `vintage`, que é look de COR e migrou pro seletor 🎨 Cor.
import { IMAGE_STYLES as STYLES, imageStyleLabel as styleLabel } from "@/lib/imageStyles";
import { emOrdem } from "@/lib/ordem";
import { emSeguida } from "@/lib/navegador";
import { useSaudeMalha } from "@/lib/hooks/useSaudeMalha";
import { MALHA_DESLIGADA, MALHA_INDISPONIVEL } from "@/lib/saudeMalha";

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

export function Personagens() {
  const jobs = useJobs();
  const { perguntar, dialogo } = useDialogo();
  const [items, setItems] = useState<Character[]>([]);
  const [loading, setLoading] = useState(true);
  const [q, setQ] = useState("");
  const [msg, setMsg] = useState<string | null>(null);
  const [open, setOpen] = useState(false);
  const [editId, setEditId] = useState<number | null>(null); // null = criando
  const [name, setName] = useState("");
  const [description, setDescription] = useState("");
  const [style, setStyle] = useState("realista");
  const [busy, setBusy] = useState(false);
  useRedeDeProtecao((m) => { setBusy(false); setMsg("❌ " + m); });
  const [selId, setSelId] = useState<number | null>(null); // card expandido (detalhe)
  const [editBaseText, setEditBaseText] = useState<Record<number, string>>({}); // instrução i2i por personagem
  const [panelEdit, setPanelEdit] = useState<string | null>(null); // `${id}:${kind}` da prancha com editor de ajuste aberto
  const [panelTweak, setPanelTweak] = useState<Record<string, string>>({}); // ajuste livre por prancha
  const [outfitText, setOutfitText] = useState<Record<number, string>>({}); // descrição da roupa (figurino manual) por personagem
  const [outfitReplaceId, setOutfitReplaceId] = useState<Record<number, string>>({}); // id do figurino em edição (regera no lugar)
  const [viewer, setViewer] = useState<{ url: string; title: string } | null>(null); // visualizador em tela cheia
  const [promptPickerOpen, setPromptPickerOpen] = useState(false); // modal "carregar da aba Prompts" → descrição
  // MOLDES (personas "Molde: …" da aba Prompts): homem, mulher, menino, menina, objeto. Cada
  // categoria erra de um jeito — criança sai como adulto em miniatura, objeto sai em escala de
  // vitrine — então o texto que guia a descrição é por categoria. Aqui eles engordam uma IDEIA
  // curta até virar a descrição densa; na extração, é a foto que passa pelo mesmo molde.
  const [moldes, setMoldes] = useState<{ id: number; title: string }[]>([]);
  const [molde, setMolde] = useState("");
  const [moldeBusy, setMoldeBusy] = useState(false);
  // Molde escolhido PARA A EXTRAÇÃO, por personagem. Vazio = automático (o detector decide pelo que
  // a vision viu). Existe porque a detecção acerta o caso claro e erra o ambíguo — e aí o dono da
  // foto sabe o que é melhor que qualquer heurística.
  const [moldeExtrair, setMoldeExtrair] = useState<Record<number, string>>({});
  const [charPromptsOpen, setCharPromptsOpen] = useState<Record<number, boolean>>({}); // seção "📝 Prompts" aberta por personagem
  const [charPromptsData, setCharPromptsData] = useState<Record<number, CharPrompts>>({}); // cache — só busca 1x por personagem
  const [charPromptsLoading, setCharPromptsLoading] = useState<Record<number, boolean>>({});
  const [uploadKind, setUploadKind] = useState<Record<number, string>>({}); // kind selecionado no "adicionar prancha externa" por personagem
  // Modelo de imagem da BASE (text-to-image). Cada modelo tem qualidade e custo diferentes (Fase 2).
  const [imageModels, setImageModels] = useState<{ slug: string; display_name: string; cost_credits: number | null; real_name?: string; own_account?: boolean }[]>([]);
  const [imageModel, setImageModel] = useState("");
  const [textModel, setTextModel] = useState(""); // seletor de modelo da bíblia (texto)
  // 🧊 Gerar malha DIRETO daqui (a malha é do personagem — a aba 3D é o acervo/viewer).
  // Só aparece com o gerador instalado no Estúdio (mesma luz da aba 3D).
  const { gerador: temGeradorMalha, indisponivel: malhaIndisponivel, desligado: malhaDesligada } = useSaudeMalha();
  const { ligadasChave } = useMaquina();
  const [gerandoMalhaId, setGerandoMalhaId] = useState<number | null>(null);
  useEffect(() => {
    sfetch("/api/gen-models?kind=image").then((r) => r.json()).then((j) => {
      const list = (Array.isArray(j) ? j : j?.data ?? []).filter((m: { subtype?: string }) => m.subtype === "text_to_image");
      setImageModels(list);
      // Padrão = o mesmo motor que ancora as pranchas (img-google-nano2), depois o da assinatura
      // e por fim o 1º da lista. A base é a âncora de
      // identidade do personagem inteiro, então o padrão é o motor que as pranchas vão seguir.
      // (Antes procurava "img-ultra", que saiu do catálogo, e o padrão caía no 1º da lista.)
      const best = ["img-google-nb3", "img-google-nano2", "img-agy"].map((sl) => list.find((m: { slug: string }) => m.slug === sl)).find(Boolean) ?? list[0];
      if (best) setImageModel((cur) => cur || best.slug);
    }).catch(() => {});
  }, [ligadasChave]); // máquina do estúdio ligou/desligou → a lista muda
  const editorRef = useRef<HTMLDivElement | null>(null);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  // Fecha o visualizador em tela cheia com Esc.
  useEffect(() => {
    if (!viewer) return;
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") setViewer(null); };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [viewer]);

  // Os moldes vêm da aba Prompts (não de lista fixa no código): renomear, ajustar ou criar um novo
  // molde é edição de texto lá, sem deploy — mesmo trato das personas do fluxo de filme.
  useEffect(() => {
    sfetch("/api/prompts").then((r) => r.json()).then((j) => {
      const list: { id: number; title: string }[] = (Array.isArray(j) ? j : j?.data ?? []);
      setMoldes(list.filter((p) => (p.title || "").includes("Molde:")));
    }).catch(() => {});
  }, []);

  // `upsert` e `poll` ficam ANTES de todo mundo que os chama (load, gerar, salvar…). Estavam
  // declarados no meio do arquivo e só funcionavam por hoisting — o que o lint reprova, porque
  // uma referência capturada antes da declaração não acompanha o valor se ele mudar.
  function upsert(c: Character) {
    setItems((prev) => (prev.some((x) => x.id === c.id) ? prev.map((x) => (x.id === c.id ? { ...x, ...c } : x)) : [c, ...prev]));
  }

  // Polling da geração assíncrona (job): lê /api/characters/{id} até status sair de '' (até ~30 min no model sheet completo).
  // O model sheet são 7 pranchas (~52 quadros, 20 a 30 min) feitas em série por um job que passa
  // o bastão para uma continuação; a janela de 35 min cobre o pior caso. Se estourar, o load()
  // retoma o polling na próxima abertura.
  async function poll(id: number): Promise<Character | null> {
    for (let n = 0; n < 525 && alive.current; n++) {
      await sleep(4000);
      try {
        const r = await sfetch(`/api/characters/${id}`);
        if (!r.ok) continue;
        const c = (await r.json()) as Character;
        upsert(c);
        if (!c.status) return c;
      } catch { /* tenta de novo */ }
    }
    return null;
  }

  // Baixa a imagem (blob → download; fallback abre em nova aba). Mesmo padrão do Story.tsx (mesmo S3).
  async function baixar(url: string, name: string) {
    try {
      const res = await fetch(url);
      if (!res.ok) throw new Error("fetch falhou");
      const obj = URL.createObjectURL(await res.blob());
      const a = document.createElement("a");
      a.href = obj; a.download = name;
      document.body.appendChild(a); a.click(); a.remove();
      URL.revokeObjectURL(obj);
    } catch { window.open(url, "_blank"); }
  }

  // Copia a imagem pro clipboard (converte pra PNG via canvas se preciso); fallback = copia o link.
  async function copiarImagem(url: string) {
    try {
      const blob = await (await fetch(url)).blob();
      let png = blob;
      if (blob.type !== "image/png") {
        const bmp = await createImageBitmap(blob);
        const c = document.createElement("canvas");
        c.width = bmp.width; c.height = bmp.height;
        c.getContext("2d")!.drawImage(bmp, 0, 0);
        png = await new Promise<Blob>((resolve) => c.toBlob((b) => resolve(b!), "image/png"));
      }
      await navigator.clipboard.write([new ClipboardItem({ "image/png": png })]);
      setMsg("📋 Imagem copiada!");
    } catch {
      try { await navigator.clipboard.writeText(url); setMsg("🔗 Link da imagem copiado."); }
      catch { setMsg("❌ não foi possível copiar a imagem."); }
    }
  }

  // Copia TEXTO (prompt/lock) — distinto de copiarImagem (que copia a imagem em si).
  async function copiarTexto(text: string) {
    try { await navigator.clipboard.writeText(text); setMsg("📝 Prompt copiado!"); }
    catch { setMsg("❌ não foi possível copiar o texto."); }
  }

  // Abre/fecha a seção de prompts; busca UMA VEZ (cache em charPromptsData) — evita recomputar o
  // model sheet inteiro a cada toggle (a rota reconstrói os prompts on-demand, não é grátis).
  async function togglePrompts(c: Character) {
    const abrir = !charPromptsOpen[c.id];
    setCharPromptsOpen((p) => ({ ...p, [c.id]: abrir }));
    if (abrir && !charPromptsData[c.id]) {
      setCharPromptsLoading((p) => ({ ...p, [c.id]: true }));
      try {
        const r = await sfetch(`/api/characters/${c.id}/prompts`);
        const d = await r.json();
        if (r.ok) setCharPromptsData((p) => ({ ...p, [c.id]: d as CharPrompts }));
        else setMsg("❌ não foi possível carregar os prompts.");
      } catch { setMsg("❌ não foi possível carregar os prompts."); }
      setCharPromptsLoading((p) => ({ ...p, [c.id]: false }));
    }
  }

  // Round-trip inverso: sobe uma imagem gerada FORA do Reachyn (ferramenta sem API) como base ou
  // como prancha do model sheet. Sem IA, sem cota — só troca a URL no personagem.
  // A malha entra PRONTA, de onde o usuário quiser (3D Gen Studio, Tripo, Blender): gerar malha
  // exige GPU local ou API 3D paga. O que fazemos com ela é o que importa — renderizar o ângulo
  // que a decupagem pediu e usar como âncora daquele plano.
  async function uploadMalha(c: Character, file: File) {
    setMsg("📤 Enviando a malha…");
    try {
      const fd = new FormData();
      fd.append("tipo", "character"); fd.append("id", String(c.id)); fd.append("file", file);
      const r = await sfetch("/api/mesh-upload", { method: "POST", body: fd });
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || "não foi possível subir a malha")); return; }
      upsert(d.asset as Character);
      setMsg("✅ Malha no personagem. Agora cada plano da decupagem pode gerar a âncora do ângulo dele.");
    } catch { setMsg("❌ não foi possível subir agora."); }
  }

  // 🔁 POLLING da malha — irmão do poll() da imagem, mas olhando `mesh_status` (que é estado
  // INDEPENDENTE do `status`: dá pra ter malha na fila sem geração de imagem em curso).
  // Existe porque a geração é assíncrona: 150 × 4s = 10 min de teto, folga larga sobre os ~5 min
  // do pior caso medido. Se estourar, o servidor destrava o asset sozinho (auto-heal de 30 min).
  async function pollMalha(id: number): Promise<{ fim: string | null | "timeout"; msg: string }> {
    for (let n = 0; n < 150 && alive.current; n++) {
      await sleep(4000);
      try {
        const r = await sfetch(`/api/characters/${id}`);
        if (!r.ok) continue;
        const c = (await r.json()) as Character;
        upsert(c);
        // O MOTIVO volta junto com o status: é ele que diz o que fazer. Sem isso a tela só
        // sabia dizer "falhou", e o usuário reclicava contra um problema que estava no dado.
        if (c.mesh_status !== "gerando") return { fim: c.mesh_status ?? null, msg: (c.mesh_msg ?? "").trim() };
      } catch { /* tenta de novo */ }
    }
    return { fim: "timeout", msg: "" };
  }

  // 🧊 GERAR a malha no Estúdio a partir daqui: o engine faz a ficha de malha (estilo
  // Pixar, julgada pela visão), a malha (Hunyuan3D), a limpeza no Blender e o juiz final —
  // se o juiz tiver ressalva, ela chega como mesh_status "aviso". 1 malha por clique.
  //
  // ASSÍNCRONO desde 2026-08-02: antes o clique esperava a resposta HTTP da geração inteira e
  // NUNCA chegava — o navegador desistia no meio (HTTP 499 no servidor) enquanto a GPU seguia
  // trabalhando. Agora o POST só enfileira e quem descobre o fim é o polling.
  async function gerarMalha(c: Character) {
    if (!c.base_url) { setMsg("🖼️ Gere ou suba a imagem-base antes — a malha nasce dela."); return; }
    setGerandoMalhaId(c.id);
    setMsg("🧊 Gerando a malha no Estúdio… (ficha → malha → limpeza; leva alguns minutos)");
    try {
      const r = await sfetch("/api/mesh-generate", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ tipo: "character", id: c.id, imageUrl: c.base_url }),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || "a geração de malha falhou")); return; }
      upsert(d.asset as Character);

      const { fim, msg: motivo } = await pollMalha(c.id);
      if (fim === "erro") setMsg("❌ " + (motivo || "a geração de malha falhou no Estúdio — tente de novo ou suba um .glb."));
      else if (fim === "aviso") setMsg("⚠️ Malha pronta, mas com ressalva do controle de qualidade" + (motivo ? `: ${motivo}` : " — confira na aba 3D."));
      else if (fim === "timeout") setMsg("⏳ A malha ainda está na fila — recarregue em alguns minutos.");
      else setMsg("✅ Malha pronta — inspecione na aba 3D ou gere âncoras de ângulo na decupagem.");
    } catch { setMsg("❌ não foi possível gerar a malha agora."); } finally { setGerandoMalhaId(null); }
  }

  async function uploadBase(c: Character, file: File) {
    if (c.status) { setMsg("⏳ Já existe uma geração em andamento para este personagem."); return; }
    setMsg("📤 Enviando imagem-base…");
    try {
      const fd = new FormData(); fd.append("file", file);
      const r = await sfetch(`/api/characters/${c.id}/base-upload`, { method: "POST", body: fd });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || "não foi possível subir a imagem")); return; }
      upsert(d.character as Character);
      setMsg("✅ Base atualizada com a imagem enviada.");
    } catch { setMsg("❌ não foi possível subir agora."); }
  }
  async function uploadPanel(c: Character, kind: string, files: FileList | File[]) {
    if (c.status) { setMsg("⏳ Já existe uma geração em andamento para este personagem."); return; }
    const list = Array.from(files).filter(Boolean);
    if (list.length === 0) return;
    const multi = list.length >= 2;
    setMsg(multi
      ? `📤 Enviando ${list.length} vistas e montando a prancha…`
      : "📤 Enviando prancha…");
    try {
      const fd = new FormData();
      fd.append("kind", kind);
      if (multi) {
        list.forEach((f) => fd.append("files[]", f));
      } else {
        fd.append("file", list[0]);
      }
      const r = await sfetch(`/api/characters/${c.id}/panel-upload`, { method: "POST", body: fd });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || "não foi possível subir a prancha")); return; }
      upsert(d.character as Character);
      setMsg(multi
        ? `✅ Prancha montada com ${list.length} vistas.`
        : "✅ Prancha atualizada com a imagem enviada.");
    } catch { setMsg("❌ não foi possível subir agora."); }
  }

  async function load() {
    setLoading(true);
    try {
      const r = await sfetch("/api/characters");
      const d = await r.json();
      const list: Character[] = Array.isArray(d) ? d : [];
      setItems(list);
      // Retoma o polling de qualquer personagem que ficou gerando (sessão anterior).
      list.filter((c) => c.status).forEach((c) => poll(c.id));
      // Idem para a MALHA: a fila 3D continua rodando no servidor mesmo com a página fechada,
      // então ao voltar a tela reencontra a geração em vez de mostrar o botão como se nada houvesse.
      list.filter((c) => c.mesh_status === "gerando").forEach((c) => {
        setGerandoMalhaId(c.id);
        void pollMalha(c.id).finally(() => setGerandoMalhaId((id) => (id === c.id ? null : id)));
      });
    } catch { setItems([]); }
    setLoading(false);
  }
  useEffect(() => { void emSeguida(load); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  function novo() {
    setEditId(null); setName(""); setDescription(""); setStyle("realista"); setOpen(true); setMsg(null);
    setTimeout(() => editorRef.current?.scrollIntoView({ behavior: "smooth", block: "center" }), 50);
  }
  function editarCampos(c: Character) {
    // Personagem extraído de imagem tem description = o CHARACTER LOCK inteiro — não jogar isso no
    // campo de descrição (era o que "repetia o lock" no editar). A identidade fica travada à parte.
    const desc = (c.description || "").startsWith("MANDATORY CHARACTER LOCK") ? "" : (c.description || "");
    setEditId(c.id); setName(c.name); setDescription(desc); setStyle(c.style || "realista"); if (c.image_model) setImageModel(c.image_model); if (c.text_model) setTextModel(c.text_model); setOpen(true); setMsg(null);
    setTimeout(() => editorRef.current?.scrollIntoView({ behavior: "smooth", block: "center" }), 50);
  }
  function fechar() { setOpen(false); setEditId(null); setName(""); setDescription(""); setStyle("realista"); }

  async function salvar() {
    // Descrição é obrigatória só na CRIAÇÃO (é a base da geração). Ao EDITAR um personagem que já
    // existe — ex.: criado por "Extrair de imagem", que não gera descrição textual — não bloquear a
    // edição de nome/estilo/modelo por falta de descrição (era o que travava mudar estilo/qualidade).
    if (!editId && !description.trim()) { setMsg("❌ Descreva o personagem (traços, cores, roupa…)."); return; }
    setBusy(true); setMsg(null);
    try {
      const body = JSON.stringify({ name: name.trim(), description: description.trim(), style, image_model: imageModel || undefined, text_model: textModel || undefined });
      const r = editId
        ? await sfetch(`/api/characters/${editId}`, { method: "PATCH", body })
        : await sfetch("/api/characters", { method: "POST", body });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || d?.message || "não foi possível salvar")); setBusy(false); return; }
      upsert(d.character as Character);
      setSelId((d.character as Character).id);
      setMsg(editId ? "✅ Personagem atualizado." : "✅ Personagem criado. Agora gere a imagem-base.");
      fechar();
    } catch { setMsg("❌ não foi possível salvar agora."); }
    setBusy(false);
  }

  async function excluir(c: Character) {
    if (!(await perguntar({
      titulo: `Excluir "${c.name}"?`,
      mensagem: "As imagens já usadas em histórias e filmes não são apagadas.\nO personagem sai da biblioteca e deixa de ficar disponível para novas gerações.",
      confirmar: "Excluir personagem",
      perigo: true,
    }))) return;
    setItems((prev) => prev.filter((x) => x.id !== c.id));
    if (selId === c.id) setSelId(null);
    await sfetch(`/api/characters/${c.id}`, { method: "DELETE" }).catch(() => {});
  }

  // Dispara uma geração assíncrona (base/sheet/edit-base) + faz polling até concluir.
  async function gerar(c: Character, path: string, body: Record<string, unknown>, okMsg: string): Promise<Character | null> {
    if (c.status) { setMsg("⏳ Já existe uma geração em andamento para este personagem."); return null; }
    setMsg(null);
    const beforeBase = c.base_url || ""; // p/ detectar se a base REALMENTE mudou (regerar não zera a antiga)
    // Feedback IMEDIATO: o card mostra "Gerando…" já no clique. O POST do sheet gera a bíblia de forma
    // síncrona (~40s) antes de responder; sem isto a UI ficava muda e parecia que "não fazia nada".
    upsert({ ...c, status: path });
    try {
      const r = await sfetch(`/api/characters/${c.id}/${path}`, { method: "POST", body: JSON.stringify(body) });
      const d = await r.json();
      if (!r.ok || !d?.ok) { upsert({ ...c, status: "" }); setMsg("❌ " + (d?.error || d?.message || "não foi possível gerar")); return null; }
      upsert(d.character as Character); // status confirmado pelo servidor
      // Central de Tarefas: o acompanhamento segue mesmo se o usuário sair da página (S1).
      jobs.registerJob({ type: "character", charId: c.id, href: "/biblioteca?sec=personagens", label: `🧍 ${c.name} — ${path === "sheet" ? "model sheet" : "imagem-base"}` });
      const done = await poll(c.id);
      // Sucesso REAL = artefato produzido, não só o status esvaziado (um job que falha também limpa o
      // status). Base: base_url novo (diferente do anterior). Model sheet: pelo menos 1 prancha gerada.
      const ok = !!done && !done.status && (
        path === "sheet"
          ? Array.isArray(done.sheets) && done.sheets.length > 0
          : !!done.base_url && done.base_url !== beforeBase
      );
      setMsg(ok ? okMsg : "❌ A geração não concluiu — o servidor não retornou a imagem. Tente de novo (a cota foi estornada).");
      return ok ? done : null;
    } catch { upsert({ ...c, status: "" }); setMsg("❌ não foi possível gerar agora."); return null; }
  }

  // Troca o modelo SALVO direto no card (2026-12-09, pedido do dono: com o personagem já criado
  // não havia como mudar o modelo sem abrir o ✏️ Editar). Só grava a escolha; o próximo "Regerar"
  // usa o modelo novo. Não gera nada nem gasta crédito.
  async function trocarModeloNoCard(c: Character, campo: "image_model" | "text_model", valor: string) {
    if ((c[campo] || "") === valor) return;
    try {
      const r = await sfetch(`/api/characters/${c.id}`, { method: "PATCH", body: JSON.stringify({ [campo]: valor }) });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || d?.message || "não foi possível trocar o modelo")); return; }
      upsert(d.character as Character);
      setMsg(campo === "image_model" ? "✅ Modelo da base trocado. Use ↻ Regerar base para gerar com ele." : "✅ Modelo de texto trocado. Vale no próximo model sheet.");
    } catch { setMsg("❌ não foi possível trocar o modelo agora."); }
  }

  // Card "Regerar base": manda o modelo SALVO do personagem (servidor também cai no salvo se
  // vazio) — antes usava o estado global do editor e regenerava no modelo mais simples.
  const gerarBase = (c: Character) => gerar(c, "base", c.image_model ? { model: c.image_model } : {}, "✅ Imagem-base gerada.");
  // Card "Gerar model sheet": usa o modelo de texto SALVO do personagem (servidor também cai no
  // salvo) — a escolha é feita na criação e só muda em edição explícita.
  const gerarSheet = (c: Character) => gerar(c, "sheet", { lang: "pt-BR", textModel: c.text_model || undefined }, "✅ Model sheet gerado (turnaround + cabeça & expressões + poses + acessórios + paleta).");

  // Regenera/edita UMA prancha do model sheet (mantém as outras). tweak = ajuste livre opcional.
  async function regenerarPrancha(c: Character, kind: string, tweak?: string) {
    if (c.status) { setMsg("⏳ Já existe uma geração em andamento para este personagem."); return; }
    setPanelEdit(null);
    setMsg(null);
    try {
      const r = await sfetch(`/api/characters/${c.id}/panel`, { method: "POST", body: JSON.stringify({ kind, tweak: (tweak || "").trim(), lang: "pt-BR" }) });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || d?.message || "não foi possível regerar a prancha")); return; }
      upsert(d.character as Character); // status='sheet' → card mostra "gerando…"
      const done = await poll(c.id);
      setMsg(done && !done.status ? "✅ Prancha atualizada." : "❌ A geração falhou (ou demorou demais). Sua cota foi estornada.");
    } catch { setMsg("❌ não foi possível regerar agora."); }
  }

  // Remove UMA prancha do model sheet (pelo índice no array sheets[]). Não apaga a mídia do S3.
  async function removerPrancha(c: Character, index: number) {
    if (!(await perguntar({
      titulo: "Remover esta prancha?",
      mensagem: "Sai do model sheet deste personagem. A imagem continua na Galeria.",
      confirmar: "Remover prancha",
      perigo: true,
    }))) return;
    try {
      const r = await sfetch(`/api/characters/${c.id}/panel`, { method: "DELETE", body: JSON.stringify({ index }) });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || d?.message || "não foi possível remover")); return; }
      upsert(d.character as Character);
    } catch { setMsg("❌ não foi possível remover agora."); }
  }

  // Figurino manual: veste o personagem com a roupa DESCRITA (peças separadas + personagem vestido),
  // i2i da base. replaceId regera um figurino existente no lugar; vazio cria um novo (vários coexistem).
  async function gerarFigurino(c: Character, description: string, replaceId?: string) {
    if (!description.trim()) { setMsg("❌ Descreva a roupa/figurino (ex: jaqueta de couro, calça jeans, tênis branco)."); return; }
    if (c.status) { setMsg("⏳ Já existe uma geração em andamento para este personagem."); return; }
    setMsg(null);
    try {
      const r = await sfetch(`/api/characters/${c.id}/outfit`, { method: "POST", body: JSON.stringify({ description: description.trim(), replaceId: replaceId || "", lang: "pt-BR" }) });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || d?.message || "não foi possível gerar o figurino")); return; }
      upsert(d.character as Character); // status='sheet' → card mostra "gerando…"
      const done = await poll(c.id);
      setMsg(done && !done.status ? "✅ Figurino gerado." : "❌ A geração falhou (ou demorou demais). Sua cota foi estornada.");
    } catch { setMsg("❌ não foi possível gerar o figurino agora."); }
  }
  // Botão "Adicionar/Salvar figurino": usa o textarea + (se editando) o replaceId; limpa os campos.
  function enviarFigurino(c: Character) {
    const desc = outfitText[c.id] || "";
    const replaceId = outfitReplaceId[c.id] || "";
    setOutfitText((t) => ({ ...t, [c.id]: "" }));
    setOutfitReplaceId((t) => ({ ...t, [c.id]: "" }));
    gerarFigurino(c, desc, replaceId);
  }
  // "Editar" um figurino: joga a descrição no textarea + marca o id p/ regerar no lugar ao salvar.
  function editarFigurino(c: Character, sh: Sheet) {
    setOutfitText((t) => ({ ...t, [c.id]: sh.label || "" }));
    setOutfitReplaceId((t) => ({ ...t, [c.id]: sh.id || "" }));
    setMsg("✏️ Ajuste a descrição do figurino e clique em Salvar figurino.");
  }

  // Destrava um personagem preso em "gerando" (job órfão/perdido). Zera o status no servidor.
  async function cancelarGeracao(c: Character) {
    try {
      const r = await sfetch(`/api/characters/${c.id}/reset`, { method: "POST" });
      const d = await r.json();
      if (d?.character) upsert(d.character as Character);
      setMsg("⏹️ Geração cancelada.");
    } catch { setMsg("❌ não foi possível cancelar agora."); }
  }
  function editarBase(c: Character) {
    const prompt = (editBaseText[c.id] || "").trim();
    if (!prompt) { setMsg("❌ Escreva o que alterar na imagem-base."); return; }
    setEditBaseText((t) => ({ ...t, [c.id]: "" }));
    gerar(c, "edit-base", { prompt }, "✅ Imagem-base editada.");
  }
  // 🎭 Tirar fundo / ✨ Melhorar qualidade da BASE (síncrono, atualiza a base no lugar). Ideal
  // pra limpar uma foto de celular ANTES de gerar o model sheet (fundo bagunçado vaza cenário).
  const [enhBusy, setEnhBusy] = useState<number | null>(null);
  async function enhanceBase(c: Character, op: "remove_bg" | "upscale") {
    if (c.status || enhBusy) { setMsg("⏳ Já existe uma geração em andamento para este personagem."); return; }
    setEnhBusy(c.id); setMsg(op === "remove_bg" ? "🎭 Tirando o fundo da base…" : "✨ Melhorando a qualidade da base…");
    try {
      const r = await sfetch(`/api/characters/${c.id}/enhance-base`, { method: "POST", body: JSON.stringify({ op }) });
      const d = await r.json();
      if (d?.ok && d.character) { upsert(d.character as Character); setMsg(op === "remove_bg" ? "✅ Fundo removido da base." : "✅ Qualidade da base melhorada."); }
      else setMsg("❌ " + (d?.error || "não foi possível processar a base"));
    } catch { setMsg("❌ não foi possível processar agora."); }
    setEnhBusy(null);
  }
  // DETALHAR a ideia com o molde da categoria: "menina de 8 anos, cabelo cacheado" vira a descrição
  // densa (proporção infantil, ossatura, pele, roupa, mãos) que o prompt-base pede. O molde é o
  // mesmo texto que a extração aplica na foto — um jeito só de descrever gente e objeto.
  async function detalharComMolde() {
    const ideia = description.trim();
    if (!molde || !ideia) { setMsg("❌ Escreva a ideia e escolha o molde."); return; }
    setMoldeBusy(true); setMsg("🧬 Detalhando com o molde…");
    try {
      const r = await sfetch("/api/characters/persona-chat", {
        method: "POST",
        body: JSON.stringify({ persona: molde, message: `IDEIA: ${ideia}`, textModel: textModel || undefined }),
      });
      const d = await r.json();
      if (!r.ok || !d?.ok || !d?.text) { setMsg("❌ " + (d?.error || "o molde não respondeu")); return; }
      setDescription(String(d.text).trim());
      setMsg("✅ Descrição detalhada pelo molde. Leia e ajuste o que quiser antes de criar.");
    } catch { setMsg("❌ não foi possível detalhar agora."); }
    setMoldeBusy(false);
  }
  // EXTRAIR da foto JÁ ENVIADA: a IA (vision) olha a base e escreve o character lock + a bíblia.
  // NÃO gera model sheet — a prancha é outro botão. Antes escolher o arquivo disparava upload +
  // vision + as 3 pranchas de uma vez, e quem ainda ia recortar ou ajustar a foto já tinha gastado
  // as pranchas na versão errada (pedido do dono, 2026-07-26). Agora é: sobe → olha → extrai.
  async function extrairDaBase(c: Character) {
    if (c.status) { setMsg("⏳ Já existe uma geração em andamento para este personagem."); return; }
    setMsg("🧬 Lendo a foto e escrevendo a identidade…");
    const antes = { lock: c.lock, bible: c.bible };
    // Resposta perdida no caminho (Cloudflare 524 em ~100 s; a extração leva ~2 min e o servidor
    // termina e grava mesmo assim): relê o personagem até a ficha aparecer, em vez de dizer "erro".
    const conferirGravada = async (): Promise<boolean> => {
      setMsg("⏳ A leitura está demorando mais que o normal. Conferindo se a ficha já foi gravada…");
      for (let i = 0; i < 12; i++) {
        await new Promise((ok) => setTimeout(ok, 10000));
        try {
          const lr = await sfetch("/api/characters");
          const lista = await lr.json();
          const novo = Array.isArray(lista) ? (lista as Character[]).find((x) => x.id === c.id) : undefined;
          if (novo && fichaMudou(antes, novo)) {
            upsert(novo);
            setMsg("✅ Identidade extraída da foto (lock + bíblia). A resposta demorou, mas a ficha foi gravada. O model sheet sai no botão dele, quando você quiser.");
            return true;
          }
        } catch { /* tenta de novo */ }
      }
      return false;
    };
    let r: Response;
    try {
      r = await sfetch(`/api/characters/${c.id}/extract`, {
        // Molde vazio = deixa a detecção decidir pelo que a vision viu. Escolhido = manda esse,
        // que é a saída pra quando a detecção erra a categoria (o sujeito ambíguo na foto).
        method: "POST", body: JSON.stringify({ lang: "pt-BR", textModel: c.text_model || undefined, molde: moldeExtrair[c.id] || undefined }),
      });
    } catch {
      if (await conferirGravada()) return;
      setMsg("❌ não foi possível extrair agora."); return;
    }
    let d: { ok?: boolean; error?: string; message?: string; character?: Character; molde?: unknown } | null = null;
    try { d = await r.json(); } catch { d = null; }
    if (respostaPerdida(r.status, d !== null) && !(r.ok && d?.ok)) {
      if (await conferirGravada()) return;
      setMsg("❌ A leitura não terminou a tempo. Atualize a página em alguns minutos: se a ficha foi gravada, ela aparece sozinha.");
      return;
    }
    if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || d?.message || "não foi possível extrair da foto")); return; }
    upsert(d.character as Character);
    // Dizer QUAL molde entrou importa: é o que explica a descrição que apareceu no personagem —
    // e avisa quando nenhum casou (bicho, criatura), caso em que só a identidade foi escrita.
    const m = typeof d.molde === "string" ? d.molde.replace("Molde: ", "") : null;
    setMsg(m
      ? `✅ Identidade + descrição extraídas da foto (molde: ${m}). O model sheet sai no botão dele, quando você quiser.`
      : "✅ Identidade extraída da foto (lock + bíblia). Nenhum molde casou com este sujeito, então a descrição ficou como estava.");
  }
  // NOVO personagem a partir de uma FOTO: cria a ficha e sobe a imagem como base. Só isso — nada de
  // IA aqui. A leitura da foto e o model sheet ficam nos botões do card, cada um uma decisão.
  async function criarComFoto(file: File) {
    if (busy) return;
    setBusy(true); setMsg("📤 Criando personagem e enviando a foto…");
    try {
      const r = await sfetch("/api/characters", { method: "POST", body: JSON.stringify({ name: name.trim(), style, image_model: imageModel || undefined, text_model: textModel || undefined }) });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || d?.message || "não foi possível criar o personagem")); setBusy(false); return; }
      const c = d.character as Character;
      upsert(c); setSelId(c.id); fechar(); setBusy(false);
      await uploadBase(c, file);
      setMsg("✅ Foto enviada como base. Ajuste a imagem se precisar e clique em 🧬 Extrair da foto quando estiver boa.");
    } catch { setMsg("❌ não foi possível agora."); setBusy(false); }
  }
  // 📸 NOVO personagem a partir de 2 a 4 FOTOS do mesmo sujeito (rosto de perto, corpo inteiro,
  // outro ângulo): a IA junta tudo numa base limpa, de frente. Uma foto só não mostra o rosto e o
  // corpo inteiros, e a base saía parecida em vez de igual. Gasta 1 imagem.
  async function criarComFotos(files: File[]) {
    if (busy) return;
    if (files.length < 2 || files.length > 4) { setMsg("❌ Escolha de 2 a 4 fotos da mesma pessoa (ou do mesmo bicho/objeto)."); return; }
    setBusy(true); setMsg(`📤 Criando personagem e enviando ${files.length} fotos…`);
    try {
      const r = await sfetch("/api/characters", { method: "POST", body: JSON.stringify({ name: name.trim(), description: description.trim() || undefined, style, text_model: textModel || undefined }) });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || d?.message || "não foi possível criar o personagem")); setBusy(false); return; }
      const c = d.character as Character;
      upsert(c); setSelId(c.id); fechar(); setBusy(false);
      const fd = new FormData();
      files.forEach((f) => fd.append("files[]", f));
      if (description.trim()) fd.append("description", description.trim());
      upsert({ ...c, status: "base" });
      const rb = await sfetch(`/api/characters/${c.id}/base-from-photos`, { method: "POST", body: fd });
      const db = await rb.json();
      if (!rb.ok || !db?.ok) { upsert({ ...c, status: "" }); setMsg("❌ " + (db?.error || db?.message || "não foi possível gerar a base")); return; }
      upsert(db.character as Character);
      setMsg("🎨 Juntando as fotos numa imagem-base… (cerca de 1 minuto)");
      jobs.registerJob({ type: "character", charId: c.id, href: "/biblioteca?sec=personagens", label: `🧍 ${c.name} — imagem-base das fotos` });
      const done = await poll(c.id);
      setMsg(done?.base_url ? "✅ Base pronta a partir das fotos. Confira e, se estiver boa, gere o model sheet." : "❌ A base não saiu — tente de novo (a cota foi estornada).");
    } catch { setMsg("❌ não foi possível agora."); setBusy(false); }
  }

  // 🎭 ELENCO PRONTO: personagens nossos, já com imagem-base. Copiar para a conta não gasta nada.
  const [elenco, setElenco] = useState<{ chave: string; nome: string; papel: string; estilo: string; base_url: string }[] | null>(null);
  const [elencoAberto, setElencoAberto] = useState(false);
  async function abrirElenco() {
    setElencoAberto((v) => !v);
    if (elenco !== null) return;
    try {
      const r = await sfetch("/api/characters/elenco");
      const d = await r.json();
      setElenco(Array.isArray(d?.elenco) ? d.elenco : []);
    } catch { setElenco([]); }
  }
  async function usarDoElenco(chave: string) {
    if (busy) return;
    setBusy(true);
    try {
      const r = await sfetch(`/api/characters/elenco/${encodeURIComponent(chave)}`, { method: "POST" });
      const d = await r.json();
      if (!r.ok || !d?.ok) { setMsg("❌ " + (d?.error || "não foi possível adicionar")); return; }
      const c = d.character as Character;
      upsert(c); setSelId(c.id); setElencoAberto(false);
      setMsg(`✅ ${c.name} entrou no seu elenco. Ele é seu agora: edite à vontade e gere o model sheet quando quiser.`);
    } catch { setMsg("❌ não foi possível agora."); } finally { setBusy(false); }
  }
  // Criar e gerar deixaram de ser o mesmo clique (2026-07-25, pedido do dono): criar só grava
  // a ficha; a base sai no botão do card. Cada geração é uma decisão sua, não um efeito colateral
  // de salvar — mesma razão que já separava o model sheet da base.

  const filtered = items.filter((c) => {
    const s = q.trim().toLowerCase();
    return !s || c.name.toLowerCase().includes(s) || (c.description || "").toLowerCase().includes(s);
  });
  // Paginação (client-side — o index já traz até 50). Coluna única + páginas de PER_PAGE.
  const PER_PAGE = 8;
  const [page, setPage] = useState(1);
  // Volta pra página 1 quando o filtro muda (senão pode ficar numa página vazia). Ajuste DURANTE
  // o render em vez de `useEffect(… , [q])`: é o padrão que o React recomenda para "corrigir
  // estado quando outro valor muda" — o efeito rodava um render tarde e o lint reprova setState
  // síncrono dentro dele.
  const [prevQ, setPrevQ] = useState(q);
  if (prevQ !== q) { setPrevQ(q); setPage(1); }
  const pageCount = Math.max(1, Math.ceil(filtered.length / PER_PAGE));
  const pageSafe = Math.min(page, pageCount);
  const paged = filtered.slice((pageSafe - 1) * PER_PAGE, pageSafe * PER_PAGE);
  // Trava GLOBAL de execução: enquanto QUALQUER coisa estiver processando — modal (busy),
  // enhance de base (enhBusy) ou qualquer personagem gerando (status setado) — todos os
  // botões de execução ficam travados. Evita duplo-clique e execuções concorrentes.
  const travado = busy || enhBusy !== null || items.some((c) => !!c.status);

  const inp = INP;
  const chip = { fontSize: ".74rem", padding: "3px 9px", borderRadius: 999, background: "var(--bg2)", border: "1px solid var(--line)", color: "var(--muted)" } as const;
  const statusLabel = (s?: string) => (s === "base" ? "Gerando base…" : s === "sheet" ? "Gerando model sheet…" : s === "edit" ? "Editando base…" : "");

  return (
    <>
      {dialogo}
      <div style={{ display: "flex", alignItems: "flex-start", justifyContent: "space-between", gap: "12px 20px", flexWrap: "wrap", marginBottom: 8 }}>
        <div style={{ maxWidth: 640, minWidth: 0 }}>
          <h2 className="h1">Personagens</h2>
          <p className="sub" style={{ marginBottom: 0 }}>Crie um personagem-base com todas as opções de estilo e gere o <strong>model sheet</strong> de referência — pra manter a integridade dele em todas as cenas.</p>
        </div>
        <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
          <button className="btn edit auto" onClick={() => void abrirElenco()} title="Personagens prontos, já com imagem-base — adicionar não gasta crédito">🎭 Elenco pronto</button>
          <button className="btn ok auto" onClick={novo}>+ Novo personagem</button>
        </div>
      </div>

      {elencoAberto && (
        <div style={{ ...card, marginTop: 14, display: "flex", flexDirection: "column", gap: 10 }}>
          <strong style={{ fontSize: ".95rem", color: "var(--peach)" }}>Elenco pronto</strong>
          <p className="sub" style={{ margin: 0 }}>Escolha um personagem e ele vira seu, com a imagem-base pronta. Adicionar é grátis; o model sheet você gera depois, como em qualquer personagem.</p>
          {elenco === null ? (
            <div className="empty">Carregando…</div>
          ) : elenco.length === 0 ? (
            <div className="empty">O elenco ainda está sendo preparado. Volte em breve.</div>
          ) : (
            <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(160px, 1fr))", gap: 10 }}>
              {elenco.map((e) => (
                <div key={e.chave} style={{ display: "flex", flexDirection: "column", gap: 6, border: "1px solid var(--line)", borderRadius: 10, padding: 8, background: "var(--bg2)" }}>
                  <img src={e.base_url} alt={e.nome} loading="lazy" style={{ width: "100%", aspectRatio: "3 / 4", objectFit: "cover", borderRadius: 8, background: "var(--bg)" }} />
                  <strong style={{ fontSize: ".86rem" }}>{e.nome}</strong>
                  <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", lineHeight: 1.35 }}>{e.papel}</span>
                  <button className="btn ok xs" disabled={busy} onClick={() => void usarDoElenco(e.chave)}>+ Usar</button>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {open && (
        <div ref={editorRef} style={{ ...card, marginTop: 14, display: "flex", flexDirection: "column", gap: 10, borderColor: "rgba(34,197,94,.4)" }}>
          <strong style={{ fontSize: ".95rem", color: "var(--peach)" }}>{editId ? "Editar personagem" : "Novo personagem"}</strong>
          <input value={name} onChange={(e) => setName(e.target.value)} placeholder="Nome (ex: Burro Estiloso)" style={inp} />
          <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
            <label className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Descrição visual</label>
            <div style={{ display: "flex", gap: 6, flexWrap: "wrap", alignItems: "center" }}>
              {/* MOLDE: engorda uma ideia curta até a descrição densa que o prompt-base pede.
                  Cada categoria tem os erros dela — por isso não é um molde só pra tudo. */}
              {moldes.length > 0 && (
                <>
<Selecao value={molde} onChange={setMolde} placeholder="Molde…" larguraMinima={170} compacto
                    title="Molde da categoria — o que cada tipo de sujeito exige na descrição"
                    opcoes={moldes.map((m) => ({ value: m.title, label: rotuloMolde(m.title), icon: iconeMolde(m.title) }))} />
                  <button className="btn edit sm" disabled={moldeBusy || !molde || !description.trim()}
                    onClick={() => void detalharComMolde()} title="Escreva a ideia em uma linha e deixe o molde detalhar (anatomia, idade, pele, roupa, mãos)">
                    {moldeBusy ? "🧬 detalhando…" : "🧬 Detalhar"}
                  </button>
                </>
              )}
              <button className="btn edit sm" onClick={() => setPromptPickerOpen(true)} title="Carregar um prompt salvo da aba Prompts">📂 Carregar prompt</button>
            </div>
          </div>
          <textarea value={description} onChange={(e) => setDescription(e.target.value)} placeholder="Descrição visual: traços, cores, roupa, acessórios… (ex: burro cinza antropomórfico, óculos escuros, shorts e chinelos pretos, expressão confiante)" style={{ ...inp, minHeight: 120, lineHeight: 1.5, resize: "vertical" }} />
          <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(220px, 1fr))", gap: 12 }}>
            <div style={{ display: "flex", flexDirection: "column", gap: 5 }}>
              <label className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Estilo</label>
<Selecao value={style} onChange={setStyle} title="Estilo visual do personagem" larguraMinima={0} style={{ width: "100%" }}
                opcoes={emOrdem(STYLES, ([, lbl]) => lbl).map(([v, lbl]) => ({ value: v, label: lbl, icon: faPalette }))} />
            </div>
            {imageModels.length > 1 && (
              <div style={{ display: "flex", flexDirection: "column", gap: 5 }}>
                <label className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Modelo da base</label>
<Selecao value={imageModel} onChange={setImageModel} larguraMinima={0} style={{ width: "100%" }}
                  title="Modelo de IA que gera a imagem-base — cada um tem qualidade e custo diferentes"
                  opcoes={gruposDeModeloImg(imageModels).flatMap(([grupo, itens]) => itens.map((m) => ({
                    value: m.slug, label: nomeModelo(m), grupo, icon: ICONE_GRUPO[grupo] ?? faCube,
                    detalhe: m.cost_credits == null ? undefined : m.cost_credits ? `${m.cost_credits} créd` : "grátis",
                  })))} />
              </div>
            )}
            <TextModelSelect value={textModel} onChange={setTextModel} label="Texto do model sheet" cheio
              title="Modelo de IA que escreve a bíblia do personagem (lock, traços, expressões) ao gerar o model sheet" />
          </div>
          <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
            {/* CRIAR ≠ GERAR: o botão principal só cria a ficha. A base sai no card, no botão
                "Gerar base", quando VOCÊ mandar — encadear gasto na criação tirava de você a
                decisão de olhar a descrição antes de pagar pela imagem. */}
            <button className="btn ok auto" style={{ background: editId ? undefined : "linear-gradient(135deg,#22c55e,#16a34a)" }} disabled={travado || (!editId && !description.trim())} onClick={salvar} title={editId ? "Salva as alterações" : "Cria o personagem — sem gerar imagem. A base você gera depois, no botão do card."}>{busy ? "Salvando…" : (editId ? "💾 Salvar" : "✨ Criar personagem")}</button>
            {!editId && (
              <label className="btn ok auto" aria-disabled={travado} title="Cria o personagem com a foto como base — sem gastar cota. A leitura da identidade (🧬 Extrair da foto) e o model sheet ficam nos botões do card, quando a imagem estiver do jeito que você quer">📤 Criar com uma foto<input type="file" accept="image/*" disabled={travado} style={{ display: "none" }} onChange={(e) => { const f = e.target.files?.[0]; e.currentTarget.value = ""; if (f) criarComFoto(f); }} /></label>
            )}
            {!editId && (
              <label className="btn ok auto" aria-disabled={travado} title="Envie de 2 a 4 fotos do MESMO sujeito (rosto de perto, corpo inteiro, outro ângulo). A IA junta tudo numa imagem-base limpa, de frente — sai mais fiel do que com uma foto só. Gasta 1 imagem.">📸 Criar com 2 a 4 fotos<input type="file" accept="image/*" multiple disabled={travado} style={{ display: "none" }} onChange={(e) => { const fs = Array.from(e.target.files ?? []); e.currentTarget.value = ""; if (fs.length) void criarComFotos(fs); }} /></label>
            )}
            <button className="btn edit auto" onClick={fechar}>Cancelar</button>
          </div>
        </div>
      )}

      {items.length > 0 && (
        <div style={{ marginTop: 16 }}>
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="🔎 Buscar por nome ou descrição…" style={{ ...inp, maxWidth: 420 }} />
        </div>
      )}

      {loading ? (
        <div className="empty" style={{ marginTop: 14 }}>Carregando…</div>
      ) : items.length === 0 ? (
        <div className="empty" style={{ marginTop: 14 }}>Nenhum personagem ainda. Clique em <strong>+ Novo personagem</strong> pra criar a primeira base reutilizável. ✨</div>
      ) : (
        <div style={{ display: "flex", flexDirection: "column", gap: 12, marginTop: 14 }}>
          {paged.map((c) => {
            const gerando = !!c.status;
            const aberto = selId === c.id;
            // Pranchas do model sheet v3 (galeria). Fallback: personagens antigos só têm sheet_url.
            // Guarda o índice ORIGINAL (idx) no array c.sheets — é o que o backend usa pra remover —
            // e ordena pela ordem canônica (PANEL_ORDER) só pra exibir.
            const rawSheets: Sheet[] = c.sheets && c.sheets.length ? c.sheets : c.sheet_url ? [{ kind: "turnaround", url: c.sheet_url }] : [];
            const sheets = rawSheets
              .map((sh, idx) => ({ ...sh, idx }))
              .sort((a, b) => {
                const ia = PANEL_ORDER.indexOf(a.kind), ib = PANEL_ORDER.indexOf(b.kind);
                return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib);
              });
            const hasSheet = rawSheets.length > 0;
            return (
              <div key={c.id} className="card" style={{ display: "flex", flexDirection: "column", gap: 10, padding: 14 }}>
                <div style={{ display: "flex", gap: 12 }}>
                  <div style={{ width: 120, height: 160, borderRadius: 8, overflow: "hidden", flex: "none", background: "#0006", border: "1px solid var(--line)", display: "flex", alignItems: "center", justifyContent: "center" }}>
                    {c.base_url ? <img key={c.base_url} src={c.base_url} alt={c.name} title="Ver em tela cheia" onClick={() => setViewer({ url: c.base_url!, title: `${c.name} — base` })} style={{ width: "100%", height: "100%", objectFit: "cover", cursor: "zoom-in" }} /> : <span style={{ fontSize: "1.6rem", opacity: .5 }}>🎭</span>}
                  </div>
                  <div style={{ flex: 1, minWidth: 0, display: "flex", flexDirection: "column", gap: 6 }}>
                    <strong style={{ fontSize: ".98rem", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{c.name || "(sem nome)"}</strong>
                    <span style={chip}>{styleLabel(c.style)}</span>
                    {gerando ? (
                      <span className="txt" style={{ color: "var(--peach)", fontSize: ".8rem" }}>⏳ {statusLabel(c.status)}</span>
                    ) : (
                      <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", lineHeight: 1.4, overflow: "hidden", display: "-webkit-box", WebkitLineClamp: 3, WebkitBoxOrient: "vertical" }}>{(c.description || "").startsWith("MANDATORY") ? "Personagem extraído de imagem — identidade travada (veja Detalhes)." : c.description}</span>
                    )}
                  </div>
                </div>

                {c.base_url && (
                  <div style={{ marginBottom: 8 }}>
                    {/* Regerar a base não apaga mais a anterior. */}
                    <HistoricoDeVersoes tipo="character" id={c.id} campo="base_url"
                      onRestaurado={(a: Record<string, unknown>) => upsert(a as unknown as Character)} />
                  </div>
                )}
                  {/* Ações do card em blocos, um por etapa do trabalho (2026-12-09, pedido do dono: layout mais
                      moderno, selects e botões do mesmo tamanho e cor, e o nome de cada select em cima). */}
                <div className="pc-acoes">
                  <div className="pc-bloco">
                    <span className="pc-bloco-titulo">🖼️ Imagem-base</span>
                    {imageModels.length > 1 && (
                      <label className="pc-campo"><span>Modelo da base</span>
<Selecao value={c.image_model || imageModel} onChange={(v) => void trocarModeloNoCard(c, "image_model", v)} larguraMinima={0} disabled={travado} compacto
                      title="Modelo que gera a imagem-base deste personagem. Trocar só salva a escolha; o próximo Gerar/Regerar base usa ele."
                      opcoes={gruposDeModeloImg(imageModels).flatMap(([grupo, itens]) => itens.map((m) => ({
                        value: m.slug, label: nomeModelo(m), grupo, icon: ICONE_GRUPO[grupo] ?? faCube,
                        detalhe: m.cost_credits == null ? undefined : m.cost_credits ? `${m.cost_credits} créd` : "grátis",
                      })))} />
                      </label>
                    )}
                    <div className="pc-linha">
                  <button className="btn ok sm" disabled={travado} onClick={() => gerarBase(c)}>{c.base_url ? "↻ Regerar base" : "🖼️ Gerar base"}</button>
                  {/* Round-trip: subir uma base gerada FORA (ferramenta sem API) usando o prompt copiado em 📝 Prompts */}
                  <label className="btn edit sm" aria-disabled={travado} title="Já gerou a imagem numa ferramenta externa (sem API)? Suba ela aqui como base — sem gastar cota">📤 Subir base<input type="file" accept="image/*" disabled={travado} style={{ display: "none" }} onChange={(e) => { const f = e.target.files?.[0]; e.currentTarget.value = ""; if (f) uploadBase(c, f); }} /></label>
                    </div>
                    {c.base_url && (<div className="pc-linha">
                  {/* 🛠 preparar a base (sempre visível quando há base) — limpar fundo antes do model sheet */}
                  {c.base_url && <button className="btn edit sm" disabled={travado} title="Recorta a pessoa e troca por fundo de estúdio liso (evita cenário vazando no model sheet)" onClick={() => void enhanceBase(c, "remove_bg")}>{enhBusy === c.id ? "⏳ processando…" : "🎭 Tirar fundo"}</button>}
                  {c.base_url && <button className="btn edit sm" disabled={travado} title="Aumenta a resolução e a nitidez da imagem-base" onClick={() => void enhanceBase(c, "upscale")}>{enhBusy === c.id ? "⏳ processando…" : "✨ Melhorar qualidade"}</button>}
                    </div>)}
                  </div>
                  {c.base_url && (
                    <div className="pc-bloco">
                      <span className="pc-bloco-titulo">🧬 Identidade</span>
                      {moldes.length > 0 && (
                        <label className="pc-campo"><span>Molde da extração</span>
                        <Selecao value={moldeExtrair[c.id] ?? ""} onChange={(v) => setMoldeExtrair((p) => ({ ...p, [c.id]: v }))} larguraMinima={0} compacto
                          title="Molde usado na extração — automático detecta pela foto; escolha um pra mandar o tipo certo quando a detecção errar"
                          opcoes={[{ value: "", label: "Automático", icon: faWandMagicSparkles }, ...moldes.map((m) => ({ value: m.title, label: rotuloMolde(m.title), icon: iconeMolde(m.title) }))]} />
                        </label>
                      )}
                      <div className="pc-linha">
                      <button className="btn ok sm" disabled={travado} title="A IA olha a foto e escreve o character lock, a bíblia e a descrição do personagem. Não gera pranchas — o model sheet continua no botão dele." onClick={() => void extrairDaBase(c)}>{c.lock ? "↻ Reextrair da foto" : "🧬 Extrair da foto"}</button>
                      </div>
                    </div>
                  )}
                  <div className="pc-bloco">
                    <span className="pc-bloco-titulo">📋 Model sheet</span>
                    <label className="pc-campo"><span>Modelo de texto</span>
                  <TextModelSelect value={c.text_model || textModel} onChange={(v) => void trocarModeloNoCard(c, "text_model", v)} compacto
                    title="Modelo que escreve a bíblia deste personagem no model sheet. Trocar só salva a escolha; vale no próximo Gerar/Regerar model sheet." />
                    </label>
                    {/* Prancha gerada FORA do Reachyn (ferramenta sem API): cobre o tipo que ainda não
                        existe ou substitui um já gerado. Ficava escondida no Detalhes (2026-12-09,
                        pedido do dono: é parte do model sheet). */}
                    {c.base_url && (
                      <label className="pc-campo"><span>Tipo de prancha (para subir pronta)</span>
                        <select value={uploadKind[c.id] || "angles"} onChange={(e) => setUploadKind((u) => ({ ...u, [c.id]: e.target.value }))}
                          style={{ background: "var(--panel2)", color: "var(--text)", border: "1px solid var(--line2)", borderRadius: 10, padding: "0 12px", height: 36, boxSizing: "border-box", fontSize: ".85rem", width: "100%" }}>
                          {UPLOAD_KINDS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                        </select>
                      </label>
                    )}
                    <div className="pc-linha">
                  <button className="btn ok sm" disabled={travado || !c.base_url} title={!c.base_url ? "Gere a imagem-base primeiro" : undefined} onClick={() => gerarSheet(c)}>{hasSheet ? "↻ Regerar model sheet" : "📋 Gerar model sheet"}</button>
                  {c.base_url && (<label className="btn edit sm" aria-disabled={travado} title="Prancha gerada fora do Reachyn (ferramenta sem API): 1 imagem = prancha pronta · várias (ex.: 10 do turnaround) = monta a folha automaticamente">📤 Subir prancha<input type="file" accept="image/*" multiple disabled={travado} style={{ display: "none" }} onChange={(e) => { const fs = e.target.files; e.currentTarget.value = ""; if (fs?.length) uploadPanel(c, uploadKind[c.id] || "angles", fs); }} /></label>)}
                    </div>
                  </div>
                  <div className="pc-bloco">
                    <span className="pc-bloco-titulo">🧊 Malha 3D</span>
                    <div className="pc-linha">
                      {malhaIndisponivel && <span role="status" style={{ fontSize: ".72rem", color: "var(--peach)" }}>⚠️ {MALHA_INDISPONIVEL}</span>}
                      {malhaDesligada && <span role="status" style={{ fontSize: ".72rem", opacity: 0.7 }}>{MALHA_DESLIGADA}</span>}
                      {temGeradorMalha && (
                    <button className="btn ok sm"
                      /* "gerando" vem do BANCO (`mesh_status`) além do flag local: a fila corre no
                         servidor e o botão tem que continuar travado após um F5 ou noutra aba. */
                      disabled={travado || gerandoMalhaId === c.id || c.mesh_status === "gerando" || !c.base_url}
                      title={!c.base_url
                        ? "Gere ou suba a imagem-base antes — a malha nasce dela."
                        /* White-label (#6): a dica fala das ETAPAS e do LUGAR, nunca do nome das
                           ferramentas por baixo (o pipeline real está no comentário acima). */
                        : "Gera a malha 3D no seu Estúdio: ficha de referência → geometria → limpeza → juiz de visão. Leva alguns minutos e não gasta crédito."}
                      onClick={() => gerarMalha(c)}>
                      {gerandoMalhaId === c.id || c.mesh_status === "gerando"
                        ? "🧊 Gerando malha…"
                        : c.mesh_url ? "🧊 Regerar malha" : "🧊 Gerar malha"}
                    </button>
                      )}
                  <label className="btn edit sm" aria-disabled={travado} title="Malha 3D (.glb) gerada fora — com ela, cada plano da decupagem vira um render no ângulo exato pedido">🧊 {c.mesh_url ? "Trocar malha" : "Subir malha"}<input type="file" accept=".glb,model/gltf-binary" disabled={travado} style={{ display: "none" }} onChange={(e) => { const f = e.target.files?.[0]; e.currentTarget.value = ""; if (f) uploadMalha(c, f); }} /></label>
                    </div>
                  </div>
                </div>
                <div className="pc-rodape">
                  <button className="btn no sm" onClick={() => setSelId(aberto ? null : c.id)}>{aberto ? "Recolher" : "🔍 Detalhes"}</button>
                  <button className="btn no sm" title="Ver e copiar os prompts (base + model sheet) pra usar numa ferramenta externa sem API" onClick={() => togglePrompts(c)}>{charPromptsOpen[c.id] ? "📝 Ocultar prompts" : "📝 Prompts"}</button>
                  <button className="btn no sm" onClick={() => editarCampos(c)}>✏️ Editar</button>
                  {gerando && (
                    <button className="btn no sm" title="Destravar: cancela uma geração presa/órfã" onClick={() => cancelarGeracao(c)}>⏹️ Cancelar</button>
                  )}
                  {/* Excluir NÃO é execução: não gasta cota nem concorre com uma geração de OUTRO
                      personagem. Por isso olha só o próprio card (`gerando`) e não a trava global —
                      com a global, um personagem preso deixava o 🗑️ de todos os outros morto. */}
                  <button className="btn no sm" disabled={gerando} title={gerando ? "Aguarde a geração deste personagem terminar (ou ⏹️ Cancelar)" : "Excluir personagem"} onClick={() => excluir(c)}>🗑️</button>
                </div>

                {charPromptsOpen[c.id] && (
                  <div style={{ display: "flex", flexDirection: "column", gap: 10, borderTop: "1px solid var(--line)", paddingTop: 12 }}>
                    <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}>📝 Prompts (copiar pra usar numa ferramenta externa sem API)</span>
                    {charPromptsLoading[c.id] ? (
                      <span className="txt" style={{ color: "var(--muted)", fontSize: ".8rem" }}>⏳ montando os prompts…</span>
                    ) : (() => {
                      const pd = charPromptsData[c.id];
                      if (!pd) return null;
                      return (
                        <>
                          {pd.base ? (
                            <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
                              <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8 }}>
                                <span className="txt" style={{ fontSize: ".76rem", color: "var(--muted)" }}>🖼️ Imagem-base</span>
                                <button className="btn edit xs" onClick={() => copiarTexto(pd.base!)}>📝 Copiar</button>
                              </div>
                              <pre style={{ whiteSpace: "pre-wrap", fontSize: ".72rem", color: "var(--muted)", background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 8, padding: 10, fontFamily: "ui-monospace, SFMono-Regular, Menlo, monospace" }}>{pd.base}</pre>
                            </div>
                          ) : (
                            <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Preencha a descrição do personagem pra ver o prompt da base.</span>
                          )}
                          {pd.sheets.length === 0 && (
                            <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Gere (ou já tenha) a imagem-base pra ver os prompts das pranchas do model sheet.</span>
                          )}
                          {pd.sheets.map((panel) => (
                            <div key={panel.kind} style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                              <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8 }}>
                                <span className="txt" style={{ fontSize: ".76rem", color: "var(--muted)" }}>{sheetLabel(panel.kind)}{panel.subtitle ? ` — ${panel.subtitle}` : ""}</span>
                                <button className="btn edit xs" onClick={() => copiarTexto(panel.shots.map((s) => `[${s.label}]\n${s.prompt}`).join("\n\n"))}>📝 Copiar todos</button>
                              </div>
                              <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                                {panel.shots.map((s, i) => (
                                  <div key={i} style={{ display: "flex", justifyContent: "space-between", alignItems: "flex-start", gap: 8, background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 8, padding: 8 }}>
                                    <div style={{ minWidth: 0 }}>
                                      <div className="txt" style={{ fontSize: ".7rem", color: "var(--peach)", marginBottom: 2 }}>{s.label}</div>
                                      <div className="txt" style={{ fontSize: ".72rem", color: "var(--muted)" }}>{s.prompt}</div>
                                    </div>
                                    <button className="btn edit xs" style={{ flex: "none" }} onClick={() => copiarTexto(s.prompt)}>📝</button>
                                  </div>
                                ))}
                              </div>
                            </div>
                          ))}
                        </>
                      );
                    })()}
                  </div>
                )}

                {aberto && (
                  <div style={{ display: "flex", flexDirection: "column", gap: 12, borderTop: "1px solid var(--line)", paddingTop: 12 }}>

                    {/* MODEL SHEET v3 — galeria de pranchas (ângulos + cabeça + poses + paleta). Cada
                        prancha pode ser regenerada, editada (ajuste livre i2i) e removida. */}
                    {sheets.length > 0 && (
                      <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
                        <span className="txt" style={{ color: "var(--text)", fontSize: "1.05rem", fontWeight: 700, letterSpacing: "-.01em" }}>📋 Model sheet{gerando && c.status === "sheet" ? " · gerando pranchas…" : ""}</span>
                        {sheets.map((sh) => {
                          const isOutfit = sh.kind === "outfit";
                          const label = isOutfit ? `👕 ${sh.label || "Figurino"}` : sheetLabel(sh.kind);
                          const title = `${c.name} — ${label.replace(/^\S+\s/, "")}`;
                          const key = `${c.id}:${sh.id || sh.kind}`;
                          const canRegen = REGENERABLE.has(sh.kind);
                          const editing = panelEdit === key;
                          return (
                            <div key={sh.url} style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                              {/* Nome da prancha e botões centralizados (2026-12-09, pedido do dono). */}
                              <div style={{ display: "flex", flexDirection: "column", alignItems: "center", gap: 8, textAlign: "center" }}>
                                <span className="txt" style={{ color: "var(--text)", fontSize: ".9rem", fontWeight: 700 }}>{label}</span>
                                <div style={{ display: "flex", gap: 6, flexWrap: "wrap", justifyContent: "center" }}>
                                  <button className="btn edit xs" onClick={() => setViewer({ url: sh.url, title })}>🔍 Tela cheia</button>
                                  <button className="btn edit xs" onClick={() => baixar(sh.url, `${slug(c.name)}-${sh.id || sh.kind}.jpg`)}>⬇ Baixar</button>
                                  <button className="btn edit xs" onClick={() => copiarImagem(sh.url)}>📋 Copiar</button>
                                  {canRegen && (
                                    <label className="btn edit xs" aria-disabled={travado} title="1 imagem = prancha pronta · várias vistas (ex.: 10 do turnaround) = monta a folha no template — sem gastar cota">📤 Substituir<input type="file" accept="image/*" multiple disabled={travado} style={{ display: "none" }} onChange={(e) => { const fs = e.target.files; e.currentTarget.value = ""; if (fs?.length) uploadPanel(c, sh.kind, fs); }} /></label>
                                  )}
                                  {canRegen && <button className="btn ok xs" disabled={travado} title="Gerar esta prancha de novo" onClick={() => regenerarPrancha(c, sh.kind)}>↻ Regerar</button>}
                                  {canRegen && <button className="btn ok xs" disabled={travado} title="Editar esta prancha com uma instrução" onClick={() => setPanelEdit(editing ? null : key)}>✏️ Editar</button>}
                                  {isOutfit && <button className="btn ok xs" disabled={travado} title="Gerar este figurino de novo" onClick={() => gerarFigurino(c, sh.label || "", sh.id)}>↻ Regerar</button>}
                                  {isOutfit && <button className="btn ok xs" disabled={travado} title="Editar a descrição deste figurino" onClick={() => editarFigurino(c, sh)}>✏️ Editar</button>}
                                  <button className="btn no xs" disabled={gerando} title="Remover esta prancha" onClick={() => removerPrancha(c, sh.idx)}>🗑️ Remover</button>
                                </div>
                              </div>
                              {editing && (
                                <div style={{ display: "flex", gap: 6, flexWrap: "wrap", alignItems: "flex-start" }}>
                                  <textarea value={panelTweak[key] || ""} onChange={(e) => setPanelTweak((t) => ({ ...t, [key]: e.target.value }))} placeholder="ajuste desta prancha (ex: expressões mais alegres; mais poses de ação; incluir vista sentada)" style={{ ...inp, minHeight: 52, resize: "vertical", flex: 1, minWidth: 220 }} />
                                  <button className="btn ok xs" style={{ alignSelf: "flex-start" }} disabled={travado} onClick={() => { regenerarPrancha(c, sh.kind, panelTweak[key]); setPanelTweak((t) => ({ ...t, [key]: "" })); }}>Aplicar ajuste</button>
                                </div>
                              )}
                              <img key={sh.url} src={sh.url} alt={title} title="Ver em tela cheia" onClick={() => setViewer({ url: sh.url, title })} style={{ width: "100%", borderRadius: 8, border: "1px solid var(--line)", cursor: "zoom-in" }} />
                            </div>
                          );
                        })}
                      </div>
                    )}

                    {/* FIGURINO MANUAL — descreve uma roupa e a IA veste o personagem (peças separadas +
                        personagem vestido). Vários figurinos coexistem; aparecem na galeria acima. */}
                    {c.base_url && (
                      <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                        <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}>👕 Adicionar figurino {outfitReplaceId[c.id] ? "· editando" : ""}</span>
                        <div style={{ display: "flex", gap: 6, flexWrap: "wrap", alignItems: "flex-start" }}>
                          <textarea value={outfitText[c.id] || ""} onChange={(e) => setOutfitText((t) => ({ ...t, [c.id]: e.target.value }))} placeholder="descreva a roupa: jaqueta de couro preta, camiseta branca, calça jeans, tênis… (a IA mantém o rosto/corpo, só troca a roupa)" style={{ ...inp, minHeight: 56, resize: "vertical", flex: 1, minWidth: 240 }} />
                          <button className="btn ok xs" style={{ alignSelf: "flex-start" }} disabled={travado || !(outfitText[c.id] || "").trim()} onClick={() => enviarFigurino(c)}>{outfitReplaceId[c.id] ? "💾 Salvar figurino" : "👕 Adicionar figurino"}</button>
                          {outfitReplaceId[c.id] && <button className="btn edit xs" style={{ alignSelf: "flex-start" }} onClick={() => { setOutfitReplaceId((t) => ({ ...t, [c.id]: "" })); setOutfitText((t) => ({ ...t, [c.id]: "" })); }}>Cancelar</button>}
                        </div>
                      </div>
                    )}

                    {/* 🧬 FICHA metodológica (F1): desejo/conflito/arco/arquétipo + o Arquiteto (mmx local) */}
                    <details>
                      <summary className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", cursor: "pointer", textTransform: "uppercase", letterSpacing: ".04em" }}>
                        🧬 Ficha do personagem{c.archetype ? ` · ${c.archetype}` : ""}
                      </summary>
                      <div style={{ marginTop: 8 }}>
                        <FichaPersonagem char={c} onSaved={(cc) => upsert(cc as Character)} />
                      </div>
                    </details>

                    {/* BÍBLIA: paleta + traços + acessórios + expressões */}
                    {c.bible && (c.bible.palette?.length || c.bible.traits?.length || c.bible.accessories?.length || c.bible.expressions?.length) ? (
                      <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
                        <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}>📖 Bíblia do personagem</span>
                        {!!c.bible.palette?.length && (
                          <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                            {c.bible.palette.map((sw, k) => (
                              <div key={k} title={sw.label} style={{ display: "flex", flexDirection: "column", alignItems: "center", gap: 3, width: 56 }}>
                                <span style={{ width: 40, height: 40, borderRadius: 8, background: sw.hex, border: "1px solid var(--line)", display: "block" }} />
                                <span className="txt" style={{ fontSize: ".62rem", color: "var(--muted)", textAlign: "center", lineHeight: 1.1 }}>{sw.label}</span>
                              </div>
                            ))}
                          </div>
                        )}
                        {bibleList("Traços", c.bible.traits, chip)}
                        {bibleList("Acessórios", c.bible.accessories, chip)}
                        {bibleList("Expressões", c.bible.expressions, chip)}
                      </div>
                    ) : null}

                    {/* CHARACTER LOCK gerado */}
                    {c.lock && (
                      <details>
                        <summary className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", cursor: "pointer", textTransform: "uppercase", letterSpacing: ".04em" }}>🔒 Character lock</summary>
                        <div style={{ display: "flex", justifyContent: "flex-end", marginTop: 6 }}>
                          <button className="btn edit xs" onClick={() => copiarTexto(c.lock!)}>📝 Copiar</button>
                        </div>
                        <pre style={{ whiteSpace: "pre-wrap", fontSize: ".74rem", color: "var(--muted)", background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 8, padding: 10, marginTop: 6, fontFamily: "ui-monospace, SFMono-Regular, Menlo, monospace" }}>{c.lock}</pre>
                      </details>
                    )}

                    {/* Editar a imagem-base (i2i in place) */}
                    {c.base_url && (
                      <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                        <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}>✏️ Ajustar a imagem-base (i2i)</span>
                        <textarea value={editBaseText[c.id] || ""} onChange={(e) => setEditBaseText((t) => ({ ...t, [c.id]: e.target.value }))} placeholder="o que alterar (ex: óculos um pouco maiores; pose de braços cruzados)" style={{ ...inp, minHeight: 56, resize: "vertical" }} />
                        <button className="btn ok sm" style={{ alignSelf: "flex-start" }} disabled={travado || !(editBaseText[c.id] || "").trim()} onClick={() => editarBase(c)}>✏️ Editar base</button>
                      </div>
                    )}
                  </div>
                )}
              </div>
            );
          })}
          {filtered.length === 0 && <div className="empty">Nenhum personagem encontrado pra “{q}”.</div>}
          {/* Paginação — só aparece quando há mais de uma página */}
          {pageCount > 1 && (
            <div style={{ display: "flex", alignItems: "center", justifyContent: "center", gap: 10, marginTop: 6 }}>
              <button className="btn edit sm" disabled={pageSafe <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>← Anterior</button>
              <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Página {pageSafe} de {pageCount} · {filtered.length} personagens</span>
              <button className="btn edit sm" disabled={pageSafe >= pageCount} onClick={() => setPage((p) => Math.min(pageCount, p + 1))}>Próxima →</button>
            </div>
          )}
        </div>
      )}

      {promptPickerOpen && (
        <PromptPicker
          onPick={(content) => { setDescription(content); setPromptPickerOpen(false); setMsg("✅ Prompt carregado na descrição."); }}
          onClose={() => setPromptPickerOpen(false)}
        />
      )}

      {viewer && (
        <div onClick={() => setViewer(null)} style={{ position: "fixed", inset: 0, zIndex: 1000, background: "rgba(0,0,0,.92)", display: "flex", flexDirection: "column" }}>
          <div onClick={(e) => e.stopPropagation()} style={{ display: "flex", alignItems: "center", gap: 8, padding: "12px 16px", flexWrap: "wrap" }}>
            <strong style={{ color: "#fff", flex: 1, minWidth: 120, fontSize: ".95rem", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{viewer.title}</strong>
            <button className="btn ok xs" onClick={() => baixar(viewer.url, `${slug(viewer.title)}.jpg`)}>⬇ Baixar</button>
            <button className="btn edit xs" onClick={() => copiarImagem(viewer.url)}>📋 Copiar</button>
            <a className="btn edit xs" style={{ textDecoration: "none" }} href={viewer.url} target="_blank" rel="noreferrer">↗ Abrir</a>
            <button className="btn no xs" onClick={() => setViewer(null)}>✕ Fechar</button>
          </div>
          <div onClick={() => setViewer(null)} style={{ flex: 1, display: "flex", alignItems: "center", justifyContent: "center", padding: "0 16px 16px", overflow: "auto" }}>
            <img src={viewer.url} alt={viewer.title} onClick={(e) => e.stopPropagation()} style={{ maxWidth: "100%", maxHeight: "100%", objectFit: "contain", borderRadius: 8 }} />
          </div>
        </div>
      )}

      {/* Os CENÁRIOS saíram daqui em 2026-07-25: existiam nesta tela E na aba Cenários, com
          criação nos dois lugares. Duas portas pro mesmo dado é onde o usuário cria metade dos
          ambientes num lugar e metade no outro. A aba Cenários é a dona — e o Roteiro cria
          direto de lá quando a cena precisa de um lugar novo. */}

      {msg && <p className="txt" style={{ marginTop: 16, fontSize: "1rem" }}>{msg}</p>}
    </>
  );
}

function bibleList(label: string, vals: string[] | undefined, chip: React.CSSProperties) {
  if (!vals?.length) return null;
  return (
    <div style={{ display: "flex", gap: 6, flexWrap: "wrap", alignItems: "center" }}>
      <span className="txt" style={{ fontSize: ".7rem", color: "var(--muted)", minWidth: 72 }}>{label}:</span>
      {vals.map((v, k) => <span key={k} style={chip}>{v}</span>)}
    </div>
  );
}

// slug pra nome de arquivo (download): tira acentos/símbolos → kebab-case.
const slug = (s: string) => (s || "personagem").toLowerCase().normalize("NFD").replace(/\p{Diacritic}/gu, "").replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "") || "personagem";

// Botões da fileira do card: todos com a mesma altura dos selects compactos (30px), seja botão
// ou label de upload (2026-12-09, pedido do dono: botões e selects com tamanhos diferentes).
const card = { background: "var(--panel)", border: "1px solid var(--line)", borderRadius: 14, padding: 16 } as const;
