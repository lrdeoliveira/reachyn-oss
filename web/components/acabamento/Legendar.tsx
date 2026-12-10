"use client";

// Legendar: legenda queimada no vídeo, palavra por palavra. O tempo de cada palavra vem da
// transcrição (servidor, usa crédito) ou de um texto digitado e espalhado pela duração (grátis).

import { useMemo, useState } from "react";
import { Wand2 } from "lucide-react";
import { sfetch } from "@/lib/api";
import { LEGENDA_PADRAO, agrupar, distribuir, legenda, type EstiloLegenda, type Palavra, type Posicao } from "@/lib/acabamento/camadas";
import { tempo } from "@/lib/acabamento/motor";
import { BarraMontagem, CaixaResultado, EscolherVideo, LIMITE_ENVIO, Opcoes, Previa, caixa, campo, grade, rotulo, useMontagem, type Clipe } from "./comum";

export function Legendar() {
  const [clipe, setClipe] = useState<Clipe | null>(null);
  const [palavras, setPalavras] = useState<Palavra[]>([]);
  const [digitado, setDigitado] = useState("");
  const [estilo, setEstilo] = useState<EstiloLegenda>(LEGENDA_PADRAO);
  const [ajuste, setAjuste] = useState(0);
  const [ocupado, setOcupado] = useState(false);
  const [aviso, setAviso] = useState("");
  const m = useMontagem();

  const camada = useMemo(() => (palavras.length ? legenda(palavras, estilo, ajuste) : null), [palavras, estilo, ajuste]);
  const blocos = useMemo(() => agrupar(palavras), [palavras]);

  function trocarClipe(c: Clipe | null) { setClipe(c); setPalavras([]); setAviso(""); m.limpar(); }

  async function transcrever() {
    if (!clipe) return;
    if (clipe.arquivo.size > LIMITE_ENVIO) { setAviso("O vídeo passa de 100 MB: a transcrição não aceita. Digite a legenda abaixo."); return; }
    if (!/\.(mp4|mov)$/i.test(clipe.arquivo.name)) { setAviso("A transcrição aceita MP4 ou MOV. Digite a legenda abaixo."); return; }
    setOcupado(true); setAviso("Enviando o vídeo…");
    try {
      const fd = new FormData();
      fd.append("file", clipe.arquivo); fd.append("kind", "video");
      const up = await (await sfetch("/api/studio/upload", { method: "POST", body: fd })).json();
      const url = (Array.isArray(up.media) ? up.media : []).filter((x: { kind?: string }) => x.kind === "video").pop()?.url;
      if (!up.ok || !url) throw new Error(up.error || up.message || "O envio do vídeo falhou.");
      setAviso("Ouvindo a fala…");
      const r = await (await sfetch("/api/acabamento/transcrever", { method: "POST", body: JSON.stringify({ videoUrl: url }) })).json();
      if (!r.ok) throw new Error(r.error || "Não consegui transcrever.");
      setPalavras(r.palavras as Palavra[]);
      setAviso(`${r.palavras.length} palavras encontradas. Confira o texto: nomes e números costumam vir errados.`);
      m.limpar();
    } catch (e) { setAviso((e as Error).message); }
    setOcupado(false);
  }

  function usarDigitado() {
    if (!clipe || !digitado.trim()) return;
    setPalavras(distribuir(digitado, 0, clipe.duracao));
    setAviso("Texto espalhado pela duração do vídeo. Sem transcrição, o encaixe com a fala é aproximado.");
    m.limpar();
  }

  // Corrigir o texto de um bloco: as palavras novas ocupam o mesmo intervalo do bloco.
  function corrigirBloco(i: number, texto: string) {
    const b = blocos[i];
    const novo = distribuir(texto, b[0].inicio, b[b.length - 1].fim);
    setPalavras(blocos.flatMap((x, n) => (n === i ? novo : x)));
    m.limpar();
  }

  const posicoes: { id: Posicao; rotulo: string }[] = [{ id: "cima", rotulo: "Em cima" }, { id: "meio", rotulo: "No meio" }, { id: "baixo", rotulo: "Embaixo" }];

  return (
    <div style={grade}>
      <div style={caixa}>
        <EscolherVideo clipe={clipe} onEscolher={trocarClipe} />
        {clipe && (
          <>
            <div style={{ marginTop: 16 }}>
              <button type="button" className="btn ok auto" disabled={ocupado || !clipe.temAudio} onClick={transcrever}>
                <Wand2 size={15} /> {ocupado ? "Transcrevendo…" : "Transcrever a fala"}
              </button>
              <p style={{ margin: "6px 0 0", fontSize: ".78rem", color: "var(--muted)" }}>
                {clipe.temAudio ? "Usa crédito de texto e guarda uma cópia do vídeo na sua galeria." : "Este vídeo não tem som — digite a legenda abaixo."}
              </p>
            </div>
            <div style={{ marginTop: 14 }}>
              <label style={rotulo} htmlFor="leg-digitado">Ou digite a legenda</label>
              <textarea id="leg-digitado" style={{ ...campo, minHeight: 70, resize: "vertical" }} value={digitado} onChange={(e) => setDigitado(e.target.value)} placeholder="O texto inteiro, na ordem em que é falado" />
              <button type="button" className="btn edit auto" style={{ marginTop: 8 }} disabled={!digitado.trim()} onClick={usarDigitado}>Usar este texto</button>
            </div>
            {aviso && <p style={{ margin: "12px 0 0", fontSize: ".84rem", color: "var(--peach)" }}>{aviso}</p>}

            {blocos.length > 0 && (
              <div style={{ marginTop: 16 }}>
                <span style={rotulo}>Texto por trecho (edite para corrigir)</span>
                <div style={{ display: "grid", gap: 6, maxHeight: 260, overflowY: "auto" }}>
                  {blocos.map((b, i) => (
                    <div key={`${i}-${b[0].inicio}`} style={{ display: "flex", gap: 8, alignItems: "center" }}>
                      <span style={{ width: 40, fontSize: ".74rem", color: "var(--muted)", fontVariantNumeric: "tabular-nums" }}>{tempo(b[0].inicio)}</span>
                      <input style={campo} defaultValue={b.map((p) => p.texto).join(" ")} onBlur={(e) => { if (e.target.value.trim() !== b.map((p) => p.texto).join(" ")) corrigirBloco(i, e.target.value); }} />
                    </div>
                  ))}
                </div>
              </div>
            )}

            <div style={{ marginTop: 16 }}>
              <span style={rotulo}>Modelo</span>
              <Opcoes valor={estilo.modelo} onTrocar={(modelo) => { setEstilo({ ...estilo, modelo }); m.limpar(); }} opcoes={[{ id: "destaque", rotulo: "Palavra em destaque" }, { id: "caixa", rotulo: "Faixa escura" }, { id: "simples", rotulo: "Simples" }]} />
            </div>
            <div style={{ marginTop: 14 }}>
              <span style={rotulo}>Posição</span>
              <Opcoes valor={estilo.posicao} onTrocar={(posicao) => { setEstilo({ ...estilo, posicao }); m.limpar(); }} opcoes={posicoes} />
            </div>
            <div style={{ marginTop: 14, display: "flex", flexWrap: "wrap", gap: 16, alignItems: "end" }}>
              <label style={{ fontSize: ".78rem", color: "var(--muted)" }}>Tamanho
                <input type="range" min={0.6} max={1.6} step={0.1} value={estilo.tamanho} onChange={(e) => { setEstilo({ ...estilo, tamanho: Number(e.target.value) }); m.limpar(); }} style={{ display: "block", width: 140 }} />
              </label>
              <label style={{ fontSize: ".78rem", color: "var(--muted)" }}>Texto
                <input type="color" value={estilo.cor} onChange={(e) => { setEstilo({ ...estilo, cor: e.target.value }); m.limpar(); }} style={{ display: "block" }} />
              </label>
              <label style={{ fontSize: ".78rem", color: "var(--muted)" }}>Destaque
                <input type="color" value={estilo.corDestaque} onChange={(e) => { setEstilo({ ...estilo, corDestaque: e.target.value }); m.limpar(); }} style={{ display: "block" }} />
              </label>
              <label style={{ fontSize: ".82rem", color: "var(--muted)", display: "flex", gap: 6, alignItems: "center" }}>
                <input type="checkbox" checked={estilo.maiusculas} onChange={(e) => { setEstilo({ ...estilo, maiusculas: e.target.checked }); m.limpar(); }} /> Maiúsculas
              </label>
            </div>
            <label style={{ display: "block", marginTop: 14, fontSize: ".78rem", color: "var(--muted)" }}>
              Adiantar ou atrasar a legenda: {ajuste === 0 ? "no tempo" : `${ajuste > 0 ? "+" : ""}${ajuste.toFixed(1).replace(".", ",")} s`}
              <input type="range" min={-1} max={1} step={0.1} value={ajuste} onChange={(e) => { setAjuste(Number(e.target.value)); m.limpar(); }} style={{ display: "block", width: "min(220px, 100%)" }} />
            </label>

            <BarraMontagem m={m} rotuloBotao="Gravar vídeo legendado" pode={!!camada}
              onMontar={() => camada && m.rodar([{ tipo: "clipe", arquivo: clipe.arquivo }], { largura: clipe.largura, altura: clipe.altura, camada })} />
          </>
        )}
      </div>
      <div>
        {clipe ? <Previa arquivo={clipe.arquivo} largura={clipe.largura} altura={clipe.altura} camada={camada} />
          : <p style={{ color: "var(--muted)", fontSize: ".9rem" }}>Escolha um vídeo. A prévia mostra a legenda por cima enquanto ele toca.</p>}
        {m.resultado && <CaixaResultado resultado={m.resultado} nome="Vídeo legendado" />}
      </div>
    </div>
  );
}
