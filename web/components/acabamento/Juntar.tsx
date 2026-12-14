"use client";

// Juntar clipes: vários vídeos e cartelas de texto, na ordem da lista, num vídeo só. Música de
// fundo opcional, casada pelo fim e no ritmo das trocas de trecho (lib/acabamento/ritmo.ts).

import { useRef, useState } from "react";
import { ArrowDown, ArrowUp, Film, Music, Trash2, Type } from "lucide-react";
import { FORMATOS, tempo, type Encaixe, type FormatoId, type Trecho } from "@/lib/acabamento/motor";
import { BarraMontagem, CaixaResultado, Opcoes, SeletorFormato, abrirClipe, caixa, campo, rotulo, useMontagem, type Clipe } from "./comum";

type Item =
  | { id: number; tipo: "clipe"; clipe: Clipe }
  | { id: number; tipo: "cartela"; texto: string; duracao: number };

let proximo = 1;

/** Volume da música (linear). "atras" fica sob a fala; "frente" é para clipes sem som. */
export const VOLUMES_DA_MUSICA = { atras: 0.25, meio: 0.5, frente: 0.85 } as const;
type VolumeDaMusica = keyof typeof VOLUMES_DA_MUSICA;

/** Frase sobre a música no resultado. */
export function fraseDaTrilha(t: { modo: "cortar_inicio" | "repetir"; noRitmo: boolean } | undefined): string {
  if (!t) return "";
  if (t.modo === "repetir") return "A música é mais curta que o vídeo: ela repete e sai suave no fim.";
  return t.noRitmo
    ? "A música termina junto com o vídeo, e o começo dela foi ajustado para as batidas caírem nas trocas de trecho."
    : "A música termina junto com o vídeo.";
}

export function Juntar() {
  const [itens, setItens] = useState<Item[]>([]);
  const [formato, setFormato] = useState<FormatoId>("9:16");
  const [encaixe, setEncaixe] = useState<Encaixe>("preencher");
  const [erro, setErro] = useState("");
  const arquivo = useRef<HTMLInputElement>(null);
  const seletorMusica = useRef<HTMLInputElement>(null);
  const [musica, setMusica] = useState<File | null>(null);
  const [volume, setVolume] = useState<VolumeDaMusica | "">("");
  const [noRitmo, setNoRitmo] = useState(true);
  const m = useMontagem();
  const f = FORMATOS.find((x) => x.id === formato)!;

  const mudar = (novos: Item[]) => { setItens(novos); m.limpar(); };

  async function adicionar(lista: FileList | null) {
    if (!lista?.length) return;
    setErro("");
    const novos: Item[] = [];
    for (const a of Array.from(lista)) {
      try { novos.push({ id: proximo++, tipo: "clipe", clipe: await abrirClipe(a) }); }
      catch { setErro(`Não consegui ler "${a.name}".`); }
    }
    mudar([...itens, ...novos]);
  }

  function mover(i: number, passo: number) {
    const j = i + passo;
    if (j < 0 || j >= itens.length) return;
    const n = [...itens];
    [n[i], n[j]] = [n[j], n[i]];
    mudar(n);
  }

  const total = itens.reduce((s, it) => s + (it.tipo === "clipe" ? it.clipe.duracao : it.duracao), 0);
  const cartelaVazia = itens.some((it) => it.tipo === "cartela" && !it.texto.trim());
  const temClipe = itens.some((it) => it.tipo === "clipe");
  const algumComSom = itens.some((it) => it.tipo === "clipe" && it.clipe.temAudio);
  // Sem escolha do usuário: atrás da fala quando algum clipe tem som, na frente quando todos são mudos.
  const volumeEfetivo: VolumeDaMusica = volume || (algumComSom ? "atras" : "frente");

  function montar() {
    const trechos: Trecho[] = itens.map((it) => it.tipo === "clipe"
      ? { tipo: "clipe", arquivo: it.clipe.arquivo }
      : { tipo: "cartela", texto: it.texto, duracao: it.duracao });
    m.rodar(trechos, {
      largura: f.largura, altura: f.altura, encaixe, fundo: "desfocado",
      ...(musica ? { trilha: { arquivo: musica, volume: VOLUMES_DA_MUSICA[volumeEfetivo], noRitmo } } : {}),
    });
  }

  return (
    <div style={{ maxWidth: 720 }}>
      <div style={caixa}>
        <input ref={arquivo} type="file" accept="video/mp4,video/quicktime,video/webm" multiple hidden onChange={(e) => { adicionar(e.target.files); e.target.value = ""; }} />
        <div style={{ display: "flex", flexWrap: "wrap", gap: 8 }}>
          <button type="button" className="btn edit auto" onClick={() => arquivo.current?.click()}><Film size={15} /> Adicionar vídeos</button>
          <button type="button" className="btn edit auto" onClick={() => mudar([...itens, { id: proximo++, tipo: "cartela", texto: "", duracao: 2 }])}><Type size={15} /> Adicionar cartela de texto</button>
        </div>
        {erro && <p style={{ margin: "8px 0 0", fontSize: ".82rem", color: "var(--peach)" }}>{erro}</p>}

        {itens.length === 0 ? (
          <p style={{ margin: "16px 0 0", color: "var(--muted)", fontSize: ".88rem" }}>Adicione os vídeos na ordem em que devem aparecer. A cartela é uma tela de texto entre dois clipes.</p>
        ) : (
          <ol style={{ listStyle: "none", padding: 0, margin: "16px 0 0", display: "grid", gap: 8 }}>
            {itens.map((it, i) => (
              <li key={it.id} style={{ display: "flex", alignItems: "center", gap: 10, padding: 10, border: "1px solid var(--line2)", borderRadius: 10, background: "var(--bg2)" }}>
                <span style={{ width: 22, textAlign: "center", color: "var(--muted)", fontSize: ".8rem" }}>{i + 1}</span>
                {it.tipo === "clipe" ? (
                  <div style={{ flex: 1, minWidth: 0 }}>
                    <div style={{ whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis", fontSize: ".88rem" }}>{it.clipe.arquivo.name}</div>
                    <div style={{ fontSize: ".76rem", color: "var(--muted)" }}>{it.clipe.largura}×{it.clipe.altura} · {tempo(it.clipe.duracao)}{it.clipe.temAudio ? "" : " · sem som"}</div>
                  </div>
                ) : (
                  <div style={{ flex: 1, minWidth: 0, display: "flex", gap: 8 }}>
                    <input style={campo} placeholder="Texto da cartela" value={it.texto} maxLength={160}
                      onChange={(e) => mudar(itens.map((x) => (x.id === it.id ? { ...it, texto: e.target.value } : x)))} />
                    <select style={{ ...campo, width: 86 }} value={it.duracao} aria-label="Duração da cartela"
                      onChange={(e) => mudar(itens.map((x) => (x.id === it.id ? { ...it, duracao: Number(e.target.value) } : x)))}>
                      {[1, 1.5, 2, 3, 4, 5].map((s) => <option key={s} value={s}>{String(s).replace(".", ",")} s</option>)}
                    </select>
                  </div>
                )}
                <button type="button" className="btn no auto sm icone" aria-label="Subir" disabled={i === 0} onClick={() => mover(i, -1)}><ArrowUp size={14} /></button>
                <button type="button" className="btn no auto sm icone" aria-label="Descer" disabled={i === itens.length - 1} onClick={() => mover(i, 1)}><ArrowDown size={14} /></button>
                <button type="button" className="btn no auto sm icone" aria-label="Remover" onClick={() => mudar(itens.filter((x) => x.id !== it.id))}><Trash2 size={14} /></button>
              </li>
            ))}
          </ol>
        )}

        <div style={{ marginTop: 16 }}>
          <span style={rotulo}>Formato de saída</span>
          <SeletorFormato valor={formato} onTrocar={setFormato} />
        </div>
        <div style={{ marginTop: 16 }}>
          <span style={rotulo}>Clipes de outro formato</span>
          <Opcoes valor={encaixe} onTrocar={setEncaixe} opcoes={[{ id: "preencher", rotulo: "Preencher a tela (corta as sobras)" }, { id: "caber", rotulo: "Mostrar inteiro, fundo desfocado" }]} />
        </div>
        <div style={{ marginTop: 16 }}>
          <span style={rotulo}>Música de fundo (opcional)</span>
          <input ref={seletorMusica} type="file" accept="audio/mpeg,audio/mp4,audio/x-m4a,audio/wav,audio/x-wav,audio/ogg,audio/webm" hidden
            onChange={(e) => { const a = e.target.files?.[0]; e.target.value = ""; if (a) { setMusica(a); m.limpar(); } }} />
          <div style={{ display: "flex", flexWrap: "wrap", alignItems: "center", gap: 8 }}>
            <button type="button" className="btn edit auto sm" onClick={() => seletorMusica.current?.click()}><Music size={14} /> {musica ? "Trocar música" : "Escolher música"}</button>
            {musica && (
              <>
                <span style={{ fontSize: ".84rem", maxWidth: 260, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>{musica.name}</span>
                <button type="button" className="linkbtn" style={{ fontSize: ".78rem" }} onClick={() => { setMusica(null); m.limpar(); }}>Tirar</button>
              </>
            )}
          </div>
          {musica && (
            <div style={{ display: "grid", gap: 10, marginTop: 10 }}>
              <Opcoes valor={volumeEfetivo} onTrocar={(v) => { setVolume(v); m.limpar(); }}
                opcoes={[{ id: "atras", rotulo: "Baixa, atrás da fala" }, { id: "meio", rotulo: "Média" }, { id: "frente", rotulo: "Alta (clipes sem fala)" }]} />
              <label style={{ display: "flex", alignItems: "center", gap: 8, fontSize: ".84rem" }}>
                <input type="checkbox" checked={noRitmo} onChange={(e) => { setNoRitmo(e.target.checked); m.limpar(); }} />
                Encaixar as batidas nas trocas de trecho
              </label>
              <span style={{ fontSize: ".76rem", color: "var(--muted)" }}>
                A música termina junto com o vídeo. Com 3 trechos ou mais, o começo dela é ajustado em até 1 segundo para as batidas caírem nos cortes.
              </span>
            </div>
          )}
        </div>
        <BarraMontagem m={m} rotuloBotao={itens.length ? `Juntar ${itens.length} ${itens.length === 1 ? "trecho" : "trechos"} · ${tempo(total)}` : "Juntar"} pode={temClipe && !cartelaVazia} onMontar={montar} />
        {cartelaVazia && <p style={{ margin: "8px 0 0", fontSize: ".8rem", color: "var(--muted)" }}>Escreva o texto da cartela ou remova-a.</p>}
      </div>
      {m.resultado?.trilha && <p style={{ margin: "12px 0 0", fontSize: ".82rem", color: "var(--muted)" }}>{fraseDaTrilha(m.resultado.trilha)}</p>}
      {m.resultado && <CaixaResultado resultado={m.resultado} nome="Clipes juntados" />}
    </div>
  );
}
