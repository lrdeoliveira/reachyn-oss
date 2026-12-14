"use client";

// 🎬 ABA VÍDEO — a aba ÚNICA de vídeo do estúdio (Vídeo + Vox unificadas em 2026-08-06).
//
// A aba Vox absorveu a aba Vídeo — e não o contrário. O layout que ficou é o do Vox (painel de
// controles + STORYBOARD de beats editáveis em cartões, cena a cena, com timestamps, contador de
// caracteres, player por cena, montador e exportação) porque é ele que põe a revisão no lado
// BARATO: o roteiro custa uma chamada de texto, a peça custa uma imagem + um clipe POR cena.
// A caixa "um prompt → um clipe" da aba Vídeo antiga entregava o vídeo pronto sem nenhum ponto de
// conferência no meio — a peça ruim só se descobria assistindo, depois de paga.
//
// O Vox deixou de ser aba e virou um ESTILO ("📰 Vox — colagem de papel"), com TODA a doutrina do
// formato intacta (preset vox no backend, voxImageDirective/voxMotionPrompt, legenda tipográfica,
// régua de caracteres, motor próprio). Nos outros estilos o pipeline é o GENÉRICO que a aba Vídeo
// sempre usou: sem preset, com o modelo/persona/cor/personagem escolhidos aqui.
//
// Fluxo: Conteúdo → "Gerar Storyboard" (texto, barato, editável) → cena a cena OU "Gerar Filme
// Completo" (o caro). O resultado cai na Galeria.
//
// ⚠️ Precedente seguido: a aba Movies absorvendo a aba Filme (a69638e) — a rota velha vira
// redirect 307 (/vox → /video), o componente legado é DELETADO e o SideNav fica com um item só.

import { ChipEstiloDoCanal, useEstiloDoCanal } from "@/components/studio/EstiloDoCanal";
import { VolumeDaTrilha, volumeDaTrilhaSalvo } from "@/components/VolumeDaTrilha";
import dynamic from "next/dynamic";
import { useRedeDeProtecao } from "@/lib/hooks/useRedeDeProtecao";
import { useEffect, useRef, useState } from "react";
import { Modelo, modeloEscolhido } from "@/components/Modelo";
import { SugerirTemasYoutube } from "@/components/studio/SugerirTemasYoutube";
import { Console, sfetch, type GenModelInfo } from "@/lib/api";
import { useParametroDaUrl } from "@/lib/navegador";
import { useJobs } from "@/lib/jobs";
import { SceneCard, type VoxBeat } from "@/components/video/SceneCard";
import { cartaoGrade } from "@/components/roteiro/cartaoCena";
import { EscolherImagem } from "@/components/EscolherImagem";
import { AbasCriar } from "@/components/AbasCriar";
import { EstiloLegenda, useEstiloLegenda, legendaPayload } from "@/components/EstiloLegenda";
import { nomeModelo, rotuloModelo } from "@/lib/motor";
import { BarraEstilo, categoriaDe, useGruposEstilo } from "@/components/video/BarraEstilo";
import { EscaletaPanel } from "@/components/escaleta/EscaletaPanel";
import { ESTILO_VOX_SEL, resolverEstilo, type EstiloGrupo } from "@/lib/estilos";
import { doPlano, salvarAgora } from "@/lib/roteiro";
import { AudioLines, Captions, Clapperboard, Clock, Cpu, Film, Gem, Image as ImageIcon, ImagePlus, Languages, Link2, Mic, Music, Palette, PenLine, Ratio, Sparkles, UserRound } from "lucide-react";
import { Campo, Etapa, GRADE, ICONE_CARD, SEL, INP } from "@/components/ui/Etapas";
import { gruposDeModelo } from "@/lib/gruposModelo";
import { padraoVideoCatalogo } from "@/lib/premium";
import { NarradorSeletor } from "@/components/NarradorSeletor";
import { CameraLenteCampos } from "@/components/CameraLenteCampos";
import { CAMERA_LENTE_VAZIA, textoCameraLente, type CameraLente } from "@/lib/cameraLente";
import { TAMANHOS_DO_FILME, cenasDoFilme, fraseDoFilme } from "@/lib/tamanhoDoFilme";
import { confirmar } from "@/components/ui/Dialogo";

// O canvas de cenas (React Flow) é pesado e só roda no navegador: carrega sob demanda, quando o
// cliente abre o painel na etapa Montar vídeo.
const RoteiroCanvas = dynamic(() => import("@/components/roteiro/RoteiroCanvas").then((m) => m.RoteiroCanvas), {
  ssr: false, loading: () => <p className="txt" style={{ color: "var(--muted)" }}>Carregando o canvas…</p>,
});

// 🎬 ETAPAS da aba Vídeo (ordem do dono, 2026-12-07): Estilo e direção (barra fixa no topo) →
// Roteiro → Storyboard → Montar vídeo → Filme.
type Etapa = "roteiro" | "storyboard" | "montar" | "filme";
const ETAPAS: { id: Etapa; rotulo: string; dica: string }[] = [
  { id: "roteiro", rotulo: "1 · Roteiro", dica: "O tema, as falas e as fichas (quem, onde, com o quê)" },
  { id: "storyboard", rotulo: "2 · Storyboard", dica: "Um quadro por cena — você aprova antes de animar" },
  { id: "montar", rotulo: "3 · Montar vídeo", dica: "Anima os quadros aprovados e monta o filme" },
  { id: "filme", rotulo: "4 · Filme", dica: "Resultado, texto de publicação e Galeria" },
];

// Um capítulo do roteiro, como o engine devolve e aceita de volta (/v1/beats). Mesmo shape que o
// StudioController::voxBeatsFrom aceita — campo novo do beat entra LÁ também, sempre.
// `script` é a frase FALADA; `image_prompt`/`image_prompt_b` são as DUAS artes do capítulo
// (cada metade da frase ganha a sua); `sfx` volta intacto (acabamento, não roteiro).
// `clip_url` (V2) é o clipe JÁ GERADO desta cena — vem do servidor (story.vox.beats), nunca é
// enviado de volta como campo editável; editar script/ilustração invalida o clipe no servidor.
// O TIPO mora no cartão (SceneCard), que é quem o edita campo a campo.

// 🎙️ Uma voz do provedor, como GET /api/studio/voices devolve (engine /v1/voices → speech.Voice).
export type Voz = { id: string; name: string; gender?: string; accent?: string; language?: string; category?: string };

// Rótulo do narrador na lista: nome + o que distingue uma voz da outra (gênero/sotaque).
export const rotuloVoz = (v: Voz) => {
  const extra = [v.gender, v.accent].map((s) => (s || "").trim()).filter(Boolean).join(" · ");
  return extra ? `${v.name} (${extra})` : v.name;
};

// Mesmo draft compartilhado do Studio: a peça do Vox continua anexando ao rascunho corrente,
// como fazia quando era card — mudar isso agora quebraria o caminho galeria→legenda→publicação.
export const DRAFT_KEY = "reachyn_draft";

// ── Presets das três seções opcionais ────────────────────────────────────────────────────────
// O item "(padrão)" tem valor VAZIO de propósito: vazio = o padrão Vox do engine, intacto.
// Escolher um preset só PREENCHE o campo de texto — o cliente pode editar por cima; o que vai
// pro servidor é sempre o texto do campo, não o preset.
//
// Estilo e Direção vão em INGLÊS porque apendam em prompts de imagem/i2v calibrados em inglês
// (voxImageDirective/voxMotionPrompt); o Roteiro vai em PT-BR porque apenda no prompt de
// segmentação, que é escrito em PT-BR.
const PRESETS_ROTEIRO: [string, string][] = [
  ["Vox clássico (padrão)", ""],
  ["Comercial 15s", "Estruture como um COMERCIAL de 15 segundos: beat 1 = GANCHO de ~2s (uma imagem/número que para o dedo); depois o PROBLEMA (a dor concreta de quem assiste); a SOLUÇÃO (o produto/ideia entrando como resposta direta); a PROVA (número, comparação ou demonstração concreta); e o ÚLTIMO beat = CTA claro e único (uma ação só, dita sem rodeio)."],
];
const PRESETS_ESTILO: [string, string][] = [
  ["Colagem de papel (padrão)", ""],
  ["Paper diorama sépia", "Sepia-toned paper diorama worlds built from aged newspaper: cut-out figures with black censor bars over the eyes, letterpress typography texture on objects, warm sepia and ink-black palette, vintage archival newsprint atmosphere."],
];
// Prontos do estilo COMUM (fora do Vox), 2026-12-10, pedido do dono: "não podemos misturar os dois
// estilos". Antes o campo mostrava os prontos do Vox (colagem de papel) em qualquer estilo.
const PRESETS_ESTILO_COMUM: [string, string][] = [
  ["Nenhum (só o estilo escolhido)", ""],
  ["Luz dourada", "Golden hour sunlight, warm low-angle light, soft long shadows, gentle lens flare, rich warm highlights."],
  ["Noir", "High-contrast film noir lighting, deep shadows, hard side light, moody desaturated tones, subtle haze."],
  ["Cores vivas para redes", "Vibrant saturated colors, bright clean lighting, crisp high detail, punchy contrast made for social feeds."],
  ["Documental", "Natural available light, handheld documentary feel, authentic textures, muted realistic color, no stylization."],
  ["Película 35 mm", "Shot on 35mm film, fine organic grain, soft halation on highlights, slightly faded blacks, natural skin tones."],
];
const PRESETS_DIRECAO: [string, string][] = [
  ["Stop-motion flat lay (padrão)", ""],
  ["Documentário observacional", "Observational documentary pacing: slow, smooth dolly-like drift of the paper elements, long contemplative takes, gentle and unhurried motion — nothing snaps or pops, everything glides."],
];

// 🎨 ESTILO da peça: vem do CATÁLOGO ÚNICO (/api/estilos?kind=video — o mesmo do Clipe rápido), pela
// barra do topo (BarraEstilo). "Vox" é o item `formato-vox` da família Formato: escolhê-lo liga o
// PRESET editorial (motor próprio, segmentação, tipografia); qualquer outro item segue o caminho
// genérico, com a técnica escolhida ao lado.

// Persona de vídeo = direção de estilo escrita por você na aba Prompts (kind=video). Veio da aba
// Vídeo antiga junto com o seletor de Cor (presets "🎨 Cor:" do catálogo de imagem).
type Persona = { id: number; title: string; content: string };

// ⏱️ Duração de UMA cena (s). O Vox é 6 por DOUTRINA — mas aceita 8 desde 2026-08-30, que é o
// beat do Vox Factory (a ferramenta do Google Labs Flow que a casa usa): o teto de 90 caracteres
// de lá sai da MESMA régua de 12,2 c/s, então um roteiro escrito lá cabe aqui sem truncar. Nos
// outros estilos quem manda é o seletor (5|10), o mesmo da aba Vídeo antiga. Os timestamps dos
// cartões derivam daqui.
const DUR_VOX = 6;
const DURACOES_VOX = ["6", "8"];

// 📏 RÉGUA DE LOCUÇÃO — espelha `charsPerSec`/`narrationRespiro`/`beatScriptSize` do engine
// (engine/internal/content/longform.go). MEDIDO em locução PT-BR: ~12,2 caracteres por segundo.
// A cena tem `dur` segundos, menos ~0,6s de respiro (entrada/saída) ⇒ nos 6s do Vox dá 65
// caracteres. Passou disso, a frase NÃO cabe no clipe e o áudio termina cortado no meio.
//
// ⚠️ O engine CORTA o excesso (rede de baixo, determinística) e o StudioController RECUSA a
// montagem com fala maior que o clipe. Esta tela existe pra o usuário não descobrir isso pelo
// vídeo pronto: ele edita o script aqui, então ele vê o contador aqui.
// Mudou a régua no Go? Muda aqui e no PHP junto — são as três metades da mesma verdade.
const CHARS_POR_SEG = 12.2;
const RESPIRO_SEG = 0.6;
export const tetoChars = (dur: number) => Math.max(0, Math.floor((dur - RESPIRO_SEG) * CHARS_POR_SEG));

// Tamanho do script de um beat, medido como o TTS mede (sem espaço em branco nas pontas).
const tamScript = (s: string) => (s || "").trim().length;

// mm:ss a partir de segundos (o filme Vox nunca passa de minutos — hh não existe no formato).
const mmss = (s: number) => `${String(Math.floor(s / 60)).padStart(2, "0")}:${String(Math.floor(s % 60)).padStart(2, "0")}`;

// Intervalo [início–fim] do beat `i` na peça (ordem × duração da cena).
const intervalo = (i: number, dur: number) => `${mmss(i * dur)}–${mmss((i + 1) * dur)}`;

// 📋 SRT → lista de falas, na ordem. O bloco de legenda é `n / hh:mm:ss,mmm --> hh:mm:ss,mmm /
// texto (1+ linhas)`, separado por linha em branco. Só o TEXTO interessa aqui: os tempos do
// arquivo externo são do vídeo de origem, e na montagem quem manda é o início da CENA (o
// ffmpeg-service ancora cada fala em anchor_voice_starts). Fora do formato, cai no TXT.
export function parseSRT(txt: string): string[] {
  return txt
    .replace(/\r/g, "")
    .split(/\n\s*\n/)
    .map((bloco) =>
      bloco
        .split("\n")
        .filter((l) => !/^\d+$/.test(l.trim()) && !l.includes("-->"))
        .join(" ")
        .trim(),
    )
    .filter(Boolean);
}

// Rótulos das redes — mesmo dicionário do compositor NovoPost (Publicar).
const PLATFORM_LABEL: Record<string, string> = {
  linkedin: "LinkedIn", instagram: "Instagram", facebook: "Facebook",
  x: "X / Twitter", twitter: "X / Twitter", youtube: "YouTube", threads: "Threads", tiktok: "TikTok",
  pinterest: "Pinterest", reddit: "Reddit", bluesky: "Bluesky", googlebusiness: "Google Business", blog: "Blog",
};

// ── Design system da casa (app/globals.css) ──────────────────────────────────────────────────
// Esta tela nasceu com estilos inline próprios (moldura de card copiada na mão, borda azul
// #38bdf8, aviso de saldo em rgba vermelho solto, campos com `background: transparent` e
// `var(--text)` — token que NEM EXISTE). Resultado: a /vox não parecia irmã da /galeria ou da
// /publicar. Agora a casca vem das CLASSES prontas (.card/.body/.acts, .btn/.btn.ok/.btn.edit,
// .chip, .err, .empty, .txt, .h1/.sub) e o que sobra de inline usa SÓ tokens — zero hex cru.
//
// `inp` é o mesmo campo do compositor de posts (components/publicar/NovoPost.tsx): o app não tem
// classe de formulário no globals.css, e repetir a MESMA constante é o padrão já adotado nas
// telas do (dash). `sel`/`ta` são ele com o ajuste do controle.
const inp = INP;
export const sel = { ...SEL, width: "auto", maxWidth: "100%", minWidth: 0 } as const;
export const ta = { ...inp, resize: "vertical" } as const;
export const lbl = { color: "var(--muted)", fontSize: ".78rem" } as const;
// Área de arrastar/escolher arquivo — mesma do NovoPost (tokens, sem hex).
export const dropzone = { display: "flex", flexDirection: "column", alignItems: "center", justifyContent: "center", gap: 7, padding: "26px 18px", border: "1px dashed var(--line2)", borderRadius: 12, background: "var(--bg2)", cursor: "pointer", textAlign: "center", transition: ".16s" } as const;

// Uma seção opcional recolhível (ROTEIRO/ESTILO/DIREÇÃO): dropdown de presets que preenche o
// campo + texto livre. Vazio = padrão Vox — a seção fechada não muda nada na peça.
function SecaoExtra({ titulo, dica, presets, valor, onChange, placeholder }: {
  titulo: string; dica: string; presets: [string, string][];
  valor: string; onChange: (v: string) => void; placeholder: string;
}) {
  return (
    <details style={{ background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px" }}>
      <summary className="txt" style={{ cursor: "pointer", fontSize: ".82rem", fontWeight: 600 }}>
        {titulo} <span style={{ color: "var(--muted)", fontWeight: 400 }}>— opcional{valor.trim() ? " · em uso" : ""}</span>
      </summary>
      <p className="txt" style={{ color: "var(--muted)", margin: "8px 0 6px", fontSize: ".76rem" }}>{dica}</p>
      <select
        style={{ ...sel, marginBottom: 6 }}
        value=""
        onChange={(e) => { const p = presets.find(([n]) => n === e.target.value); if (p) onChange(p[1]); }}
        title="Escolher um preset preenche o campo abaixo — dá pra editar por cima."
      >
        <option value="" disabled>Presets…</option>
        {presets.map(([n]) => <option key={n} value={n}>{n}</option>)}
      </select>
      <textarea value={valor} onChange={(e) => onChange(e.target.value)} rows={3} maxLength={2000}
        placeholder={placeholder} style={ta} />
    </details>
  );
}

export function VideoStudio() {
  const jobs = useJobs();
  const [conteudo, setConteudo] = useState("");
  // 📚 Pesquisa do rascunho atual (palavra-chave) e se ela entra como base do roteiro (plano R1).
  const [pesquisa, setPesquisa] = useState("");
  const [usarPesquisa, setUsarPesquisa] = useState(true);
  const [beatsN, setBeatsN] = useState(6);
  // Tamanho do filme final (s). Escolhido, ele decide os beats; 0 = beats digitados à mão.
  const [filmeSeg, setFilmeSeg] = useState(0);
  const [aspect, setAspect] = useState("9:16");
  // 🎬 Etapa aberta (Roteiro → Storyboard → Montar vídeo → Filme). `?etapa=` do endereço escolhe a
  // de entrada (é como /escaleta e /roteiro, agora redirects, caem na etapa certa).
  // Etapa: o clique desta visita; sem clique, ?etapa= da URL; sem nada, o roteiro.
  const [etapaEscolhida, setEtapa] = useState<Etapa | null>(null);
  const etapaDaUrl = useParametroDaUrl("etapa");
  const etapa: Etapa = etapaEscolhida ?? (etapaDaUrl === "roteiro" || etapaDaUrl === "storyboard" || etapaDaUrl === "montar" || etapaDaUrl === "filme" ? etapaDaUrl : "roteiro");
  // 🎨 ESTILO E DIREÇÃO (barra do topo): Técnica | Categoria | Estilo do catálogo único. O Vox é o
  // item `formato-vox` do catálogo — NÃO é mais o padrão ao abrir (decisão do dono, 2026-12-07).
  const [estiloSel, setEstiloSel] = useState("");
  const [tecnica, setTecnica] = useState("cinematografico");
  const [catSel, setCatSel] = useState("");
  const [catalogo, setCatalogo] = useState<EstiloGrupo[]>([]);
  // ⏱️ Duração da cena no estilo genérico (o Vox é 6s por doutrina, sem seletor).
  const [duracao, setDuracao] = useState("5");
  const [lang, setLang] = useState("pt-BR");
  // 🎬 Catálogo de motores de vídeo (só no genérico — o Vox tem motor próprio no servidor).
  const [models, setModels] = useState<GenModelInfo[]>([]);
  const [model, setModel] = useState("");
  // Motor da IMAGEM do quadro (genérico). "" = o servidor escolhe o mais barato que aceita as referências.
  const [imgModel, setImgModel] = useState("");
  const [quality, setQuality] = useState("");
  // Direção escrita (personas kind=video), paleta de cor e personagem da biblioteca — os três
  // vieram inteiros da aba Vídeo antiga.
  const [personas, setPersonas] = useState<Persona[]>([]);
  const [cores, setCores] = useState<Persona[]>([]);
  const [corId, setCorId] = useState("");
  const [chars, setChars] = useState<{ id: number; name: string; base_url?: string | null }[]>([]);
  const [charId, setCharId] = useState("");
  // 🖼️ Imagem-base (i2v): o engine usa a MESMA referência em TODAS as cenas da peça (ver
  // longform.go — `opt.refs()` é lido dentro do laço por beat). O rótulo diz isso: prometer
  // "imagem da primeira cena" seria mentir sobre o que o pipeline faz.
  const [imagemBase, setImagemBase] = useState("");
  // 🔗 Continuidade entre cenas (só fora do Vox): o quadro inicial da cena 2+ é o final da anterior —
  // plano-sequência, sem imagem extra. Padrão LIGADO; viaja com o storyboard (story.vox.encadear).
  const [encadear, setEncadear] = useState(true);
  // 🎨 Estilo do canal: o visual extraído dos vídeos de referência (Paleta de cores) entra na
  // descrição de cada quadro. Lembrado no navegador, como as outras preferências da tela.
  const [estiloDoCanal, alternarEstiloDoCanal] = useEstiloDoCanal();
  // 🎭 Direto do personagem (só motor com ref_video): pula a imagem de cada cena — o clipe sai das
  // imagens do personagem. Mais barato e rápido; perde o checkpoint de aprovar o quadro.
  const [semQuadro, setSemQuadro] = useState(false);
  const [escolhendoBase, setEscolhendoBase] = useState(false);
  // Estilo da legenda QUEIMADA (só no genérico — o Vox tem a tipografia própria do formato).
  const [estiloLegenda, ajustarLegenda] = useEstiloLegenda();
  // A narração CONDUZ o formato, a legenda é o 2º canal da ideia e a trilha sustenta — os três
  // nascem LIGADOS (a doutrina do formato). Desligar é decisão explícita do cliente.
  const [narracao, setNarracao] = useState(true);
  const [legenda, setLegenda] = useState(true);
  const [musica, setMusica] = useState(true);
  const [trilhaDesc, setTrilhaDesc] = useState(""); // clima da trilha; vazio = a padrão do formato
  // 🎙️ NARRADOR — quem lê a peça. "" = padrão da conta (a voz do tenant, que no RedFoxCode é a
  // voz clonada). `vozes` vem do provedor; `vozTenant` é só pra rotular o padrão com o nome dela.
  const [, setVozes] = useState<Voz[]>([]);
  const [voz, setVoz] = useState("");
  const [vozTenant, setVozTenant] = useState("");
  // As três direções opcionais — vazias, a peça é o Vox padrão de sempre.
  const [roteiroExtra, setRoteiroExtra] = useState("");
  const [estiloExtra, setEstiloExtra] = useState("");
  // 🎥 Câmera e lente do filme (só no estilo genérico: o Vox proíbe vocabulário de câmera).
  const [camLente, setCamLente] = useState<CameraLente>(CAMERA_LENTE_VAZIA);
  const [direcaoExtra, setDirecaoExtra] = useState("");
  // Storyboard pra aprovar ANTES de gastar: null = ainda não pediu.
  const [beats, setBeats] = useState<VoxBeat[] | null>(null);
  const [busy, setBusy] = useState<null | "storyboard" | "gerartudo" | "montar" | "cena">(null);
  // 🧩 Canvas de cenas (modo avançado da etapa Montar vídeo): aberto/fechado e a chave que o remonta
  // quando o storyboard é enviado a ele.
  const [canvasEscolhido, setCanvasAberto] = useState<boolean | null>(null);
  const painelDaUrl = useParametroDaUrl("painel");
  const canvasAberto = canvasEscolhido ?? painelDaUrl === "canvas";
  const [canvasKey, setCanvasKey] = useState(0);
  const [escaletaAberta, setEscaletaAberta] = useState(false);
  // 📚 Biblioteca de personagens (a mesma que o seletor da barra lê) ganhou rota própria no Vídeo.
  const [msg, setMsg] = useState<string | null>(null);
  useRedeDeProtecao((m) => { setBusy(null); setMsg("❌ " + m); });
  // 💳 Saldo do provedor. null = não deu pra saber → não mostra nada (mostrar "0" sem ter
  // perguntado assusta à toa e ensina o cliente a ignorar o aviso).
  const [, setSaldo] = useState<number | null>(null);

  const pollRef = useRef<ReturnType<typeof setInterval> | null>(null);

  useEffect(() => {
    sfetch("/api/studio/saldo").then((r) => r.json())
      .then((d) => { if (d?.ok) setSaldo(Number(d.credits)); })
      .catch(() => {});
  }, []);

  // 🎬 Catálogo do estilo genérico: motores de vídeo, personas de direção, paletas de cor e
  // personagens. Tudo veio da aba Vídeo antiga — some daqui = feature que morreu sem decisão.
  useEffect(() => {
    Console.videoModels()
      .then((r) => {
        // Mantém a ordem do catálogo do servidor (vid-grok primeiro). Modelos premium (vid-premium
        // / vid-google-omni) ficam disponíveis só por escolha explícita, nunca como padrão automático.
        const list = r.data ?? [];
        setModels(list);
        const padrao = padraoVideoCatalogo(list);
        if (padrao) setModel((cur) => cur || padrao.slug);
      })
      .catch(() => {});
    sfetch("/api/prompts?kind=video").then((r) => r.json())
      .then((d) => setPersonas(Array.isArray(d) ? d : [])).catch(() => {});
    sfetch("/api/estilos?kind=video").then((r) => r.json())
      .then((j) => { if (j?.ok) setCatalogo(j.grupos || []); }).catch(() => {});
    // Os presets de COR vivem no catálogo de imagem (é onde foram cadastrados), mas direção de
    // cor é texto de direção — vale igual pra vídeo. Reconhecidos pelo prefixo do título.
    sfetch("/api/prompts?kind=image").then((r) => r.json())
      .then((d) => setCores(Array.isArray(d) ? d.filter((x: Persona) => x.title.startsWith("🎨 Cor:")) : [])).catch(() => {});
    sfetch("/api/characters").then((r) => r.json())
      .then((j) => setChars((Array.isArray(j) ? j : j?.data ?? []).map((c: { id: number; name: string; base_url?: string | null }) => ({ id: c.id, name: c.name, base_url: c.base_url }))))
      .catch(() => {});
  }, []);

  // 🎙️ Vozes do provedor + a voz da conta (pra dizer QUAL é o "padrão da conta"). As duas falham
  // caladas de propósito: sem lista o seletor some e a peça sai na voz da conta, como sempre saiu.
  useEffect(() => {
    sfetch("/api/studio/voices").then((r) => r.json())
      .then((d) => { if (d?.ok && Array.isArray(d.voices)) setVozes(d.voices as Voz[]); })
      .catch(() => {});
    sfetch("/api/usage").then((r) => r.json())
      .then((d) => { if (d?.ok) setVozTenant(String(d.voice_id ?? "")); })
      .catch(() => {});
  }, []);

  useEffect(() => {
    const id = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
    if (!id) return;
    sfetch(`/api/studio/draft?id=${id}`).then((r) => r.json()).then((d) => {
      const rs = d?.ok ? d.draft?.research : null;
      if (rs && (rs.summary || rs.brief)) setPesquisa(String(d.draft?.keyword || "pesquisa do rascunho"));
    }).catch(() => {});
  }, []);

  // 💾 Restaura o storyboard salvo (story.vox) ao abrir: o fluxo cena a cena atravessa vários
  // requests e dias — sem isto, um F5 jogava fora o roteiro com cenas já pagas penduradas nele.
  useEffect(() => {
    const draftId = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
    if (!draftId) return;
    sfetch(`/api/studio/draft?id=${draftId}`).then((r) => r.json()).then((d) => {
      const vox = d?.ok ? d.draft?.story?.vox : null;
      if (!vox?.beats?.length) return;
      setBeats(vox.beats as VoxBeat[]);
      if (vox.tema) setConteudo(String(vox.tema));
      if (vox.aspect === "16:9" || vox.aspect === "9:16") setAspect(vox.aspect);
      if (vox.voice_id) setVoz(String(vox.voice_id));
      if (vox.style === "vox") setEstiloSel(ESTILO_VOX_SEL);
      else {
        if (vox.style) setTecnica(String(vox.style));
        if (vox.estilo_id) setEstiloSel(`e:${vox.estilo_id}`);
      }
      if (Array.isArray(vox.char_ids) && vox.char_ids[0]) setCharId(String(vox.char_ids[0]));
      if (vox.img_base) setImagemBase(String(vox.img_base));
      if (vox.encadear === false) setEncadear(false);
      if (vox.sem_quadro === true) setSemQuadro(true);
      setEtapa((e) => ((e ?? "roteiro") === "roteiro" && !new URLSearchParams(window.location.search).get("etapa") ? "storyboard" : e));
      if (vox.model) setModel(String(vox.model));
      if (vox.image_model) setImgModel(String(vox.image_model));
      if (["5", "6", "8", "10"].includes(String(vox.duration))) setDuracao(String(vox.duration));
      // Só no Vox o `style_extra` é o TEXTO do campo; no genérico ele é a craft inteira
      // (persona + cor + texto livre), que recolocar no campo duplicaria a direção.
      if (vox.style === undefined || vox.style === "vox") {
        if (vox.style_extra) setEstiloExtra(String(vox.style_extra));
        if (vox.direction_extra) setDirecaoExtra(String(vox.direction_extra));
      }
      setMsg("💾 Storyboard salvo restaurado — continue de onde parou.");
    }).catch(() => {});
  }, []);

  // Encerra o polling ao desmontar (o JobCenter continua avisando; só a atualização inline para).
  useEffect(() => () => { if (pollRef.current) clearInterval(pollRef.current); }, []);

  const clampBeats = (n: number) => Math.min(12, Math.max(2, Math.round(n) || 6));

  // ── Derivados do ESTILO — é o seletor que decide o pipeline inteiro ─────────────────────────
  const ehVox = estiloSel === ESTILO_VOX_SEL;
  // Entrar ou sair do Vox limpa a direção extra: o texto escrito para um não vale no outro
  // (colagem de papel no Cinematográfico, ou luz de cinema na colagem do Vox).
  function trocarEstilo(v: string) {
    if ((v === ESTILO_VOX_SEL) !== ehVox) { setEstiloExtra(""); setDirecaoExtra(""); }
    setEstiloSel(v);
  }
  const gruposEstilo = useGruposEstilo(catalogo, personas);
  const categoria = categoriaDe(gruposEstilo, estiloSel, catSel);
  // O que o engine entende: "vox" liga o preset; senão é a técnica (slug de vídeo) escolhida.
  const estilo = ehVox ? "vox" : tecnica;
  // Estilo do catálogo (e:<id>) → id que o servidor resolve; persona do cliente (p:<id>) → o TEXTO
  // dela entra na direção composta (craftGenerico). Vox não manda estilo_id (é o preset).
  const estiloResolvido = resolverEstilo(estiloSel, catalogo, tecnica);
  const personaDoEstilo = estiloSel.startsWith("p:") ? personas.find((x) => String(x.id) === estiloSel.slice(2))?.content : undefined;
  // Duração da cena: 6s fixos no Vox (doutrina do formato), o seletor nos outros estilos.
  // No Vox a escolha é 6 ou 8; qualquer outro valor (o "5" do genérico, por exemplo) volta pra
  // doutrina do formato em vez de virar clipe com teto de fala errado.
  const durCena = ehVox ? (DURACOES_VOX.includes(duracao) ? Number(duracao) : DUR_VOX) : (Number(duracao) || 5);
  const MAX_CHARS = tetoChars(durCena);
  const beatsDoFilme = filmeSeg ? cenasDoFilme(filmeSeg, durCena) : null;
  const nBeats = beatsDoFilme ?? clampBeats(beatsN);
  const modeloAtual = models.find((m) => m.slug === model);
  const qualities = modeloAtual?.qualities ?? [];
  // 🎨 A DIREÇÃO do estilo genérico vira UM texto (o engine recebe craft, não slug): persona
  // escrita + paleta de cor + o texto livre da seção 🎨 Estilo. Fonte ÚNICA: é este mesmo texto
  // que vai no filme inteiro E que é salvo com o storyboard pra a cena avulsa reusar — se os dois
  // divergirem, a cena regerada sai com outra cara no meio da peça.
  const craftGenerico = [
    personaDoEstilo,
    cores.find((x) => String(x.id) === corId)?.content,
    estiloExtra.trim() || undefined,
    textoCameraLente(camLente) || undefined,
  ].filter(Boolean).join("\n\n");

  // ✅ Escreve SÓ o storyboard (texto, barato) pra revisão. Não gera imagem nem clipe.
  async function gerarStoryboard() {
    if (!conteudo.trim()) return setMsg("❌ Escreva o conteúdo antes.");
    setBusy("storyboard"); setMsg(null);
    try {
      const r = await sfetch("/api/studio/vox-roteiro", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          prompt: conteudo, scenes: nBeats, aspect, lang,
          // 🎨 O estilo decide a segmentação: "vox" pede o preset editorial (voxBeatSystem, duas
          // ilustrações por beat); qualquer outro cai na segmentação genérica de sempre.
          style: estilo || "", duration: String(durCena),
          ...(roteiroExtra.trim() ? { script_rules: roteiroExtra.trim() } : {}),
          textModel: modeloEscolhido("text") || undefined,
          // 📚 Pesquisa do rascunho como base factual do roteiro (só se o cliente deixou marcado).
          ...(usarPesquisa && pesquisa ? { draftId: Number(localStorage.getItem(DRAFT_KEY)) } : {}),
        }),
      });
      const d = await r.json();
      if (!d.ok) { setMsg("❌ " + d.error); return; }
      const semLastro: string[] = Array.isArray(d.fatos_sem_lastro) ? d.fatos_sem_lastro : [];
      const novos = d.beats as VoxBeat[];
      setBeats(novos);
      // 💾 Persiste já: storyboard novo derruba clip_url de cena cujo texto mudou (regra do
      // servidor) e sobrevive a F5. O retorno traz os beats com os clipes preservados.
      const salvo = await salvarStoryboard(novos);
      if (salvo) setBeats(salvo);
      setMsg(semLastro.length
        ? `⚠️ Storyboard pronto, mas confira os fatos: ${semLastro.slice(0, 4).map((x) => `“${x}”`).join(", ")} não ${semLastro.length > 1 ? "aparecem" : "aparece"} na pesquisa.`
        : `✅ Storyboard pronto${d.com_pesquisa ? " com base na pesquisa" : ""} — leia, ajuste o que quiser e gere o filme (inteiro ou cena a cena).`);
    } catch (e) { setMsg("❌ " + (e as Error).message); } finally { setBusy(null); }
  }

  // Edita UM campo de UM capítulo — corrigir uma frase é mais barato que pedir outro roteiro.
  function editarBeat(i: number, campo: keyof VoxBeat, valor: string) {
    setBeats((bs) => bs && bs.map((b, k) => (k === i ? { ...b, [campo]: valor } : b)));
  }

  // 💾 Salva o storyboard no rascunho (story.vox). O servidor preserva quadro/aprovação/clipe por
  // índice quando o que os originou não mudou — e derruba quando mudou (quadro de ilustração
  // velha é mentira). Devolve os beats como ficaram salvos ou null em erro.
  async function salvarStoryboard(bs: VoxBeat[]): Promise<VoxBeat[] | null> {
    const draftId = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
    const r = await sfetch("/api/studio/vox-storyboard", {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        draftId, beats: bs, tema: conteudo, aspect,
        // 🎙️ O narrador vai JUNTO do storyboard (o servidor valida e grava em story.vox) — o
        // fluxo atravessa dias e a peça tem de sair na voz que estava na tela na aprovação.
        voice_id: voz,
        ...(modeloEscolhido("audio") ? { audioModel: modeloEscolhido("audio") } : {}),
        // 🎨 Estilo/motor/duração viajam COM o storyboard: a cena regerada daqui a dois dias tem
        // de sair no mesmo estilo e no mesmo motor, senão a emenda aparece na montagem.
        style: estilo, model: ehVox ? "" : model, duration: String(durCena),
        // No Vox é a direção de ARTE extra do formato; no genérico é a craft inteira (persona +
        // cor + texto livre) — é o que a geração cena a cena lê de volta.
        vox_style_extra: ehVox ? estiloExtra.trim() : craftGenerico,
        vox_direction_extra: ehVox ? direcaoExtra.trim() : "",
        // 🎬 O que o GERADOR ÚNICO de cena lê: o estilo do catálogo (a direção é resolvida no
        // servidor pelo id), o personagem da biblioteca (trava de identidade + imagem de
        // referência por cena) e a imagem base.
        ...(!ehVox && estiloResolvido.estiloId ? { estilo_id: estiloResolvido.estiloId } : {}),
        char_ids: !ehVox && charId ? [Number(charId)] : [],
        img_base: !ehVox ? imagemBase : "",
        image_model: !ehVox ? imgModel : "",
        encadear: !ehVox ? encadear : true,
        ...(!ehVox && estiloDoCanal ? { estilo_do_canal: true } : {}),
        sem_quadro: !ehVox && semQuadro && !!models.find((m) => m.slug === model)?.ref_video,
      }),
    });
    const d = await r.json();
    if (!d.ok) { setMsg("❌ " + d.error); return null; }
    if (d.draftId && typeof window !== "undefined") localStorage.setItem(DRAFT_KEY, String(d.draftId));
    return (d.vox?.beats as VoxBeat[]) ?? null;
  }

  // 📏 Capítulos cujo script não cabe na cena (ver MAX_CHARS). Devolve os NÚMEROS visíveis na
  // tela (1-based), pra a mensagem apontar a linha que o usuário tem de mexer.
  const beatsEstourados = (bs: VoxBeat[]) =>
    bs.map((b, i) => (tamScript(b.script) > MAX_CHARS ? i + 1 : 0)).filter(Boolean);

  // ── 🎬 GERADOR ÚNICO DE CENA — quadro → aprovar → animar ─────────────────────────────────────
  // A cena é a unidade. Os três passos chamam o MESMO servidor (CenaController) que o "Gerar tudo"
  // usa: não existe mais um pipeline de filme separado.

  // Salva o storyboard como está (edições contam) e devolve o draftId — todo passo parte disto.
  async function prepararCena(): Promise<string | null> {
    if (!beats) return null;
    const salvos = await salvarStoryboard(beats);
    if (!salvos) return null;
    setBeats(salvos);
    return typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
  }

  async function chamarCena(rota: string, corpo: Record<string, unknown>, aviso: string): Promise<boolean> {
    const draftId = await prepararCena();
    if (!draftId) return false;
    const r = await sfetch(`/api/studio/${rota}`, {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ draftId, ...corpo }),
    });
    const d = await r.json();
    if (!d.ok) { setMsg("❌ " + (d.error ?? "Não foi possível gerar.")); void sincronizar(); return false; }
    const avisos = Array.isArray(d.avisos) && d.avisos.length ? "\n⚠️ " + (d.avisos as string[]).join("\n⚠️ ") : "";
    setMsg(aviso + avisos);
    await sincronizar();
    iniciarPolling();
    return true;
  }

  async function gerarQuadro(i: number) {
    if (!beats) return;
    setBusy("cena"); setMsg(null);
    try { await chamarCena("cena-quadro", { index: i }, `🖼️ Quadro da cena ${i + 1} em geração — aparece no cartão em instantes. Confira e aprove antes de animar.`); }
    catch (e) { setMsg("❌ " + (e as Error).message); } finally { setBusy(null); }
  }

  async function aprovarQuadro(i: number, aprovado: boolean) {
    setBusy("cena"); setMsg(null);
    try {
      const draftId = await prepararCena();
      if (!draftId) return;
      const r = await sfetch("/api/studio/cena-aprovar", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ draftId, index: i, approved: aprovado }),
      });
      const d = await r.json();
      if (!d.ok) return setMsg("❌ " + d.error);
      setBeats((bs) => bs && bs.map((b, k) => (k === i ? { ...b, frame_ok: aprovado } : b)));
    } catch (e) { setMsg("❌ " + (e as Error).message); } finally { setBusy(null); }
  }

  async function animarCena(i: number) {
    if (!beats) return;
    // Barra ANTES de gastar: o engine corta o excesso e a cena sairia com a frase encurtada
    // sem o usuário saber. Aqui ele decide o que cortar — é o texto dele.
    if (tamScript(beats[i].script) > MAX_CHARS) {
      return setMsg(`❌ Capítulo ${i + 1}: a frase tem ${tamScript(beats[i].script)} caracteres e só cabem ${MAX_CHARS} nos ${durCena}s da cena — encurte antes de animar (senão a narração sai cortada no meio).`);
    }
    setBusy("cena"); setMsg(null);
    try { await chamarCena("vox-cena", { index: i }, `🎬 Cena ${i + 1} em animação — o player aparece aqui quando ficar pronta (alguns minutos).`); }
    catch (e) { setMsg("❌ " + (e as Error).message); } finally { setBusy(null); }
  }

  // 🚀 GERAR TUDO — NÃO é outro pipeline: enfileira as mesmas etapas, cena a cena, para o que está
  // pendente (quadro → aprovação do lote → animação), com pré-voo de crédito do conjunto no
  // servidor. Cena com quadro aguardando aprovação fica de fora (o cliente decide aquela).
  async function gerarTudo() {
    if (!beats) return setMsg("❌ Gere o storyboard antes.");
    const fora = beatsEstourados(beats);
    if (fora.length) {
      return setMsg(`❌ ${fora.length === 1 ? "O capítulo" : "Os capítulos"} ${fora.join(", ")} ${fora.length === 1 ? "tem frase" : "têm frases"} maior${fora.length === 1 ? "" : "es"} que ${MAX_CHARS} caracteres — não cabe nos ${durCena}s da cena e a narração sairia cortada. Encurte antes de gerar tudo.`);
    }
    if (!(await confirmar("Gerar tudo: o lote gera os quadros (início e fim) de cada cena pendente, APROVA os quadros novos por você e anima cada uma, uma a uma. Quadros que você já gerou e ainda não aprovou ficam de fora. Para revisar quadro a quadro, use os botões de cada cena. Continuar?"))) return;
    setBusy("gerartudo"); setMsg(null);
    try {
      const draftId = await prepararCena();
      if (!draftId) return;
      const r = await sfetch("/api/studio/cena-gerar-tudo", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ draftId }),
      });
      const d = await r.json();
      if (!d.ok) { setMsg("❌ " + d.error); return; }
      const avisos = Array.isArray(d.avisos) && d.avisos.length ? "\n⚠️ " + (d.avisos as string[]).join("\n⚠️ ") : "";
      setMsg(`🚀 ${d.message}${avisos}`);
      await sincronizar();
      if (d.enfileiradas > 0) iniciarPolling();
    } catch (e) { setMsg("❌ " + (e as Error).message); } finally { setBusy(null); }
  }

  // Relê o rascunho e traz pra tela o que o SERVIDOR escreveu em cada cena (quadro, aprovação,
  // clipe, geração em curso) — o texto que você está editando fica como está. Devolve se ainda
  // há cena em geração.
  // `null` = não deu para ler agora (rede, sessão): NÃO é "acabou". Quem chama decide o que fazer.
  async function sincronizar(): Promise<boolean | null> {
    const draftId = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
    if (!draftId) return false;
    const d = await sfetch(`/api/studio/draft?id=${draftId}`).then((x) => (x.ok ? x.json() : null)).catch(() => null);
    if (!d?.ok) return null;
    const remotos = d.draft?.story?.vox?.beats as VoxBeat[] | null | undefined;
    if (!remotos) return false;
    setBeats((bs) => bs && bs.map((b, i) => (remotos[i]
      ? { ...b, frame_url: remotos[i].frame_url, frame_b_url: remotos[i].frame_b_url, frame_fim_url: remotos[i].frame_fim_url, frame_encadeado: remotos[i].frame_encadeado, frame_ok: remotos[i].frame_ok, clip_url: remotos[i].clip_url, pendente: remotos[i].pendente ?? null }
      : b)));
    return remotos.some((b) => b.pendente && Date.now() / 1000 - Number(b.pendente.em) < 1500);
  }

  // Polling enquanto houver cena em geração. Um intervalo só pra todas; para quando nenhuma está
  // pendente. Teto de ~40 min (um lote de várias cenas leva minutos por cena) — geração presa não
  // deve pollar pra sempre (a mídia ainda entra na Galeria; só a atualização inline desiste).
  function iniciarPolling() {
    if (pollRef.current) return; // já rodando
    let n = 0, falhas = 0, lendo = false;
    pollRef.current = setInterval(async () => {
      if (lendo) return; // a leitura anterior ainda não voltou: não empilha outra
      lendo = true;
      n++;
      const aindaGerando = await sincronizar().finally(() => { lendo = false; });
      // Falha de leitura (rede caiu, sessão expirou) NÃO é "concluída": antes o laço parava aqui e
      // a tela dizia "✅ Geração concluída" com as cenas ainda gerando. Segue tentando e avisa.
      if (aindaGerando === null) {
        falhas++;
        if (falhas === 3) setMsg("⚠️ Sem resposta do servidor agora — a geração continua lá; sigo tentando atualizar esta tela.");
        if (n <= 300) return;
      } else falhas = 0;
      if (!aindaGerando || n > 300) {
        if (pollRef.current) { clearInterval(pollRef.current); pollRef.current = null; }
        setMsg(aindaGerando !== false
          ? "⏳ Está demorando — o que sair aparece na Galeria; recarregue a página em alguns minutos."
          : "✅ Geração concluída — confira os quadros e os clipes e, quando todas as cenas estiverem no ponto, monte o vídeo.");
      }
    }, 8000);
  }

  // 🎬 MONTAGEM FINAL (única): concatena as cenas PRONTAS na ordem do storyboard
  // (/api/studio/vox-montar → /v1/filmassemble). Voz ancorada por cena + legenda + trilha; no Vox
  // a legenda sai com a tipografia animada do formato.
  async function montarCenas() {
    const prontos = (beats ?? []).filter((b) => b.clip_url);
    if (prontos.length < 2) return setMsg("❌ Anime ao menos 2 cenas antes de montar.");
    setBusy("montar"); setMsg(null);
    try {
      const draftId = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
      let before = 0;
      if (draftId) {
        const rr = await sfetch(`/api/studio/draft?id=${draftId}`).then((x) => x.json()).catch(() => null);
        if (rr?.ok) before = (rr.draft.media || []).length;
      }
      const r = await sfetch("/api/studio/vox-montar", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          draftId, clipUrls: prontos.map((b) => b.clip_url), aspect, music: musica, musicVolume: volumeDaTrilhaSalvo(), ...(musica && trilhaDesc.trim() ? { musicPrompt: trilhaDesc.trim() } : {}), style: estilo,
          // 🎙️ As cenas saem MUDAS (o clipe não narra) — a voz entra na montagem, ancorada por
          // cena, com a fala do próprio storyboard.
          ...(narracao
            ? {
                narration: true,
                scripts: prontos.map((b) => b.script.trim()),
                durations: prontos.map(() => durCena),
                ...(voz ? { voice_id: voz } : {}),
                ...(modeloEscolhido("audio") ? { audioModel: modeloEscolhido("audio") } : {}),
                ...(legenda ? { subtitles: true, ...(ehVox ? {} : legendaPayload(estiloLegenda)) } : {}),
              }
            : {}),
        }),
      });
      const d = await r.json();
      if (!d.ok) return setMsg("❌ " + d.error);
      if (d.draftId && typeof window !== "undefined") localStorage.setItem(DRAFT_KEY, String(d.draftId));
      setMsg("🎬 Montando o filme com as cenas prontas — aparece na Galeria em alguns minutos.");
      setEtapa("filme");
      jobs.registerJob({ type: "draft-media", draftId: Number(d.draftId || draftId), baseline: before, href: "/galeria", label: `🎬 Cenas — ${conteudo.slice(0, 40)}` });
    } catch (e) { setMsg("❌ " + (e as Error).message); } finally { setBusy(null); }
  }

  // 🧩 Leva o storyboard para o CANVAS DE CENAS (modo avançado da etapa Montar vídeo): cada cena
  // vira um nó com quadro e clipe já gerados aqui. O canvas segue com os mesmos refs/identidade.
  async function abrirNoCanvas() {
    if (!beats) return;
    const doc = doPlano(conteudo.slice(0, 80) || "Storyboard", beats.map((b) => ({
      title: b.caption, frame_prompt: b.image_prompt, voiceover: b.script,
    })), undefined, aspect, ehVox ? String(durCena) : "5");
    doc.nodes = doc.nodes.map((n, i) => ({
      ...n, data: { ...n.data, imageUrl: beats[i].frame_url, clipUrl: beats[i].clip_url, estilo: ehVox ? "colagem" : "realista" },
    }));
    if (!(await confirmar("Isto substitui o grafo salvo do canvas por este storyboard. Continuar?", { perigo: true, confirmar: "Substituir" }))) return;
    salvarAgora(doc);
    setCanvasKey((k) => k + 1);
    setCanvasAberto(true);
  }

  // ── ⏱️ Roteiro com timestamps — pra sincronizar edição externa e descrição de vídeo ────────
  const [copiado, setCopiado] = useState<"" | "roteiro" | "capitulos">("");
  // [00:00–00:06] frase — o formato de conferência/edição (intervalo completo).
  const roteiroComTimestamps = (bs: VoxBeat[]) =>
    bs.map((b, i) => `[${intervalo(i, durCena)}] ${b.script.trim()}`).join("\n");
  // Capítulos do YouTube usam SÓ o início e o título curto (caption); a 1ª linha TEM de ser
  // 00:00 — regra do próprio YouTube pra ativar os capítulos.
  const capitulosYouTube = (bs: VoxBeat[]) =>
    bs.map((b, i) => `${mmss(i * durCena)} ${(b.caption || b.script).trim()}`).join("\n");
  async function copiar(texto: string, qual: "roteiro" | "capitulos") {
    try {
      await navigator.clipboard.writeText(texto);
      setCopiado(qual);
      setTimeout(() => setCopiado(""), 2000);
    } catch { setMsg("❌ Não deu pra copiar — selecione o texto e copie na mão."); }
  }

  // ── ✍️ TEXTO DE PUBLICAÇÃO — copy por rede a partir do tema+roteiro do Vox ──────────────────
  // Mesmo mecanismo do compositor NovoPost/aba Conteúdo: POST /api/studio/text {draftId,
  // platform}. O draft é o do storyboard salvo (o voxStoryboard grava keyword = tema, que é de
  // onde o /v1/text tira o assunto).
  const [redes, setRedes] = useState<string[]>([]);          // redes conectadas
  const [redesSel, setRedesSel] = useState<string[]>([]);    // redes escolhidas pra copy
  const [textos, setTextos] = useState<Record<string, string>>({});
  const [textoBusy, setTextoBusy] = useState<string | null>(null); // "all" | plataforma

  useEffect(() => {
    sfetch("/api/connections").then((r) => r.json()).then((d) => {
      if (d.ok) setRedes(Array.from(new Set(((d.accounts ?? []) as { platform: string }[]).map((a) => a.platform))));
    }).catch(() => {});
  }, []);

  async function gerarTextoDe(draftId: string, platform: string): Promise<string> {
    const r = await sfetch("/api/studio/text", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, platform, textModel: modeloEscolhido("text") || undefined }) });
    const d = await r.json();
    if (!d.ok || !String(d.post || "").trim()) throw new Error(d.error || `não foi possível gerar o texto de ${PLATFORM_LABEL[platform] ?? platform}`);
    return String(d.post).trim();
  }

  // Gera a copy das redes escolhidas (sequencial: cada geração é cobrada e o endpoint tem
  // throttle por minuto — rajada paralela só colecionaria 429). Exige storyboard salvo: é ele
  // que garante draft com keyword = tema (sem tema o redator não tem em que se apoiar).
  async function gerarTextos() {
    if (redesSel.length === 0) return setMsg("❌ Escolha ao menos uma rede pra gerar o texto.");
    setTextoBusy("all"); setMsg(null);
    try {
      let draftId = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
      if (!draftId || !beats) {
        if (!beats) return setMsg("❌ Gere (ou restaure) o storyboard antes — a copy nasce do tema+roteiro.");
        const salvos = await salvarStoryboard(beats);
        if (!salvos) return;
        draftId = localStorage.getItem(DRAFT_KEY);
      }
      for (const p of redesSel) {
        const post = await gerarTextoDe(String(draftId), p);
        setTextos((t) => ({ ...t, [p]: post }));
      }
      setMsg("✅ Textos gerados — revise antes de publicar (a IA inventa número com confiança).");
    } catch (e) { setMsg("❌ " + (e as Error).message); } finally { setTextoBusy(null); }
  }

  // ↻ Regenera SÓ uma rede — as outras ficam como estão.
  async function regerarTexto(p: string) {
    const draftId = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
    if (!draftId) return setMsg("❌ Gere o storyboard antes.");
    setTextoBusy(p); setMsg(null);
    try {
      const post = await gerarTextoDe(draftId, p);
      setTextos((t) => ({ ...t, [p]: post }));
    } catch (e) { setMsg("❌ " + (e as Error).message); } finally { setTextoBusy(null); }
  }

  const anyBusy = busy !== null;

  // ✨ NOVO — zera a criação e devolve a aba ao estado de tela em branco.
  //
  // Sem isto, a única forma de começar outra peça era recarregar a página: o storyboard aprovado,
  // os clipes da fila e as direções escritas ficavam na tela e entravam, sem querer, na peça
  // seguinte. Um storyboard velho sobrevivendo à troca de assunto não é sujeira visual — é a peça
  // errada sendo gerada e cobrada.
  //
  // O que NÃO se perde de propósito: catálogos carregados do servidor (motores, personas, cores,
  // personagens, vozes, saldo) e as preferências de formato/estilo/idioma/narrador. São a bancada
  // de trabalho, não o conteúdo; quem começa uma peça nova quer a mesma bancada.
  async function novo() {
    if ((beats?.length || conteudo.trim()) && !(await confirmar("Limpar esta criação e começar do zero? O storyboard e os clipes desta tela serão descartados.", { perigo: true, confirmar: "Limpar" }))) {
      return;
    }
    // 🧹 O RASCUNHO em si. Sem isto o "Novo" seria cosmético: a tela limpava, mas o próximo
    // storyboard era gravado NO MESMO draft (salvarStoryboard reusa o DRAFT_KEY), então a peça
    // nova nascia dentro da anterior — herdando mídia, story.vox e histórico dela.
    if (typeof window !== "undefined") localStorage.removeItem(DRAFT_KEY);
    // ⏹️ E o polling das cenas, que escreve em setBeats: deixá-lo vivo repovoaria o storyboard
    // que acabamos de limpar, com os beats do rascunho antigo.
    if (pollRef.current) { clearInterval(pollRef.current); pollRef.current = null; }

    setConteudo("");
    setBeats(null);
    setEtapa("roteiro");
    setEstiloSel(""); setCharId("");
    setImagemBase("");
    setRoteiroExtra(""); setEstiloExtra(""); setDirecaoExtra("");
    setMsg(null);
    if (typeof window !== "undefined") window.scrollTo({ top: 0, behavior: "smooth" });
  }

  const prontos = beats ? beats.filter((b) => b.clip_url).length : 0;
  const algumaGerando = !!beats?.some((b) => b.pendente);
  const podeMontar = prontos >= 2 && !algumaGerando;

  return (
    <>
      <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 12, flexWrap: "wrap" }}>
        <h1 className="h1" style={{ margin: 0 }}>🎬 Vídeo</h1>
        <button type="button" className="btn edit sm"
          onClick={novo} disabled={anyBusy}
          title={anyBusy ? "Espere a geração terminar" : "Limpar esta criação e começar do zero"}>
          ✨ Novo
        </button>
      </div>
      <p className="sub">
        Defina o <b>estilo e a direção</b>, escreva o <b>roteiro</b>, aprove um <b>quadro por cena</b> e só então anime e
        monte o vídeo — o barato primeiro, o caro só com o que você aprovou.
      </p>

      {/* 🎨 ESTILO E DIREÇÃO — a barra do TOPO, antes de qualquer botão de gerar. O estilo decide o
          resto: o Vox liga o preset inteiro (motor próprio, tipografia) e esconde o que ele ignora. */}
      <article className="card">
        <div className="body" style={{ gap: 18 }}>
        <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
          <span style={{ ...ICONE_CARD, background: "rgba(124,58,237,.18)", color: "#a78bfa" }}><Palette size={18} /></span>
          <strong style={{ fontSize: "1.02rem" }}>Estilo e direção{ehVox ? " · Vox" : ""}</strong>
        </div>

        {/* Ordem de criação (2026-12-10, pedido do dono): estilo → motores → formato → visual →
            som → direção extra. O estilo vem primeiro porque decide o resto (o Vox esconde os
            controles que ignora). */}
        <Etapa n={1} icone={Sparkles} titulo="Estilo" ajuda="Decide o resto da peça">
          <BarraEstilo grupos={gruposEstilo} tecnica={tecnica} onTecnica={setTecnica}
            categoria={categoria} onCategoria={(c) => { trocarEstilo(""); setCatSel(c); }}
            estiloSel={estiloSel} onEstilo={trocarEstilo} travado={anyBusy} />
        </Etapa>

        {!ehVox && (
          <Etapa n={2} icone={Cpu} titulo="Motores" ajuda="O quadro de cada cena é aprovado antes de animar">
            <div style={GRADE}>
              {models.length > 0 && (
                <Campo icone={Clapperboard} rotulo="Motor do vídeo" largo>
                  <select value={model} onChange={(e) => { setModel(e.target.value); setQuality(""); }} style={SEL}>
                    {/* Separados por onde rodam, como nos seletores de Imagem e do Personagem. */}
                    {gruposDeModelo(models, nomeModelo).map(([grupo, itens]) => (
                      <optgroup key={grupo} label={grupo}>
                        {itens.map((m) => (
                          <option key={m.slug} value={m.slug}>
                            {rotuloModelo(m)}{m.cost_credits != null ? ` · ${m.cost_credits} cr` : ""}{m.is_unstable ? " ⚠️" : ""}
                          </option>
                        ))}
                      </optgroup>
                    ))}
                  </select>
                </Campo>
              )}
              {qualities.length > 0 && (
                <Campo icone={Gem} rotulo="Resolução">
                  <select value={quality} onChange={(e) => setQuality(e.target.value)} style={SEL}>
                    <option value="">Padrão</option>
                    {qualities.map((q) => <option key={q.key} value={q.key}>{q.label}</option>)}
                  </select>
                </Campo>
              )}
            </div>
            <div style={{ display: "flex", flexDirection: "column", gap: 5 }}>
              <span className="txt" style={{ display: "inline-flex", alignItems: "center", gap: 5, color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}><ImageIcon size={12} /> Motor do quadro</span>
              <Modelo kind="image" value={imgModel} onChange={setImgModel} comRef={!!charId || !!imagemBase}
                title="A imagem de cada cena, aprovada antes de animar" />
            </div>
            <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
              <ChipEstiloDoCanal ligado={estiloDoCanal} alternar={alternarEstiloDoCanal} disabled={anyBusy} onde="a descrição de cada quadro" />
              {!!models.find((m) => m.slug === model)?.last_frame && (
                <button type="button" disabled={anyBusy} onClick={() => setEncadear((v) => !v)} className={encadear ? "chip on" : "chip"}
                  title="Ligada: o quadro inicial de cada cena é o quadro final da anterior (plano-sequência, sem imagem extra) e as cenas geram em ordem. Desligada: cada cena tem o seu par de quadros.">
                  <Link2 size={14} /> Continuidade entre cenas{encadear ? " ✓" : ""}
                </button>
              )}
              {!!models.find((m) => m.slug === model)?.ref_video && (
                <button type="button" disabled={anyBusy} onClick={() => setSemQuadro((v) => !v)} className={semQuadro ? "chip on" : "chip"}
                  title="Ligado: o clipe de cada cena sai direto das imagens do personagem (e da imagem base), sem gerar nem aprovar o quadro antes. Mais rápido e mais barato; a cena que já tem quadro continua partindo dele. Precisa de um personagem com imagem-base.">
                  <UserRound size={14} /> Direto do personagem{semQuadro ? " ✓" : ""}
                </button>
              )}
            </div>
          </Etapa>
        )}

        <Etapa n={ehVox ? 2 : 3} icone={Film} titulo="Formato e tempo">
          <div style={GRADE}>
            <Campo icone={Ratio} rotulo="Formato">
              <select value={aspect} onChange={(e) => setAspect(e.target.value)} style={SEL} title="Proporção da peça">
                <option value="9:16">9:16 vertical</option>
                <option value="16:9">16:9 horizontal</option>
              </select>
            </Campo>
            <Campo icone={Clock} rotulo="Duração da cena">
            <select value={ehVox ? String(durCena) : duracao} onChange={(e) => setDuracao(e.target.value)} style={SEL}
              title="Quantos segundos cada cena dura. É dela que sai o teto de caracteres da fala.">
              {ehVox ? (
                <>
                  {/* 6s = a doutrina do formato (o clipe testado). 8s = o beat do Vox Factory
                      (Google Labs), pra um roteiro escrito lá caber aqui sem truncar a fala. */}
                  <option value="6">6 segundos (padrão Vox)</option>
                  <option value="8">8 segundos (padrão Vox Factory)</option>
                </>
              ) : (
                <>
                  <option value="5">5 segundos</option>
                  <option value="10">10 segundos</option>
                </>
              )}
            </select>
            </Campo>
            <Campo icone={Languages} rotulo="Idioma">
              <select value={lang} onChange={(e) => setLang(e.target.value)} style={SEL} title="Idioma do roteiro e da narração. Em inglês, o narrador passa a ser uma voz de inglês.">
                <option value="pt-BR">Português</option>
                <option value="en-US">Inglês (roteiro e narração)</option>
              </select>
            </Campo>
          </div>
        </Etapa>

        {!ehVox && (
          <Etapa n={4} icone={Palette} titulo="Visual" ajuda="Paleta, personagem e referência fixa">
            <div style={GRADE}>
              {cores.length > 0 && (
                <Campo icone={Palette} rotulo="Cor">
                  <select value={corId} onChange={(e) => setCorId(e.target.value)} style={SEL}
                    title="Paleta cinematográfica — combina com a direção escolhida">
                    <option value="">Sem paleta</option>
                    {cores.map((c) => <option key={c.id} value={String(c.id)}>{c.title.replace("🎨 Cor: ", "")}</option>)}
                  </select>
                </Campo>
              )}
              {chars.length > 0 && (
                <Campo icone={UserRound} rotulo="Personagem">
                  <select value={charId} onChange={(e) => setCharId(e.target.value)} style={SEL}
                    title="Injeta o IDENTITY LOCK do personagem no prompt de cada cena">
                    <option value="">Nenhum</option>
                    {chars.map((c) => <option key={c.id} value={String(c.id)}>{c.name}{c.base_url ? "" : " (sem base)"}</option>)}
                  </select>
                </Campo>
              )}
              <div style={{ display: "flex", flexDirection: "column", gap: 5 }}>
                <span className="txt" style={{ display: "inline-flex", alignItems: "center", gap: 5, color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}><ImagePlus size={12} /> Imagem base (opcional)</span>
              <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
                {imagemBase && (
                  <img src={imagemBase} alt="Imagem base" style={{ width: 38, height: 38, objectFit: "cover", borderRadius: 8, border: "1px solid var(--line2)" }} />
                )}
                <button type="button" className="btn edit sm"
                  onClick={() => setEscolhendoBase(true)}
                  title="A referência é usada em TODAS as cenas da peça (o engine lê as refs dentro do laço por cena) — serve pra travar cenário/produto, não pra 'a imagem da 1ª cena'.">
                  {imagemBase ? "Trocar" : "Escolher"}
                </button>
                {imagemBase && (
                  <button type="button" className="btn edit sm"
                    onClick={() => setImagemBase("")} title="Tirar a imagem base">✕</button>
                )}
              </div>
              </div>
            </div>
            {!ehVox && (
              <div style={{ display: "flex", flexDirection: "column", gap: 8, marginTop: 10 }}>
                <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}>Câmera e lente</span>
                <CameraLenteCampos valor={camLente} onChange={setCamLente} />
              </div>
            )}
          </Etapa>
        )}

        <Etapa n={ehVox ? 3 : 5} icone={AudioLines} titulo="Som e legenda">
          <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
            {([
              [Mic, "Narração", narracao, setNarracao, "A voz que conduz o raciocínio — é ela que dita o ritmo da peça."],
              [Captions, "Legenda", legenda, setLegenda, "A tipografia Vox: condensada carimbando palavra a palavra + sweep de marca-texto."],
              [Music, "Música", musica, setMusica, "Trilha de fundo discreta sustentando a narração."],
            ] as [typeof Mic, string, boolean, (v: boolean) => void, string][]).map(([Icone, nome, on, set, dica]) => (
              <button key={nome} type="button" title={dica} onClick={() => set(!on)} className={on ? "chip on" : "chip"}>
                <Icone size={14} /> {nome}{on ? " ✓" : ""}
              </button>
            ))}
            {musica && <VolumeDaTrilha />}
            {musica && (
              <input value={trilhaDesc} onChange={(e) => setTrilhaDesc(e.target.value)} maxLength={300}
                placeholder="Estilo da trilha (opcional), ex.: documental, piano minimalista" style={{ ...inp, flex: "1 1 220px", minWidth: 0 }} />
            )}
          </div>
          {/* Narrador no idioma da peça, com amostra e "ouvir o meu texto" (NarradorSeletor). */}
          {narracao && <NarradorSeletor lang={lang} value={voz} onChange={setVoz} texto={conteudo} disabled={anyBusy} />}
        {/* Aviso sutil: a legenda animada É parte da assinatura visual do formato. */}
        {/* Narrador fora do padrão: o contador N/65 continua valendo pela voz da conta (ver o
            comentário da régua no seletor) — dizer isso aqui evita confiar cegamente no número. */}
        {narracao && voz && voz !== vozTenant && (
          <p className="txt" style={{ color: "var(--muted)", margin: 0, fontSize: ".76rem" }}>
            ℹ️ O contador de caracteres do storyboard foi medido na <strong>voz padrão da conta</strong>. Uma voz
            mais lenta pode não caber nos {durCena}s mesmo dentro do limite — confira a 1ª cena antes de gerar o filme todo.
          </p>
        )}
        {!legenda && ehVox && (
          <p className="txt" style={{ color: "var(--muted)", margin: 0, fontSize: ".76rem" }}>
            ℹ️ Sem legenda a peça perde a <strong>tipografia Vox</strong> (a palavra carimbando na tela) — que é parte da assinatura do formato.
          </p>
        )}
        {/* 🔤 Estilo da legenda QUEIMADA — só fora do Vox: o formato tem tipografia própria
            (animada, no caption-service) e um force_style por cima dela brigaria com a arte. */}
        {legenda && !ehVox && (
          // Recolhido: o editor completo (prévia em escala real) ocupava metade da barra de estilo.
          <details style={{ background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px" }}>
            <summary className="txt" style={{ cursor: "pointer", fontSize: ".82rem", fontWeight: 600 }}>
              🔤 Estilo da legenda <span style={{ color: "var(--muted)", fontWeight: 400 }}>— fonte, cor, posição</span>
            </summary>
            <div style={{ marginTop: 10 }}>
              <EstiloLegenda estilo={estiloLegenda} onChange={ajustarLegenda} aspect={aspect} disabled={anyBusy} />
            </div>
          </details>
        )}
        </Etapa>

        <Etapa n={ehVox ? 4 : 6} icone={PenLine} titulo="Direção extra" ajuda="Opcional, em texto livre">
        {/* As três direções opcionais. Fechadas/vazias = o Vox padrão, intacto. */}
        <SecaoExtra titulo="🎨 Estilo (texto livre)"
          dica={ehVox
            ? "Direção de arte extra, apendada à colagem de papel padrão (em inglês rende melhor — vai direto pro motor de imagem)."
            : "Direção de arte extra — entra JUNTO da direção e da paleta escolhidas acima, como texto de persona (em inglês rende melhor)."}
          presets={ehVox ? PRESETS_ESTILO : PRESETS_ESTILO_COMUM} valor={estiloExtra} onChange={setEstiloExtra}
          placeholder={ehVox ? "Ex.: warm sepia palette, letterpress typography texture on objects…" : "Ex.: golden hour light, shallow depth of field, 35mm film grain…"} />
        {/* 🎥 Direção de MOVIMENTO só existe no Vox: o campo é o `vox_direction_extra`, que o
            engine apenda no voxMotionPrompt. Fora do preset ele não tem onde entrar — mostrar o
            campo seria oferecer um controle que o servidor descarta em silêncio. */}
        {ehVox && (
          <SecaoExtra titulo="🎥 Direção" dica="Movimento/câmera extra, apendado ao stop-motion padrão (em inglês rende melhor — vai direto pro motor de vídeo). A câmera travada continua lei."
            presets={PRESETS_DIRECAO} valor={direcaoExtra} onChange={setDirecaoExtra}
            placeholder="Ex.: slow gliding motion, long contemplative takes…" />
        )}
        </Etapa>

        </div>
      </article>

      {/* 🧭 ETAPAS + o Montar vídeo SEMPRE à mão, ao lado: desligado até haver 2+ cenas animadas, com o contador. */}
      <div style={{ display: "flex", gap: 12, flexWrap: "wrap", alignItems: "center", margin: "16px 0 12px" }}>
        <AbasCriar abas={ETAPAS} aba={etapa} onTrocar={setEtapa} />
        <button type="button" className="btn ok sm" style={{ marginBottom: 14 }}
          disabled={anyBusy}
          onClick={() => (etapa === "montar" && podeMontar ? montarCenas() : setEtapa("montar"))}
          title={podeMontar ? "Abre a etapa Montar vídeo (e monta, se você já estiver nela)." : "Anime ao menos 2 cenas para montar o vídeo."}>
          🎬 Montar vídeo{beats ? ` (${prontos}/${beats.length})` : ""}
        </button>
      </div>

      {msg && (msg.startsWith("❌")
        ? <div className="err" style={{ margin: "0 0 12px", whiteSpace: "pre-line" }}>{msg.replace(/^❌\s*/, "")}</div>
        : <p className="txt" style={{ margin: "0 0 12px", fontSize: ".88rem", whiteSpace: "pre-line" }}>{msg}</p>)}

      {/* ───── 1 · ROTEIRO ───── */}
      {etapa === "roteiro" && (
        <article className="card">
          <div className="body" style={{ gap: 12 }}>
        <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
          <label className="txt" style={lbl}>Conteúdo — o tema, ou um roteiro seu colado inteiro</label>
          <textarea value={conteudo} onChange={(e) => setConteudo(e.target.value)} rows={4}
            placeholder="Ex.: por que a conta de luz subiu por causa dos data centers — ou cole aqui o texto que a peça deve seguir"
            style={ta} />
          <SugerirTemasYoutube valorAtual={conteudo} onEscolher={(t) => setConteudo(t)} />
        </div>

            <div style={{ display: "flex", gap: 14, flexWrap: "wrap", alignItems: "flex-end" }}>
          <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
            <label className="txt" style={lbl}>Beats (capítulos)</label>
            <input type="number" min={2} max={12} value={beatsDoFilme ?? beatsN}
              onChange={(e) => { setFilmeSeg(0); setBeatsN(Number(e.target.value)); }}
              onBlur={() => setBeatsN(clampBeats(beatsN))}
              style={{ ...sel, width: 90 }}
              title="Quantas frases o raciocínio tem (2 a 12). Cada uma vira uma ilustração e um trecho de narração — mais beats, peça mais longa e mais cara." />
          </div>
          <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
            <label className="txt" style={lbl}>Tamanho do filme</label>
            <select value={filmeSeg} onChange={(e) => setFilmeSeg(Number(e.target.value))} style={sel}
              title="Quanto o vídeo final dura. Os beats saem daqui: tamanho ÷ duração da cena.">
              <option value={0}>Pelos beats ({clampBeats(beatsN) * durCena} s)</option>
              {TAMANHOS_DO_FILME.map((t) => <option key={t} value={t}>{t} segundos</option>)}
            </select>
          </div>
          {filmeSeg > 0 && <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem", alignSelf: "center" }}>{fraseDoFilme(filmeSeg, durCena)}</span>}
            </div>
        <SecaoExtra titulo="📝 Roteiro" dica="Regras extras de ESTRUTURA do roteiro — entram por cima das regras do formato, nunca no lugar delas."
          presets={PRESETS_ROTEIRO} valor={roteiroExtra} onChange={setRoteiroExtra}
          placeholder="Ex.: cada beat termina com um número concreto; o público é dono de restaurante…" />
            <div style={{ display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
              <Modelo kind="text" title="Modelo de IA que escreve o roteiro e o storyboard" />
              {pesquisa && (
                <label className="txt" title="Números, nomes e datas do roteiro saem só das fontes da pesquisa; o que não estiver lá é apontado para você conferir."
                  style={{ display: "flex", alignItems: "center", gap: 6, fontSize: ".8rem", cursor: "pointer" }}>
                  <input type="checkbox" checked={usarPesquisa} onChange={(e) => setUsarPesquisa(e.target.checked)} />
                  Usar a pesquisa “{pesquisa.slice(0, 40)}”
                </label>
              )}
              <button className="btn edit auto" disabled={anyBusy} onClick={gerarStoryboard}
                title="Escreve só o storyboard pra você ler e ajustar. Não gera imagem nem vídeo, e não consome cota de mídia.">
                {busy === "storyboard" ? "Escrevendo…" : beats ? "📝 Escrever outro roteiro" : "📝 Gerar roteiro e storyboard"}
              </button>
              {beats && <button className="btn ok auto" onClick={() => setEtapa("storyboard")}>Ir para o Storyboard →</button>}
            </div>
            {/* 📋 Fichas do filme (a antiga Escaleta): quem está em cada cena, onde, com o quê. */}
            <details onToggle={(e) => { if ((e.target as HTMLDetailsElement).open) setEscaletaAberta(true); }}
              style={{ background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px" }}>
              <summary className="txt" style={{ cursor: "pointer", fontSize: ".82rem", fontWeight: 600 }}>
                📋 Roteiro com fichas <span style={{ color: "var(--muted)", fontWeight: 400 }}>— cenas, personagens, cenários e elementos do filme</span>
              </summary>
              <div style={{ marginTop: 10 }}>{escaletaAberta && <EscaletaPanel />}</div>
            </details>
          </div>
        </article>
      )}

      {/* ───── 2 · STORYBOARD ───── */}
      {etapa === "storyboard" && (
        <article className="card">
          <div className="body" style={{ gap: 12 }}>
            {!beats && (
              <div className="empty" style={{ padding: 22, fontSize: ".85rem" }}>
                Ainda não há storyboard. <a href="#" onClick={(e) => { e.preventDefault(); setEtapa("roteiro"); }} style={{ color: "var(--green)" }}>Escreva o roteiro</a> primeiro.
              </div>
            )}
        {beats && (
          <div style={{ display: "flex", flexDirection: "column", gap: 8, borderTop: "1px solid var(--line)", paddingTop: 10 }}>
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
              <strong className="txt" style={{ fontSize: ".84rem" }}>Storyboard — {beats.length} capítulos</strong>
              <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                <button type="button" className="btn edit xs"
                  disabled={anyBusy} onClick={gerarStoryboard} title="Escreve outro storyboard pro mesmo conteúdo (continua sem gerar mídia)">
                  ↻ Escrever outro
                </button>
                <button type="button" className="btn ok xs"
                  disabled={anyBusy || algumaGerando} onClick={gerarTudo}
                  title="Enfileira as MESMAS etapas das cenas (quadro, aprovação do lote e animação) para tudo o que está pendente, com checagem de saldo do conjunto antes de gastar.">
                  {busy === "gerartudo" ? "Enfileirando…" : "🚀 Gerar tudo"}
                </button>
              </div>
            </div>
            <p className="txt" style={{ color: "var(--muted)", margin: 0, fontSize: ".76rem" }}>
              Leia como um texto só: o 1º capítulo tem de se sustentar sozinho e o último precisa <strong>concluir</strong> — não terminar num “mas”.
            </p>
            {/* 🎴 GRADE DE CARTÕES — mesma linguagem visual do cartão de cena da MONTAGEM (aba
                /roteiro): quadro/clipe em cima, texto no meio, ações no rodapé. A casca vem de
                components/roteiro/cartaoCena (compartilhada com o SceneNode); o cartão em si é o
                VoxSceneCard, que explica por que o SceneNode não foi importado direto. */}
            <div style={cartaoGrade}>
              {beats.map((b, i) => (
                <SceneCard
                  key={i}
                  vox={ehVox}
                  encadeia={encadear}
                  motorUsaFim={models.length === 0 || !!models.find((m) => m.slug === model)?.last_frame}
                  direto={semQuadro && !!models.find((m) => m.slug === model)?.ref_video}
                  beat={b}
                  index={i}
                  intervalo={intervalo(i, durCena)}
                  maxChars={MAX_CHARS}
                  tamanho={tamScript(b.script)}
                  travado={anyBusy}
                  onEditar={(campo, valor) => editarBeat(i, campo, valor)}
                  onQuadro={() => gerarQuadro(i)}
                  onAprovar={(ok) => aprovarQuadro(i, ok)}
                  onAnimar={() => animarCena(i)}
                />
              ))}
            </div>
            {/* ⏱️ ROTEIRO COM TIMESTAMPS — o storyboard como texto copiável, em dois formatos:
                [início–fim] frase (pra sincronizar edição externa) e capítulos do YouTube
                (`00:00 Título`, só o início + caption — a 1ª linha em 00:00 é exigência do
                próprio YouTube pra ativar os capítulos). */}
            <details style={{ background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px" }}>
              <summary className="txt" style={{ cursor: "pointer", fontSize: ".82rem", fontWeight: 600 }}>
                🕒 Roteiro com timestamps <span style={{ color: "var(--muted)", fontWeight: 400 }}>— copiável (edição externa · capítulos do YouTube)</span>
              </summary>
              <div style={{ display: "flex", flexDirection: "column", gap: 10, marginTop: 8 }}>
                <div>
                  <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, marginBottom: 4 }}>
                    <span className="txt" style={{ fontSize: ".78rem", color: "var(--muted)" }}>Roteiro completo — um intervalo por cena</span>
                    <button type="button" className="btn edit xs"
                      onClick={() => copiar(roteiroComTimestamps(beats), "roteiro")}>
                      {copiado === "roteiro" ? "✅ Copiado" : "📋 Copiar"}
                    </button>
                  </div>
                  <pre className="txt" style={{ margin: 0, padding: 10, background: "var(--panel2)", border: "1px solid var(--line2)", borderRadius: 8, fontSize: ".76rem", whiteSpace: "pre-wrap", overflowX: "auto" }}>
                    {roteiroComTimestamps(beats)}
                  </pre>
                </div>
                <div>
                  <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, marginBottom: 4 }}>
                    <span className="txt" style={{ fontSize: ".78rem", color: "var(--muted)" }}>Capítulos (YouTube) — cole na descrição do vídeo</span>
                    <button type="button" className="btn edit xs"
                      onClick={() => copiar(capitulosYouTube(beats), "capitulos")}>
                      {copiado === "capitulos" ? "✅ Copiado" : "📋 Copiar"}
                    </button>
                  </div>
                  <pre className="txt" style={{ margin: 0, padding: 10, background: "var(--panel2)", border: "1px solid var(--line2)", borderRadius: 8, fontSize: ".76rem", whiteSpace: "pre-wrap", overflowX: "auto" }}>
                    {capitulosYouTube(beats)}
                  </pre>
                </div>
              </div>
            </details>

          </div>
        )}
          </div>
        </article>
      )}

      {/* ───── 3 · MONTAR VÍDEO ───── */}
      {etapa === "montar" && (
        <>
          <article className="card">
            <div className="body" style={{ gap: 12 }}>
              <strong className="title">🎬 Montar vídeo</strong>
              <p className="txt" style={{ color: "var(--muted)", margin: "-4px 0 0", fontSize: ".82rem" }}>
                Junta as cenas animadas do storyboard, na ordem, com a <strong>voz</strong> (ancorada em cada cena), a
                <strong> legenda</strong>{ehVox ? " (com a tipografia animada do Vox)" : ""} e a <strong>trilha</strong> — as opções estão na barra de
                estilo e direção, no topo. O filme cai na <strong>Galeria</strong>.
              </p>
              <div style={{ display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
                <button className="btn ok auto" disabled={anyBusy || !podeMontar} onClick={montarCenas}
                  title={podeMontar ? "Concatena as cenas animadas, na ordem do storyboard." : "Anime ao menos 2 cenas no Storyboard."}>
                  {busy === "montar" ? "Montando…" : `🎬 Montar vídeo (${prontos}/${beats?.length ?? 0} cenas prontas)`}
                </button>
                {beats && <button className="btn edit auto" onClick={() => setEtapa("storyboard")}>← Voltar ao Storyboard</button>}
                {beats && <button className="btn edit auto" disabled={anyBusy} onClick={abrirNoCanvas}
                  title="Leva as cenas, com quadros e clipes, para o canvas de cenas (modo avançado)">🧩 Abrir no canvas</button>}
                <button className="btn edit auto" onClick={() => setCanvasAberto(!canvasAberto)}>
                  {canvasAberto ? "Fechar o canvas" : "🧩 Canvas de cenas"}
                </button>
              </div>
              {!beats && <p className="txt" style={{ color: "var(--muted)", margin: 0, fontSize: ".8rem" }}>Sem storyboard ainda — o canvas abaixo funciona sem ele. Clipes feitos fora vão na aba <strong>Montar clipes</strong>.</p>}
            </div>
          </article>
          {canvasAberto && (
            <div style={{ marginTop: 16 }}>
              <RoteiroCanvas key={canvasKey} embutido />
            </div>
          )}

        </>
      )}

      {/* ───── 4 · FILME ───── */}
      {etapa === "filme" && (
        <>
          <article className="card">
            <div className="body" style={{ gap: 10 }}>
              <strong className="title">🎞️ Filme</strong>
              <p className="txt" style={{ color: "var(--muted)", margin: 0, fontSize: ".85rem" }}>
                O filme montado e todas as cenas aparecem na <a href="/galeria" style={{ color: "var(--green)" }}>Galeria</a> (a Central de Tarefas, 🔔 no topo, avisa quando ficar pronto).
                Daqui você gera o texto de publicação e segue para <a href="/publicar" style={{ color: "var(--green)" }}>Publicar</a>.
              </p>
            </div>
          </article>
      {/* ✍️ TEXTO DE PUBLICAÇÃO — o fim do fluxo: com o filme montado (ou o storyboard pronto),
          gera a copy de cada rede a partir do tema+roteiro. Mesmo POST /api/studio/text da aba
          Conteúdo/compositor — o draft do Vox já tem keyword = tema (voxStoryboard), e é dela
          que o redator tira o assunto. Texto editável + ↻ por rede; publicar é na aba Publicar. */}
      <article className="card" style={{ marginTop: 16 }}>
        <div className="body" style={{ gap: 12 }}>
        <strong className="title">✍️ Texto de publicação</strong>
        <p className="txt" style={{ color: "var(--muted)", margin: "-4px 0 0", fontSize: ".82rem" }}>
          A peça pronta ainda precisa da <strong>legenda</strong>: gere a copy de cada rede a partir do tema e do
          roteiro. Os textos ficam salvos no rascunho — a publicação segue o caminho normal (aba <a href="/publicar" style={{ color: "var(--green)" }}>Publicar</a>).
        </p>
        {redes.length === 0
          ? <p className="txt" style={{ color: "var(--muted)", margin: 0, fontSize: ".82rem" }}>Nenhuma rede conectada. Vá em <a href="/conexoes" style={{ color: "var(--green)" }}>Conexões</a> para conectar.</p>
          : (
            <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
              {redes.map((p) => (
                <button key={p} type="button" className={redesSel.includes(p) ? "chip on" : "chip"}
                  onClick={() => setRedesSel((s) => (s.includes(p) ? s.filter((x) => x !== p) : [...s, p]))}>
                  {PLATFORM_LABEL[p] ?? p}
                </button>
              ))}
              <Modelo kind="text" />
              <button type="button" className="btn edit sm"
                disabled={textoBusy !== null || anyBusy || redesSel.length === 0 || !beats}
                title={beats ? "Gera a legenda de cada rede escolhida a partir do tema + roteiro" : "Gere o storyboard antes — a copy nasce dele"}
                onClick={gerarTextos}>
                {textoBusy === "all" ? "Gerando…" : "✨ Gerar texto de publicação"}
              </button>
            </div>
          )}
        {redesSel.map((p) => (
          <label key={p}>
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, marginBottom: 4 }}>
              <span className="txt" style={{ fontSize: ".82rem" }}>{PLATFORM_LABEL[p] ?? p}</span>
              <button type="button" className="btn edit xs" style={{ whiteSpace: "nowrap" }}
                disabled={textoBusy !== null || anyBusy} onClick={() => regerarTexto(p)}
                title="Regenera só o texto desta rede — as outras ficam como estão.">
                {textoBusy === p ? "…" : "↻"}
              </button>
            </div>
            {/* onBlur persiste a EDIÇÃO manual (PATCH): o POST já salva o texto gerado no
                rascunho, mas a correção feita aqui morreria no F5 — e é ela que publica. */}
            <textarea value={textos[p] ?? ""} onChange={(e) => setTextos((t) => ({ ...t, [p]: e.target.value }))} rows={4}
              onBlur={() => {
                const draftId = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
                const text = String(textos[p] ?? "").trim();
                if (draftId && text) void sfetch("/api/studio/text", { method: "PATCH", body: JSON.stringify({ draftId, platform: p, text }) }).catch(() => {});
              }}
              placeholder={`Texto do ${PLATFORM_LABEL[p] ?? p} — gere com ✨ ou escreva aqui`} style={ta} />
          </label>
        ))}
        </div>
      </article>

        </>
      )}

      {/* 🖼️ Seletor do acervo/upload pra imagem-base do estilo genérico. */}
      <EscolherImagem
        aberto={escolhendoBase}
        onFechar={() => setEscolhendoBase(false)}
        onEscolher={(u) => setImagemBase(u)}
        titulo="Imagem base do vídeo"
      />
    </>
  );
}
