"use client";

// Peças que as quatro abas do Acabamento repartem: escolher vídeo, escolher formato, rodar a
// montagem com progresso/cancelar, prévia com a camada por cima e a caixa do resultado.

import { useEffect, useMemo, useRef, useState } from "react";
import { Download, FolderUp, Send, UploadCloud, X } from "lucide-react";
import { sfetch } from "@/lib/api";
import { FORMATOS, MontagemCancelada, lerClipe, mensagem, montar, tempo, type Camada, type FormatoId, type OpcoesMontagem, type Resultado, type Trecho } from "@/lib/acabamento/motor";
import { INP } from "@/components/ui/Etapas";

export const caixa: React.CSSProperties = { background: "var(--panel)", border: "1px solid var(--line)", borderRadius: 12, padding: 16 };
export const rotulo: React.CSSProperties = { display: "block", fontSize: ".78rem", color: "var(--muted)", marginBottom: 6, fontWeight: 600 };
export const campo: React.CSSProperties = INP;
// Duas colunas quando cabe (≥ 2×300px); no celular vira uma. Antes eram 2 fixas: ~150px cada no telefone.
export const grade: React.CSSProperties = { display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(min(300px, 100%), 1fr))", gap: 16, alignItems: "start" };

export type Clipe = { arquivo: File; duracao: number; largura: number; altura: number; temAudio: boolean };

/** Limite do envio ao acervo (o mesmo do servidor para vídeo). */
export const LIMITE_ENVIO = 100 * 1024 * 1024;

export async function abrirClipe(arquivo: File): Promise<Clipe> {
  return { arquivo, ...(await lerClipe(arquivo)) };
}

export function EscolherVideo({ clipe, onEscolher, texto = "Escolher vídeo do computador" }: { clipe: Clipe | null; onEscolher: (c: Clipe | null) => void; texto?: string }) {
  const ref = useRef<HTMLInputElement>(null);
  const [erro, setErro] = useState("");
  const [lendo, setLendo] = useState(false);
  async function escolher(f: File | undefined) {
    if (!f) return;
    setErro(""); setLendo(true);
    try { onEscolher(await abrirClipe(f)); }
    catch (e) { onEscolher(null); setErro(mensagem(e, "Não consegui ler este arquivo. Tente um MP4.")); }
    setLendo(false);
  }
  return (
    <div>
      <input ref={ref} type="file" accept="video/mp4,video/quicktime,video/webm" hidden onChange={(e) => { escolher(e.target.files?.[0]); e.target.value = ""; }} />
      <button type="button" className="btn edit auto icone" style={{ width: "100%" }} onClick={() => ref.current?.click()} disabled={lendo}>
        <UploadCloud size={17} /> {lendo ? "Lendo o vídeo…" : clipe ? "Trocar vídeo" : texto}
      </button>
      {clipe && (
        <p style={{ margin: "8px 0 0", fontSize: ".8rem", color: "var(--muted)" }}>
          {clipe.arquivo.name} · {clipe.largura}×{clipe.altura} · {tempo(clipe.duracao)}{clipe.temAudio ? "" : " · sem som"}
        </p>
      )}
      {erro && <p style={{ margin: "8px 0 0", fontSize: ".82rem", color: "var(--peach)" }}>{erro}</p>}
    </div>
  );
}

export function SeletorFormato({ valor, onTrocar }: { valor: FormatoId; onTrocar: (f: FormatoId) => void }) {
  return (
    <div style={{ display: "flex", flexWrap: "wrap", gap: 8 }}>
      {FORMATOS.map((f) => (
        <button key={f.id} type="button" className={`chip${valor === f.id ? " on" : ""}`} title={f.dica} onClick={() => onTrocar(f.id)}>{f.rotulo}</button>
      ))}
    </div>
  );
}

export function Opcoes<T extends string>({ valor, opcoes, onTrocar }: { valor: T; opcoes: { id: T; rotulo: string }[]; onTrocar: (v: T) => void }) {
  return (
    <div style={{ display: "flex", flexWrap: "wrap", gap: 8 }}>
      {opcoes.map((o) => (
        <button key={o.id} type="button" className={`chip${valor === o.id ? " on" : ""}`} onClick={() => onTrocar(o.id)}>{o.rotulo}</button>
      ))}
    </div>
  );
}

/** Roda a montagem guardando progresso, erro e resultado; trocar de vídeo descarta o resultado. */
export function useMontagem() {
  const [progresso, setProgresso] = useState<number | null>(null);
  const [resultado, setResultado] = useState<Resultado | null>(null);
  const [erro, setErro] = useState("");
  const controle = useRef<AbortController | null>(null);

  useEffect(() => () => controle.current?.abort(), []);

  async function rodar(trechos: Trecho[], opcoes: Omit<OpcoesMontagem, "aoProgresso" | "sinal">) {
    controle.current?.abort();
    const c = new AbortController();
    controle.current = c;
    setErro(""); setResultado(null); setProgresso(0);
    try {
      setResultado(await montar(trechos, { ...opcoes, sinal: c.signal, aoProgresso: setProgresso }));
    } catch (e) {
      if (!(e instanceof MontagemCancelada)) setErro(mensagem(e, "Não consegui gravar este vídeo. Tente converter o original para MP4 e repetir."));
    }
    if (controle.current === c) setProgresso(null);
  }
  return {
    progresso, resultado, erro, rodar,
    ocupado: progresso !== null,
    cancelar: () => controle.current?.abort(),
    limpar: () => { setResultado(null); setErro(""); },
  };
}

export function BarraMontagem({ m, rotuloBotao, pode, onMontar }: { m: ReturnType<typeof useMontagem>; rotuloBotao: string; pode: boolean; onMontar: () => void }) {
  return (
    <div style={{ marginTop: 16 }}>
      {m.ocupado ? (
        <div>
          <div style={{ height: 8, borderRadius: 999, background: "var(--bg2)", overflow: "hidden" }}>
            <div style={{ height: "100%", width: `${Math.round((m.progresso ?? 0) * 100)}%`, background: "var(--red)", transition: "width .2s" }} />
          </div>
          <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", marginTop: 8, fontSize: ".82rem", color: "var(--muted)" }}>
            <span>Gravando no seu computador… {Math.round((m.progresso ?? 0) * 100)}%</span>
            <button type="button" className="btn no auto xs" onClick={m.cancelar}><X size={14} /> Cancelar</button>
          </div>
        </div>
      ) : (
        <button type="button" className="btn ok auto" disabled={!pode} onClick={onMontar}>{rotuloBotao}</button>
      )}
      {m.erro && <div className="err" style={{ marginTop: 12, marginBottom: 0 }}>{m.erro}</div>}
    </div>
  );
}

/** Vídeo original com a camada desenhada por cima, no tempo em que o vídeo está. */
export function Previa({ arquivo, largura, altura, camada }: { arquivo: Blob; largura: number; altura: number; camada: Camada | null }) {
  const video = useRef<HTMLVideoElement>(null);
  const tela = useRef<HTMLCanvasElement>(null);
  const url = useMemo(() => URL.createObjectURL(arquivo), [arquivo]);
  useEffect(() => () => URL.revokeObjectURL(url), [url]);

  useEffect(() => {
    let vivo = true;
    let quadro = 0;
    const desenhar = () => {
      if (!vivo) return;
      const c = tela.current;
      const ctx = c?.getContext("2d");
      if (c && ctx) {
        ctx.clearRect(0, 0, c.width, c.height);
        camada?.(ctx, video.current?.currentTime ?? 0, c.width, c.height);
      }
      quadro = requestAnimationFrame(desenhar);
    };
    quadro = requestAnimationFrame(desenhar);
    return () => { vivo = false; cancelAnimationFrame(quadro); };
  }, [camada]);

  return (
    <div style={{ position: "relative", width: "100%", maxWidth: altura > largura ? 300 : 520, aspectRatio: `${largura} / ${altura}`, background: "#000", borderRadius: 10, overflow: "hidden", margin: "0 auto" }}>
      <video ref={video} src={url} controls playsInline style={{ width: "100%", height: "100%", objectFit: "contain", display: "block" }} />
      <canvas ref={tela} width={largura} height={altura} style={{ position: "absolute", inset: 0, width: "100%", height: "100%", pointerEvents: "none" }} />
    </div>
  );
}

/** Sobe o vídeo pronto para o acervo da marca e devolve a URL. */
export async function enviarAoAcervo(arquivo: Blob, nome: string): Promise<string> {
  if (arquivo.size > LIMITE_ENVIO) throw new Error("O vídeo passou de 100 MB e não cabe na galeria. Baixe o arquivo ou monte um trecho menor.");
  const rascunho = await (await sfetch("/api/studio/draft", { method: "POST", body: JSON.stringify({ keyword: nome.slice(0, 200) }) })).json();
  if (!rascunho.ok) throw new Error(rascunho.error || "Não foi possível criar a peça na galeria.");
  const fd = new FormData();
  fd.append("file", new File([arquivo], "acabamento.mp4", { type: "video/mp4" }));
  fd.append("draftId", String(rascunho.draftId));
  fd.append("kind", "video");
  const resposta = await sfetch("/api/studio/upload", { method: "POST", body: fd });
  const up = await resposta.json().catch(() => ({}));
  const midias: { kind?: string; url?: string }[] = Array.isArray(up.media) ? up.media : [];
  const url = midias.filter((x) => x.kind === "video").pop()?.url;
  if (!up.ok || !url) throw new Error(up.error || up.message || "O envio à galeria falhou.");
  return url;
}

export function CaixaResultado({ resultado, nome }: { resultado: Resultado; nome: string }) {
  const url = useMemo(() => URL.createObjectURL(resultado.arquivo), [resultado]);
  useEffect(() => () => URL.revokeObjectURL(url), [url]);
  const [estado, setEstado] = useState<"" | "enviando" | "salvo">("");
  const [salvo, setSalvo] = useState("");
  const [erro, setErro] = useState("");
  const mb = (resultado.arquivo.size / 1024 / 1024).toFixed(1);

  async function salvar(irPublicar: boolean) {
    setErro(""); setEstado("enviando");
    try {
      const destino = salvo || (await enviarAoAcervo(resultado.arquivo, nome));
      setSalvo(destino); setEstado("salvo");
      // Recarga completa de propósito; a URL absoluta só deixa isso explícito.
      if (irPublicar) window.location.href = new URL(`/publicar?novo=1&midia=${encodeURIComponent(destino)}`, window.location.origin).href;
    } catch (e) { setEstado(""); setErro((e as Error).message); }
  }

  return (
    <div style={{ ...caixa, marginTop: 16 }}>
      <div style={{ fontWeight: 700, marginBottom: 10 }}>Vídeo pronto · {resultado.largura}×{resultado.altura} · {tempo(resultado.duracao)} · {mb} MB{resultado.comAudio ? "" : " · sem som"}</div>
      <video src={url} controls playsInline style={{ display: "block", width: "100%", maxWidth: resultado.altura > resultado.largura ? 300 : 560, maxHeight: 520, margin: "0 auto", borderRadius: 10, background: "#000" }} />
      <div style={{ display: "flex", flexWrap: "wrap", gap: 8, marginTop: 12 }}>
        <a className="btn edit auto" style={{ textDecoration: "none" }} href={url} download={`${nome.replace(/[^\p{L}\p{N}]+/gu, "-").replace(/^-|-$/g, "") || "video"}.mp4`}><Download size={15} /> Baixar</a>
        <button type="button" className="btn edit auto" disabled={estado !== ""} onClick={() => salvar(false)}>
          <FolderUp size={15} /> {estado === "salvo" ? "Salvo na galeria" : estado === "enviando" ? "Enviando…" : "Salvar na galeria"}
        </button>
        <button type="button" className="btn ok auto" disabled={estado === "enviando"} onClick={() => salvar(true)}><Send size={15} /> Publicar este vídeo</button>
      </div>
      {erro && <p style={{ margin: "10px 0 0", fontSize: ".84rem", color: "var(--peach)" }}>{erro}</p>}
    </div>
  );
}
