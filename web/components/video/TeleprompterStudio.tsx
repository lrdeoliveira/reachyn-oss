"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Camera, ChevronLeft, ChevronRight, Download, Eye, EyeOff, Pause, Play, Square, Video } from "lucide-react";
import { useToast } from "@/components/ui/Toast";
import { INP } from "@/components/ui/Etapas";
import {
  ROTEIRO_INICIAL,
  parseDirectiveItems,
  parseRoteiroTeleprompter,
  serializeRoteiroTeleprompter,
  type Enquadramento,
  type TeleprompterSlide,
  extrairPreambuloRoteiro,
} from "@/lib/teleprompter";

type RestrictionTargetStatic = {
  fromElement: (el: Element) => Promise<unknown>;
};

export function TeleprompterStudio() {
  const toast = useToast();
  const [markdown, setMarkdown] = useState(ROTEIRO_INICIAL);
  const slides = useMemo(() => parseRoteiroTeleprompter(markdown), [markdown]);
  const [slideIdx, setSlideIdx] = useState(0);
  const current: TeleprompterSlide | undefined = slides[Math.min(slideIdx, Math.max(0, slides.length - 1))];

  const [camActive, setCamActive] = useState(false);
  const [recording, setRecording] = useState(false);
  const [recordMode, setRecordMode] = useState<"element-capture" | "webcam-only" | null>(null);
  const [downloadUrl, setDownloadUrl] = useState<string | null>(null);
  // Nome do arquivo fixado quando a gravação termina (Date.now() no render é impuro: o lint barra).
  const [downloadName, setDownloadName] = useState("reachyn-aula.webm");

  const [showPrompter, setShowPrompter] = useState(true);
  const [scrolling, setScrolling] = useState(false);
  const [scrollSpeed, setScrollSpeed] = useState(32); // px/s
  const [fontSize, setFontSize] = useState(26);

  const stageRef = useRef<HTMLDivElement | null>(null);
  const videoRef = useRef<HTMLVideoElement | null>(null);
  const prompterRef = useRef<HTMLDivElement | null>(null);
  const camStreamRef = useRef<MediaStream | null>(null);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const chunksRef = useRef<Blob[]>([]);
  // Stream do getDisplayMedia (captura de palco) — guardado pra parar no erro/desmontagem.
  const dispStreamRef = useRef<MediaStream | null>(null);
  const downloadUrlRef = useRef<string | null>(null);
  useEffect(() => {
    downloadUrlRef.current = downloadUrl;
  }, [downloadUrl]);

  const stopCamera = useCallback(() => {
    camStreamRef.current?.getTracks().forEach((t) => t.stop());
    camStreamRef.current = null;
    if (videoRef.current) videoRef.current.srcObject = null;
    setCamActive(false);
  }, []);

  const startCamera = useCallback(async () => {
    try {
      const stream = await navigator.mediaDevices.getUserMedia({
        video: { width: { ideal: 1920 }, height: { ideal: 1080 }, frameRate: { ideal: 30 } },
        audio: true,
      });
      camStreamRef.current = stream;
      if (videoRef.current) {
        videoRef.current.srcObject = stream;
        await videoRef.current.play().catch(() => {});
      }
      setCamActive(true);
    } catch {
      toast.err("Não foi possível acessar câmera/microfone — verifique as permissões do navegador.");
    }
  }, [toast]);

  // Liga/re-liga o stream no elemento <video> ao alternar entre camera e thirds
  useEffect(() => {
    if (camActive && camStreamRef.current && videoRef.current && videoRef.current.srcObject !== camStreamRef.current) {
      videoRef.current.srcObject = camStreamRef.current;
      videoRef.current.play().catch(() => {});
    }
  }, [camActive, current?.layout, slideIdx]);

  // Limpeza ao desmontar
  useEffect(() => {
    return () => {
      const rec = recorderRef.current;
      if (rec && rec.state !== "inactive") {
        try { rec.stop(); } catch {}
      }
      dispStreamRef.current?.getTracks().forEach((t) => t.stop());
      dispStreamRef.current = null;
      stopCamera();
      if (downloadUrlRef.current) URL.revokeObjectURL(downloadUrlRef.current);
    };
  }, [stopCamera]);

  // Rolagem automática suave do teleprompter
  useEffect(() => {
    if (!scrolling) return;
    let raf = 0;
    let last = performance.now();
    const tick = (now: number) => {
      const dt = (now - last) / 1000;
      last = now;
      if (prompterRef.current) {
        prompterRef.current.scrollTop += scrollSpeed * dt;
      }
      raf = requestAnimationFrame(tick);
    };
    raf = requestAnimationFrame(tick);
    return () => cancelAnimationFrame(raf);
  }, [scrolling, scrollSpeed]);

  const stopRecording = useCallback(() => {
    if (recorderRef.current && recorderRef.current.state !== "inactive") {
      recorderRef.current.stop();
    }
    setRecording(false);
    setScrolling(false);
  }, []);

  const startRecording = useCallback(async () => {
    if (!stageRef.current) return;
    if (downloadUrl) {
      URL.revokeObjectURL(downloadUrl);
      setDownloadUrl(null);
    }

    let disp: MediaStream | null = null;
    try {
      let streamToRecord: MediaStream | null = null;
      let usedMode: "element-capture" | "webcam-only" = "webcam-only";

      const RT = (globalThis as unknown as { RestrictionTarget?: RestrictionTargetStatic }).RestrictionTarget;
      if (RT && typeof navigator.mediaDevices.getDisplayMedia === "function") {
        try {
          disp = await navigator.mediaDevices.getDisplayMedia({
            video: { frameRate: 30 },
            audio: false,
            preferCurrentTab: true,
          } as DisplayMediaStreamOptions);
          dispStreamRef.current = disp;
          const [vTrack] = disp.getVideoTracks();
          const target = await RT.fromElement(stageRef.current);
          const restrictable = vTrack as MediaStreamTrack & { restrictTo?: (t: unknown) => Promise<void> };
          if (typeof restrictable.restrictTo === "function") {
            await restrictable.restrictTo(target);
            const tracks: MediaStreamTrack[] = [vTrack];
            const micTrack = camStreamRef.current?.getAudioTracks()[0];
            if (micTrack) tracks.push(micTrack);
            streamToRecord = new MediaStream(tracks);
            usedMode = "element-capture";
          } else {
            disp.getTracks().forEach((t) => t.stop());
            disp = null;
            dispStreamRef.current = null;
          }
        } catch {
          // Usuário cancelou ou browser bloqueou Element Capture → cai no fallback webcam.
          // Para o stream de tela que ficou aberto (senão vaza e o indicador de captura fica ligado).
          disp?.getTracks().forEach((t) => t.stop());
          disp = null;
          dispStreamRef.current = null;
        }
      }

      if (!streamToRecord) {
        if (!camStreamRef.current) {
          toast.err("Ligue a câmera primeiro (ou use Microsoft Edge / Chrome desktop para gravar o palco com slides).");
          return;
        }
        streamToRecord = camStreamRef.current;
        usedMode = "webcam-only";
        toast.ok("Gravando direto da câmera (teleprompter invisível). Para gravar slides + câmera juntos, use Edge ou Chrome desktop.");
      }

      const mime = MediaRecorder.isTypeSupported("video/webm;codecs=vp9,opus")
        ? "video/webm;codecs=vp9,opus"
        : "video/webm";
      const rec = new MediaRecorder(streamToRecord, { mimeType: mime, videoBitsPerSecond: 6_000_000 });
      chunksRef.current = [];
      rec.ondataavailable = (ev) => {
        if (ev.data.size > 0) chunksRef.current.push(ev.data);
      };
      rec.onstop = () => {
        const blob = new Blob(chunksRef.current, { type: mime });
        if (blob.size > 0) {
          setDownloadName(`reachyn-aula-${Date.now()}.webm`);
          setDownloadUrl(URL.createObjectURL(blob));
          toast.ok("Gravação pronta! Confira abaixo ou baixe o vídeo.");
        }
        if (usedMode === "element-capture") {
          streamToRecord?.getVideoTracks().forEach((t) => t.stop());
        }
      };

      recorderRef.current = rec;
      setRecordMode(usedMode);
      rec.start(500);
      setRecording(true);
      setScrolling(true);
    } catch (e) {
      // Falha após abrir a captura de tela (ex.: new MediaRecorder lançou): libera o stream.
      disp?.getTracks().forEach((t) => t.stop());
      dispStreamRef.current?.getTracks().forEach((t) => t.stop());
      dispStreamRef.current = null;
      toast.err(e instanceof Error ? e.message : "Erro ao iniciar gravação.");
    }
  }, [downloadUrl, toast]);

  // Atalhos de estúdio: R gravar, L rolar teleprompter, +/- velocidade, setas trocam slide
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      // Não rouba Cmd/Ctrl+R (recarregar), Cmd+L (barra de endereço), Cmd+-/= (zoom) etc.
      if (e.metaKey || e.ctrlKey || e.altKey) return;
      const el = e.target as HTMLElement | null;
      const tag = el?.tagName;
      if (tag === "TEXTAREA" || tag === "INPUT" || tag === "SELECT" || el?.isContentEditable) return;
      const k = e.key.toLowerCase();
      if (k === "r") {
        e.preventDefault();
        if (recording) stopRecording();
        else void startRecording();
      } else if (k === "l") {
        e.preventDefault();
        setScrolling((s) => !s);
      } else if (k === "+" || k === "=") {
        setScrollSpeed((v) => Math.min(120, v + 8));
      } else if (k === "-") {
        setScrollSpeed((v) => Math.max(8, v - 8));
      } else if (e.key === "ArrowRight") {
        setSlideIdx((i) => Math.min(slides.length - 1, i + 1));
      } else if (e.key === "ArrowLeft") {
        setSlideIdx((i) => Math.max(0, i - 1));
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [recording, slides.length, startRecording, stopRecording]);

  function updateCurrentLayout(layout: Enquadramento) {
    if (!current) return;
    const next = slides.map((s, idx) => (idx === slideIdx ? { ...s, layout } : s));
    setMarkdown(serializeRoteiroTeleprompter(next, extrairPreambuloRoteiro(markdown)));
  }

  const parsedDir = parseDirectiveItems(current?.directive || "");

  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 18 }}>
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", flexWrap: "wrap", gap: 10 }}>
        <div>
          <strong style={{ fontSize: "1.05rem" }}>Estúdio de Gravação com Teleprompter Invisível</strong>
          <div style={{ color: "var(--muted)", fontSize: ".8rem" }}>
            Atalhos: <code>R</code> gravar/parar · <code>L</code> rolar teleprompter · <code>+ / -</code> velocidade · <code>← / →</code> slides
          </div>
        </div>
        <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
          <button type="button" className={camActive ? "btn edit sm" : "btn ok sm"} onClick={camActive ? stopCamera : startCamera}>
            <Camera size={14} /> {camActive ? "Desligar câmera" : "Ligar câmera"}
          </button>
          <button type="button" className={recording ? "btn perigo sm" : "btn ok sm"} onClick={recording ? stopRecording : startRecording}>
            {recording ? <Square size={14} /> : <Video size={14} />} {recording ? "Parar (R)" : "Gravar 16:9 (R)"}
          </button>
          <button type="button" className={showPrompter ? "chip on" : "chip"} onClick={() => setShowPrompter((v) => !v)}>
            {showPrompter ? <Eye size={14} /> : <EyeOff size={14} />} Teleprompter
          </button>
        </div>
      </div>

      {/* Contêiner relativo: #stage (gravado) e Teleprompter (irmão, excluído da gravação) */}
      <div style={{ position: "relative", width: "100%", aspectRatio: "16 / 9", borderRadius: 14, overflow: "hidden", border: "1px solid var(--line)", background: "#0b0f19" }}>
        {/* PALCO GRAVADO (#stage) */}
        <div
          ref={stageRef}
          style={{
            position: "absolute",
            inset: 0,
            display: "flex",
            background: "radial-gradient(circle at 20% 20%, #1e293b, #0b0f19 72%)",
            color: "#f8fafc",
          }}
        >
          {current?.layout !== "camera" && (
            <div
              style={{
                flex: current?.layout === "thirds" ? "0 0 66.666%" : "1 1 100%",
                padding: "36px 40px",
                display: "flex",
                flexDirection: "column",
                justifyContent: "center",
                gap: 20,
              }}
            >
              <div style={{ fontSize: ".75rem", letterSpacing: ".14em", color: "#f97316", fontWeight: 800 }}>
                {current?.label.toUpperCase()}
              </div>
              <h2 style={{ fontSize: "clamp(1.4rem, 3vw, 2.4rem)", fontWeight: 900, lineHeight: 1.12, margin: 0 }}>
                {current?.title}
              </h2>
              {parsedDir.items.length > 0 && (
                <div style={{ display: "flex", gap: 12, flexWrap: "wrap", marginTop: 8 }}>
                  {parsedDir.items.map((item, i) => (
                    <div
                      key={i}
                      style={{
                        padding: "12px 18px",
                        borderRadius: 12,
                        background: "rgba(255,255,255,.08)",
                        border: "1px solid rgba(249,115,22,.45)",
                        fontWeight: 700,
                        fontSize: "clamp(.85rem, 1.4vw, 1.1rem)",
                      }}
                    >
                      {item}
                    </div>
                  ))}
                </div>
              )}
            </div>
          )}

          {current?.layout !== "full" && (
            <div
              style={{
                flex: current?.layout === "thirds" ? "0 0 33.333%" : "1 1 100%",
                position: "relative",
                background: "#020617",
                borderLeft: current?.layout === "thirds" ? "2px solid rgba(255,255,255,.12)" : "none",
                display: "flex",
                alignItems: "center",
                justifyContent: "center",
              }}
            >
              <video
                ref={videoRef}
                muted
                playsInline
                style={{ width: "100%", height: "100%", objectFit: "cover", transform: "scaleX(-1)" }}
              />
              {!camActive && (
                <div style={{ position: "absolute", color: "var(--muted)", fontSize: ".85rem", textAlign: "center", padding: 12 }}>
                  Clique em &ldquo;Ligar câmera&rdquo; para aparecer ao vivo aqui
                </div>
              )}
            </div>
          )}
        </div>

        {/* TELEPROMPTER INVISÍVEL (irmão fora de #stage — não entra no vídeo no Element Capture) */}
        {showPrompter && (
          <div
            style={{
              position: "absolute",
              top: 14,
              left: "50%",
              transform: "translateX(-50%)",
              width: "min(76%, 680px)",
              maxHeight: "48%",
              background: "rgba(2, 6, 23, 0.78)",
              border: "1px solid rgba(56, 189, 248, 0.45)",
              borderRadius: 12,
              padding: "10px 16px",
              display: "flex",
              flexDirection: "column",
              gap: 8,
              zIndex: 10,
            }}
          >
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", fontSize: ".72rem", color: "#38bdf8" }}>
              <span>TELEPROMPTER (INVISÍVEL NA GRAVAÇÃO)</span>
              <div style={{ display: "flex", gap: 6, alignItems: "center" }}>
                <button type="button" className="btn edit xs" onClick={() => setScrolling((s) => !s)}>
                  {scrolling ? <Pause size={12} /> : <Play size={12} />} {scrolling ? "Pausar (L)" : "Rolar (L)"}
                </button>
                <button type="button" className="btn no xs" onClick={() => setFontSize((f) => Math.max(16, f - 2))}>A-</button>
                <button type="button" className="btn no xs" onClick={() => setFontSize((f) => Math.min(44, f + 2))}>A+</button>
              </div>
            </div>
            <div
              ref={prompterRef}
              style={{
                overflowY: "auto",
                fontSize,
                lineHeight: 1.42,
                color: "#f8fafc",
                fontWeight: 600,
                maxHeight: 190,
                paddingRight: 6,
              }}
            >
              {current?.speech || "Sem fala definida para este slide."}
            </div>
          </div>
        )}
      </div>

      {/* Navegação de slides e enquadramento */}
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", flexWrap: "wrap", gap: 10 }}>
        <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
          <button type="button" className="btn no sm" disabled={slideIdx <= 0} onClick={() => setSlideIdx((i) => Math.max(0, i - 1))}>
            <ChevronLeft size={14} /> Anterior
          </button>
          <span style={{ fontSize: ".84rem", color: "var(--muted)" }}>
            Slide {Math.min(slideIdx + 1, slides.length)} de {slides.length}
          </span>
          <button type="button" className="btn no sm" disabled={slideIdx >= slides.length - 1} onClick={() => setSlideIdx((i) => Math.min(slides.length - 1, i + 1))}>
            Próximo <ChevronRight size={14} />
          </button>
        </div>

        <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
          {(["camera", "thirds", "full"] as const).map((lay) => (
            <button
              key={lay}
              type="button"
              className={current?.layout === lay ? "chip on" : "chip"}
              onClick={() => updateCurrentLayout(lay)}
            >
              {lay === "camera" ? "Câmera cheia" : lay === "thirds" ? "Dois terços (Aula)" : "Tela cheia (Off)"}
            </button>
          ))}
        </div>
      </div>

      {downloadUrl && (
        <div style={{ padding: 14, borderRadius: 12, border: "1px solid var(--line)", display: "flex", flexDirection: "column", gap: 10 }}>
          <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", flexWrap: "wrap", gap: 8 }}>
            <strong>Gravação pronta ({recordMode === "element-capture" ? "Palco 16:9 sem teleprompter" : "Câmera direta"})</strong>
            <a href={downloadUrl} download={downloadName} className="btn ok sm">
              <Download size={14} /> Baixar vídeo (.webm)
            </a>
          </div>
          <video src={downloadUrl} controls style={{ width: "100%", maxHeight: 320, borderRadius: 8, background: "#000" }} />
        </div>
      )}

      {/* Editor bidirecional do roteiro Markdown */}
      <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
        <strong style={{ fontSize: ".86rem" }}>Roteiro sincronizado (Markdown)</strong>
        <textarea
          value={markdown}
          onChange={(e) => setMarkdown(e.target.value)}
          rows={9}
          style={{ ...INP, fontFamily: "ui-monospace, SFMono-Regular, Menlo, monospace", fontSize: ".82rem", resize: "vertical" }}
        />
      </div>
    </div>
  );
}
