"use client";

// 🎞️ MONTAR CLIPES — aba própria do Vídeo (2026-12-08). Para quem já tem os clipes prontos
// (gerados fora, ex.: Google Flow): sobe os MP4s, ordena, escreve a fala de cada cena e monta a
// peça completa (voz + legenda + trilha) pelo /api/studio/vox-montar → /v1/filmassemble. Antes
// ficava dentro do Filme e a tela tinha dois "Montar vídeo" fazendo coisas diferentes.

import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { useJobs } from "@/lib/jobs";
import { EstiloLegenda, useEstiloLegenda, legendaPayload } from "@/components/EstiloLegenda";
import { GalleryPicker } from "@/components/GalleryPicker";
import { DRAFT_KEY, dropzone, lbl, parseSRT, rotuloVoz, sel, ta, tetoChars, type Voz } from "@/components/video/VideoStudio";

export function MontadorClipes() {
  const jobs = useJobs();
  const [estiloLegenda, ajustarLegenda] = useEstiloLegenda();
  const [montando, setMontando] = useState(false);
  const [vozes, setVozes] = useState<Voz[]>([]);
  const [voz, setVoz] = useState("");
  const [vozTenant, setVozTenant] = useState("");
  useEffect(() => {
    sfetch("/api/studio/voices").then((r) => r.json())
      .then((d) => { if (d?.ok && Array.isArray(d.voices)) setVozes(d.voices as Voz[]); }).catch(() => {});
    sfetch("/api/usage").then((r) => r.json())
      .then((d) => { if (d?.ok) setVozTenant(String(d.voice_id ?? "")); }).catch(() => {});
  }, []);

  // ── 🎬 MONTADOR — clipes prontos (gerados fora, ex.: Google Flow) → filme concatenado ──────
  // Sobe os MP4s pro nosso storage (/api/studio/upload), ordena, e /api/studio/vox-montar
  // concatena pelo MESMO caminho de montagem da aba Filme (/v1/filmassemble). O resultado cai
  // na Galeria como peça Vox.
  // Um clipe da fila: arquivo subido + a DURAÇÃO REAL medida nele + a FALA daquela cena.
  type ClipeFila = { name: string; url: string; dur: number; script: string };
  const [clipes, setClipes] = useState<ClipeFila[]>([]);
  const [subindo, setSubindo] = useState(false);
  const [montMusica, setMontMusica] = useState(false);
  const [montMusicaDesc, setMontMusicaDesc] = useState("");
  const [montAspect, setMontAspect] = useState("9:16");
  const [montMsg, setMontMsg] = useState<string | null>(null);
  // 🎙️ Montagem COMPLETA (2026-08-06): narração por cena + legenda, além da trilha. Antes o
  // montador SÓ concatenava — quem exportava os clipes de fora (Google Flow etc.) subia o vídeo
  // cru e não tinha como completar a peça.
  const [montNarracao, setMontNarracao] = useState(false);
  const [montLegenda, setMontLegenda] = useState(false);
  // Roteiro colado de uma vez, distribuído por cena (TXT linha a linha ou SRT).
  const [montRoteiro, setMontRoteiro] = useState("");
  // 🖼️ CAPA nos primeiros quadros (2026-12-10): a imagem escolhida ocupa os ~5 primeiros quadros
  // do arquivo final — é o que Instagram e WhatsApp mostram como miniatura. Áudio e legenda não
  // se mexem. `capaQuadros` null = padrão do formato (ligada no 9:16, desligada no 16:9).
  const [capaUrl, setCapaUrl] = useState("");
  const [capaQuadros, setCapaQuadros] = useState<boolean | null>(null);
  const [escolhendoCapa, setEscolhendoCapa] = useState(false);
  const capaLigada = capaQuadros ?? montAspect === "9:16";
  // 🖐️ DRAG-AND-DROP (V2): índice do clipe sendo arrastado. HTML5 drag events puros — o projeto
  // não usa lib de DnD e uma dependência pra reordenar uma lista curta não se paga. Os botões
  // ↑/↓ continuam como fallback de acessibilidade (drag não funciona por teclado).
  const [dragIdx, setDragIdx] = useState<number | null>(null);

  // ⏱️ DURAÇÃO REAL do arquivo, medida ANTES do upload no próprio navegador (metadata do
  // <video>). É ela que dá o teto de caracteres da fala daquela cena — usar um valor fixo (os 6s
  // do Vox) mentiria sobre clipe externo, que tem a duração que tem.
  //
  // ⚠️ PENDÊNCIA CONHECIDA: a medição é do CLIENTE. O servidor re-checa o teto com a duração que
  // a tela mandou (StudioController::voxMontar), mas não a mede sozinho — um ffprobe por URL
  // exigiria endpoint novo no ffmpeg-service + engine + console. O risco é só estético (fala
  // vazando pra cena seguinte numa peça do próprio usuário), não de gasto: a montagem custa 1
  // short independentemente. Quando o probe existir, a régua passa a sair dele.
  function duracaoDoArquivo(file: File): Promise<number> {
    return new Promise((resolve) => {
      const url = URL.createObjectURL(file);
      const v = document.createElement("video");
      v.preload = "metadata";
      const fim = (d: number) => { URL.revokeObjectURL(url); resolve(d); };
      v.onloadedmetadata = () => fim(Number.isFinite(v.duration) ? v.duration : 0);
      v.onerror = () => fim(0);
      v.src = url;
    });
  }

  // 📋 Distribui um roteiro colado pelas cenas, na ordem. Aceita SRT (blocos numerados com
  // timecode) e TXT (uma linha por cena) — é o que sai das ferramentas externas.
  function distribuirRoteiro() {
    const bruto = montRoteiro.trim();
    if (!bruto) return setMontMsg("❌ Cole o roteiro antes de distribuir.");
    if (clipes.length === 0) return setMontMsg("❌ Suba os clipes antes — a distribuição é por cena.");
    const falas = bruto.includes("-->") ? parseSRT(bruto) : bruto.split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
    if (falas.length === 0) return setMontMsg("❌ Não encontrei nenhuma fala no que foi colado.");
    setClipes((cs) => cs.map((c, i) => ({ ...c, script: falas[i] ?? "" })));
    setMontNarracao(true);
    setMontMsg(falas.length === clipes.length
      ? `✅ ${falas.length} falas distribuídas — uma por cena.`
      : `⚠️ ${falas.length} falas para ${clipes.length} cenas: ${falas.length > clipes.length ? "as que sobraram foram ignoradas" : "as cenas finais ficaram mudas"}. Confira antes de montar.`);
  }

  async function subirClipes(files: FileList | null) {
    if (!files || files.length === 0) return;
    setSubindo(true); setMontMsg(null);
    try {
      // Sequencial de propósito: cada upload pode ter 100MB — paralelizar N vídeos pelo mesmo
      // link do cliente só divide a banda e multiplica timeout.
      for (const f of Array.from(files)) {
        // Mede ANTES de subir: o arquivo local está aqui, e depois do upload só teríamos a URL.
        const dur = await duracaoDoArquivo(f);
        const fd = new FormData();
        fd.append("file", f);
        fd.append("kind", "video");
        const draftId = typeof window !== "undefined" ? localStorage.getItem(DRAFT_KEY) : null;
        if (draftId) fd.append("draftId", draftId);
        const r = await sfetch("/api/studio/upload", { method: "POST", body: fd });
        const d = await r.json();
        if (!d.ok) { setMontMsg(`❌ ${f.name}: ${d.error || "falha no upload"}`); continue; }
        if (d.draftId && typeof window !== "undefined") localStorage.setItem(DRAFT_KEY, String(d.draftId));
        const item = (d.media as { url: string }[] | undefined)?.at(-1);
        if (item?.url) setClipes((cs) => [...cs, { name: f.name, url: item.url, dur, script: "" }]);
      }
    } catch (e) { setMontMsg("❌ " + (e as Error).message); } finally { setSubindo(false); }
  }

  function moverClipe(i: number, delta: -1 | 1) {
    setClipes((cs) => {
      const j = i + delta;
      if (j < 0 || j >= cs.length) return cs;
      const out = [...cs];
      [out[i], out[j]] = [out[j], out[i]];
      return out;
    });
  }

  // Solta o clipe arrastado na posição `alvo` (antes do item que está lá).
  function soltarClipe(alvo: number) {
    setClipes((cs) => {
      if (dragIdx === null || dragIdx === alvo) return cs;
      const out = [...cs];
      const [movido] = out.splice(dragIdx, 1);
      out.splice(alvo, 0, movido);
      return out;
    });
    setDragIdx(null);
  }

  async function montarFilme() {
    if (clipes.length < 2) return setMontMsg("❌ Suba ao menos 2 clipes pra montar.");
    // 📏 BARRA A MONTAGEM com cena estourada. O /concat-clips NÃO estica o clipe: a fala maior
    // que a cena vaza pra próxima e a última é cortada. O servidor recusa igual — aqui é pra o
    // usuário ver QUAL cena antes de esperar minutos por um vídeo desalinhado.
    if (montNarracao) {
      const fora = clipes
        .map((c, i) => (c.script.trim() && c.dur > 0 && c.script.trim().length > tetoChars(c.dur) ? i + 1 : 0))
        .filter(Boolean);
      if (fora.length) {
        return setMontMsg(`❌ ${fora.length === 1 ? "A cena" : "As cenas"} ${fora.join(", ")} ${fora.length === 1 ? "tem fala" : "têm falas"} maior${fora.length === 1 ? "" : "es"} do que cabe no clipe — encurte antes de montar (a montagem não estica o vídeo: a fala vazaria pra cena seguinte).`);
      }
      if (clipes.every((c) => !c.script.trim())) {
        return setMontMsg("❌ Narração ligada e nenhuma fala escrita — escreva o texto das cenas ou desligue a narração.");
      }
    }
    setMontando(true); setMontMsg(null);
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
          draftId, clipUrls: clipes.map((c) => c.url), aspect: montAspect,
          music: montMusica, ...(montMusica && montMusicaDesc.trim() ? { musicPrompt: montMusicaDesc.trim() } : {}),
          // 🎙️ Montagem COMPLETA: a fala de cada cena + a duração real medida no arquivo (é ela
          // que o servidor usa pra recobrar o teto). Sem narração, nada disto vai — e o servidor
          // faz o concat puro de sempre.
          ...(montNarracao
            ? {
                narration: true,
                scripts: clipes.map((c) => c.script.trim()),
                durations: clipes.map((c) => c.dur),
                ...(voz ? { voice_id: voz } : {}),
                ...(montLegenda ? { subtitles: true, ...legendaPayload(estiloLegenda) } : {}),
              }
            : {}),
          ...(capaUrl ? { coverUrl: capaUrl, coverFirstFrames: capaLigada } : {}),
        }),
      });
      const d = await r.json();
      if (!d.ok) return setMontMsg("❌ " + d.error);
      if (d.draftId && typeof window !== "undefined") localStorage.setItem(DRAFT_KEY, String(d.draftId));
      setMontMsg("🎬 Montando o filme — aparece na Galeria (categoria Vox) em alguns minutos; a Central de Tarefas (🔔) avisa.");
      jobs.registerJob({ type: "draft-media", draftId: Number(d.draftId || draftId), baseline: before, href: "/galeria", label: `🎬 Montagem Vox — ${clipes.length} clipes` });
    } catch (e) { setMontMsg("❌ " + (e as Error).message); } finally { setMontando(false); }
  }

  const anyBusy = montando || subindo;

  return (
    <article className="card">
      <div className="body" style={{ gap: 12 }}>
      <strong className="title">🎞️ Montar clipes</strong>
      <p className="txt" style={{ color: "var(--muted)", margin: "-4px 0 0", fontSize: ".82rem" }}>
        Já tem os clipes prontos? Suba os vídeos, arrume a ordem, escreva a <strong>fala de cada
        cena</strong> e monte a peça completa (voz + legenda + trilha) — ela cai na
        <strong> Galeria</strong>. O áudio original dos clipes é preservado por baixo.
      </p>
      {/* Dropzone no MESMO desenho do compositor de posts (NovoPost): caixa tracejada em
          var(--line2) sobre var(--bg2). Era um <input type=file> cru no meio do card. */}
      <label htmlFor="vox-clipes" style={dropzone}>
        <span style={{ fontSize: ".9rem", color: "var(--text)", fontWeight: 600 }}>
          {subindo ? "⏳ Subindo…" : "🎞️ Clique para escolher os clipes"}
        </span>
        <span style={{ fontSize: ".74rem", color: "var(--muted)" }}>MP4/MOV, até 100MB cada · dá pra escolher vários de uma vez</span>
      </label>
      <input id="vox-clipes" type="file" accept="video/mp4,video/quicktime" multiple disabled={anyBusy}
        onChange={(e) => { void subirClipes(e.target.files); e.target.value = ""; }} style={{ display: "none" }} />
      {clipes.length === 0 && !subindo && (
        <div className="empty" style={{ padding: 22, fontSize: ".85rem" }}>Nenhum clipe na fila de montagem ainda.</div>
      )}
      {clipes.length > 0 && (
        <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
          {clipes.map((c, i) => (
            // 🖐️ Arraste pra reordenar (↑/↓ continuam como fallback de teclado). preventDefault
            // no dragOver é o que habilita o drop no HTML5 — sem ele o navegador recusa.
            <div key={c.url + i} style={{ display: "flex", flexDirection: "column" }}>
            <div draggable={!anyBusy}
              onDragStart={() => setDragIdx(i)}
              onDragOver={(e) => e.preventDefault()}
              onDrop={(e) => { e.preventDefault(); soltarClipe(i); }}
              onDragEnd={() => setDragIdx(null)}
              title="Arraste pra mudar a posição na montagem"
              style={{ display: "flex", alignItems: "center", gap: 8, background: "var(--bg2)", border: `1px solid ${dragIdx === i ? "var(--red)" : "var(--line)"}`, borderRadius: 8, padding: "6px 10px", cursor: anyBusy ? "default" : "grab", opacity: dragIdx === i ? 0.6 : 1 }}>
              <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }} aria-hidden>⠿</span>
              <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", minWidth: 18 }}>{i + 1}</span>
              <span className="txt" style={{ flex: 1, minWidth: 0, overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap", fontSize: ".82rem" }}>{c.name}</span>
              {/* ⏱️ DURAÇÃO REAL do clipe — é ela que define quanto texto cabe nesta cena. */}
              <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem", whiteSpace: "nowrap" }}
                title={c.dur > 0 ? "Duração medida no arquivo — o teto de caracteres da fala sai daqui." : "Não deu pra medir a duração deste arquivo; o teto de caracteres fica desligado nesta cena."}>
                {c.dur > 0 ? `${c.dur.toFixed(1)}s` : "—"}
              </span>
              <button type="button" className="btn edit xs" disabled={anyBusy || i === 0} onClick={() => moverClipe(i, -1)} title="Subir na ordem">↑</button>
              <button type="button" className="btn edit xs" disabled={anyBusy || i === clipes.length - 1} onClick={() => moverClipe(i, 1)} title="Descer na ordem">↓</button>
              <button type="button" className="btn edit xs" disabled={anyBusy} onClick={() => setClipes((cs) => cs.filter((_, k) => k !== i))} title="Tirar da montagem (o arquivo continua na galeria)">✕</button>
              </div>
              {/* 🎙️ A FALA desta cena. O contador usa a duração REAL do clipe (não os 6s fixos
                  do Vox): a montagem não estica o vídeo, então texto a mais vaza pra cena
                  seguinte e a última é cortada. */}
              {montNarracao && (() => {
                const teto = c.dur > 0 ? tetoChars(c.dur) : 0;
                const tam = c.script.trim().length;
                const estourou = teto > 0 && tam > teto;
                return (
                  <div style={{ display: "flex", flexDirection: "column", gap: 3, marginTop: 6 }}>
                    <textarea value={c.script} rows={2} disabled={anyBusy}
                      onChange={(e) => setClipes((cs) => cs.map((x, k) => (k === i ? { ...x, script: e.target.value } : x)))}
                      placeholder={`Fala da cena ${i + 1} — o que o narrador diz enquanto este clipe roda`}
                      style={{ ...ta, ...(estourou ? { borderColor: "var(--red)" } : {}) }} />
                    <span style={{ alignSelf: "flex-end", fontSize: 10, color: estourou ? "var(--red)" : "var(--muted)", fontWeight: estourou ? 600 : 400 }}>
                      {teto > 0 ? `${tam}/${teto}${estourou ? " · não cabe neste clipe" : ""}` : `${tam} caracteres · duração desconhecida`}
                    </span>
                  </div>
                );
              })()}
            </div>
          ))}
        </div>
      )}

      {/* 📋 ROTEIRO INTEIRO → uma fala por cena. Atalho pra quem já exportou o TXT/SRT da
          ferramenta externa em vez de digitar cena a cena. */}
      {clipes.length > 0 && (
        <details style={{ background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px" }}>
          <summary className="txt" style={{ cursor: "pointer", fontSize: ".82rem", fontWeight: 600 }}>
            📋 Colar roteiro inteiro <span style={{ color: "var(--muted)", fontWeight: 400 }}>— distribui uma fala por cena (TXT linha a linha ou SRT)</span>
          </summary>
          <textarea value={montRoteiro} onChange={(e) => setMontRoteiro(e.target.value)} rows={5} disabled={anyBusy}
            placeholder={"Uma linha por cena…\n\nou cole o SRT exportado da ferramenta (os tempos dele são ignorados: na montagem cada fala é ancorada no início da SUA cena)."}
            style={{ ...ta, marginTop: 8 }} />
          <button type="button" className="btn edit sm" style={{ marginTop: 6 }}
            disabled={anyBusy} onClick={distribuirRoteiro}>
            ↧ Distribuir pelas {clipes.length} cenas
          </button>
        </details>
      )}
      <div style={{ display: "flex", gap: 14, flexWrap: "wrap", alignItems: "flex-end" }}>
        <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
          <label className="txt" style={lbl}>Formato</label>
          <select value={montAspect} onChange={(e) => setMontAspect(e.target.value)} style={sel} title="Proporção do filme montado — os clipes são normalizados pra ela.">
            <option value="9:16">🖼️ 9:16 vertical</option>
            <option value="16:9">🖼️ 16:9 horizontal</option>
          </select>
        </div>
        {/* 🎙️/🔤/🎵 — os três canais da peça. Narração ligada abre o campo de fala em cada
            clipe; a legenda word-level só existe COM narração (é o áudio que dá os tempos —
            regra do próprio ffmpeg-service), então ela acompanha o toggle de voz. */}
        <label className="txt" title="Lê a fala escrita em cada clipe, ancorada no início da SUA cena (anchor_voice_starts)."
          style={{ display: "flex", alignItems: "center", gap: 6, fontSize: ".82rem", cursor: "pointer", paddingBottom: 9 }}>
          <input type="checkbox" checked={montNarracao} onChange={(e) => { setMontNarracao(e.target.checked); if (!e.target.checked) setMontLegenda(false); }} /> 🎙️ Narração por cena
        </label>
        <label className="txt" title={montNarracao ? "Legenda word-level, sincronizada com a locução." : "Ligue a narração antes: a legenda word-level nasce dos tempos do áudio."}
          style={{ display: "flex", alignItems: "center", gap: 6, fontSize: ".82rem", cursor: montNarracao ? "pointer" : "default", opacity: montNarracao ? 1 : 0.5, paddingBottom: 9 }}>
          <input type="checkbox" checked={montLegenda} disabled={!montNarracao} onChange={(e) => setMontLegenda(e.target.checked)} /> 🔤 Legenda
        </label>
        <label className="txt" title="Gera uma trilha instrumental e mixa POR BAIXO do áudio original dos clipes."
          style={{ display: "flex", alignItems: "center", gap: 6, fontSize: ".82rem", cursor: "pointer", paddingBottom: 9 }}>
          <input type="checkbox" checked={montMusica} onChange={(e) => setMontMusica(e.target.checked)} /> 🎵 Trilha de fundo
        </label>
        {montMusica && (
          <input value={montMusicaDesc} onChange={(e) => setMontMusicaDesc(e.target.value)} maxLength={300}
            placeholder="Clima da trilha (opcional) — ex.: documental, tensa, piano minimalista"
            style={{ ...sel, flex: "1 1 200px", minWidth: 0 }} />
        )}
        <button className="btn ok auto" disabled={anyBusy || clipes.length < 2} onClick={montarFilme}
          title="Monta os clipes na ordem acima (com voz/legenda/trilha, se ligadas) e salva o filme na Galeria.">
          {montando ? "Montando…" : "🎬 Montar"}
        </button>
      </div>
      <div style={{ display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
        {capaUrl
          // eslint-disable-next-line @next/next/no-img-element -- miniatura do nosso storage, sem otimizador
          ? <img src={capaUrl} alt="Capa escolhida" style={{ width: 40, height: 40, objectFit: "cover", borderRadius: 6, border: "1px solid var(--line)" }} />
          : null}
        <button className="btn edit sm" type="button" disabled={anyBusy} onClick={() => setEscolhendoCapa(true)}
          title="Imagem da Galeria que vira a miniatura do vídeo no Instagram e no WhatsApp.">
          {capaUrl ? "🖼️ Trocar capa" : "🖼️ Escolher capa"}
        </button>
        {capaUrl && (
          <>
            <label className="txt" title="Coloca a capa nos ~5 primeiros quadros do vídeo (0,2 s). O áudio e a legenda não se mexem."
              style={{ display: "flex", alignItems: "center", gap: 6, fontSize: ".82rem", cursor: "pointer" }}>
              <input type="checkbox" checked={capaLigada} onChange={(e) => setCapaQuadros(e.target.checked)} /> Capa nos primeiros quadros
            </label>
            <button className="btn no xs" type="button" disabled={anyBusy} onClick={() => { setCapaUrl(""); setCapaQuadros(null); }}>Tirar capa</button>
          </>
        )}
        {!capaUrl && (
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>Sem capa, o vídeo sai como está.</span>
        )}
      </div>
      {escolhendoCapa && (
        <GalleryPicker kind="image" onClose={() => setEscolhendoCapa(false)}
          onPick={(url) => { setCapaUrl(url); setEscolhendoCapa(false); }} />
      )}
      {montNarracao && vozes.length > 0 && (
        <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
          <label className="txt" style={lbl}>Narrador</label>
          <select value={voz} onChange={(e) => setVoz(e.target.value)} style={{ ...sel, width: "100%", maxWidth: 320 }}>
            <option value="">🎙️ Padrão da conta{vozes.find((x) => x.id === vozTenant) ? ` — ${vozes.find((x) => x.id === vozTenant)!.name}` : ""}</option>
            {vozes.filter((v) => v.id !== vozTenant).map((v) => <option key={v.id} value={v.id}>🎙️ {rotuloVoz(v)}</option>)}
          </select>
        </div>
      )}
      {montNarracao && (
        <p className="txt" style={{ color: "var(--muted)", margin: 0, fontSize: ".76rem" }}>
          A montagem <strong>não estica o vídeo</strong>:
          a fala que não cabe no clipe vaza pra cena seguinte, por isso o contador barra antes.
        </p>
      )}
      {montLegenda && (
        <details style={{ background: "var(--bg2)", border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px" }}>
          <summary className="txt" style={{ cursor: "pointer", fontSize: ".82rem", fontWeight: 600 }}>
            🔤 Estilo da legenda <span style={{ color: "var(--muted)", fontWeight: 400 }}>— fonte, cor, posição</span>
          </summary>
          <div style={{ marginTop: 10 }}>
            <EstiloLegenda estilo={estiloLegenda} onChange={ajustarLegenda} aspect={montAspect} disabled={anyBusy} />
          </div>
        </details>
      )}
      {montMsg && (montMsg.startsWith("❌")
        ? <div className="err" style={{ margin: 0 }}>{montMsg.replace(/^❌\s*/, "")}</div>
        : <p className="txt" style={{ margin: 0, fontSize: ".88rem" }}>{montMsg}</p>)}
      </div>
    </article>
  );
}
