"use client";

// 🎞️ Card de MOTION do Estúdio — tela estática → aprovação → MP4 de motion graphics.
// Não se anima do nada: primeiro existe um quadro com todos os elementos dentro, e só
// depois de aprovado é que ele vira clipe. Animar de texto puro devolve movimento
// genérico; animar de um quadro aprovado devolve a peça do usuário se mexendo.

import { useState } from "react";
import { Brush, Clapperboard, Clock, Cpu, ImagePlus, PenLine, Ratio, Shapes } from "lucide-react";
import { SeletorModeloImagem } from "@/components/SeletorModeloImagem";
import { EscolherImagem } from "@/components/EscolherImagem";
import { Campo, Etapa, GRADE, ICONE_CARD, SEL, INP } from "@/components/ui/Etapas";
import { sfetch } from "@/lib/api";
import { IMAGE_STYLES as STYLES } from "@/lib/imageStyles";
import { MOTION_STRUCTURES, MOTION_DUR_MIN, MOTION_DUR_MAX, parseFrases, telaEstaticaPrompt } from "@/lib/motion";
import { rotuloModelo } from "@/lib/motor";
import { emOrdem } from "@/lib/ordem";
import { CARD as card, type ContextoMidia } from "./tipos";
import type { ModelosDeMidia } from "./useModelosDeMidia";

export function CardMotion({ ctx, modelos, busy, anyBusy }: { ctx: ContextoMidia; modelos: ModelosDeMidia; busy: string | null; anyBusy: boolean }) {
  const { draftId, media, setMedia, mediaNets, adotarDraft, setBusy, setMsg, intervalo, jobs } = ctx;
  const { imageModels, imageModel, setImageModel, imageQuality, videoModels, videoModel, setVideoModel, videoQuality } = modelos;
  // 🎞️ MOTION — o card gera uma TELA ESTÁTICA, o usuário APROVA, e só então o clipe é enfileirado.
  // `motionTela` é o quadro pendente de aprovação: enquanto ele existe, o card mostra
  // "Aprovar e animar" / "Refazer". Refazer só descarta a tela — não cobra vídeo.
  // 🖼️ Imagem de PARTIDA do motion: em vez de sempre gerar a tela por prompt, dá pra trazer uma
  // do acervo ou do computador. Sem isto, quem já tinha a arte pronta não conseguia animá-la aqui.
  // 🎬 Clipes de motion ACUMULADOS nesta sessão. Cada aprovação de tela vira um clipe; quando há
  // 2 ou mais, dá pra juntar tudo num vídeo só. Antes o motion parava numa peça de 4-15s e montar
  // uma sequência exigia baixar cada clipe e abrir um editor fora.
  const [motionClipes, setMotionClipes] = useState<string[]>([]);
  const [motionBase, setMotionBase] = useState("");
  // Fila de imagens do Motion (2026-12-10): a 1ª vira a tela na hora; as outras esperam e abrem
  // sozinhas depois que a tela atual é aprovada. Cada uma vira um clipe; "Juntar" monta a peça.
  const [motionFila, setMotionFila] = useState<string[]>([]);
  const [motionEscolher, setMotionEscolher] = useState(false);
  const [motionDesc, setMotionDesc] = useState("");
  const [motionStruct, setMotionStruct] = useState("camadas");
  const [motionStyle, setMotionStyle] = useState("colagem"); // técnica: a colagem é a linguagem web-doc
  const [motionAspect, setMotionAspect] = useState("9:16");
  const [motionSecs, setMotionSecs] = useState(8);
  const [motionLines, setMotionLines] = useState(""); // uma frase por linha (estrutura cartelas)
  const [motionTela, setMotionTela] = useState<string | null>(null);
  // 🎞️ MOTION — passo 1: a TELA ESTÁTICA. Passa pela MESMA rota do card de Imagem (kind:"image"),
  // com o mesmo tratamento de técnica e formato: a peça cai na galeria como qualquer imagem e,
  // ao mesmo tempo, fica pendurada em `motionTela` esperando a aprovação.
  // 📰 VOX: o card que vivia aqui virou a aba /video (components/video/VideoStudio.tsx) — estados,
  // saldo e funções vox* foram junto; nada de função órfã ficando pra trás.
  async function gerarTelaMotion() {
    // Imagem trazida do acervo/computador JÁ é a tela: pular a geração economiza o crédito e
    // respeita a escolha — quem trouxe a arte não quer que a IA desenhe outra por cima.
    if (motionBase) {
      setMotionTela(motionBase);
      return setMsg("🎞️ Tela definida a partir da sua imagem — aprove para animar.");
    }
    if (!motionDesc.trim()) return setMsg("❌ Descreva a peça antes de gerar a tela.");
    const frases = parseFrases(motionLines);
    if (motionStruct === "cartelas" && frases.length === 0) return setMsg("❌ Escreva ao menos uma frase para as cartelas.");
    setBusy("motion-tela"); setMsg(null); setMotionTela(null);
    const before = media.length;
    const body: Record<string, unknown> = {
      draftId, kind: "image", prompt: telaEstaticaPrompt(motionDesc, motionStruct, frases),
      aspect: motionAspect, style: motionStyle, platforms: mediaNets,
      model: imageModel || undefined, quality: imageQuality || undefined,
    };
    const r = await sfetch("/api/studio/media", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    const d = await r.json();
    if (!d.ok) { setBusy(null); return setMsg("❌ " + d.error); }
    const did = d.draftId || draftId; adotarDraft(d.draftId);
    // Síncrono (motor rápido) → a tela já veio; assíncrono → polling, igual ao card de Imagem.
    if (d.item?.url) {
      if (d.media) setMedia(d.media);
      setMotionTela(d.item.url); setBusy(null);
      return setMsg("🎞️ Tela pronta — confira e aprove para animar.");
    }
    setMsg("🎞️ Gerando a tela… leva alguns instantes.");
    const jobId = jobs.registerJob({ type: "draft-media", draftId: Number(did), baseline: before, href: "/galeria", label: `🎞️ Motion (tela) — ${motionDesc.slice(0, 40)}` });
    let n = 0;
    let encerrado = false;
    const iv = intervalo(async () => {
      n++;
      const rr = await sfetch(`/api/studio/draft?id=${did}`).then((x) => x.json()).catch(() => null);
      if (encerrado) return;
      const lista = rr?.ok ? (rr.draft.media || []) : null;
      if (lista) {
        setMedia(lista);
        if (lista.length > before) {
          const nova = lista[lista.length - 1];
          encerrado = true; clearInterval(iv); setBusy(null);
          if (nova?.url) { setMotionTela(nova.url); setMsg("🎞️ Tela pronta — confira e aprove para animar."); }
          return;
        }
      }
      if (n > 45) { encerrado = true; clearInterval(iv); setBusy(null); setMsg("⏳ A tela está demorando — quando aparecer na galeria, escolha-a como base e gere de novo."); }
    }, 4000, { jobId, onCancel: () => { encerrado = true; setBusy(null); setMsg("Tarefa cancelada."); } });
  }
  // 🎞️ MOTION — passo 2: APROVAR E ANIMAR. O único ponto em que o fluxo para, e é de propósito:
  // a tela estática custa pouco, o vídeo custa caro. Refazer não passa por aqui (não cobra vídeo);
  // só a aprovação enfileira o clipe. O prompt de motion é montado no BACK-END a partir da
  // estrutura escolhida — o usuário não escreve o prompt.
  async function animarTelaMotion() {
    if (!motionTela) return;
    setBusy("motion-clip"); setMsg(null);
    const before = media.length;
    const r = await sfetch("/api/studio/motion-clip", {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        draftId, imageUrl: motionTela, structure: motionStruct, style: motionStyle,
        aspect: motionAspect, seconds: motionSecs, lines: parseFrases(motionLines),
        model: videoModel || undefined, quality: videoQuality || undefined, platforms: mediaNets,
        description: motionDesc,
      }),
    });
    const d = await r.json();
    if (!d.ok) { setBusy(null); return setMsg("❌ " + d.error); }
    // Aprovada: sai do gate. Se há imagem na fila, ela já vira a próxima tela a aprovar.
    if (motionFila.length) {
      const [prox, ...resto] = motionFila;
      setMotionFila(resto); setMotionBase(prox); setMotionTela(prox);
    } else setMotionTela(null);
    setMsg("🎞️ " + (d.message || "Animando a tela aprovada…"));
    const did = d.draftId || draftId; adotarDraft(d.draftId);
    const jobId = jobs.registerJob({ type: "draft-media", draftId: Number(did), baseline: before, href: "/galeria", label: `🎞️ Motion — ${motionDesc.slice(0, 40) || "sem título"}` });
    let n = 0;
    let encerrado = false;
    const iv = intervalo(async () => {
      n++;
      const rr = await sfetch(`/api/studio/draft?id=${did}`).then((x) => x.json()).catch(() => null);
      if (encerrado) return;
      if (rr?.ok) {
        setMedia(rr.draft.media || []);
        if ((rr.draft.media || []).length > before) {
          // O clipe novo é o último item de vídeo: guarda pra poder juntar depois.
          const novos = (rr.draft.media || []).filter((m: { kind?: string; url?: string }) => m.kind === "video" && m.url);
          const ultimo = novos[novos.length - 1]?.url;
          if (ultimo) setMotionClipes((prev) => (prev.includes(ultimo) ? prev : [...prev, ultimo]));
          encerrado = true; setMsg("✅ Motion pronto na galeria!"); clearInterval(iv); setBusy(null); return;
        }
      }
      if (n > 60) { encerrado = true; clearInterval(iv); setBusy(null); setMsg("⏳ O motion está demorando — a Central de Tarefas (🔔 no topo) avisa quando ficar pronto."); }
    }, 18000, { jobId, onCancel: () => { encerrado = true; setBusy(null); setMsg("Tarefa cancelada."); } });
  }
  // Junta os clipes acumulados num vídeo só. Não gera nem cobra crédito de IA — os clipes já
  // foram pagos na geração; aqui é só montagem (a mesma do filme contínuo, no ffmpeg-service).
  async function juntarMotion() {
    if (motionClipes.length < 2) return setMsg("❌ Gere pelo menos 2 clipes para juntar.");
    setBusy("motion-join"); setMsg("🎬 Juntando os clipes…");
    const r = await sfetch("/api/studio/motion-join", {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ draftId, clipUrls: motionClipes, aspect: motionAspect, platforms: mediaNets }),
    });
    const d = await r.json();
    setBusy(null);
    if (!d.ok) return setMsg("❌ " + d.error);
    adotarDraft(d.draftId);
    const rr = await sfetch(`/api/studio/draft?id=${d.draftId || draftId}`).then((x) => x.json()).catch(() => null);
    if (rr?.ok) setMedia(rr.draft.media || []);
    setMsg(`✅ Motion montado com ${d.clipes} clipes — está na galeria.`);
  }

  const sel = SEL;
  const estrutura = MOTION_STRUCTURES.find(([v]) => v === motionStruct);
  return (
    <div style={{ ...card, borderColor: "rgba(245,158,11,.4)", display: "flex", flexDirection: "column", gap: 18 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
        <span style={{ ...ICONE_CARD, background: "rgba(245,158,11,.18)", color: "#fbbf24" }}><Shapes size={18} /></span>
        <strong style={{ fontSize: "1.02rem" }}>Motion</strong>
      </div>
      <p className="txt" style={{ color: "var(--muted)", margin: "-4px 0 0", fontSize: ".82rem" }}>
        Gera uma <strong>tela estática</strong> com todos os elementos da peça. Você aprova, e ela vira um MP4 de motion graphics — camadas entrando uma a uma, segunda composição, quadro limpo no fim.
      </p>
      <Etapa n={1} icone={PenLine} titulo="O que a peça mostra">
      <textarea value={motionDesc} onChange={(e) => setMotionDesc(e.target.value)} rows={2}
        placeholder="Ex.: como um pedido chega até a sua porta — do clique à entrega"
        style={{ ...INP, resize: "vertical" }} />
      </Etapa>
      <Etapa n={2} icone={Shapes} titulo="Estrutura, técnica e modelos">
      <div style={GRADE}>
        <Campo icone={Shapes} rotulo="Estrutura">
          <select value={motionStruct} onChange={(e) => setMotionStruct(e.target.value)} style={sel} title="Como a peça se move. Cada estrutura é um roteiro de tempos montado pelo servidor — você escolhe a intenção, não o prompt.">
            {MOTION_STRUCTURES.map(([v, label]) => <option key={v} value={v}>{label}</option>)}
          </select>
        </Campo>
        {/* Mesma Técnica do card de Imagem, de propósito: motion não precisa de catálogo
              próprio de estilo, e é na técnica que o look se trava. */}
          <Campo icone={Brush} rotulo="Técnica">
          <select value={motionStyle} onChange={(e) => setMotionStyle(e.target.value)} style={sel} title="Do que a peça é feita. A colagem editorial é a linguagem do jornalismo explicativo em motion graphics.">
            {emOrdem(STYLES, ([, label]) => label).map(([v, label]) => <option key={v} value={v}>{label}</option>)}
          </select>
        </Campo>
        <Campo icone={Ratio} rotulo="Formato">
          <select value={motionAspect} onChange={(e) => setMotionAspect(e.target.value)} style={sel} title="Proporção da peça">
            <option value="9:16">🖼️ 9:16 vertical</option>
            <option value="16:9">🖼️ 16:9 horizontal</option>
          </select>
        </Campo>
        {/* MODELOS do motion, à vista no próprio card. Eles sempre foram enviados
            (imageModel na tela, videoModel na animação), mas os selects moravam nos cards
            de Imagem e Vídeo, lá em cima: quem estava no Motion não via com o que estava
            gerando nem conseguia trocar sem sair daqui. Mesmo estado, agora visível —
            trocar aqui é trocar lá, de propósito, pra não existir dois motores em
            disputa pela mesma peça. */}
        <SeletorModeloImagem modelos={imageModels} valor={imageModel} onChange={setImageModel} estilo={sel}
          rotulo="Modelo da tela"
          desabilitadoPor={motionBase ? "A tela veio da sua imagem — não há geração a fazer." : undefined} />
        {videoModels.length > 1 && (
          <Campo icone={Cpu} rotulo="Modelo da animação">
            <select value={videoModel} onChange={(e) => setVideoModel(e.target.value)} style={sel} title="Modelo que ANIMA a tela aprovada (passo 2) — é onde o custo do motion mora. Mesmo seletor do card de Vídeo.">
              {videoModels.map((m) => <option key={m.slug} value={m.slug}>{rotuloModelo(m)}{!m.qualities?.length && m.cost_credits != null ? ` · ${m.cost_credits} créd` : ""}</option>)}
            </select>
          </Campo>
        )}
        <Campo icone={Clock} rotulo={`Duração · ${motionSecs}s`}>
          <input type="range" min={MOTION_DUR_MIN} max={MOTION_DUR_MAX} value={motionSecs}
            onChange={(e) => setMotionSecs(Number(e.target.value))} style={{ width: "100%", height: 40, accentColor: "var(--red)" }}
            title="Duração do clipe (4 a 15s — o limite do modelo de vídeo). O servidor entrega a duração mais próxima que o motor produz e avisa qual foi." />
        </Campo>
      </div>
      {motionStruct === "cartelas" && (
        <Campo icone={PenLine} rotulo="Frases (uma por linha, até 6)">
          <textarea value={motionLines} onChange={(e) => setMotionLines(e.target.value)} rows={3}
            placeholder={"Você não precisa de mais tempo.\nVocê precisa de menos ruído.\nComece hoje."}
            style={{ ...INP, resize: "vertical" }} />
        </Campo>
      )}
      {estrutura && <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>{estrutura[2]}</span>}
      </Etapa>
      {/* Motor da tela — o card já mandava `imageModel` ao servidor, mas não deixava
          escolher: a decisão ficava presa no default da aba Imagem. Com imagem de
          partida a escolha não se aplica (a tela já existe, não há o que gerar). */}
      <Etapa n={3} icone={ImagePlus} titulo="Imagem de partida" ajuda="Opcional: a sua imagem já vira a tela, sem gerar nada">
      <div style={{ display: "flex", gap: 14, flexWrap: "wrap", alignItems: "flex-end" }}>
        <>
          <div style={{ display: "flex", gap: 6, alignItems: "center" }}>
            <button type="button" className="btn edit sm" onClick={() => setMotionEscolher(true)}
              title={motionTela ? "Põe mais uma imagem na fila: ela abre sozinha depois que você aprovar a tela atual" : "Usar uma imagem da galeria ou do computador: ela já vira a tela, sem gerar nada"}>
              {motionTela ? "➕ Mais uma imagem" : "🖼️ Escolher imagem"}
            </button>
            {(motionBase || motionFila.length > 0) && (
              <button type="button" className="btn sm"
                onClick={() => { setMotionBase(""); setMotionFila([]); if (motionBase && motionTela === motionBase) setMotionTela(null); }}
                title="Tira as imagens e volta a gerar a tela pelo texto">Limpar</button>
            )}
          </div>
        </>
      </div>
      {motionBase && (
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
          A tela vem da sua imagem: o texto acima vale para a ANIMAÇÃO, não para desenhar o quadro.
        </span>
      )}
      {motionFila.length > 0 && (
        <div style={{ display: "flex", gap: 6, alignItems: "center", flexWrap: "wrap" }}>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>Na fila ({motionFila.length}):</span>
          {motionFila.map((u, i) => (
            <button className="miniatura" key={u + i} type="button" onClick={() => setMotionFila((f) => f.filter((_, j) => j !== i))}
              title="Tirar da fila" style={{ borderRadius: 6 }}>
              <img src={u} alt="" style={{ height: 44, display: "block", borderRadius: 5 }} />
            </button>
          ))}
        </div>
      )}
      </Etapa>
      <Etapa n={4} icone={Clapperboard} titulo="Aprovar a tela e animar" ajuda="A tela custa uma imagem; o vídeo só é cobrado depois de aprovar">
      {/* FICHA DA PEÇA — o que sai no fim, à vista antes de gastar. O motion não dizia o
          tamanho nem quanto ia durar: o operador só descobria na galeria. */}
      <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
        Sai em <b>{motionAspect === "16:9" ? "1920×1080" : "1080×1920"}</b> ({motionAspect}), {motionSecs}s por clipe
        {motionClipes.length > 0 && <> · {motionClipes.length} clipe{motionClipes.length > 1 ? "s" : ""} pronto{motionClipes.length > 1 ? "s" : ""} = <b>~{motionClipes.length * motionSecs}s</b> se juntar</>}
        . Cada tela aprovada vira um clipe; junte-os no fim para a peça completa.
      </span>
      {motionClipes.length > 0 && (
        <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap", padding: "8px 10px", border: "1px solid var(--line)", borderRadius: 8 }}>
          <span className="txt" style={{ fontSize: ".8rem" }}>🎬 Sequência: {motionClipes.length} clipe{motionClipes.length > 1 ? "s" : ""}</span>
          <button type="button" className="btn ok sm"
            disabled={anyBusy || motionClipes.length < 2} onClick={juntarMotion}
            title={motionClipes.length < 2 ? "Gere pelo menos 2 clipes para juntar" : "Monta os clipes na ordem num vídeo só. Não gasta crédito de IA — os clipes já foram pagos."}>
            {busy === "motion-join" ? "Juntando…" : "🎬 Juntar num vídeo"}
          </button>
          <button type="button" className="btn sm" onClick={() => setMotionClipes([])}
            title="Esvazia a fila. Os clipes continuam na galeria.">Limpar fila</button>
        </div>
      )}
      <EscolherImagem aberto={motionEscolher} onFechar={() => setMotionEscolher(false)}
        titulo="Imagem de partida do motion" onEscolher={(u) => {
          setMotionEscolher(false);
          // Sem tela aberta: a imagem JÁ é a tela (abre a aprovação na hora). Com tela aberta: vai pra fila.
          if (motionTela) setMotionFila((f) => [...f, u]);
          else { setMotionBase(u); setMotionTela(u); setMsg("🎞️ Tela da sua imagem: confira e aprove para animar."); }
        }} />
      {!motionTela ? (
        <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
          <button className="btn ok auto" disabled={anyBusy} onClick={gerarTelaMotion}>
            {busy === "motion-tela" ? "Gerando a tela…" : motionBase ? "Abrir a tela" : "Gerar a tela"}
          </button>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>Custa uma imagem. O vídeo só é cobrado depois que você aprovar.</span>
        </div>
      ) : (
        /* GATE DE APROVAÇÃO — o único ponto em que o fluxo para, e é de propósito: a tela
           custa pouco, o vídeo custa caro. Refazer não cobra vídeo nenhum. */
        <div style={{ display: "flex", gap: 12, flexWrap: "wrap", alignItems: "flex-start", border: "1px dashed rgba(245,158,11,.5)", borderRadius: 10, padding: 10 }}>
          <img src={motionTela} alt="Tela estática gerada" style={{ width: 120, borderRadius: 8, display: "block" }} />
          <div style={{ display: "flex", flexDirection: "column", gap: 8, flex: "1 1 200px", minWidth: 0 }}>
            <span className="txt" style={{ fontSize: ".82rem" }}>Esta é a tela que vai ser animada. Confira os elementos — o clipe só os revela, move e remove; não redesenha nada.</span>
            <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
              <button className="btn ok auto" disabled={anyBusy} onClick={animarTelaMotion}>
                {busy === "motion-clip" ? "Animando…" : "✅ Aprovar e animar"}
              </button>
              <button className="btn edit auto" disabled={anyBusy} onClick={() => { setMotionTela(null); setMsg(null); }} title="Descarta esta tela e volta aos campos. Não cobra vídeo.">↺ Refazer</button>
            </div>
          </div>
        </div>
      )}
      </Etapa>
    </div>
  );
}
