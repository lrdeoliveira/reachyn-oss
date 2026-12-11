"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Film, Globe, Image as ImageIcon, Mic, Play, Sparkles, Square, User, Volume2 } from "lucide-react";
import { sfetch } from "@/lib/api";
import { GalleryPicker } from "@/components/GalleryPicker";
import { Campo, Etapa, GRADE, INP, RODAPE, SEL } from "@/components/ui/Etapas";
import { Spinner } from "@/components/ui/Spinner";

export type AvatarItem = {
  id: string;
  name: string;
  gender?: string;
  looks_count?: number;
  default_voice_id?: string;
  preview_image_url?: string;
  supported_api_engines?: string[];
};

export type VozApresentador = {
  voice_id: string;
  name: string;
  language?: string;
  gender?: string;
  preview_audio_url?: string;
};

export type MotorApresentador = {
  id: string;
  label: string;
  /** Créditos por segundo de fala, por resolução (1080p/2k) ou modo (image/avatar). */
  creditsPorSegundo?: Record<string, number>;
  desc?: string;
};

/** Mesma régua do servidor (Locucao::CHARS_POR_SEGUNDO): roteiro → segundos de fala; áudio = 30 s. */
const CHARS_POR_SEGUNDO = 12.2;
const SEGUNDOS_AUDIO = 30;
export function creditosEstimados(m: MotorApresentador | undefined, resolucao: string, modo: string, roteiro: string): number | null {
  const tabela = m?.creditsPorSegundo;
  if (!tabela) return null;
  const porSeg = tabela[resolucao] ?? tabela[modo] ?? Math.max(...Object.values(tabela));
  const seg = roteiro.trim() ? Math.max(5, Math.ceil(roteiro.trim().length / CHARS_POR_SEGUNDO)) : SEGUNDOS_AUDIO;
  return Math.max(1, Math.ceil(seg * porSeg));
}

type AudioGaleria = {
  id: string;
  kind: string;
  url: string;
  keyword?: string | null;
};

type EstadoJob = {
  jobId: string;
  status: "queued" | "processing" | "done" | "failed";
  url?: string;
  error?: string;
};

const ENGINE_PADRAO = "heygen-avatar-6-turbo";
const POLL_MS = 4000;

function escolherMotorCompativel(
  suportados: string[] | undefined,
  motorAtual: string,
  listaMotores: MotorApresentador[],
): string | null {
  if (!Array.isArray(suportados) || suportados.length === 0) return null;
  if (suportados.includes(motorAtual)) return null;
  if (suportados.includes("avatar_iv") && listaMotores.some((e) => e.id === "avatar_iv")) {
    return "avatar_iv";
  }
  const primeiroCatalogo = listaMotores.find((e) => suportados.includes(e.id));
  return primeiroCatalogo?.id ?? suportados[0] ?? null;
}

export function ApresentadorStudio() {
  const [avatars, setAvatars] = useState<AvatarItem[]>([]);
  const [voices, setVoices] = useState<VozApresentador[]>([]);
  const [engines, setEngines] = useState<MotorApresentador[]>([]);
  const [audiosGaleria, setAudiosGaleria] = useState<AudioGaleria[]>([]);
  const [carregando, setCarregando] = useState(true);
  const [erroCarga, setErroCarga] = useState<string | null>(null);

  const [mode, setMode] = useState<"avatar" | "image">("avatar");
  const [buscaAvatar, setBuscaAvatar] = useState("");
  const [avatarId, setAvatarId] = useState("");
  const [imageUrl, setImageUrl] = useState("");
  const [abrindoGaleria, setAbrindoGaleria] = useState(false);

  const [audioMode, setAudioMode] = useState<"script" | "audio">("script");
  const [script, setScript] = useState("");
  const [voiceId, setVoiceId] = useState("");
  const [audioUrl, setAudioUrl] = useState("");
  const [tocandoPrevia, setTocandoPrevia] = useState(false);
  const audioRef = useRef<HTMLAudioElement | null>(null);

  const [engine, setEngine] = useState(ENGINE_PADRAO);
  const [avisoMotor, setAvisoMotor] = useState<string | null>(null);
  const [resolution, setResolution] = useState<"1080p" | "2k">("1080p");
  const [aspect, setAspect] = useState<"9:16" | "16:9">("9:16");
  const [motionPrompt, setMotionPrompt] = useState("");

  const [enviando, setEnviando] = useState(false);
  const [erroEnvio, setErroEnvio] = useState<string | null>(null);
  const [job, setJob] = useState<EstadoJob | null>(null);
  const pollRef = useRef<ReturnType<typeof setInterval> | null>(null);

  const pararPrevia = useCallback(() => {
    if (audioRef.current) {
      audioRef.current.pause();
      audioRef.current.currentTime = 0;
      audioRef.current = null;
    }
    setTocandoPrevia(false);
  }, []);

  const pararPolling = useCallback(() => {
    if (pollRef.current !== null) {
      clearInterval(pollRef.current);
      pollRef.current = null;
    }
  }, []);

  const carregarCatalogo = useCallback(async () => {
    setCarregando(true);
    setErroCarga(null);
    try {
      const r = await sfetch("/api/studio/apresentadores");
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d?.ok) {
        throw new Error(d?.error || d?.message || "Não foi possível carregar o catálogo de apresentadores.");
      }
      const listaAvatares = Array.isArray(d.avatars) ? (d.avatars as AvatarItem[]) : [];
      const listaVozes = Array.isArray(d.voices) ? (d.voices as VozApresentador[]) : [];
      const listaMotores = Array.isArray(d.engines) ? (d.engines as MotorApresentador[]) : [];

      setAvatars(listaAvatares);
      setVoices(listaVozes);
      setEngines(listaMotores);

      if (listaAvatares.length > 0) {
        // O formato padrão é vertical: um apresentador gravado deitado sai pequeno, com barras
        // brancas em cima e embaixo. Prefere o primeiro apresentador vertical da lista.
        const vertical = listaAvatares.find((a) => /portrait|vertical/i.test(a.name));
        setAvatarId((atual) => atual || (vertical ?? listaAvatares[0]).id);
      }
      if (listaVozes.length > 0) {
        const vozPadrao = listaAvatares[0]?.default_voice_id;
        const temPadrao = vozPadrao && listaVozes.some((v) => v.voice_id === vozPadrao);
        setVoiceId((atual) => atual || (temPadrao ? vozPadrao : listaVozes[0].voice_id));
      }
      if (listaMotores.length > 0) {
        const temPadrao = listaMotores.some((e) => e.id === ENGINE_PADRAO);
        let motorInicial = temPadrao ? ENGINE_PADRAO : listaMotores[0].id;
        const primeiroAvatar = listaAvatares[0];
        const compativel = escolherMotorCompativel(primeiroAvatar?.supported_api_engines, motorInicial, listaMotores);
        if (compativel) {
          motorInicial = compativel;
          const rotulo = listaMotores.find((e) => e.id === compativel)?.label ?? compativel;
          setAvisoMotor(`Motor ajustado automaticamente para ${rotulo}, compatível com este apresentador.`);
        } else {
          setAvisoMotor(null);
        }
        setEngine(motorInicial);
      }
    } catch (e) {
      setErroCarga((e as Error).message || "Não foi possível carregar o catálogo de apresentadores.");
    } finally {
      setCarregando(false);
    }
  }, []);

  useEffect(() => {
    void carregarCatalogo();
  }, [carregarCatalogo]);

  useEffect(() => {
    sfetch("/api/media/list")
      .then((r) => r.json())
      .then((d) => {
        if (d?.ok && Array.isArray(d.items)) {
          setAudiosGaleria((d.items as AudioGaleria[]).filter((it) => it.kind === "audio" && it.url));
        }
      })
      .catch(() => {});
  }, []);

  useEffect(() => {
    return () => {
      pararPolling();
      pararPrevia();
    };
  }, [pararPolling, pararPrevia]);

  useEffect(() => {
    pararPrevia();
  }, [voiceId, audioMode, pararPrevia]);

  const avataresFiltrados = useMemo(() => {
    const q = buscaAvatar.trim().toLowerCase();
    if (!q) return avatars;
    return avatars.filter((a) => a.name.toLowerCase().includes(q));
  }, [avatars, buscaAvatar]);

  const avatarSelecionado = useMemo(
    () => avatars.find((a) => a.id === avatarId) ?? null,
    [avatars, avatarId],
  );

  const vozSelecionada = useMemo(
    () => voices.find((v) => v.voice_id === voiceId) ?? null,
    [voices, voiceId],
  );

  const motorSelecionado = useMemo(
    () => engines.find((e) => e.id === engine) ?? null,
    [engines, engine],
  );

  const motoresSuportadosAvatar = useMemo(() => {
    if (mode !== "avatar") return null;
    const sup = avatarSelecionado?.supported_api_engines;
    return Array.isArray(sup) && sup.length > 0 ? sup : null;
  }, [mode, avatarSelecionado]);

  const motorIncompativel = Boolean(
    motoresSuportadosAvatar && !motoresSuportadosAvatar.includes(engine),
  );

  function selecionarAvatar(a: AvatarItem) {
    setAvatarId(a.id);
    if (a.default_voice_id && voices.some((v) => v.voice_id === a.default_voice_id)) {
      setVoiceId(a.default_voice_id);
    }
    const compativel = escolherMotorCompativel(a.supported_api_engines, engine, engines);
    if (compativel) {
      setEngine(compativel);
      const rotulo = engines.find((e) => e.id === compativel)?.label ?? compativel;
      setAvisoMotor(`Motor ajustado automaticamente para ${rotulo}, compatível com ${a.name}.`);
    } else {
      setAvisoMotor(null);
    }
  }

  function alternarPreviaVoz() {
    if (tocandoPrevia) {
      pararPrevia();
      return;
    }
    const url = vozSelecionada?.preview_audio_url;
    if (!url) return;
    const audio = new Audio(url);
    audioRef.current = audio;
    audio.onended = () => setTocandoPrevia(false);
    audio.onerror = () => setTocandoPrevia(false);
    setTocandoPrevia(true);
    void audio.play().catch(() => setTocandoPrevia(false));
  }

  const iniciarPolling = useCallback((jobId: string) => {
    pararPolling();
    const consultar = async () => {
      try {
        const r = await sfetch(`/api/studio/apresentador/${encodeURIComponent(jobId)}`);
        const d = await r.json().catch(() => ({}));
        if (!r.ok) {
          throw new Error(d?.error || d?.message || "Erro ao consultar o andamento do vídeo.");
        }
        const status = d.status as EstadoJob["status"];
        setJob({ jobId, status, url: d.url, error: d.error });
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

  const podeGerar = !emAndamento && (
    (mode === "avatar" ? Boolean(avatarId) : Boolean(imageUrl.trim())) &&
    (audioMode === "script" ? Boolean(script.trim()) : Boolean(audioUrl.trim()))
  );

  async function gerar() {
    if (!podeGerar) return;
    setEnviando(true);
    setErroEnvio(null);
    setJob(null);
    pararPolling();
    try {
      const payload: Record<string, unknown> = {
        mode,
        engine,
        resolution,
        aspect,
      };
      if (mode === "avatar") payload.avatarId = avatarId;
      else payload.imageUrl = imageUrl.trim();

      if (audioMode === "script") {
        payload.script = script.trim();
        if (voiceId) payload.voiceId = voiceId;
      } else {
        payload.audioUrl = audioUrl.trim();
      }
      if (motionPrompt.trim()) payload.motionPrompt = motionPrompt.trim();

      const r = await sfetch("/api/studio/apresentador", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d?.ok || !d?.jobId) {
        throw new Error(d?.error || d?.message || "Não foi possível iniciar a geração do apresentador.");
      }
      const novoJob: EstadoJob = {
        jobId: String(d.jobId),
        status: (d.status as EstadoJob["status"]) || "queued",
      };
      setJob(novoJob);
      iniciarPolling(novoJob.jobId);
    } catch (e) {
      setErroEnvio((e as Error).message || "Não foi possível iniciar a geração do apresentador.");
    } finally {
      setEnviando(false);
    }
  }

  return (
    <article className="card">
      <div className="body" style={{ gap: 18 }}>
        <div>
          <strong className="title">Apresentador com lip sync</strong>
          <p className="txt" style={{ color: "var(--muted)", margin: "4px 0 0", fontSize: ".85rem" }}>
            Escolha um avatar do catálogo ou uma foto da Galeria, escreva a fala ou anexe um áudio pronto e gere o vídeo com sincronia labial.
          </p>
        </div>

        {carregando ? (
          <div style={{ display: "flex", alignItems: "center", gap: 10, padding: "14px 0", color: "var(--muted)" }}>
            <Spinner /> <span>Carregando apresentadores…</span>
          </div>
        ) : erroCarga ? (
          <div className="err" style={{ marginBottom: 0, display: "flex", alignItems: "center", justifyContent: "space-between", gap: 12, flexWrap: "wrap" }}>
            <span>{erroCarga}</span>
            <button type="button" className="btn edit sm" onClick={() => void carregarCatalogo()}>
              Tentar de novo
            </button>
          </div>
        ) : (
          <>
            <Etapa n={1} icone={User} titulo="Quem apresenta" ajuda="Avatar pronto ou foto da Galeria">
              <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                <button type="button" className={mode === "avatar" ? "chip on" : "chip"} disabled={emAndamento} onClick={() => setMode("avatar")}>
                  <User size={14} /> Avatar do catálogo
                </button>
                <button type="button" className={mode === "image" ? "chip on" : "chip"} disabled={emAndamento} onClick={() => setMode("image")}>
                  <ImageIcon size={14} /> Foto da Galeria
                </button>
              </div>

              {mode === "avatar" ? (
                <>
                  <input
                    type="search"
                    aria-label="Buscar apresentador"
                    value={buscaAvatar}
                    onChange={(e) => setBuscaAvatar(e.target.value)}
                    placeholder="Buscar apresentador por nome…"
                    style={INP}
                    disabled={emAndamento}
                  />
                  {avataresFiltrados.length === 0 ? (
                    <div className="empty" style={{ padding: 20, fontSize: ".85rem" }}>
                      Nenhum apresentador encontrado para essa busca.
                    </div>
                  ) : (
                    <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(min(112px, 100%), 1fr))", gap: 10, maxHeight: 280, overflowY: "auto", paddingRight: 2 }}>
                      {avataresFiltrados.map((a) => {
                        const selecionado = avatarId === a.id;
                        return (
                          <button
                            key={a.id}
                            type="button"
                            className={`miniatura${selecionado ? " on" : ""}`}
                            disabled={emAndamento}
                            onClick={() => selecionarAvatar(a)}
                            aria-pressed={selecionado}
                            style={{ display: "flex", flexDirection: "column", textAlign: "left" }}
                          >
                            {a.preview_image_url ? (
                              // eslint-disable-next-line @next/next/no-img-element -- miniatura externa do catálogo de apresentadores
                              <img src={a.preview_image_url} alt={a.name} loading="lazy" style={{ width: "100%", aspectRatio: "1 / 1", objectFit: "cover", display: "block" }} />
                            ) : (
                              <div style={{ width: "100%", aspectRatio: "1 / 1", display: "grid", placeItems: "center", color: "var(--muted)" }}>
                                <User size={24} />
                              </div>
                            )}
                            <span style={{ padding: "6px 8px", fontSize: ".78rem", fontWeight: selecionado ? 700 : 500, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis", width: "100%" }}>
                              {a.name}
                            </span>
                          </button>
                        );
                      })}
                    </div>
                  )}
                </>
              ) : (
                <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
                  <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
                    <input
                      type="url"
                      aria-label="URL da foto do apresentador"
                      value={imageUrl}
                      onChange={(e) => setImageUrl(e.target.value)}
                      placeholder="https://… ou escolha uma foto da Galeria"
                      style={{ ...INP, flex: "1 1 200px", minWidth: 0 }}
                      disabled={emAndamento}
                    />
                    <button type="button" className="btn edit sm" disabled={emAndamento} onClick={() => setAbrindoGaleria(true)}>
                      <ImageIcon size={14} /> Escolher da Galeria
                    </button>
                  </div>
                  {imageUrl.trim() && (
                    <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                      {/* eslint-disable-next-line @next/next/no-img-element -- prévia da foto escolhida */}
                      <img src={imageUrl.trim()} alt="Foto escolhida" style={{ width: 64, height: 64, objectFit: "cover", borderRadius: 10, border: "1px solid var(--line2)" }} />
                      <button type="button" className="btn no xs" disabled={emAndamento} onClick={() => setImageUrl("")}>
                        Limpar foto
                      </button>
                    </div>
                  )}
                </div>
              )}
            </Etapa>

            <Etapa n={2} icone={Mic} titulo="Fala e voz" ajuda="Roteiro falado ou áudio pronto">
              <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                <button type="button" className={audioMode === "script" ? "chip on" : "chip"} disabled={emAndamento} onClick={() => setAudioMode("script")}>
                  <Mic size={14} /> Roteiro falado + Voz
                </button>
                <button type="button" className={audioMode === "audio" ? "chip on" : "chip"} disabled={emAndamento} onClick={() => setAudioMode("audio")}>
                  <Volume2 size={14} /> Áudio pronto
                </button>
              </div>

              {audioMode === "script" ? (
                <>
                  <textarea
                    aria-label="Roteiro falado"
                    value={script}
                    onChange={(e) => setScript(e.target.value)}
                    rows={4}
                    placeholder="Escreva exatamente o que o apresentador vai falar…"
                    style={{ ...INP, minHeight: 96, resize: "vertical" }}
                    disabled={emAndamento}
                  />
                  <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "flex-end" }}>
                    <div style={{ flex: "1 1 200px", minWidth: 0, maxWidth: "100%" }}>
                      <Campo icone={Volume2} rotulo="Voz">
                        <select aria-label="Voz" value={voiceId} onChange={(e) => setVoiceId(e.target.value)} style={SEL} disabled={emAndamento}>
                          {voices.length === 0 && <option value="">Padrão do apresentador</option>}
                          {voices.map((v) => (
                            <option key={v.voice_id} value={v.voice_id}>
                              {v.name}{v.language ? ` · ${v.language}` : ""}{v.gender ? ` · ${v.gender}` : ""}
                            </option>
                          ))}
                        </select>
                      </Campo>
                    </div>
                    {vozSelecionada?.preview_audio_url && (
                      <button type="button" className="btn edit sm" onClick={alternarPreviaVoz} disabled={emAndamento}>
                        {tocandoPrevia ? <><Square size={13} /> Parar prévia</> : <><Play size={13} /> Ouvir prévia</>}
                      </button>
                    )}
                  </div>
                </>
              ) : (
                <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
                  <input
                    type="url"
                    aria-label="URL do áudio pronto"
                    value={audioUrl}
                    onChange={(e) => setAudioUrl(e.target.value)}
                    placeholder="Cole a URL de um áudio da Galeria"
                    style={INP}
                    disabled={emAndamento}
                  />
                  {audiosGaleria.length > 0 && (
                    <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
                      {audiosGaleria.slice(0, 6).map((a) => (
                        <button
                          key={a.id}
                          type="button"
                          className={audioUrl === a.url ? "chip sm on" : "chip sm"}
                          disabled={emAndamento}
                          onClick={() => setAudioUrl(a.url)}
                        >
                          {a.keyword || "Áudio da Galeria"}
                        </button>
                      ))}
                    </div>
                  )}
                </div>
              )}
            </Etapa>

            <Etapa n={3} icone={Sparkles} titulo="Motor e formato">
              <div style={GRADE}>
                <Campo icone={Sparkles} rotulo="Motor" largo>
                  <select aria-label="Motor" value={engine} onChange={(e) => { setEngine(e.target.value); setAvisoMotor(null); }} style={SEL} disabled={emAndamento}>
                    {engines.map((e) => (
                      <option key={e.id} value={e.id}>
                        {e.label}{(() => { const c = e.creditsPorSegundo; const v = c ? (c[resolution] ?? c[mode] ?? Math.max(...Object.values(c))) : null; return v != null ? ` · ${v} créd/s` : ""; })()}
                      </option>
                    ))}
                  </select>
                </Campo>

                <Campo icone={Film} rotulo="Resolução">
                  <select aria-label="Resolução" value={resolution} onChange={(e) => setResolution(e.target.value as "1080p" | "2k")} style={SEL} disabled={emAndamento}>
                    <option value="1080p">1080p</option>
                    <option value="2k">2K</option>
                  </select>
                </Campo>

                <Campo icone={Globe} rotulo="Formato">
                  <select aria-label="Formato" value={aspect} onChange={(e) => setAspect(e.target.value as "9:16" | "16:9")} style={SEL} disabled={emAndamento}>
                    <option value="9:16">9:16 vertical</option>
                    <option value="16:9">16:9 horizontal</option>
                  </select>
                </Campo>
              </div>
              {(() => {
                const c = creditosEstimados(engines.find((e) => e.id === engine), resolution, mode, script);
                return c != null ? (
                  <p className="txt" style={{ color: "var(--muted)", fontSize: ".76rem", margin: 0 }}>
                    Custo estimado: <strong>{c} créditos</strong> ({script.trim() ? "pela duração da fala do roteiro" : "áudio enviado: cobrado como 30 s"}).
                  </p>
                ) : null;
              })()}

              {motorIncompativel && motoresSuportadosAvatar && (
                <div className="err" role="alert" style={{ marginBottom: 0 }}>
                  Este apresentador não suporta o motor selecionado. Escolha um motor compatível:{" "}
                  {motoresSuportadosAvatar
                    .map((id) => engines.find((e) => e.id === id)?.label ?? id)
                    .join(", ")}.
                </div>
              )}

              {!motorIncompativel && avisoMotor && (
                <p className="txt" role="status" style={{ margin: 0, fontSize: ".8rem", color: "var(--muted)" }}>
                  {avisoMotor}
                </p>
              )}

              {motorSelecionado?.desc && (
                <p className="txt" style={{ margin: 0, fontSize: ".78rem", color: "var(--muted)" }}>
                  {motorSelecionado.desc}
                </p>
              )}

              <Campo icone={Sparkles} rotulo="Direção de gestos (opcional)">
                <input
                  type="text"
                  aria-label="Direção de gestos"
                  value={motionPrompt}
                  onChange={(e) => setMotionPrompt(e.target.value)}
                  placeholder="Ex.: gesticula com calma, olhar confiante para a câmera"
                  style={INP}
                  disabled={emAndamento}
                />
              </Campo>
            </Etapa>

            <div style={RODAPE}>
              <button type="button" className="btn ok auto" disabled={!podeGerar} onClick={() => void gerar()}>
                {emAndamento ? <><Spinner size={14} /> Gerando vídeo…</> : "Gerar vídeo com apresentador"}
              </button>
              {job && (job.status === "queued" || job.status === "processing") && (
                <span className="txt" style={{ fontSize: ".84rem", color: "var(--muted)" }}>
                  {job.status === "queued" ? "Na fila de geração…" : "Renderizando o apresentador com lip sync…"}
                </span>
              )}
            </div>

            {erroEnvio && <div className="err" style={{ marginBottom: 0 }}>{erroEnvio}</div>}
            {job?.status === "failed" && (
              <div className="err" style={{ marginBottom: 0 }}>
                {job.error || "A geração do apresentador falhou. Tente novamente."}
              </div>
            )}

            {job?.status === "done" && job.url && (
              <div style={{ display: "flex", flexDirection: "column", gap: 10, paddingTop: 12, borderTop: "1px solid var(--line)" }}>
                <p className="txt" style={{ margin: 0, fontSize: ".88rem", color: "var(--green)" }}>
                  Vídeo pronto e salvo na <strong>Galeria</strong>.
                </p>
                <video
                  controls
                  playsInline
                  src={job.url}
                  style={{ width: "100%", maxWidth: aspect === "9:16" ? 320 : 600, borderRadius: 10, background: "#000" }}
                />
              </div>
            )}
          </>
        )}
      </div>

      {abrindoGaleria && (
        <GalleryPicker
          kind="image"
          onClose={() => setAbrindoGaleria(false)}
          onPick={(url) => {
            setImageUrl(url);
            setAbrindoGaleria(false);
          }}
        />
      )}
    </article>
  );
}
