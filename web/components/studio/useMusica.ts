import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { catalogo, type ModeloInfo } from "@/components/Modelo";
import { daMaquina, useMaquina } from "@/lib/maquina";
import type { ContextoMidia } from "./tipos";

/** Slug do Eleven Music v2.5 no catálogo e o teto de duração dele quando canta uma letra. */
export const ELEVEN_MUSIC = "audio-eleven-music-25";
export const LIMITE_LETRA_S = 120;

/** Card de Música: o pedido, os modelos disponíveis (nuvem + máquinas ligadas) e a geração. */
export function useMusica(ctx: ContextoMidia) {
  const { draftId, media, setMedia, adotarDraft, setBusy, setMsg, intervalo, jobs } = ctx;
  const [musicPrompt, setMusicPrompt] = useState(""); // descrição da música (estilo/mood/tema)
  const [musicInstrumental, setMusicInstrumental] = useState(false); // sem vocais
  const [musicLyrics, setMusicLyrics] = useState(""); // letra do cliente (vazio = o modelo escolhe/inventa a letra)
  // Duração da faixa em segundos (0 = inteira, ~3 min). O motor não aceita duração: o servidor corta com fade.
  const [musicSeconds, setMusicSeconds] = useState(60);
  // Modelo da música: "" = padrão (nuvem). Os do ComfyUI (ex.: YuE2 no Colab) só aparecem com a
  // máquina ligada (2026-12-09); a lista é refeita quando uma máquina liga ou desliga.
  const [musicModel, setMusicModel] = useState("");
  const [musicModels, setMusicModels] = useState<ModeloInfo[]>([]);
  const { ligadas: maquinasLigadas, ligadasChave } = useMaquina();
  useEffect(() => {
    let vivo = true;
    catalogo("audio", ligadasChave).then((l) => { if (vivo) setMusicModels(l.filter((m) => m.subtype === "music")); });
    return () => { vivo = false; };
  }, [ligadasChave]);
  const musicasDisponiveis = daMaquina(musicModels, maquinasLigadas);
  // Modelo escolhido saiu da lista (ex.: trocou de máquina): volta ao padrão. Ajuste na renderização.
  if (musicModel && !musicasDisponiveis.some((m) => m.slug === musicModel)) setMusicModel("");
  // Eleven Music v2.5: com letra, a faixa inteira tem no máximo 120 s (a letra não é cortada no meio).
  const elevenComLetra = musicModel === ELEVEN_MUSIC && !musicInstrumental && musicLyrics.trim() !== "";
  if (elevenComLetra && (musicSeconds === 0 || musicSeconds > LIMITE_LETRA_S)) setMusicSeconds(LIMITE_LETRA_S);

  // Gera uma faixa de música (RedFox AI · Música) e faz polling da galeria até o áudio surgir.
  async function gerarMusica() {
    // Sem post aberto também vale (aba Música): o servidor cria um rascunho "música" e a peça vai pra galeria.
    if (!musicPrompt.trim()) { setMsg("❌ Descreva a música (estilo, mood, tema)."); return; }
    setBusy("music"); setMsg(null);
    const before = media.length;
    const r = await sfetch("/api/studio/music", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, prompt: musicPrompt, instrumental: musicInstrumental, ...(!musicInstrumental && musicLyrics.trim() ? { lyrics: musicLyrics } : {}), seconds: musicSeconds, ...(musicModel ? { model: musicModel } : {}) }) });
    const d = await r.json();
    if (!d.ok) { setBusy(null); return setMsg("❌ " + d.error); }
    setMsg("🎵 " + (d.message || "Gerando música… aparece na galeria em instantes."));
    const did = d.draftId || draftId; adotarDraft(d.draftId);
    const jobId = jobs.registerJob({ type: "draft-media", draftId: Number(did), baseline: before, href: "/galeria", label: `🎵 Música — ${musicPrompt.slice(0, 40) || "sem título"}` });
    let n = 0;
    let encerrado = false;
    const iv = intervalo(async () => {
      n++;
      const rr = await sfetch(`/api/studio/draft?id=${did}`).then((x) => x.json()).catch(() => null);
      if (encerrado) return;
      if (rr?.ok) {
        setMedia(rr.draft.media || []);
        if ((rr.draft.media || []).length > before) { encerrado = true; setMsg("✅ Música pronta na galeria!"); clearInterval(iv); setBusy(null); return; }
      }
      if (n > 40) { encerrado = true; clearInterval(iv); setBusy(null); setMsg("⏳ A música está demorando — a Central de Tarefas (🔔 no topo) avisa quando ficar pronta, mesmo se você sair desta tela."); }
    }, 8000, { jobId, onCancel: () => { encerrado = true; setBusy(null); setMsg("Tarefa cancelada."); } });
  }

  return { musicPrompt, setMusicPrompt, musicInstrumental, setMusicInstrumental, musicLyrics, setMusicLyrics, elevenComLetra, musicSeconds, setMusicSeconds, musicModel, setMusicModel, musicasDisponiveis, gerarMusica };
}

export type Musica = ReturnType<typeof useMusica>;
