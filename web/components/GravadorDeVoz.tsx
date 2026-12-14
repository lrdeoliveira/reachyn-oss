"use client";

// 🎙️ GRAVAR E CLONAR A VOZ: grava pelo microfone (ou recebe um áudio), deixa ouvir, e clona na
// ElevenLabs (vira a voz padrão da conta) ou na HeyGen (entra na lista dos modelos HeyGen Voice).
// A gravação é limpa e convertida para WAV aqui no navegador (lib/wav.ts: limparVoz), formato que os
// dois provedores aceitam.

import { useEffect, useRef, useState } from "react";
import { Mic, Square, Upload } from "lucide-react";
import { useToast } from "@/components/ui/Toast";
import { sfetch } from "@/lib/api";
import { FOLGA_MINIMA_DB, paraWav, type Limpeza } from "@/lib/wav";

type Resumo = Omit<Limpeza, "amostras">;

/** O que a limpeza fez, numa frase. Vazio quando não mexeu em nada que valha dizer. */
export function frasesDaLimpeza(l: Resumo): { feito: string; aviso: string } {
  if (l.semFala) return { feito: "", aviso: "Não deu para achar a fala neste áudio. Confira se o microfone certo está ligado." };
  const partes: string[] = [];
  const tirado = l.antes - l.depois;
  if (tirado >= 0.5) partes.push(`tirei ${tirado.toFixed(1).replace(".", ",")} s de silêncio`);
  if (l.ganhoDb >= 3) partes.push("aumentei o volume");
  const feito = partes.length ? `Áudio limpo: ${partes.join(" e ")}.` : "";
  const aviso = l.folgaDb < FOLGA_MINIMA_DB ? "Tem barulho de fundo: a voz clonada vai copiar esse ruído. Se puder, grave de novo num lugar mais silencioso." : "";
  return { feito, aviso };
}

export type ProvedorDeVoz = "elevenlabs" | "heygen";

const MAX_GRAVACAO = 120; // segundos; um minuto de fala clara já basta
const MINIMO = 15;
const NOTA: React.CSSProperties = { color: "var(--muted)", fontSize: ".76rem", lineHeight: 1.45 };

const TEXTO_PARA_LER = "Olá! Este é um teste para clonar a minha voz. Vou falar de forma natural, no meu ritmo de sempre, como se estivesse conversando com alguém. "
  + "Hoje cedo tomei um café, abri a janela e vi que o dia estava claro. Gosto de explicar as coisas com calma: primeiro o que é, depois por que importa e, por fim, o que fazer. "
  + "Às vezes eu pergunto: será que isso faz sentido? Outras vezes eu afirmo com firmeza: sim, faz! Números também entram, como dois mil e vinte e seis, trinta por cento e sete e meia da noite. "
  + "Para terminar, respiro, sorrio e agradeço por ouvir até aqui.";

const relogio = (s: number) => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, "0")}`;

export function GravadorDeVoz({ heygen, onClonada }: {
  /** A conta pode clonar na HeyGen (o provedor é só do operador). */
  heygen: boolean;
  onClonada: (provedor: ProvedorDeVoz, voiceId: string, pendente: boolean) => void;
}) {
  const toast = useToast();
  const [gravando, setGravando] = useState(false);
  const [tempo, setTempo] = useState(0);
  const [preparando, setPreparando] = useState(false);
  const [audio, setAudio] = useState<{ arquivo: File; url: string; segundos: number; limpeza?: Resumo } | null>(null);
  const [clonando, setClonando] = useState<"" | ProvedorDeVoz>("");
  const gravador = useRef<MediaRecorder | null>(null);
  const microfone = useRef<MediaStream | null>(null);
  const pedacos = useRef<Blob[]>([]);
  const relogioId = useRef(0);
  const urlAtual = useRef("");

  function soltarMicrofone() {
    window.clearInterval(relogioId.current);
    microfone.current?.getTracks().forEach((t) => t.stop());
    microfone.current = null;
  }
  useEffect(() => () => {
    if (gravador.current && gravador.current.state !== "inactive") { gravador.current.onstop = null; gravador.current.stop(); }
    soltarMicrofone();
    if (urlAtual.current) URL.revokeObjectURL(urlAtual.current);
  }, []);

  function guardar(a: { arquivo: File; segundos: number; limpeza?: Resumo } | null) {
    if (urlAtual.current) URL.revokeObjectURL(urlAtual.current);
    urlAtual.current = a ? URL.createObjectURL(a.arquivo) : "";
    setAudio(a ? { ...a, url: urlAtual.current } : null);
  }

  async function receber(bruto: Blob) {
    setPreparando(true);
    try { guardar(await paraWav(bruto)); }
    catch { guardar(null); toast.err("Não deu para ler este áudio. Tente gravar de novo ou envie um MP3 ou WAV."); }
    finally { setPreparando(false); }
  }

  async function gravar() {
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === "undefined") { toast.err("Este navegador não grava áudio. Envie um arquivo."); return; }
    try {
      const fluxo = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
      microfone.current = fluxo;
      const g = new MediaRecorder(fluxo);
      gravador.current = g;
      pedacos.current = [];
      g.ondataavailable = (e) => { if (e.data.size > 0) pedacos.current.push(e.data); };
      g.onstop = () => {
        soltarMicrofone();
        setGravando(false);
        const tudo = new Blob(pedacos.current, { type: g.mimeType || "audio/webm" });
        if (tudo.size > 0) receber(tudo);
      };
      guardar(null);
      setTempo(0);
      g.start();
      setGravando(true);
      const inicio = Date.now();
      relogioId.current = window.setInterval(() => {
        const s = (Date.now() - inicio) / 1000;
        setTempo(s);
        if (s >= MAX_GRAVACAO && g.state !== "inactive") g.stop();
      }, 250);
    } catch {
      soltarMicrofone();
      toast.err("Não deu para usar o microfone. Libere a permissão no navegador ou envie um arquivo.");
    }
  }
  const parar = () => { if (gravador.current && gravador.current.state !== "inactive") gravador.current.stop(); };

  async function clonar(provedor: ProvedorDeVoz) {
    if (!audio) return;
    setClonando(provedor);
    try {
      const fd = new FormData();
      fd.append("file", audio.arquivo);
      fd.append("provider", provedor);
      const r = await sfetch("/api/studio/voice-clone", { method: "POST", body: fd });
      const j = await r.json().catch(() => null);
      if (!j?.ok || !j.voice_id) { toast.err(j?.error || j?.message || "Não deu para clonar a voz agora."); return; }
      onClonada(provedor, String(j.voice_id), Boolean(j.pendente));
    } catch { toast.err("Não deu para clonar a voz agora."); }
    finally { setClonando(""); }
  }

  const curto = !!audio && audio.segundos < MINIMO;
  const ocupado = gravando || preparando || clonando !== "";
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 10, padding: "12px 14px", border: "1px solid var(--line2)", borderRadius: 10, background: "var(--bg2)" }}>
      <span className="txt" style={{ fontSize: ".82rem", fontWeight: 600 }}>Gravar e clonar a minha voz</span>
      <span className="txt" style={NOTA}>
        Grave cerca de um minuto, em lugar silencioso, falando como você fala nos vídeos. Use só a sua voz ou a de quem autorizou.
      </span>
      <details>
        <summary className="txt" style={{ ...NOTA, cursor: "pointer" }}>Texto para ler em voz alta (opcional)</summary>
        <p className="txt" style={{ fontSize: ".84rem", lineHeight: 1.6, margin: "8px 0 0" }}>{TEXTO_PARA_LER}</p>
      </details>
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
        {gravando ? (
          <button type="button" className="btn perigo sm" onClick={parar}><Square size={14} /> Parar · {relogio(tempo)}</button>
        ) : (
          <button type="button" className="btn edit sm" onClick={gravar} disabled={ocupado}><Mic size={14} /> {audio ? "Gravar de novo" : "Gravar"}</button>
        )}
        <label className="btn edit sm" style={ocupado ? { opacity: 0.5, pointerEvents: "none" } : undefined}>
          <Upload size={14} /> Enviar um áudio
          <input type="file" accept="audio/*" disabled={ocupado} style={{ display: "none" }}
            onChange={(e) => { const f = e.target.files?.[0]; e.target.value = ""; if (f) receber(f); }} />
        </label>
        {gravando && <span className="txt" style={NOTA}>Gravando… para sozinho em {relogio(MAX_GRAVACAO)}.</span>}
        {preparando && <span className="txt" style={NOTA}>Preparando o áudio…</span>}
      </div>
      {audio && (
        <>
          <audio src={audio.url} controls style={{ width: "100%", height: 36 }} />
          {audio.limpeza && (() => {
            const { feito, aviso } = frasesDaLimpeza(audio.limpeza);
            return (
              <>
                {feito && <span className="txt" style={NOTA}>{feito}</span>}
                {aviso && <span className="txt" style={{ ...NOTA, color: "var(--warn, #f59e0b)" }}>{aviso}</span>}
              </>
            );
          })()}
          <span className="txt" style={{ ...NOTA, color: curto ? "var(--warn, #f59e0b)" : "var(--muted)" }}>
            {relogio(audio.segundos)} de áudio.{curto ? ` Curto demais para clonar: grave pelo menos ${MINIMO} segundos (o ideal é um minuto).` : audio.segundos < 45 ? " Dá para clonar, mas com um minuto a voz fica mais fiel." : ""}
          </span>
          <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
            <button type="button" className="btn ok sm" disabled={ocupado || curto} onClick={() => clonar("elevenlabs")}
              title="A voz clonada vira a voz padrão da conta (a opção Padrão da conta nos seletores de narrador).">
              {clonando === "elevenlabs" ? "Clonando…" : "Clonar na ElevenLabs"}
            </button>
            {heygen && (
              <button type="button" className="btn ok sm" disabled={ocupado || curto} onClick={() => clonar("heygen")}
                title="A voz clonada aparece no topo da lista de narradores dos modelos HeyGen Voice.">
                {clonando === "heygen" ? "Clonando… (até 1 min)" : "Clonar na HeyGen"}
              </button>
            )}
            <button type="button" className="linkbtn" style={{ fontSize: ".78rem" }} disabled={ocupado} onClick={() => guardar(null)}>Descartar</button>
          </div>
        </>
      )}
    </div>
  );
}
