"use client";

// 🎵 TRILHA DE UM DIA do padrão da semana: de onde vem (IA ou faixa pronta do acervo), qual IA
// gera, o estilo (prontos, com amostra para ouvir, ou escrito à mão) e o volume. Fica dentro dos
// ajustes do dia: segunda pode ter piano pela Lyria e quarta uma faixa fixa.

import { useEffect, useRef, useState } from "react";
import { catalogo, type ModeloInfo } from "@/components/Modelo";
import { INP } from "@/components/ui/Etapas";
import { useToast } from "@/components/ui/Toast";
import { VolumeDaTrilha } from "@/components/VolumeDaTrilha";
import { sfetch } from "@/lib/api";
import type { TrilhaDoDiaCfg } from "./tipos";

/** A trilha gerada dentro da montagem (ElevenLabs Music): na tela é uma opção; no servidor, modelo vazio. */
export const IA_DA_MONTAGEM = "montagem";
export const TRILHA_EM_BRANCO: TrilhaDoDiaCfg = { fonte: "", modelo: "", estilo: "", url: "", volume: 50 };

const ROTULO: React.CSSProperties = { color: "var(--muted)", fontSize: ".78rem" };

export function TrilhaDoDia({ t, onMudar }: { t: TrilhaDoDiaCfg; onMudar: (patch: Partial<TrilhaDoDiaCfg>) => void }) {
  const toast = useToast();
  // IAs de música do catálogo: nuvem (Google) e as das máquinas (servidor remoto, GPU pequena). As de máquina só
  // geram com a máquina ligada na hora; senão o piloto cai na trilha da própria montagem.
  const [ias, setIas] = useState<ModeloInfo[]>([]);
  useEffect(() => { catalogo("audio").then((l) => setIas(l.filter((m) => m.subtype === "music"))).catch(() => {}); }, []);
  // Estilos prontos (nome + pedido que vai para a IA).
  const [estilos, setEstilos] = useState<{ chave: string; nome: string; pedido: string }[]>([]);
  useEffect(() => { sfetch("/api/piloto/trilhas").then((r) => r.json()).then((j) => { if (j?.ok && Array.isArray(j.estilos)) setEstilos(j.estilos); }).catch(() => {}); }, []);
  // Áudios da Galeria, para a faixa pronta. Narração de cena não serve de trilha.
  const [faixas, setFaixas] = useState<{ url: string; nome: string }[]>([]);
  useEffect(() => {
    sfetch("/api/media/list").then((r) => r.json()).then((d) => {
      const itens = (d.items ?? []) as { kind: string; url: string; scene?: number | null; keyword?: string | null; date?: string }[];
      setFaixas(itens.filter((i) => i.kind === "audio" && i.scene == null && i.url)
        .map((i) => ({ url: i.url, nome: `${i.keyword || "Áudio"} · ${(i.date || "").slice(0, 10)}` })));
    }).catch(() => {});
  }, []);

  const [livre, setLivre] = useState(false);
  const pronto = estilos.find((x) => x.pedido === t.estilo);
  const escolhido = pronto ? pronto.chave : livre || t.estilo ? "meu" : "";
  const podeOuvir = !!pronto && !!t.modelo && t.modelo !== IA_DA_MONTAGEM;

  const [amostra, setAmostra] = useState<"" | "gerando" | "tocando">("");
  const som = useRef<HTMLAudioElement | null>(null);
  const vezAtual = useRef(0);
  function parar() {
    vezAtual.current += 1; // cancela a espera em curso
    som.current?.pause(); som.current = null;
    setAmostra("");
  }
  useEffect(() => () => { vezAtual.current += 1; som.current?.pause(); }, []);
  async function ouvir() {
    if (!pronto) return;
    parar();
    const vez = vezAtual.current;
    setAmostra("gerando");
    try {
      // A 1ª escuta gera a faixa; a tela pergunta de novo até ela chegar (no máximo ~4 min).
      for (let i = 0; i < 48; i++) {
        const r = await sfetch("/api/piloto/trilha-amostra", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ estilo: pronto.chave, modelo: t.modelo }) });
        const j = await r.json().catch(() => null);
        if (vez !== vezAtual.current) return;
        if (!j?.ok) { toast.err(j?.error || "Não deu para gerar a amostra agora."); setAmostra(""); return; }
        if (j.url) {
          const a = new Audio(j.url as string);
          som.current = a;
          a.onended = () => setAmostra("");
          a.onerror = () => { setAmostra(""); toast.err("Não deu para tocar a amostra."); };
          setAmostra("tocando");
          a.play().catch(() => setAmostra(""));
          return;
        }
        await new Promise((ok) => setTimeout(ok, 5000));
        if (vez !== vezAtual.current) return;
      }
      toast.err("A amostra demorou demais. Tente de novo em instantes.");
      setAmostra("");
    } catch { if (vez === vezAtual.current) { setAmostra(""); toast.err("Não deu para gerar a amostra agora."); } }
  }

  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 10, padding: "12px 14px", border: "1px solid var(--line2)", borderRadius: 10, background: "var(--bg2)" }}>
      <span className="txt" style={{ fontSize: ".82rem", fontWeight: 600 }}>Trilha</span>
      <label style={{ display: "grid", gap: 4 }}>
        <span className="txt" style={ROTULO}>De onde vem a trilha</span>
        <select style={INP} value={t.fonte} onChange={(e) => { parar(); onMudar({ fonte: e.target.value === "faixa" ? "faixa" : e.target.value === "ia" ? "ia" : "" }); }}>
          <option value="">Escolha</option>
          <option value="ia">Gerada pela IA a cada vídeo</option>
          <option value="faixa">Uma faixa pronta do meu acervo</option>
        </select>
      </label>
      {t.fonte === "ia" && (
        <>
          <label style={{ display: "grid", gap: 4 }}>
            <span className="txt" style={ROTULO}>IA que gera a trilha</span>
            <select style={INP} value={t.modelo} onChange={(e) => { parar(); onMudar({ modelo: e.target.value }); }}>
              <option value="">Escolha a IA</option>
              <option value={IA_DA_MONTAGEM}>ElevenLabs Music (gerada dentro da montagem, do tamanho do vídeo)</option>
              {t.modelo && t.modelo !== IA_DA_MONTAGEM && !ias.some((m) => m.slug === t.modelo) && <option value={t.modelo}>{t.modelo}</option>}
              {ias.map((m) => <option key={m.slug} value={m.slug}>{m.display_name}{m.maquina ? " · precisa da máquina ligada" : m.cost_credits != null ? ` · ${m.cost_credits} ${m.cost_credits === 1 ? "crédito" : "créditos"} por faixa` : ""}</option>)}
            </select>
            <span className="txt" style={{ ...ROTULO, fontSize: ".76rem" }}>
              Com outra IA, a faixa é gerada antes, fica na galeria da peça e entra na montagem. Se ela falhar, o vídeo sai com a trilha da própria montagem.
            </span>
          </label>
          <div style={{ display: "grid", gap: 6 }}>
            <span className="txt" style={ROTULO}>Estilo da trilha</span>
            <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
              <select style={{ ...INP, flex: "1 1 240px", width: "auto" }} aria-label="Estilo da trilha" value={escolhido}
                onChange={(e) => {
                  const v = e.target.value;
                  parar();
                  if (v === "meu") { setLivre(true); onMudar({ estilo: "" }); return; }
                  setLivre(false);
                  onMudar({ estilo: estilos.find((x) => x.chave === v)?.pedido ?? "" });
                }}>
                <option value="">Escolha o estilo</option>
                {estilos.map((x) => <option key={x.chave} value={x.chave}>{x.nome}</option>)}
                <option value="meu">Escrever o meu…</option>
              </select>
              <button type="button" className="btn edit sm" disabled={!podeOuvir || amostra === "gerando"}
                title={podeOuvir ? "Amostra de 15 s deste estilo nesta IA. A primeira escuta gera a faixa (custa uma música); depois fica guardada." : "A amostra existe para os estilos prontos nas IAs da lista (não na ElevenLabs da montagem)."}
                onClick={() => (amostra === "tocando" ? parar() : ouvir())}>
                {amostra === "gerando" ? "Gerando a amostra…" : amostra === "tocando" ? "Parar" : "Ouvir"}
              </button>
            </div>
            {escolhido === "meu" && (
              <input value={t.estilo} onChange={(e) => onMudar({ estilo: e.target.value })} maxLength={300} style={INP}
                placeholder="Descreva a trilha, ex.: documental, piano minimalista, curiosa e leve" />
            )}
          </div>
        </>
      )}
      {t.fonte === "faixa" && (
        <label style={{ display: "grid", gap: 4 }}>
          <span className="txt" style={ROTULO}>Faixa</span>
          <select style={INP} value={t.url} onChange={(e) => onMudar({ url: e.target.value })}>
            <option value="">Escolha um áudio da Galeria</option>
            {t.url && !faixas.some((f) => f.url === t.url) && <option value={t.url}>Faixa salva</option>}
            {faixas.map((f) => <option key={f.url} value={f.url}>{f.nome}</option>)}
          </select>
          {t.url && <audio src={t.url} controls preload="none" style={{ width: "100%", height: 32 }} />}
          {faixas.length === 0 && <span className="txt" style={{ ...ROTULO, fontSize: ".76rem" }}>Nenhum áudio na Galeria ainda. Gere ou envie uma música em Criar.</span>}
        </label>
      )}
      <VolumeDaTrilha valor={t.volume} onMudar={(v) => onMudar({ volume: v })} />
    </div>
  );
}
