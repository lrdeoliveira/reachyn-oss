"use client";

import { useState } from "react";
import { Film, Palette, Plus, Sparkles, Trash2, Wand2, Play } from "lucide-react";
import { sfetch } from "@/lib/api";
import { useToast } from "@/components/ui/Toast";
import { Campo, Etapa, GRADE, ICONE_CARD, INP, RODAPE, SEL } from "@/components/ui/Etapas";
import { CARD as card } from "./tipos";

export type StyleSpec = {
  nome: string;
  paleta: {
    bg: string;
    primary: string;
    accent: string;
    text: string;
  };
  iluminacao_textura: string;
  tipografia: string;
  ritmo_corte: string;
  camera: string;
  transicoes: string;
  sfx: string;
  diretriz_imagem: string;
  diretriz_video: string;
  assinatura_visual?: "nenhuma" | "faixa_diagonal" | "barra_topo" | "moldura_editorial";
  nao_copiar: string[];
};

const ASSINATURAS_VISUAIS: Array<{ value: NonNullable<StyleSpec["assinatura_visual"]>; label: string }> = [
  { value: "nenhuma", label: "Nenhuma" },
  { value: "faixa_diagonal", label: "Faixa diagonal" },
  { value: "barra_topo", label: "Barra no topo" },
  { value: "moldura_editorial", label: "Moldura editorial" },
];

const ELEMENTOS_REFINO = [
  { value: "paleta", label: "Paleta de cores" },
  { value: "iluminacao_textura", label: "Iluminação e textura" },
  { value: "tipografia", label: "Tipografia" },
  { value: "ritmo_corte", label: "Ritmo de corte" },
  { value: "camera", label: "Câmera e enquadramento" },
  { value: "transicoes", label: "Transições" },
  { value: "sfx", label: "Assinatura sonora (SFX)" },
  { value: "diretriz_imagem", label: "Diretriz de imagem" },
  { value: "diretriz_video", label: "Diretriz de vídeo" },
  { value: "assinatura_visual", label: "Assinatura visual (<0,5s)" },
];

export function CardExtratorEstilo() {
  const toast = useToast();
  const [urls, setUrls] = useState<string[]>([""]);
  const [hint, setHint] = useState("");
  const [saveToProfile, setSaveToProfile] = useState(true);
  const [busy, setBusy] = useState<"extract" | "refine" | "test" | "frame" | null>(null);

  const [spec, setSpec] = useState<StyleSpec | null>(null);
  const [framesAnalyzed, setFramesAnalyzed] = useState(0);
  const [element, setElement] = useState("iluminacao_textura");
  const [instruction, setInstruction] = useState("");
  const [temaTeste, setTemaTeste] = useState("");
  const [aspectTeste, setAspectTeste] = useState<"16:9" | "9:16">("16:9");

  function setUrlAt(idx: number, val: string) {
    setUrls((prev) => prev.map((u, i) => (i === idx ? val : u)));
  }

  function addUrl() {
    setUrls((prev) => (prev.length < 3 ? [...prev, ""] : prev));
  }

  function removeUrl(idx: number) {
    setUrls((prev) => (prev.length > 1 ? prev.filter((_, i) => i !== idx) : prev));
  }

  async function copiarHex(hex: string) {
    try {
      await navigator.clipboard.writeText(hex);
      toast.ok(`${hex} copiado.`);
    } catch {
      toast.err("Não deu pra copiar o código da cor.");
    }
  }

  async function extrair() {
    const clean = urls.map((u) => u.trim()).filter(Boolean);
    if (clean.length === 0) {
      toast.err("Informe pelo menos 1 URL de vídeo do seu acervo.");
      return;
    }
    setBusy("extract");
    try {
      const res = await sfetch("/api/studio/extrair-estilo", {
        method: "POST",
        body: JSON.stringify({ videoUrls: clean, hint: hint.trim(), saveToProfile }),
      });
      const data = await res.json();
      if (!res.ok || !data?.ok) {
        toast.err(data?.error || "Falha ao extrair estilo.");
        return;
      }
      setSpec(data.style_spec);
      setFramesAnalyzed(Number(data.frames_analyzed || 0));
      toast.ok(saveToProfile ? "Estilo extraído e salvo no perfil do canal." : "Estilo extraído com sucesso.");
    } catch (e) {
      toast.err(e instanceof Error ? e.message : "Erro ao extrair estilo.");
    } finally {
      setBusy(null);
    }
  }

  async function refinar() {
    if (!spec) return;
    if (!instruction.trim()) {
      toast.err("Descreva o ajuste desejado para o elemento selecionado.");
      return;
    }
    setBusy("refine");
    try {
      const res = await sfetch("/api/studio/refinar-estilo", {
        method: "POST",
        body: JSON.stringify({ spec, element, instruction: instruction.trim() }),
      });
      const data = await res.json();
      if (!res.ok || !data?.ok) {
        toast.err(data?.error || "Falha ao refinar estilo.");
        return;
      }
      setSpec(data.style_spec);
      setInstruction("");
      toast.ok("Elemento refinado no estilo do canal.");
    } catch (e) {
      toast.err(e instanceof Error ? e.message : "Erro ao refinar estilo.");
    } finally {
      setBusy(null);
    }
  }

  async function testar1Quadro() {
    if (!spec) return;
    setBusy("frame");
    try {
      const res = await sfetch("/api/studio/testar-estilo-quadro", {
        method: "POST",
        body: JSON.stringify({ spec, tema: temaTeste.trim(), aspect: aspectTeste }),
      });
      const data = await res.json();
      if (!res.ok || !data?.ok) {
        toast.err(data?.error || "Falha ao gerar quadro-teste.");
        return;
      }
      toast.ok(data.message || "Quadro-teste enviado para a Galeria.");
    } catch (e) {
      toast.err(e instanceof Error ? e.message : "Erro ao gerar quadro-teste.");
    } finally {
      setBusy(null);
    }
  }

  async function testar10s() {
    if (!spec) return;
    setBusy("test");
    try {
      const res = await sfetch("/api/studio/testar-estilo", {
        method: "POST",
        body: JSON.stringify({ spec, tema: temaTeste.trim(), aspect: aspectTeste }),
      });
      const data = await res.json();
      if (!res.ok || !data?.ok) {
        toast.err(data?.error || "Falha ao iniciar preview de 10s.");
        return;
      }
      toast.ok(data.message || "Preview de 10s enviado para a Galeria.");
    } catch (e) {
      toast.err(e instanceof Error ? e.message : "Erro ao disparar preview.");
    } finally {
      setBusy(null);
    }
  }

  return (
    <div style={{ ...card, borderColor: "rgba(56,189,248,.4)", display: "flex", flexDirection: "column", gap: 18, marginBottom: 28 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
        <span style={{ ...ICONE_CARD, background: "rgba(56,189,248,.18)", color: "#38bdf8" }}>
          <Sparkles size={18} />
        </span>
        <div>
          <strong style={{ fontSize: "1.02rem" }}>Extrator de Estilo do Canal</strong>
          <div style={{ color: "var(--muted)", fontSize: ".78rem" }}>
            Mede paleta, luz, tipografia, câmera e ritmo de 1 a 3 clipes do seu acervo — sem copiar conteúdo nem personagens.
          </div>
        </div>
      </div>

      <Etapa n={1} icone={Film} titulo="Clipes de referência do acervo" ajuda="1 a 3 vídeos curtos (MP4/MOV/WebM)">
        <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
          {urls.map((u, idx) => (
            <div key={idx} style={{ display: "flex", gap: 8, alignItems: "center" }}>
              <input
                type="url"
                value={u}
                onChange={(e) => setUrlAt(idx, e.target.value)}
                placeholder={`https://... (vídeo de referência ${idx + 1})`}
                disabled={busy !== null}
                style={INP}
              />
              {urls.length > 1 && (
                <button type="button" className="btn no sm" disabled={busy !== null} onClick={() => removeUrl(idx)} title="Remover vídeo">
                  <Trash2 size={14} />
                </button>
              )}
            </div>
          ))}
          <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
            {urls.length < 3 && (
              <button type="button" className="btn edit sm" disabled={busy !== null} onClick={addUrl}>
                <Plus size={14} /> Adicionar vídeo
              </button>
            )}
            <button
              type="button"
              className={saveToProfile ? "chip on" : "chip"}
              disabled={busy !== null}
              onClick={() => setSaveToProfile(!saveToProfile)}
            >
              Salvar no perfil do canal{saveToProfile ? " ✓" : ""}
            </button>
          </div>
        </div>
      </Etapa>

      <Etapa n={2} icone={Palette} titulo="Foco opcional" ajuda="Ex.: focar nas transições e no brilho">
        <input
          type="text"
          value={hint}
          onChange={(e) => setHint(e.target.value)}
          placeholder="Opcional: o que você mais quer preservar desse estilo?"
          disabled={busy !== null}
          style={INP}
        />
      </Etapa>

      <div style={RODAPE}>
        <button type="button" className="btn ok auto" disabled={busy !== null} onClick={extrair}>
          <Sparkles size={16} /> {busy === "extract" ? "Extraindo keyframes e estilo…" : "Extrair estilo"}
        </button>
        {framesAnalyzed > 0 && (
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
            {framesAnalyzed} quadros analisados
          </span>
        )}
      </div>

      {spec && (
        <div style={{ borderTop: "1px solid var(--line)", paddingTop: 16, display: "flex", flexDirection: "column", gap: 14 }}>
          <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", flexWrap: "wrap", gap: 8 }}>
            <strong style={{ fontSize: ".96rem" }}>{spec.nome}</strong>
            <span style={{ color: "var(--muted)", fontSize: ".75rem" }}>Clique numa cor para copiar</span>
          </div>

          <div style={{ display: "flex", borderRadius: 8, overflow: "hidden", height: 42 }}>
            {(["bg", "primary", "accent", "text"] as const).map((k) => (
              <button
                key={k}
                type="button"
                className="cor"
                onClick={() => copiarHex(spec.paleta[k])}
                title={`${k}: ${spec.paleta[k]}`}
                style={{ flex: 1, background: spec.paleta[k] }}
              />
            ))}
          </div>

          <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(220px, 1fr))", gap: 10, fontSize: ".82rem" }}>
            <div><strong>Luz/Textura:</strong> {spec.iluminacao_textura || "—"}</div>
            <div><strong>Tipografia:</strong> {spec.tipografia || "—"}</div>
            <div><strong>Ritmo:</strong> {spec.ritmo_corte || "—"}</div>
            <div><strong>Câmera:</strong> {spec.camera || "—"}</div>
            <div><strong>Transições:</strong> {spec.transicoes || "—"}</div>
            <div><strong>SFX:</strong> {spec.sfx || "—"}</div>
            <div style={{ display: "flex", alignItems: "center", gap: 6 }}>
              <strong>Assinatura:</strong>
              <select
                aria-label="Assinatura visual do canal"
                value={spec.assinatura_visual || "nenhuma"}
                disabled={busy !== null}
                onChange={(e) => setSpec({ ...spec, assinatura_visual: e.target.value as StyleSpec["assinatura_visual"] })}
                style={{ ...SEL, width: "auto", padding: "3px 8px", fontSize: ".78rem" }}
              >
                {ASSINATURAS_VISUAIS.map((a) => (
                  <option key={a.value} value={a.value}>{a.label}</option>
                ))}
              </select>
            </div>
          </div>

          {spec.nao_copiar.length > 0 && (
            <div style={{ fontSize: ".78rem", color: "var(--muted)" }}>
              <strong>Trava não copiar:</strong> {spec.nao_copiar.join(" · ")}
            </div>
          )}

          <div style={GRADE}>
            <Campo icone={Wand2} rotulo="Refinar elemento">
              <select value={element} onChange={(e) => setElement(e.target.value)} disabled={busy !== null} style={SEL}>
                {ELEMENTOS_REFINO.map((el) => (
                  <option key={el.value} value={el.value}>{el.label}</option>
                ))}
              </select>
            </Campo>
            <Campo icone={Wand2} rotulo="Ajuste desejado">
              <input
                type="text"
                value={instruction}
                onChange={(e) => setInstruction(e.target.value)}
                placeholder="Ex.: mais contraste, brilho sutil, cortes mais rápidos"
                disabled={busy !== null}
                style={INP}
              />
            </Campo>
          </div>
          <div style={RODAPE}>
            <button type="button" className="btn edit sm" disabled={busy !== null} onClick={refinar}>
              <Wand2 size={14} /> {busy === "refine" ? "Refinando…" : "Refinar elemento"}
            </button>
          </div>

          <div style={{ borderTop: "1px solid var(--line)", paddingTop: 12, display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
            <input
              type="text"
              value={temaTeste}
              onChange={(e) => setTemaTeste(e.target.value)}
              placeholder="Tema curto para o preview de 10s (opcional)"
              disabled={busy !== null}
              style={{ ...INP, flex: "1 1 220px" }}
            />
            <select
              value={aspectTeste}
              onChange={(e) => setAspectTeste(e.target.value === "9:16" ? "9:16" : "16:9")}
              disabled={busy !== null}
              style={{ ...SEL, width: "auto" }}
            >
              <option value="16:9">16:9 (Horizontal)</option>
              <option value="9:16">9:16 (Vertical)</option>
            </select>
            <button type="button" className="btn edit sm" disabled={busy !== null} onClick={testar1Quadro}>
              <Palette size={14} /> {busy === "frame" ? "Gerando quadro…" : "Testar 1 quadro"}
            </button>
            <button type="button" className="btn ok sm" disabled={busy !== null} onClick={testar10s}>
              <Play size={14} /> {busy === "test" ? "Disparando…" : "Testar estilo (10s)"}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
