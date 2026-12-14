"use client";

// 🎬 Prévia em blocos (2026-12-11). Planeja a tomada com caixas cinza no Blender do servidor
// (sem crédito) e devolve o vídeo de referência + o prompt de 7 partes para o modelo de vídeo.
// Regras do método (estudo dos estúdios que usam Blender como guia):
//   · personagem = corpo + cabeça, sem braços; a tampa colorida diz quem é;
//   · corpo com frente vermelha, lados verdes e costas pretas (o modelo sabe para onde olha);
//   · objeto em cor chapada; veículo com frente amarela e traseira vermelha;
//   · escala e velocidade reais; uma ideia de câmera por tomada; eventos em segundos inteiros.
import { useCallback, useEffect, useRef, useState } from "react";
import { Box, Camera, Clapperboard, Copy, Film, Image as ImageIcon, Plus, Trash2, Users, X } from "lucide-react";
import { sfetch } from "@/lib/api";
import { Campo, Etapa, GRADE, INP, RODAPE, SEL } from "@/components/ui/Etapas";
import { Spinner } from "@/components/ui/Spinner";
import { GalleryPicker } from "@/components/GalleryPicker";

const CORES_TAMPA = ["laranja", "branco", "azul", "rosa", "amarelo", "roxo"] as const;
const CORES_OBJETO = ["amarelo", "magenta", "azul", "ciano", "verde", "laranja", "rosa", "roxo"] as const;
const COR_CSS: Record<string, string> = {
  laranja: "#ff7a0d", branco: "#f2f2f2", azul: "#1a5aff", rosa: "#ff66b3", amarelo: "#ffe60d",
  roxo: "#8026d9", magenta: "#f20dbf", ciano: "#0de6f2", verde: "#1abf26",
};
const ACOES = [
  ["parado", "Parado"], ["anda", "Anda"], ["corre", "Corre"], ["atravessa", "Atravessa"],
  ["aproxima", "Vem para a câmera"], ["afasta", "Se afasta"],
] as const;
const MOVIMENTOS = [
  ["static", "Parada"], ["dolly_in", "Avança"], ["dolly_out", "Recua"], ["pan", "Panorâmica"],
  ["orbit", "Arco em volta"], ["tracking", "Acompanha de lado"], ["crane_up", "Sobe (grua)"], ["crane_down", "Desce (grua)"],
] as const;

type Ator = { nome: string; altura: number; acao: string; de: [number, number]; para: [number, number]; inicio: number; fim: number; olhar: number };
type Objeto = { nome: string; forma: string; tamanho: number; pos: [number, number, number] };
type Veiculo = { nome: string; tipo: string; de: [number, number]; para: [number, number]; inicio: number; fim: number };
type Evento = { segundo: number; texto: string };

const num = (v: string, d = 0) => (Number.isFinite(Number(v)) ? Number(v) : d);

/** Corpo do POST /api/previz: plano numérico (vai ao Blender) + nomes e textos (só no prompt). */
export function montarPedido(p: {
  duracao: number; aspecto: string; cenario: string; movimento: string; lente: number; distancia: number;
  alturaCam: number; alvo: string; tremida: boolean; atores: Ator[]; objetos: Objeto[]; veiculos: Veiculo[];
  eventos: Evento[]; visual: string;
}) {
  return {
    plano: {
      duracao: p.duracao, aspecto: p.aspecto, cenario: p.cenario,
      atores: p.atores.map((a, i) => ({ cor: CORES_TAMPA[i], altura: a.altura, acao: a.acao, de: a.de, para: a.acao === "parado" ? a.de : a.para, inicio: a.inicio, fim: a.fim, olhar: a.olhar })),
      objetos: p.objetos.map((o, i) => ({ forma: o.forma, cor: CORES_OBJETO[i % CORES_OBJETO.length], tamanho: o.tamanho, pos: o.pos })),
      veiculos: p.veiculos.map((v) => ({ tipo: v.tipo, de: v.de, para: v.para, inicio: v.inicio, fim: v.fim })),
      camera: { movimento: p.movimento, lente: p.lente, distancia: p.distancia, altura: p.alturaCam, alvo: p.alvo, tremida: p.tremida },
    },
    nomes: { atores: p.atores.map((a) => a.nome), objetos: p.objetos.map((o) => o.nome), veiculos: p.veiculos.map((v) => v.nome) },
    eventos: p.eventos.filter((e) => e.texto.trim() !== ""),
    visual: p.visual,
  };
}

function Bolinha({ cor }: { cor: string }) {
  return <span aria-hidden style={{ display: "inline-block", width: 12, height: 12, borderRadius: 3, background: COR_CSS[cor] ?? "#999", border: "1px solid var(--line)", marginRight: 6, verticalAlign: "middle" }} />;
}

function Par({ rotulo, v, onChange }: { rotulo: string; v: [number, number]; onChange: (v: [number, number]) => void }) {
  return (
    <label style={{ display: "flex", gap: 4, alignItems: "center", fontSize: ".8rem" }}>
      {rotulo}
      <input aria-label={`${rotulo} x`} style={{ ...INP, width: 64 }} type="number" step="0.5" value={v[0]} onChange={(e) => onChange([num(e.target.value), v[1]])} />
      <input aria-label={`${rotulo} y`} style={{ ...INP, width: 64 }} type="number" step="0.5" value={v[1]} onChange={(e) => onChange([v[0], num(e.target.value)])} />
    </label>
  );
}

type FaixaFinal = { key: string; label: string; creditosPorSegundo: number };
type ModeloFinal = { slug: string; nome: string; nota?: string; imagensMax: number; duracaoMax: number; faixas: FaixaFinal[] };
type InfoFinal = { disponivel: boolean; padrao?: string | null; modelos: ModeloFinal[] };
type EstadoFinal = { status: string; url?: string; error?: string };

/** Créditos do vídeo final: mesma conta do console (US$/s × 200 × segundos até o teto do modelo). */
export function creditosFinal(modelo: ModeloFinal | null | undefined, faixa: string, segundos: number): number | null {
  const porSeg = modelo?.faixas.find((f) => f.key === faixa)?.creditosPorSegundo;
  return porSeg ? Math.ceil(Math.round(porSeg * Math.min(segundos, modelo!.duracaoMax) * 100) / 100) : null;
}

/**
 * Vídeo final pela API: a prévia vai como "video 1" e as fichas como "image 1..N", na ordem em
 * que o prompt cita (personagens, depois veículos, depois o cenário).
 */
function VideoFinal({ video, prompt, duracao, aspecto }: { video: string; prompt: string; duracao: number; aspecto: string }) {
  const [info, setInfo] = useState<InfoFinal | null>(null);
  const [fichas, setFichas] = useState<string[]>([]);
  const [galeria, setGaleria] = useState(false);
  const [slug, setSlug] = useState("");
  const [resolucao, setResolucao] = useState("");
  const [estado, setEstado] = useState<EstadoFinal | null>(null);
  const [erro, setErro] = useState("");
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const modelo = info?.modelos.find((m) => m.slug === slug) ?? null;
  const segundos = Math.min(Math.max(5, duracao), modelo?.duracaoMax ?? 12);
  const custo = creditosFinal(modelo, resolucao, segundos);

  // Trocar de modelo: volta para a 1ª resolução dele (a mais barata) e corta as fichas no teto.
  const escolherModelo = useCallback((s: string, lista: InfoFinal["modelos"]) => {
    const m = lista.find((x) => x.slug === s);
    if (!m) return;
    setSlug(s);
    setResolucao(m.faixas[0]?.key ?? "");
    setFichas((xs) => xs.slice(0, m.imagensMax));
  }, []);

  useEffect(() => {
    sfetch("/api/previz/final").then((r) => r.json()).then((j) => {
      if (!j?.ok) return;
      setInfo(j);
      if (j.padrao) escolherModelo(j.padrao, j.modelos ?? []);
    }).catch(() => undefined);
    return () => { if (timer.current) clearTimeout(timer.current); };
  }, [escolherModelo]);

  function acompanhar(jobId: string) {
    timer.current = setTimeout(async () => {
      try {
        const j = await (await sfetch(`/api/previz/final/${encodeURIComponent(jobId)}`)).json();
        setEstado(j);
        if (j.status === "queued" || j.status === "processing") acompanhar(jobId);
      } catch { acompanhar(jobId); }
    }, 5000);
  }

  async function gerar() {
    setErro(""); setEstado({ status: "queued" });
    try {
      const r = await sfetch("/api/previz/final", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ modelo: slug, video, prompt, imagens: fichas, duracao: segundos, aspecto, resolucao }),
      });
      const j = await r.json().catch(() => ({}));
      if (!r.ok || !j.ok) { setEstado(null); setErro(j.error || j.message || "O vídeo final não começou."); return; }
      acompanhar(j.jobId);
    } catch {
      setEstado(null); setErro("Sem conexão com o servidor.");
    }
  }

  if (!info) return null;
  if (!info.disponivel || !modelo) {
    return <p style={{ fontSize: ".85rem", color: "var(--muted)", margin: 0 }}>O vídeo final direto daqui ainda não está ligado na sua conta. Use o prompt acima no modelo que aceita vídeo de referência.</p>;
  }
  const rodando = estado?.status === "queued" || estado?.status === "processing";
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 10, paddingTop: 12, borderTop: "1px solid var(--line)" }}>
      <strong style={{ fontSize: ".95rem" }}><Film size={15} style={{ verticalAlign: "-2px" }} /> Vídeo final</strong>
      <span style={{ fontSize: ".82rem", color: "var(--muted)" }}>
        A prévia vai como vídeo 1. Escolha as fichas na ordem do prompt: imagem 1 = personagem 1, depois os outros, os veículos e o cenário.
      </span>
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
        {fichas.map((u, i) => (
          <span key={u + i} style={{ position: "relative", display: "inline-block" }}>
            <img src={u} alt={`Imagem ${i + 1}`} style={{ width: 64, height: 64, objectFit: "cover", borderRadius: 6, border: "1px solid var(--line)" }} />
            <span style={{ position: "absolute", left: 3, top: 2, fontSize: ".7rem", background: "rgba(0,0,0,.7)", color: "#fff", borderRadius: 4, padding: "0 4px" }}>{i + 1}</span>
            <button type="button" className="fechar claro" aria-label={`Tirar imagem ${i + 1}`} onClick={() => setFichas((xs) => xs.filter((_, k) => k !== i))} style={{ position: "absolute", right: -6, top: -6, background: "rgba(0,0,0,.7)" }}><X size={12} /></button>
          </span>
        ))}
        {fichas.length < modelo.imagensMax && <button type="button" className="btn sm" onClick={() => setGaleria(true)}><ImageIcon size={14} /> Ficha da galeria</button>}
      </div>
      <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
        <select aria-label="Modelo do vídeo final" style={{ ...SEL, width: 230 }} value={slug} onChange={(e) => escolherModelo(e.target.value, info?.modelos ?? [])}>
          {info.modelos.map((m) => <option key={m.slug} value={m.slug}>{m.nome}</option>)}
        </select>
        <select aria-label="Resolução" style={{ ...SEL, width: 110 }} value={resolucao} onChange={(e) => setResolucao(e.target.value)}>
          {modelo.faixas.map((f, i) => <option key={f.key} value={f.key}>{f.label}{i === 0 && modelo.faixas.length > 1 ? " (rascunho)" : ""}</option>)}
        </select>
        <button type="button" className="btn ok" onClick={gerar} disabled={rodando}>
          {rodando ? <Spinner /> : <Film size={15} />} {rodando ? "Gerando o vídeo final…" : `Gerar vídeo final${custo ? ` (${segundos} s · ${custo} créditos)` : ""}`}
        </button>
      </div>
      <span style={{ fontSize: ".8rem", color: "var(--muted)" }}>
        {modelo.nota}. Até {modelo.imagensMax} fichas e {modelo.duracaoMax} s{Math.max(5, duracao) > modelo.duracaoMax ? `: a prévia tem ${duracao} s, o vídeo sai com ${modelo.duracaoMax} s` : ""}.
      </span>
      {erro && <span role="alert" style={{ color: "var(--red)" }}>{erro}</span>}
      {estado?.status === "failed" && <span role="alert" style={{ color: "var(--red)" }}>{estado.error}</span>}
      {estado?.status === "done" && estado.url && (
        <>
          <video src={estado.url} controls style={{ width: "100%", maxHeight: 460, borderRadius: 8, background: "#000" }} />
          <span style={{ fontSize: ".82rem", color: "var(--muted)" }}>Guardado na Galeria.</span>
        </>
      )}
      {galeria && <GalleryPicker kind="image" onClose={() => setGaleria(false)} onPick={(u) => { setFichas((xs) => [...xs, u].slice(0, modelo.imagensMax)); setGaleria(false); }} />}
    </div>
  );
}

export function PrevizStudio() {
  const [duracao, setDuracao] = useState(5);
  const [aspecto, setAspecto] = useState("16:9");
  const [cenario, setCenario] = useState("vazio");
  const [movimento, setMovimento] = useState("dolly_in");
  const [lente, setLente] = useState(35);
  const [distancia, setDistancia] = useState(7);
  const [alturaCam, setAlturaCam] = useState(1.6);
  const [alvo, setAlvo] = useState("centro");
  const [tremida, setTremida] = useState(false);
  const [atores, setAtores] = useState<Ator[]>([{ nome: "", altura: 1.75, acao: "parado", de: [0, 0], para: [0, 5], inicio: 0, fim: 5, olhar: 0 }]);
  const [objetos, setObjetos] = useState<Objeto[]>([]);
  const [veiculos, setVeiculos] = useState<Veiculo[]>([]);
  const [eventos, setEventos] = useState<Evento[]>([]);
  const [visual, setVisual] = useState("");
  const [busy, setBusy] = useState(false);
  const [erro, setErro] = useState("");
  const [saida, setSaida] = useState<{ video: string; prompt: string; avisos: string[] } | null>(null);
  const [copiado, setCopiado] = useState(false);

  const mudaAtor = (i: number, p: Partial<Ator>) => setAtores((xs) => xs.map((a, k) => (k === i ? { ...a, ...p } : a)));
  const mudaObj = (i: number, p: Partial<Objeto>) => setObjetos((xs) => xs.map((a, k) => (k === i ? { ...a, ...p } : a)));
  const mudaVeic = (i: number, p: Partial<Veiculo>) => setVeiculos((xs) => xs.map((a, k) => (k === i ? { ...a, ...p } : a)));

  async function renderizar() {
    setBusy(true); setErro(""); setSaida(null); setCopiado(false);
    try {
      const corpo = montarPedido({ duracao, aspecto, cenario, movimento, lente, distancia, alturaCam, alvo, tremida, atores, objetos, veiculos, eventos, visual });
      const r = await sfetch("/api/previz", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(corpo) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok || !j.ok) { setErro(j.error || j.message || "A prévia não renderizou."); return; }
      setSaida({ video: j.video, prompt: j.prompt, avisos: j.avisos ?? [] });
    } catch {
      setErro("Sem conexão com o servidor.");
    } finally {
      setBusy(false);
    }
  }

  async function copiar() {
    if (!saida) return;
    try { await navigator.clipboard.writeText(saida.prompt); setCopiado(true); } catch { setCopiado(false); }
  }

  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 16 }}>
      <p style={{ margin: 0, color: "var(--muted)", fontSize: ".88rem" }}>
        Planeje a câmera com blocos antes de gastar crédito. O vídeo cinza vai como <strong>vídeo de referência</strong> para o
        modelo de vídeo, junto com as fichas dos personagens, e o prompt abaixo diz quem é cada bloco. Medidas em metros:
        <strong> x</strong> é esquerda e direita, <strong>y</strong> é para longe da câmera. A prévia não gasta crédito.
      </p>

      <Etapa n={1} icone={Camera} titulo="Tomada e câmera" ajuda="Uma ideia de câmera por tomada: um avanço, um arco ou um recuo.">
        <div style={GRADE}>
          <Campo icone={Clapperboard} rotulo="Duração (s)">
            <input style={INP} type="number" min={5} max={12} value={duracao} onChange={(e) => setDuracao(Math.max(5, Math.min(12, Math.trunc(num(e.target.value, 5)))))} />
          </Campo>
          <Campo icone={Clapperboard} rotulo="Formato">
            <select style={SEL} value={aspecto} onChange={(e) => setAspecto(e.target.value)}>
              <option value="16:9">Horizontal 16:9</option><option value="9:16">Vertical 9:16</option><option value="1:1">Quadrado 1:1</option>
            </select>
          </Campo>
          <Campo icone={Box} rotulo="Cenário">
            <select style={SEL} value={cenario} onChange={(e) => setCenario(e.target.value)}>
              <option value="vazio">Chão vazio</option><option value="rua">Rua com prédios</option><option value="sala">Sala</option><option value="ponte">Ponte</option>
            </select>
          </Campo>
          <Campo icone={Camera} rotulo="Movimento">
            <select style={SEL} value={movimento} onChange={(e) => setMovimento(e.target.value)}>
              {MOVIMENTOS.map(([v, r]) => <option key={v} value={v}>{r}</option>)}
            </select>
          </Campo>
          <Campo icone={Camera} rotulo={`Lente ${lente} mm`}>
            <input type="range" min={14} max={135} value={lente} onChange={(e) => setLente(num(e.target.value, 35))} />
          </Campo>
          <Campo icone={Camera} rotulo="Distância (m)">
            <input style={INP} type="number" min={1} max={60} step="0.5" value={distancia} onChange={(e) => setDistancia(num(e.target.value, 7))} />
          </Campo>
          <Campo icone={Camera} rotulo="Altura da câmera (m)">
            <input style={INP} type="number" min={0.2} max={40} step="0.1" value={alturaCam} onChange={(e) => setAlturaCam(num(e.target.value, 1.6))} />
          </Campo>
          <Campo icone={Users} rotulo="A câmera segue">
            <select style={SEL} value={alvo} onChange={(e) => setAlvo(e.target.value)}>
              <option value="centro">O centro da cena</option>
              {atores.map((a, i) => <option key={i} value={String(i + 1)}>{a.nome || `Personagem ${i + 1}`}</option>)}
            </select>
          </Campo>
          <label style={{ display: "flex", gap: 8, alignItems: "center" }}>
            <input type="checkbox" checked={tremida} onChange={(e) => setTremida(e.target.checked)} /> Câmera na mão (tremida leve)
          </label>
        </div>
      </Etapa>

      <Etapa n={2} icone={Users} titulo="Personagens" ajuda="Cada um vira corpo + cabeça, sem braços. A cor da tampa diz quem é no prompt.">
        {atores.map((a, i) => (
          <div key={i} style={{ display: "flex", flexWrap: "wrap", gap: 8, alignItems: "center", padding: "8px 0", borderBottom: "1px solid var(--line)" }}>
            <span style={{ fontSize: ".8rem", minWidth: 80 }}><Bolinha cor={CORES_TAMPA[i]} />{CORES_TAMPA[i]}</span>
            <input aria-label="Nome" placeholder="Nome (ex.: Ana)" style={{ ...INP, width: 150 }} value={a.nome} maxLength={60} onChange={(e) => mudaAtor(i, { nome: e.target.value })} />
            <label style={{ fontSize: ".8rem" }}>Altura <input aria-label="Altura" style={{ ...INP, width: 64 }} type="number" min={0.9} max={2.2} step="0.05" value={a.altura} onChange={(e) => mudaAtor(i, { altura: num(e.target.value, 1.75) })} /></label>
            <select aria-label="Ação" style={{ ...SEL, width: 160 }} value={a.acao} onChange={(e) => mudaAtor(i, { acao: e.target.value })}>
              {ACOES.map(([v, r]) => <option key={v} value={v}>{r}</option>)}
            </select>
            <Par rotulo="De" v={a.de} onChange={(v) => mudaAtor(i, { de: v })} />
            {a.acao === "parado" ? (
              <label style={{ fontSize: ".8rem" }}>Olha para <select aria-label="Olha para" style={{ ...SEL, width: 140 }} value={a.olhar} onChange={(e) => mudaAtor(i, { olhar: num(e.target.value) })}>
                <option value={0}>a câmera</option><option value={180}>longe da câmera</option><option value={90}>a esquerda</option><option value={-90}>a direita</option>
              </select></label>
            ) : (
              <>
                <Par rotulo="Até" v={a.para} onChange={(v) => mudaAtor(i, { para: v })} />
                <label style={{ fontSize: ".8rem" }}>do s <input aria-label="Início" style={{ ...INP, width: 52 }} type="number" min={0} max={duracao} value={a.inicio} onChange={(e) => mudaAtor(i, { inicio: Math.trunc(num(e.target.value)) })} /></label>
                <label style={{ fontSize: ".8rem" }}>ao s <input aria-label="Fim" style={{ ...INP, width: 52 }} type="number" min={0} max={duracao} value={a.fim} onChange={(e) => mudaAtor(i, { fim: Math.trunc(num(e.target.value)) })} /></label>
              </>
            )}
            {atores.length > 1 && <button type="button" className="btn sm" aria-label="Remover personagem" onClick={() => setAtores((xs) => xs.filter((_, k) => k !== i))}><Trash2 size={14} /></button>}
          </div>
        ))}
        {atores.length < 6 && (
          <button type="button" className="btn sm" style={{ marginTop: 8 }} onClick={() => setAtores((xs) => [...xs, { nome: "", altura: 1.75, acao: "parado", de: [xs.length * 1.2, 0], para: [xs.length * 1.2, 5], inicio: 0, fim: duracao, olhar: 0 }])}>
            <Plus size={14} /> Personagem
          </button>
        )}
      </Etapa>

      <Etapa n={3} icone={Box} titulo="Objetos e veículos" ajuda="Objeto = forma simples em cor chapada, na altura em que a mão estaria. Veículo: frente amarela, traseira vermelha.">
        {objetos.map((o, i) => (
          <div key={`o${i}`} style={{ display: "flex", flexWrap: "wrap", gap: 8, alignItems: "center", padding: "6px 0" }}>
            <span style={{ fontSize: ".8rem", minWidth: 80 }}><Bolinha cor={CORES_OBJETO[i % CORES_OBJETO.length]} />{CORES_OBJETO[i % CORES_OBJETO.length]}</span>
            <input aria-label="O que é" placeholder="O que é (ex.: uma lanterna)" style={{ ...INP, width: 190 }} value={o.nome} maxLength={60} onChange={(e) => mudaObj(i, { nome: e.target.value })} />
            <select aria-label="Forma" style={{ ...SEL, width: 120 }} value={o.forma} onChange={(e) => mudaObj(i, { forma: e.target.value })}>
              <option value="caixa">Caixa</option><option value="cilindro">Cilindro</option><option value="esfera">Esfera</option>
            </select>
            <label style={{ fontSize: ".8rem" }}>Tamanho <input aria-label="Tamanho" style={{ ...INP, width: 64 }} type="number" min={0.05} max={5} step="0.05" value={o.tamanho} onChange={(e) => mudaObj(i, { tamanho: num(e.target.value, 0.4) })} /></label>
            <label style={{ fontSize: ".8rem" }}>Altura do chão <input aria-label="Altura do chão" style={{ ...INP, width: 64 }} type="number" min={0} max={20} step="0.1" value={o.pos[2]} onChange={(e) => mudaObj(i, { pos: [o.pos[0], o.pos[1], num(e.target.value, 1)] })} /></label>
            <Par rotulo="Onde" v={[o.pos[0], o.pos[1]]} onChange={(v) => mudaObj(i, { pos: [v[0], v[1], o.pos[2]] })} />
            <button type="button" className="btn sm" aria-label="Remover objeto" onClick={() => setObjetos((xs) => xs.filter((_, k) => k !== i))}><Trash2 size={14} /></button>
          </div>
        ))}
        {veiculos.map((v, i) => (
          <div key={`v${i}`} style={{ display: "flex", flexWrap: "wrap", gap: 8, alignItems: "center", padding: "6px 0" }}>
            <input aria-label="Qual veículo" placeholder="Qual (ex.: o SUV preto)" style={{ ...INP, width: 170 }} value={v.nome} maxLength={60} onChange={(e) => mudaVeic(i, { nome: e.target.value })} />
            <select aria-label="Tipo" style={{ ...SEL, width: 120 }} value={v.tipo} onChange={(e) => mudaVeic(i, { tipo: e.target.value })}>
              <option value="carro">Carro</option><option value="moto">Moto</option><option value="caminhao">Caminhão</option><option value="aviao">Avião</option>
            </select>
            <Par rotulo="De" v={v.de} onChange={(x) => mudaVeic(i, { de: x })} />
            <Par rotulo="Até" v={v.para} onChange={(x) => mudaVeic(i, { para: x })} />
            <label style={{ fontSize: ".8rem" }}>do s <input aria-label="Início do veículo" style={{ ...INP, width: 52 }} type="number" min={0} max={duracao} value={v.inicio} onChange={(e) => mudaVeic(i, { inicio: Math.trunc(num(e.target.value)) })} /></label>
            <label style={{ fontSize: ".8rem" }}>ao s <input aria-label="Fim do veículo" style={{ ...INP, width: 52 }} type="number" min={0} max={duracao} value={v.fim} onChange={(e) => mudaVeic(i, { fim: Math.trunc(num(e.target.value)) })} /></label>
            <button type="button" className="btn sm" aria-label="Remover veículo" onClick={() => setVeiculos((xs) => xs.filter((_, k) => k !== i))}><Trash2 size={14} /></button>
          </div>
        ))}
        <div style={{ display: "flex", gap: 8, marginTop: 8 }}>
          {objetos.length < 8 && <button type="button" className="btn sm" onClick={() => setObjetos((xs) => [...xs, { nome: "", forma: "caixa", tamanho: 0.4, pos: [0.5, 0, 1] }])}><Plus size={14} /> Objeto</button>}
          {veiculos.length < 3 && <button type="button" className="btn sm" onClick={() => setVeiculos((xs) => [...xs, { nome: "", tipo: "carro", de: [3, -25], para: [3, 20], inicio: 0, fim: duracao }])}><Plus size={14} /> Veículo</button>}
        </div>
      </Etapa>

      <Etapa n={4} icone={Clapperboard} titulo="O que acontece e o visual" ajuda="Momentos em segundos inteiros (a batida, o tiro, a porta) e a luz e o som do filme. Vai só para o prompt.">
        {eventos.map((e, i) => (
          <div key={i} style={{ display: "flex", gap: 8, alignItems: "center", padding: "4px 0" }}>
            <label style={{ fontSize: ".8rem" }}>No s <input aria-label="Segundo" style={{ ...INP, width: 52 }} type="number" min={0} max={duracao} value={e.segundo} onChange={(x) => setEventos((xs) => xs.map((y, k) => (k === i ? { ...y, segundo: Math.trunc(num(x.target.value)) } : y)))} /></label>
            <input aria-label="O que acontece" placeholder="O que acontece (em inglês rende melhor)" style={{ ...INP, flex: 1 }} maxLength={200} value={e.texto} onChange={(x) => setEventos((xs) => xs.map((y, k) => (k === i ? { ...y, texto: x.target.value } : y)))} />
            <button type="button" className="btn sm" aria-label="Remover momento" onClick={() => setEventos((xs) => xs.filter((_, k) => k !== i))}><Trash2 size={14} /></button>
          </div>
        ))}
        {eventos.length < 8 && <button type="button" className="btn sm" onClick={() => setEventos((xs) => [...xs, { segundo: 0, texto: "" }])}><Plus size={14} /> Momento</button>}
        <textarea aria-label="Visual e som" placeholder="Visual e som (ex.: dawn, wet asphalt, engine roar)" style={{ ...INP, height: 70, marginTop: 10, width: "100%" }} maxLength={600} value={visual} onChange={(e) => setVisual(e.target.value)} />
      </Etapa>

      <div style={RODAPE}>
        <button type="button" className="btn ok" onClick={renderizar} disabled={busy}>
          {busy ? <Spinner /> : <Clapperboard size={15} />} {busy ? "Renderizando a prévia…" : "Renderizar prévia"}
        </button>
        {erro && <span role="alert" style={{ color: "var(--red)" }}>{erro}</span>}
      </div>

      {saida && (
        <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
          <video src={saida.video} controls loop style={{ width: "100%", maxHeight: 420, borderRadius: 8, background: "#000" }} />
          {saida.avisos.map((a, i) => <div key={i} role="status" style={{ color: "#b7791f", fontSize: ".85rem" }}>⚠️ {a}</div>)}
          <label style={{ fontSize: ".85rem", fontWeight: 600 }}>Prompt do vídeo final (pode ajustar; vale também em outro modelo, com a prévia como vídeo 1 e as fichas na ordem das imagens)</label>
          <textarea aria-label="Prompt gerado" value={saida.prompt} onChange={(e) => setSaida((x) => (x ? { ...x, prompt: e.target.value } : x))} style={{ ...INP, height: 220, width: "100%", fontFamily: "ui-monospace, monospace", fontSize: ".8rem" }} />
          <div><button type="button" className="btn sm" onClick={copiar}><Copy size={14} /> {copiado ? "Copiado" : "Copiar prompt"}</button></div>
          <VideoFinal video={saida.video} prompt={saida.prompt} duracao={duracao} aspecto={aspecto} />
        </div>
      )}
    </div>
  );
}
