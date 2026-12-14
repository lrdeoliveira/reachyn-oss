"use client";

// 🎵 Card de MÚSICA do Estúdio (RedFox AI · Música). Estado e geração em useMusica.

import { Cpu, Music, PenLine } from "lucide-react";
import { Campo, Etapa, GRADE, ICONE_CARD, RODAPE, SEL, INP } from "@/components/ui/Etapas";
import { nomeModelo } from "@/lib/motor";
import { CARD as card } from "./tipos";
import type { Musica } from "./useMusica";

export function CardMusica({ musica, busy, anyBusy }: { musica: Musica; busy: string | null; anyBusy: boolean }) {
  const { musicPrompt, setMusicPrompt, musicInstrumental, setMusicInstrumental, musicLyrics, setMusicLyrics, elevenComLetra, musicSeconds, setMusicSeconds, musicModel, setMusicModel, musicasDisponiveis, gerarMusica } = musica;
  return (
    <div style={{ ...card, borderColor: "rgba(236,72,153,.4)", display: "flex", flexDirection: "column", gap: 18 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
        <span style={{ ...ICONE_CARD, background: "rgba(236,72,153,.18)", color: "#f472b6" }}><Music size={18} /></span>
        <strong style={{ fontSize: "1.02rem" }}>Música</strong>
      </div>
      <Etapa n={1} icone={PenLine} titulo="Como é a música" ajuda="Estilo, clima e instrumentos">
        <textarea value={musicPrompt} onChange={(e) => setMusicPrompt(e.target.value)} placeholder="Ex.: indie folk melancólico, violão suave, clima introspectivo" rows={2} style={{ ...INP, resize: "vertical" }} />
      </Etapa>
      <Etapa n={2} icone={Cpu} titulo="Modelo e voz">
        {musicasDisponiveis.length > 0 && (
          <div style={GRADE}>
            <Campo icone={Cpu} rotulo="Modelo">
              <select value={musicModel} onChange={(e) => setMusicModel(e.target.value)} disabled={anyBusy} title="Modelo da música" style={SEL}>
                {/* O padrão é o Lyria 3 Pro (decisão de 2026-12-11): não repete o mesmo modelo na lista. */}
                <option value="">Padrão — Lyria 3 Pro</option>
                {musicasDisponiveis.filter((m) => m.slug !== "audio-lyria-pro").map((m) => <option key={m.slug} value={m.slug}>{nomeModelo(m)}</option>)}
              </select>
            </Campo>
          </div>
        )}
        {!musicInstrumental && (
          <Campo icone={PenLine} rotulo="Letra (opcional)">
            <textarea value={musicLyrics} onChange={(e) => setMusicLyrics(e.target.value)} disabled={anyBusy} rows={4} style={{ ...INP, resize: "vertical" }}
              placeholder={"Cole a letra. Marque as partes com [Verse], [Chorus]…\nSem letra, o modelo escolhe o que cantar."} />
          </Campo>
        )}
        {elevenComLetra && (
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>
            Eleven Music v2.5 com letra: a faixa dura no máximo 2 minutos e a letra não é cortada no meio.
          </span>
        )}
        <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
          <button type="button" onClick={() => setMusicInstrumental(!musicInstrumental)} className={musicInstrumental ? "chip on" : "chip"} title="Sem vocais (só instrumental)">
            <Music size={14} /> Instrumental{musicInstrumental ? " ✓" : ""}
          </button>
          <select value={musicSeconds} onChange={(e) => setMusicSeconds(Number(e.target.value))} disabled={anyBusy} style={{ ...SEL, width: "auto" }}
            title="Tamanho da faixa. A música é gerada e cortada nesse tempo, com o volume baixando no fim.">
            <option value={15}>15 segundos</option>
            <option value={30}>30 segundos</option>
            <option value={60}>1 minuto</option>
            <option value={90}>1 min 30 s</option>
            <option value={120}>2 minutos</option>
            <option value={0} disabled={elevenComLetra}>Faixa inteira (~3 min)</option>
          </select>
        </div>
      </Etapa>
      <div style={RODAPE}>
        <button className="btn ok auto" disabled={anyBusy} onClick={() => gerarMusica()}><Music size={16} /> {busy === "music" ? "Gerando música…" : "Gerar música"}</button>
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>A música vai para a Galeria como áudio.</span>
      </div>
    </div>
  );
}
