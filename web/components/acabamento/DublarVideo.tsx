"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Download, Film, Globe, Languages, Sparkles } from "lucide-react";
import { sfetch } from "@/lib/api";
import { GalleryPicker } from "@/components/GalleryPicker";
import { Campo, Etapa, INP, RODAPE, SEL } from "@/components/ui/Etapas";
import { Spinner } from "@/components/ui/Spinner";
import { Opcoes } from "./comum";
import { emSeguida } from "@/lib/navegador";

type VideoGaleria = {
  id: string;
  kind: string;
  url: string;
  scene?: number | null;
  keyword?: string | null;
  date?: string;
};

type EstadoDublagem = {
  jobId: string;
  status: "queued" | "processing" | "done" | "failed";
  url?: string;
  srtUrl?: string;
  vttUrl?: string;
  error?: string;
};

const POLL_MS = 4000;

export function DublarVideo() {
  const [idiomas, setIdiomas] = useState<string[]>([]);
  const [carregandoIdiomas, setCarregandoIdiomas] = useState(true);
  const [erroIdiomas, setErroIdiomas] = useState<string | null>(null);

  const [videosGaleria, setVideosGaleria] = useState<VideoGaleria[]>([]);
  const [videoUrl, setVideoUrl] = useState("");
  const [abrindoGaleria, setAbrindoGaleria] = useState(false);

  const [buscaIdioma, setBuscaIdioma] = useState("");
  const [outputLanguage, setOutputLanguage] = useState("");
  const [mode, setMode] = useState<"speed" | "precision">("speed");
  const [title, setTitle] = useState("");

  const [enviando, setEnviando] = useState(false);
  const [erroEnvio, setErroEnvio] = useState<string | null>(null);
  const [job, setJob] = useState<EstadoDublagem | null>(null);
  const pollRef = useRef<ReturnType<typeof setInterval> | null>(null);

  const pararPolling = useCallback(() => {
    if (pollRef.current !== null) {
      clearInterval(pollRef.current);
      pollRef.current = null;
    }
  }, []);

  const carregarIdiomas = useCallback(async () => {
    setCarregandoIdiomas(true);
    setErroIdiomas(null);
    try {
      const r = await sfetch("/api/studio/dublagem/idiomas");
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d?.ok || !Array.isArray(d.languages)) {
        throw new Error(d?.error || d?.message || "Não foi possível carregar os idiomas de dublagem.");
      }
      const lista = d.languages.filter((l: unknown): l is string => typeof l === "string" && l.trim().length > 0);
      setIdiomas(lista);
      if (lista.length > 0) {
        setOutputLanguage((atual) => (atual && lista.includes(atual) ? atual : lista[0]));
      }
    } catch (e) {
      setErroIdiomas((e as Error).message || "Não foi possível carregar os idiomas de dublagem.");
    } finally {
      setCarregandoIdiomas(false);
    }
  }, []);

  useEffect(() => {
    void emSeguida(carregarIdiomas);
  }, [carregarIdiomas]);

  useEffect(() => {
    sfetch("/api/media/list")
      .then((r) => r.json())
      .then((d) => {
        if (d?.ok && Array.isArray(d.items)) {
          const videos = (d.items as VideoGaleria[]).filter((it) => it.kind === "video" && it.scene == null && Boolean(it.url));
          setVideosGaleria(videos);
        }
      })
      .catch(() => {});
  }, []);

  useEffect(() => {
    return () => {
      pararPolling();
    };
  }, [pararPolling]);

  const idiomasFiltrados = useMemo(() => {
    const q = buscaIdioma.trim().toLowerCase();
    if (!q) return idiomas;
    return idiomas.filter((l) => l.toLowerCase().includes(q));
  }, [idiomas, buscaIdioma]);

  const idiomaEfetivo = useMemo(() => {
    if (idiomasFiltrados.includes(outputLanguage)) return outputLanguage;
    return idiomasFiltrados[0] ?? outputLanguage;
  }, [idiomasFiltrados, outputLanguage]);

  const iniciarPolling = useCallback((jobId: string) => {
    pararPolling();
    const consultar = async () => {
      try {
        const r = await sfetch(`/api/studio/dublagem/${encodeURIComponent(jobId)}`);
        const d = await r.json().catch(() => ({}));
        if (!r.ok) {
          throw new Error(d?.error || d?.message || "Erro ao consultar o andamento da dublagem.");
        }
        const status = d.status as EstadoDublagem["status"];
        setJob({
          jobId,
          status,
          url: d.url,
          srtUrl: d.srtUrl,
          vttUrl: d.vttUrl,
          error: d.error,
        });
        if (status === "done" || status === "failed") {
          pararPolling();
        }
      } catch (e) {
        setJob({ jobId, status: "failed", error: (e as Error).message });
        pararPolling();
      }
    };
    pollRef.current = setInterval(() => {
      void consultar();
    }, POLL_MS);
  }, [pararPolling]);

  const emAndamento = enviando || job?.status === "queued" || job?.status === "processing";
  const podeDublar = !emAndamento && Boolean(videoUrl.trim()) && Boolean(idiomaEfetivo);

  async function dublar() {
    if (!podeDublar) return;
    setEnviando(true);
    setErroEnvio(null);
    setJob(null);
    pararPolling();
    try {
      const payload: Record<string, unknown> = {
        videoUrl: videoUrl.trim(),
        outputLanguage: idiomaEfetivo,
        mode,
      };
      if (title.trim()) payload.title = title.trim();

      const r = await sfetch("/api/studio/dublagem", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d?.ok || !d?.jobId) {
        throw new Error(d?.error || d?.message || "Não foi possível iniciar a dublagem.");
      }
      const novoJob: EstadoDublagem = {
        jobId: String(d.jobId),
        status: (d.status as EstadoDublagem["status"]) || "queued",
      };
      setJob(novoJob);
      iniciarPolling(novoJob.jobId);
    } catch (e) {
      setErroEnvio((e as Error).message || "Não foi possível iniciar a dublagem.");
    } finally {
      setEnviando(false);
    }
  }

  return (
    <article className="card">
      <div className="body" style={{ gap: 18 }}>
        <div>
          <strong className="title">Dublagem com lip sync</strong>
          <p className="txt" style={{ color: "var(--muted)", margin: "4px 0 0", fontSize: ".85rem" }}>
            Traduz a fala de um vídeo da Galeria para outro idioma ajustando o movimento labial. O vídeo dublado é salvo automaticamente na Galeria.
          </p>
        </div>

        {carregandoIdiomas ? (
          <div style={{ display: "flex", alignItems: "center", gap: 10, padding: "14px 0", color: "var(--muted)" }}>
            <Spinner /> <span>Carregando idiomas disponíveis…</span>
          </div>
        ) : erroIdiomas ? (
          <div className="err" style={{ marginBottom: 0, display: "flex", alignItems: "center", justifyContent: "space-between", gap: 12, flexWrap: "wrap" }}>
            <span>{erroIdiomas}</span>
            <button type="button" className="btn edit sm" onClick={() => void carregarIdiomas()}>
              Tentar de novo
            </button>
          </div>
        ) : (
          <>
            <Etapa n={1} icone={Film} titulo="Vídeo de origem" ajuda="Escolha da Galeria ou cole a URL">
              <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
                <input
                  type="url"
                  aria-label="URL do vídeo"
                  value={videoUrl}
                  onChange={(e) => setVideoUrl(e.target.value)}
                  placeholder="https://… ou escolha um vídeo recente abaixo"
                  style={{ ...INP, flex: "1 1 200px", minWidth: 0 }}
                  disabled={emAndamento}
                />
                <button type="button" className="btn edit sm" disabled={emAndamento} onClick={() => setAbrindoGaleria(true)}>
                  <Film size={14} /> Escolher da Galeria
                </button>
              </div>

              {videosGaleria.length > 0 && (
                <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(min(136px, 100%), 1fr))", gap: 10 }}>
                  {videosGaleria.slice(0, 8).map((v) => {
                    const selecionado = videoUrl === v.url;
                    return (
                      <button
                        key={v.id}
                        type="button"
                        className={`miniatura${selecionado ? " on" : ""}`}
                        disabled={emAndamento}
                        onClick={() => setVideoUrl(v.url)}
                        aria-pressed={selecionado}
                        style={{ display: "flex", flexDirection: "column", textAlign: "left" }}
                      >
                        <video src={v.url} muted preload="metadata" style={{ width: "100%", aspectRatio: "16 / 9", objectFit: "cover", display: "block", background: "#000" }} />
                        <span style={{ padding: "6px 8px", fontSize: ".76rem", fontWeight: selecionado ? 700 : 500, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis", width: "100%" }}>
                          {v.keyword || "Vídeo da Galeria"}
                        </span>
                      </button>
                    );
                  })}
                </div>
              )}
            </Etapa>

            <Etapa n={2} icone={Languages} titulo="Idioma de destino">
              <input
                type="search"
                aria-label="Buscar idioma"
                value={buscaIdioma}
                onChange={(e) => setBuscaIdioma(e.target.value)}
                placeholder="Filtrar idioma… ex.: English, Spanish, Portuguese"
                style={INP}
                disabled={emAndamento}
              />
              <Campo icone={Globe} rotulo="Idioma">
                <select
                  aria-label="Idioma de destino"
                  value={idiomaEfetivo}
                  onChange={(e) => setOutputLanguage(e.target.value)}
                  style={SEL}
                  disabled={emAndamento || idiomasFiltrados.length === 0}
                >
                  {idiomasFiltrados.length === 0 ? (
                    <option value="">Nenhum idioma encontrado</option>
                  ) : (
                    idiomasFiltrados.map((lang) => (
                      <option key={lang} value={lang}>
                        {lang}
                      </option>
                    ))
                  )}
                </select>
              </Campo>
            </Etapa>

            <Etapa n={3} icone={Sparkles} titulo="Qualidade e título">
              <Opcoes
                valor={mode}
                onTrocar={(v) => { if (!emAndamento) setMode(v); }}
                opcoes={[
                  { id: "speed", rotulo: "Rápido · 40 créditos" },
                  { id: "precision", rotulo: "Alta precisão labial · 70 créditos" },
                ]}
              />

              <Campo icone={Film} rotulo="Título (opcional)">
                <input
                  type="text"
                  aria-label="Título da dublagem"
                  value={title}
                  onChange={(e) => setTitle(e.target.value)}
                  placeholder="Ex.: Campanha de lançamento (EN)"
                  style={INP}
                  disabled={emAndamento}
                />
              </Campo>
            </Etapa>

            <div style={RODAPE}>
              <button type="button" className="btn ok auto" disabled={!podeDublar} onClick={() => void dublar()}>
                {emAndamento ? <><Spinner size={14} /> Dublando vídeo…</> : "Dublar com lip sync"}
              </button>
              {job && (job.status === "queued" || job.status === "processing") && (
                <span className="txt" style={{ fontSize: ".84rem", color: "var(--muted)" }}>
                  {job.status === "queued" ? "Na fila de dublagem…" : "Traduzindo fala e sincronizando lábios…"}
                </span>
              )}
            </div>

            {erroEnvio && <div className="err" style={{ marginBottom: 0 }}>{erroEnvio}</div>}
            {job?.status === "failed" && (
              <div className="err" style={{ marginBottom: 0 }}>
                {job.error || "A dublagem falhou. Tente novamente."}
              </div>
            )}

            {job?.status === "done" && job.url && (
              <div style={{ display: "flex", flexDirection: "column", gap: 12, paddingTop: 12, borderTop: "1px solid var(--line)" }}>
                <p className="txt" style={{ margin: 0, fontSize: ".88rem", color: "var(--green)" }}>
                  Vídeo dublado pronto e salvo na <strong>Galeria</strong>.
                </p>
                <video
                  controls
                  playsInline
                  src={job.url}
                  style={{ width: "100%", maxWidth: 560, borderRadius: 10, background: "#000" }}
                />
                {(job.srtUrl || job.vttUrl) && (
                  <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                    {job.srtUrl && (
                      <a className="btn edit sm" href={job.srtUrl} download target="_blank" rel="noreferrer">
                        <Download size={14} /> Baixar SRT
                      </a>
                    )}
                    {job.vttUrl && (
                      <a className="btn edit sm" href={job.vttUrl} download target="_blank" rel="noreferrer">
                        <Download size={14} /> Baixar VTT
                      </a>
                    )}
                  </div>
                )}
              </div>
            )}
          </>
        )}
      </div>

      {abrindoGaleria && (
        <GalleryPicker
          kind="video"
          onClose={() => setAbrindoGaleria(false)}
          onPick={(url) => {
            setVideoUrl(url);
            setAbrindoGaleria(false);
          }}
        />
      )}
    </article>
  );
}
