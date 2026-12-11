"use client";

// 🎙️ NARRAÇÃO avulsa (aba Áudio, 2026-12-05): texto → voz → Galeria. Mesmo caminho da prévia de
// narração do Roteiro (/studio/tts), agora com tela própria e o seletor de Modelo à vista.

import { useEffect, useState } from "react";
import Link from "next/link";
import { Cpu, Languages, Mic, PenLine } from "lucide-react";
import { Console } from "@/lib/api";
import { Modelo, modeloEscolhido, type ModeloInfo } from "@/components/Modelo";
import { NarradorSeletor } from "@/components/NarradorSeletor";
import { Campo, Etapa, GRADE, ICONE_CARD, INP, RODAPE, SEL } from "@/components/ui/Etapas";
import { useToast } from "@/components/ui/Toast";
import { AvisosVoz } from "@/components/AvisosVoz";
import { Voz, type Previa } from "@/lib/pronuncia";

const soNarracao = (m: ModeloInfo) => !m.subtype || m.subtype === "text_to_speech";
const IDIOMAS: [string, string][] = [["pt-BR", "Português (BR)"], ["en-US", "Inglês (US)"]];

// Mesmo desenho das telas de Vídeo e Imagem (etapas numeradas), e o MESMO seletor de narrador do
// Clipe rápido e do Filme: a lista segue o idioma e dá para ouvir antes de gerar (2026-12-10).
export function Narracao() {
  const toast = useToast();
  const [texto, setTexto] = useState("");
  const [lang, setLang] = useState("pt-BR");
  const [voz, setVoz] = useState("");
  const [busy, setBusy] = useState(false);
  const [url, setUrl] = useState("");
  // 🗣️ Conferência do texto falado (dicionário de pronúncia + números por extenso), ANTES de gerar.
  const [previa, setPrevia] = useState<Previa | null>(null);
  useEffect(() => {
    const t = texto.trim();
    if (!t) { setPrevia(null); return; }
    let vivo = true;
    const id = window.setTimeout(() => {
      Voz.previa(t, null, lang).then((p) => { if (vivo) setPrevia(p); }).catch(() => { if (vivo) setPrevia(null); });
    }, 700);
    return () => { vivo = false; window.clearTimeout(id); };
  }, [texto, lang]);

  async function gerar() {
    const t = texto.trim();
    if (!t) return toast.err("Escreva o texto da narração.");
    setBusy(true); setUrl("");
    try {
      const d = await Console.tts(t, voz || undefined, lang, modeloEscolhido("audio") || undefined);
      if (!d.ok || !d.url) return toast.err(d.error || "Não foi possível gerar a narração.");
      setUrl(d.url);
      // O /studio/tts já anexa o áudio a um rascunho (= Galeria); salvar de novo duplicava.
      toast.ok("Narração pronta. Está na Galeria.", { label: "Ver", href: "/galeria" });
    } catch (e) {
      toast.err(e instanceof Error ? e.message : "Erro ao gerar a narração.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="card" style={{ maxWidth: 860 }}>
      <div className="body" style={{ gap: 18 }}>
        <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
          <span style={{ ...ICONE_CARD, background: "rgba(16,185,129,.16)", color: "#34d399" }}><Mic size={18} /></span>
          <strong style={{ fontSize: "1.02rem" }}>Narração</strong>
        </div>
        <Etapa n={1} icone={PenLine} titulo="Texto" ajuda="O que vai ser falado">
          <textarea value={texto} onChange={(e) => setTexto(e.target.value)} rows={6} disabled={busy}
            placeholder="Escreva o texto que vai ser narrado."
            style={{ ...INP, resize: "vertical", lineHeight: 1.5 }} />
          {previa && <AvisosVoz avisos={previa.avisos} falado={previa.falado} original={texto} />}
          <Link href="/pronuncia" prefetch={false} className="linkbtn" style={{ fontSize: ".76rem", alignSelf: "flex-start" }}>Dicionário de pronúncia e velocidade da voz</Link>
        </Etapa>
        <Etapa n={2} icone={Mic} titulo="Voz" ajuda="Ouça a amostra ou a primeira frase do seu texto antes de gerar">
          <NarradorSeletor lang={lang} value={voz} onChange={setVoz} texto={texto} disabled={busy} semModelo
            antes={
              <Campo icone={Languages} rotulo="Idioma">
                <select value={lang} onChange={(e) => setLang(e.target.value)} disabled={busy} style={SEL}>
                  {IDIOMAS.map(([v, r]) => <option key={v} value={v}>{r}</option>)}
                </select>
              </Campo>
            } />
        </Etapa>
        <Etapa n={3} icone={Cpu} titulo="Modelo">
          <div style={GRADE}><Modelo kind="audio" filtro={soNarracao} cheio /></div>
        </Etapa>
        <div style={RODAPE}>
          <button type="button" className="btn ok auto" onClick={gerar} disabled={busy || !texto.trim()}>
            <Mic size={16} /> {busy ? "Gerando…" : "Gerar narração"}
          </button>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>A narração vai para a Galeria como áudio.</span>
        </div>
        {url && <audio controls src={url} style={{ width: "100%" }} />}
      </div>
    </div>
  );
}
