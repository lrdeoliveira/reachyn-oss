"use client";

// 🎙️ NARRADOR com prévia (2026-12-10, pedido do dono: "narração em inglês também, e um simulador
// para selecionar e ouvir a narração selecionada").
//   - A lista segue o IDIOMA da peça: português traz as vozes PT-BR da conta, inglês as de inglês
//     (GET /api/studio/voices?lang=…, filtro no engine).
//   - ▶ Amostra: o áudio de exemplo que o provedor guarda para cada voz. Grátis, mas é a frase dele.
//   - 🔊 Ouvir o meu texto: a primeira frase do SEU texto na voz escolhida e no idioma escolhido.
//     Custa uma narração (a mesma rota das amostras do roteiro, /api/studio/voice-samples).
// Em português, "" = a voz da conta (como sempre foi). Em inglês a voz da conta (que fala PT) não
// serve: o seletor já escolhe a primeira voz de inglês.
import { useEffect, useRef, useState, type ReactNode } from "react";
import { Mic, Play, Square, Volume2 } from "lucide-react";
import { sfetch } from "@/lib/api";
import { Campo, GRADE, SEL } from "@/components/ui/Etapas";

export type VozNarrador = { id: string; name: string; gender?: string; accent?: string; language?: string; preview_url?: string };

const rotulo = (v: VozNarrador) => {
  const extra = [v.gender, v.accent].map((s) => (s || "").trim()).filter(Boolean).join(" · ");
  return extra ? `${v.name} (${extra})` : v.name;
};

export function NarradorSeletor({ lang, value, onChange, texto, disabled, extra, antes, acoes }: {
  lang: string;
  value: string;
  onChange: (id: string) => void;
  /** Texto para "Ouvir o meu texto" (o roteiro/conteúdo). Vazio = o botão fica desligado. */
  texto?: string;
  disabled?: boolean;
  /** Voz a mais na lista (ex.: a voz clonada do usuário). */
  extra?: { id: string; name: string };
  /** Campos que ficam na MESMA linha do narrador (ex.: Idioma): mesma grade, mesma altura. */
  antes?: ReactNode;
  /** Ações a mais na fila de botões, depois de ouvir (ex.: clonar a voz). */
  acoes?: ReactNode;
}) {
  const ingles = lang.startsWith("en");
  const [vozes, setVozes] = useState<VozNarrador[]>([]);
  const [vozConta, setVozConta] = useState("");
  const [tocando, setTocando] = useState<"" | "amostra" | "texto">("");
  const [gerando, setGerando] = useState(false);
  const [erro, setErro] = useState("");
  const audio = useRef<HTMLAudioElement | null>(null);

  useEffect(() => {
    let vivo = true;
    sfetch(`/api/studio/voices?lang=${ingles ? "en-US" : "pt-BR"}`).then((r) => r.json())
      .then((d) => { if (vivo && d?.ok && Array.isArray(d.voices)) setVozes(d.voices as VozNarrador[]); })
      .catch(() => {});
    return () => { vivo = false; };
  }, [ingles]);
  useEffect(() => {
    sfetch("/api/usage").then((r) => r.json()).then((d) => { if (d?.ok) setVozConta(String(d.voice_id ?? "")); }).catch(() => {});
  }, []);

  // Em inglês, a voz escolhida tem de ser uma voz de inglês: senão, a primeira da lista.
  useEffect(() => {
    if (!vozes.length) return;
    const naLista = vozes.some((v) => v.id === value);
    if (ingles && !naLista) onChange(vozes[0].id);
    if (!ingles && value && !naLista && value !== vozConta && value !== extra?.id) onChange("");
  }, [ingles, vozes, value, vozConta, onChange, extra?.id]);

  useEffect(() => () => { audio.current?.pause(); }, []);

  const efetiva = value || (ingles ? "" : vozConta);
  const atual = vozes.find((v) => v.id === efetiva);

  function parar() {
    audio.current?.pause();
    audio.current = null;
    setTocando("");
  }
  function tocar(url: string, tipo: "amostra" | "texto") {
    parar();
    const a = new Audio(url);
    audio.current = a;
    a.onended = () => setTocando("");
    a.onerror = () => { setTocando(""); setErro("Não deu para tocar o áudio."); };
    setTocando(tipo);
    a.play().catch(() => setTocando(""));
  }
  async function ouvirTexto() {
    if (!texto?.trim() || !efetiva) return;
    setGerando(true); setErro("");
    try {
      const r = await sfetch("/api/studio/voice-samples", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ text: texto, voice_ids: [efetiva], lang: ingles ? "en-US" : "pt-BR" }),
      });
      const d = await r.json();
      const url = d?.samples?.[0]?.url as string | undefined;
      if (!d?.ok || !url) setErro(d?.error || "A voz não respondeu agora. Tente de novo.");
      else tocar(url, "texto");
    } catch { setErro("A voz não respondeu agora. Tente de novo."); }
    finally { setGerando(false); }
  }

  // Campos numa grade (rótulo em cima, 40px de altura, iguais aos demais da etapa) e, embaixo,
  // UMA fila de ações. Antes o bloco era uma coluna solta no meio de uma fila alinhada pela base:
  // o Idioma descia para a altura dos botões e o conjunto ficava torto.
  const temVozes = vozes.length > 0;
  if (!temVozes && !antes && !acoes) return null;
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
      <div style={GRADE}>
        {antes}
        {temVozes && (
          <Campo icone={Mic} rotulo={`Narrador · ${ingles ? "inglês" : "português"}`} largo>
            <select value={value} onChange={(e) => { parar(); onChange(e.target.value); }} disabled={disabled} style={SEL}
              title="Quem narra a peça. A lista segue o idioma escolhido.">
              {!ingles && (
                <option value="">Padrão da conta{(() => { const v = vozes.find((x) => x.id === vozConta); return v ? ` — ${v.name}` : ""; })()}</option>
              )}
              {vozes.filter((v) => ingles || v.id !== vozConta).map((v) => <option key={v.id} value={v.id}>{rotulo(v)}</option>)}
              {!ingles && extra && extra.id !== vozConta && !vozes.some((v) => v.id === extra.id) && <option value={extra.id}>{extra.name}</option>}
            </select>
          </Campo>
        )}
      </div>
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
        {temVozes && (
          <>
            <button type="button" disabled={!atual?.preview_url} className="btn edit sm"
              onClick={() => (tocando === "amostra" ? parar() : atual?.preview_url && tocar(atual.preview_url, "amostra"))}
              title={atual?.preview_url ? "Amostra pronta desta voz (grátis; é a frase de exemplo da voz)" : "Esta voz não tem amostra pronta"}>
              {tocando === "amostra" ? <Square size={13} /> : <Play size={13} />} {tocando === "amostra" ? "Parar" : "Amostra"}
            </button>
            <button type="button" disabled={!texto?.trim() || gerando || !efetiva} className="btn edit sm"
              onClick={() => (tocando === "texto" ? parar() : ouvirTexto())}
              title={texto?.trim() ? "A primeira frase do seu texto nesta voz e neste idioma (custa uma narração)" : "Escreva o conteúdo para ouvir na voz"}>
              {tocando === "texto" ? <Square size={13} /> : <Volume2 size={13} />} {gerando ? "Gerando…" : tocando === "texto" ? "Parar" : "Ouvir o meu texto"}
            </button>
          </>
        )}
        {acoes}
        {erro && <span className="txt" style={{ color: "var(--amber)", fontSize: ".74rem" }}>{erro}</span>}
      </div>
    </div>
  );
}
