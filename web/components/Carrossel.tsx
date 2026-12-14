"use client";

// 🎠 CARROSSEL — post de slides com motor editorial próprio.
//
// O fluxo tem DOIS passos separados de propósito, e essa separação é a feature:
//
//   1. PLANO (texto, barato) — headline vencedora, arquitetura narrativa e brief de imagem por
//      slide. Sai na tela pra ser lido e editado.
//   2. RENDER (imagem, caro) — N slides = N imagens. Só acontece depois que o plano foi revisado.
//
// Juntar os dois num botão só transformaria um tema mal interpretado em N cobranças. O custo
// aparece na tela ANTES do clique que gasta.

import { useCallback, useEffect, useRef, useState } from "react";
import { useRedeDeProtecao } from "@/lib/hooks/useRedeDeProtecao";
import { sfetch } from "@/lib/api";
import { lerJsonOk } from "@/lib/leituraJson";
import {
  acompanhamentoTerminou, acompanharRascunho, acompanhandoRascunho, listarSlides, mensagemDoCarrossel, resumirCarrossel,
} from "@/lib/carrossel";
import { ChipEstiloDoCanal, useEstiloDoCanal } from "@/components/studio/EstiloDoCanal";
import { TextModelSelect } from "@/components/TextModelSelect";
import { SeletorModeloImagem } from "@/components/SeletorModeloImagem";
import { Campo, Etapa, GRADE, ICONE_CARD, INP, RODAPE, SEL } from "@/components/ui/Etapas";
import { Brush, GalleryHorizontalEnd, Layers, Palette, PenLine, Ratio, Shapes } from "lucide-react";

type Slide = {
  index: number;
  role: string;
  tag?: string;
  blocks: string[];
  accent?: string[];
  image_url?: string;
  slide_url?: string;
  status?: string;
  error?: string;
  cancelado?: boolean;
  enhanced?: boolean;
};

type Plano = {
  topic?: string;
  headline?: string;
  family?: string;
  axis?: string;
  caption?: string;
  slides?: Slide[];
  status?: string;
  error?: string;
  mode?: string;
  format?: string;
  tone?: string;
};

const PAPEIS: Record<string, string> = {
  capa: "Capa",
  hook: "Gancho",
  contexto: "Contexto",
  mecanismo: "Mecanismo",
  prova: "Prova",
  expansao: "Virada",
  aplicacao: "Na prática",
  direcao: "Direção",
  assinatura: "Assinatura",
};

const sel = SEL;

export function Carrossel({
  draftId, card, onDraft, onMedia, platforms,
}: {
  draftId: string | null;
  card: React.CSSProperties;
  /** Redes marcadas em "🎯 Para quais redes é a próxima mídia?" (vazio = todas). */
  platforms?: string[];
  onDraft?: (id: string) => void;
  onMedia?: () => void;
}) {
  const [topic, setTopic] = useState("");
  const [slides, setSlides] = useState(9);
  const [format, setFormat] = useState("retrato");
  const [mode, setMode] = useState("editorial");
  const [tone, setTone] = useState("light");
  // Modelo de TEXTO: é ele que escreve headline, narrativa e direção de arte. Nasce em PREMIUM,
  // e não no Equilibrado que é o default do resto do app, porque aqui a economia sai cara: o plano
  // é UMA geração de texto contra N imagens no render, e é a copy que decide se o post funciona.
  // Poupar na headline pra depois gastar 9 imagens num carrossel morno é trocar o barato pelo caro.
  //
  // "Profundo" e não "Avançado": em 03/08/2026 a linha do Avançado estava recusando as chamadas no
  // provedor e a geração caía calada na reserva — o cliente pagava o tier caro e recebia o de
  // baixo. Premium só vale se ENTREGAR; quando a linha voltar, é uma palavra aqui. O seletor
  // mostra ⚠️ nos modelos instáveis e continua aceitando qualquer tier.
  const [textModel, setTextModel] = useState("txt-profundo");
  // Modelo de IMAGEM do render. O servidor JÁ aceitava `model` (imageT2IModel lê do request) — o
  // que faltava era a tela oferecer a escolha: o carrossel é a peça que mais gasta imagem (N
  // slides por clique) e era a única que não deixava escolher o motor.
  const [imageModels, setImageModels] = useState<{ slug: string; display_name: string; cost_credits: number | null; real_name?: string; qualities?: unknown[]; origem?: string }[]>([]);
  const [imageModel, setImageModel] = useState("");
  const [busy, setBusy] = useState<"" | "plano" | "render" | "video" | "melhorar">("");
  const [melhorando, setMelhorando] = useState<number | null>(null);
  const [msg, setMsg] = useState("");
  useRedeDeProtecao((m) => { setBusy(""); setMsg("❌ " + m); });
  const [plano, setPlano] = useState<Plano | null>(null);
  // UMA leitura ativa por rascunho: `acompanharRascunho` (lib/carrossel) cancela a anterior ao
  // começar outra e não agenda a próxima antes de a atual responder.
  const pararRef = useRef<(() => void) | null>(null);

  const parar = useCallback(() => {
    pararRef.current?.();
    pararRef.current = null;
  }, []);
  useEffect(() => parar, [parar]);

  // Só os t2i: o render do slide parte do texto. O i2i entra sozinho no servidor quando o slide
  // herda a capa — e ali a escolha é do backend, não desta lista.
  useEffect(() => {
    sfetch("/api/gen-models?kind=image").then((r) => r.json()).then((j) => {
      const list = (Array.isArray(j) ? j : j?.data ?? []).filter((m: { subtype?: string }) => m.subtype === "text_to_image");
      setImageModels(list);
      // Default = o MAIS BARATO, igual ao card de Imagem. Aqui pesa mais: um clique = N slides,
      // então estrear no caro multiplica a conta por N sem ninguém ter pedido.
      const barato = [...list].sort((a: { cost_credits: number | null }, b: { cost_credits: number | null }) =>
        (a.cost_credits ?? 1e9) - (b.cost_credits ?? 1e9))[0];
      if (barato) setImageModel((cur) => cur || barato.slug);
    }).catch(() => {});
  }, []);

  // Polling do rascunho: o plano e o render são assíncronos (fila), então a tela lê o estado real
  // em vez de adivinhar pelo tempo. Termina quando não há plano sendo escrito nem slide
  // renderizando — e a mensagem final sai dos SLIDES (quantos prontos, quais falharam), não do
  // status geral do plano: um plano "concluído" com slide em erro não pode dizer "Pronto" (A5).
  const lerRascunho = useCallback(async (did: string): Promise<Plano | null> => {
    const r = await lerJsonOk(() => sfetch(`/api/studio/draft?id=${did}`));
    if (!r.ok) return null;
    const j = r.dados as { ok?: boolean; draft?: { carousel?: Plano | null } };
    return j?.ok ? (j.draft?.carousel ?? null) : null;
  }, []);

  const acompanhar = useCallback((did: string) => {
    parar();
    pararRef.current = acompanharRascunho<Plano>({
      draftId: did,
      ler: () => lerRascunho(did),
      aoLer: (c) => {
        if (!c) return false;
        setPlano(c);
        onMedia?.();
        setMsg(mensagemDoCarrossel(c));
        if (!acompanhamentoTerminou(c)) return false;
        setBusy("");
        return true;
      },
      aoEstourar: () => { setBusy(""); setMsg("⏳ Está demorando — a Central de Tarefas (🔔 no topo) avisa quando terminar, mesmo se você sair desta tela."); },
    });
  }, [parar, onMedia, lerRascunho]);

  // Reabrir a página (ou voltar para a aba) com um rascunho que JÁ tem carrossel: o plano e os
  // slides vivem no rascunho, mas a tela só os lia durante a geração. Depois de recarregar, os
  // cartões sumiam, e como a grade de baixo não repete mais os slides (2026-12-10), o carrossel
  // pronto ficava sem lugar para aparecer. Aqui a tela lê o rascunho ao abrir.
  const carregadoRef = useRef<string | null>(null);
  useEffect(() => {
    if (!draftId || carregadoRef.current === draftId) return;
    carregadoRef.current = draftId;
    // Sem "cancelar no cleanup": o `acompanhar` muda de identidade a cada render do Estúdio, o
    // efeito reexecuta e um cleanup descartaria a resposta desta leitura. A trava é a ref.
    void lerRascunho(draftId).then((c) => {
      if (carregadoRef.current !== draftId || !c) return;
      setPlano((atual) => atual ?? c);
      if (c.format) setFormat(c.format);
      if (c.mode) setMode(c.mode);
      if (c.tone) setTone(c.tone);
      // Só retoma o acompanhamento se ninguém estiver acompanhando (quem acabou de pedir o plano já está).
      if (!acompanhandoRascunho(draftId) && !acompanhamentoTerminou(c)) {
        setBusy(c.status === "generating" ? "plano" : "render");
        acompanhar(draftId);
      } else if (resumirCarrossel(c).erros.length > 0) {
        // Reabriu com slide em erro: a tela já mostra o que falhou e como retomar.
        setMsg(mensagemDoCarrossel(c));
      }
    });
  }, [draftId, acompanhar, lerRascunho]);

  const [estiloDoCanal, alternarEstiloDoCanal] = useEstiloDoCanal();

  async function gerarPlano() {
    if (!topic.trim()) { setMsg("❌ Descreva o tema ou cole o conteúdo."); return; }
    setBusy("plano"); setMsg("✍️ Escrevendo o carrossel…");
    const r = await sfetch("/api/studio/carousel", {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ draftId: draftId || undefined, topic: topic.trim(), slides, format, mode, textModel: textModel || undefined, platforms: platforms?.length ? platforms : undefined, ...(estiloDoCanal ? { estilo_do_canal: true } : {}) }),
    });
    const d = await r.json();
    if (!d.ok) { setBusy(""); setMsg("❌ " + (d.message || d.error)); return; }
    onDraft?.(String(d.draftId));
    acompanhar(String(d.draftId));
  }

  async function renderizar(only?: number, retomar?: boolean) {
    const did = draftId || "";
    if (!did) { setMsg("❌ Gere o plano primeiro."); return; }
    setBusy("render"); setMsg("🎨 Enfileirando o render…");
    const r = await sfetch("/api/studio/carousel-render", {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ draftId: did, tone, ...(imageModel ? { model: imageModel } : {}), ...(only !== undefined ? { only } : {}), ...(retomar ? { retomar: true } : {}) }),
    });
    const d = await r.json();
    if (!d.ok) { setBusy(""); setMsg("❌ " + (d.message || d.error)); return; }
    setMsg("🎨 " + d.message);
    acompanhar(did);
  }

  // 🎬 Junta os slides prontos num vídeo (o backend /studio/carousel-video já existia e nunca
  // teve botão: o carrossel virava vídeo só por quem chamasse a API na mão).
  // ✨ Melhorar NO LUGAR: o servidor refaz o fundo do slide em alta e recompõe o mesmo texto por
  // cima. Não nasce arquivo novo — o slide continua sendo um só, na mesma posição.
  async function melhorar(i: number) {
    if (!draftId || busy !== "") return;
    setBusy("melhorar"); setMelhorando(i); setMsg("✨ Melhorando o slide… pode levar alguns minutos; não feche a página.");
    try {
      const r = await sfetch("/api/studio/carousel-enhance", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ draftId, index: i }),
      });
      const d = await r.json().catch(() => ({}));
      if (!d.ok) { setMsg("❌ " + (d.message || d.error || "não foi possível melhorar")); return; }
      if (d.carousel) setPlano(d.carousel);
      onMedia?.();
      setMsg("✅ Slide melhorado.");
    } catch {
      setMsg("❌ não foi possível melhorar o slide");
    } finally {
      setBusy(""); setMelhorando(null);
    }
  }

  // Vídeo com narração por padrão: sem voz ele é um slideshow mudo e perde para o próprio carrossel.
  const [comVoz, setComVoz] = useState(true);
  async function virarVideo() {
    const did = draftId || "";
    if (!did) { setMsg("❌ Gere o plano primeiro."); return; }
    setBusy("video"); setMsg("🎬 Montando o vídeo do carrossel…");
    const r = await sfetch("/api/studio/carousel-video", {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ draftId: did, narration: comVoz }),
    });
    const d = await r.json();
    if (!d.ok) { setBusy(""); setMsg("❌ " + (d.message || d.error)); return; }
    setMsg("🎬 " + (d.message || "Vídeo em montagem — aparece na galeria."));
    acompanhar(did);
  }

  const lista = plano?.slides ?? [];
  const temPlano = lista.length > 0 && plano?.status !== "generating";
  const custo = lista.length;
  const resumo = resumirCarrossel(plano);

  return (
    <div style={{ ...card, borderColor: "rgba(99,102,241,.4)", display: "flex", flexDirection: "column", gap: 18 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
        <span style={{ ...ICONE_CARD, background: "rgba(99,102,241,.18)", color: "#818cf8" }}><GalleryHorizontalEnd size={18} /></span>
        <strong style={{ fontSize: "1.02rem" }}>Carrossel</strong>
      </div>
      <p className="txt" style={{ color: "var(--muted)", margin: "-8px 0 0", fontSize: ".82rem" }}>
        Um tema vira uma peça editorial: <strong>headline</strong>, arquitetura narrativa de {slides} slides e direção de arte por slide.
        Você <strong>lê e edita o plano antes</strong> — o render só acontece depois, e é ele que gasta imagem.
        O texto sai num <strong>modelo premium</strong> por padrão: é a copy que decide se o post funciona.
      </p>

      <Etapa n={1} icone={PenLine} titulo="Tema" ajuda="Uma frase, ou cole um texto, uma transcrição, um rascunho">
      <textarea
        value={topic} onChange={(e) => setTopic(e.target.value)} rows={3}
        placeholder="Ex.: bicicletas elétricas em São Paulo — ou cole aqui um texto, uma transcrição, um rascunho"
        style={{ ...INP, resize: "vertical" }}
      />
      </Etapa>

      <Etapa n={2} icone={Shapes} titulo="Formato e modelos" ajuda="Quem escreve e quem desenha são modelos separados">
      <div style={GRADE}>
        <Campo icone={Layers} rotulo="Slides">
          <select value={slides} onChange={(e) => setSlides(Number(e.target.value))} style={sel} title="9 é o padrão: capa, gancho, mecanismo, prova, virada, prática, direção e assinatura.">
            <option value={5}>5 — curto</option>
            <option value={7}>7 — médio</option>
            <option value={9}>9 — padrão</option>
            <option value={12}>12 — longo</option>
          </select>
        </Campo>
        <Campo icone={Ratio} rotulo="Formato">
          <select value={format} onChange={(e) => setFormat(e.target.value)} style={sel} title="Retrato 4:5 é o formato de feed que mais ocupa a tela no Instagram.">
            <option value="retrato">🖼️ 4:5 retrato</option>
            <option value="feed">🖼️ 1:1 quadrado</option>
            <option value="story">🖼️ 9:16 story</option>
            <option value="paisagem">🖼️ 16:9 paisagem</option>
          </select>
        </Campo>
        <Campo icone={Palette} rotulo="Fundo">
          <select value={tone} onChange={(e) => setTone(e.target.value)} style={sel} title="O registro tonal do feed. Escuro é escolha, não padrão: escurecer uma marca de feed claro é o erro mais comum do formato.">
            <option value="light">☀️ Claro</option>
            <option value="dark">🌙 Escuro</option>
          </select>
        </Campo>
        <TextModelSelect value={textModel} onChange={setTextModel} label="Modelo do texto"
          title="Quem ESCREVE o carrossel: headline, narrativa e direção de arte. O plano custa uma geração de texto — é o lugar mais barato pra pagar por qualidade, porque a copy decide se o post funciona." />
        {/* Quem DESENHA os slides. Separado do modelo de texto de propósito: um escreve, o outro
            renderiza, e o custo mora aqui — um clique de render = N imagens. */}
        <SeletorModeloImagem modelos={imageModels} valor={imageModel} onChange={setImageModel} estilo={sel}
          rotulo="Modelo da imagem" />
        <Campo icone={Brush} rotulo="Acabamento">
          <select value={mode} onChange={(e) => setMode(e.target.value)} style={sel} title="Editorial: a IA gera o fundo e o texto é composto por cima — tipografia perfeita e igual em todos os slides. Arte-total: a IA escreve o texto dentro da imagem (mais livre, mais sujeito a erro de ortografia).">
            <option value="editorial">✒️ Editorial (recomendado)</option>
            <option value="arte-total">🎨 Arte-total (avançado)</option>
          </select>
        </Campo>
      </div>
      </Etapa>

      <div style={RODAPE}>
        <ChipEstiloDoCanal ligado={estiloDoCanal} alternar={alternarEstiloDoCanal} disabled={busy !== ""} onde="a imagem de cada slide" />
        <button className="btn ok auto" disabled={busy !== ""} onClick={gerarPlano}>
          {busy === "plano" ? "✍️ Escrevendo…" : "✍️ Escrever o carrossel"}
        </button>
        {temPlano && (
          <button className="btn auto" disabled={busy !== ""} onClick={() => renderizar()}
            title={`Gera ${custo} imagens — uma por slide. A capa sai primeiro e vira a referência visual das outras.`}>
            {busy === "render" ? "🎨 Renderizando…" : `🎨 Renderizar ${custo} slides`}
          </button>
        )}
        {/* Slides prontos viram VÍDEO — mesma lógica do "juntar" do Motion: a peça existe em
            pedaços e alguém precisa montá-la. Só aparece quando há slide renderizado. */}
        {temPlano && lista.some((sl) => sl.image_url) && (
          <button className="btn edit auto" disabled={busy !== ""} onClick={virarVideo}
            title="Monta os slides já renderizados num vídeo, na ordem. Não gera imagem nova.">
            {busy === "video" ? "🎬 Montando…" : "🎬 Juntar num vídeo"}
          </button>
        )}
        {temPlano && lista.some((sl) => sl.image_url) && (
          <label className="txt" style={{ display: "inline-flex", alignItems: "center", gap: 6, fontSize: ".8rem", cursor: "pointer" }}
            title="Com narração, uma voz lê cada bloco e o ritmo segue a fala. Sem narração, o vídeo sai mudo e mais curto.">
            <input type="checkbox" checked={comVoz} onChange={(e) => setComVoz(e.target.checked)} /> Vídeo com narração
          </label>
        )}
        {temPlano && (
          <span className="txt" style={{ fontSize: ".76rem", color: "var(--muted)" }}>
            Custo do render: <strong style={{ color: "var(--text)" }}>{custo} imagens</strong> (1 por slide).
          </span>
        )}
      </div>

      {msg && <p className="txt" role="status" style={{ fontSize: ".82rem", margin: 0, color: "var(--muted)" }}>{msg}</p>}

      {/* Slide em erro: a ação de retomar fica aqui, com o custo — só o que falhou, sem repagar os prontos. */}
      {temPlano && busy === "" && resumo.erros.length > 0 && (
        <div>
          <button className="btn edit auto" onClick={() => (resumo.erros.length === 1 ? renderizar(resumo.erros[0]) : renderizar(undefined, true))}
            title="Gera de novo só o que falhou, com a capa pronta como referência. Os slides prontos não são refeitos nem cobrados.">
            {resumo.erros.length === 1
              ? `🔁 Tentar novamente o slide ${listarSlides(resumo.erros)} (1 imagem)`
              : resumo.capaFalhou
                ? `🔁 Retomar a capa e os dependentes (${resumo.custoRetomada} imagens)`
                : `🔁 Tentar novamente os slides ${listarSlides(resumo.erros)} (${resumo.custoRetomada} imagens)`}
          </button>
        </div>
      )}

      {temPlano && (
        <div style={{ display: "flex", flexDirection: "column", gap: 10, borderTop: "1px solid var(--line)", paddingTop: 12 }}>
          <div>
            <div className="txt" style={{ fontSize: ".7rem", color: "var(--muted)", textTransform: "uppercase", letterSpacing: ".08em" }}>
              Headline{plano?.family ? ` · ${plano.family}` : ""}{plano?.axis ? ` · ${plano.axis}` : ""}
            </div>
            <div style={{ fontSize: "1.02rem", fontWeight: 800, marginTop: 3 }}>{plano?.headline}</div>
          </div>

          <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(min(220px, 100%), 1fr))", gap: 10 }}>
            {lista.map((s, i) => (
              <div key={i} style={{ border: "1px solid var(--line)", borderRadius: 10, padding: 10, background: "var(--bg2)", display: "flex", flexDirection: "column", gap: 6 }}>
                <div style={{ display: "flex", alignItems: "center", gap: 6 }}>
                  <span style={{ fontSize: ".62rem", fontWeight: 800, letterSpacing: ".06em", textTransform: "uppercase", color: "var(--peach)" }}>
                    {PAPEIS[s.role] || s.role}
                  </span>
                  {s.tag && <span className="txt" style={{ fontSize: ".62rem", color: "var(--muted)" }}>{s.tag}</span>}
                  {s.status === "rendering" && <span className="txt" style={{ marginLeft: "auto", fontSize: ".62rem", color: "var(--muted)" }}>⏳</span>}
                  {s.status === "error" && <span title={s.error} style={{ marginLeft: "auto", fontSize: ".62rem", color: "#ef4444" }}>{s.cancelado ? "⛔ cancelado" : "❌ erro"}</span>}
                </div>
                {s.slide_url ? (
                  <img src={s.slide_url} alt="" style={{ width: "100%", borderRadius: 6, display: "block" }} />
                ) : null}
                {(s.blocks || []).map((b, j) => (
                  <p key={j} className="txt" style={{ margin: 0, fontSize: j === 0 ? ".84rem" : ".76rem", fontWeight: j === 0 ? 700 : 400, color: j === 0 ? "var(--text)" : "var(--muted)" }}>{b}</p>
                ))}
                {s.slide_url || s.status === "error" ? (
                  <div style={{ display: "flex", gap: 6, flexWrap: "wrap", marginTop: "auto" }}>
                    {/* Re-render POR SLIDE: consertar um slide fraco não deve custar o carrossel inteiro. */}
                    <button className="btn edit xs" style={{ flex: 1 }} disabled={busy !== "" || (!!s.cancelado && resumo.capaFalhou)} onClick={() => renderizar(i)}
                      title="Gera de novo só este slide, usando a capa já pronta como referência (1 imagem).">
                      🔁 Refazer
                    </button>
                    {s.slide_url && s.status === "ready" && (
                      <button className="btn edit xs" style={{ flex: 1 }} disabled={busy !== "" || !!s.enhanced} onClick={() => melhorar(i)}
                        title={s.enhanced ? "Este slide já foi melhorado." : "Dobra a qualidade da imagem deste slide e redesenha o texto por cima. Troca o arquivo do slide, sem criar outro."}>
                        {melhorando === i ? "✨ Melhorando…" : s.enhanced ? "✨ Melhorado" : "✨ Melhorar"}
                      </button>
                    )}
                  </div>
                ) : null}
              </div>
            ))}
          </div>

          {plano?.caption && (
            <div>
              <div className="txt" style={{ fontSize: ".7rem", color: "var(--muted)", textTransform: "uppercase", letterSpacing: ".08em" }}>Legenda</div>
              <p className="txt" style={{ whiteSpace: "pre-wrap", margin: "3px 0 0", fontSize: ".82rem" }}>{plano.caption}</p>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
