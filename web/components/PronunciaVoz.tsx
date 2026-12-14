"use client";

// 🗣️ PRONÚNCIA E VOZ do canal (live do Antares, 2026-12-10). O que a voz erra se corrige aqui uma
// vez e vale para toda narração: "palavra escrita → como falar" (só a voz recebe a troca; legenda e
// post ficam com a grafia original) e a velocidade da narração por formato (short mais rápido).

import { useCallback, useEffect, useMemo, useState } from "react";
import { BookA, Check, Gauge, Plus, SpellCheck, Trash2, UserRound, Volume2 } from "lucide-react";
import { Voz, type DadosVoz, type OpcaoPronunciaAb, type Previa, type Pronuncia } from "@/lib/pronuncia";
import { AvisosVoz } from "@/components/AvisosVoz";
import { Campo, Etapa, ICONE_CARD, INP, RODAPE, SEL } from "@/components/ui/Etapas";
import { confirmar, pedirTexto } from "@/components/ui/Dialogo";
import { useToast } from "@/components/ui/Toast";
import { emSeguida } from "@/lib/navegador";

const erro = (e: unknown, padrao: string) => (e instanceof Error ? e.message : padrao);

export function PronunciaVoz() {
  const toast = useToast();
  const [dados, setDados] = useState<DadosVoz | null>(null);
  const [escopo, setEscopo] = useState<number | null>(null); // null = marca inteira
  const [palavra, setPalavra] = useState("");
  const [fala, setFala] = useState("");
  const [busy, setBusy] = useState(false);
  const [curto, setCurto] = useState("");
  const [longo, setLongo] = useState("");
  const [teste, setTeste] = useState("");
  const [previa, setPrevia] = useState<Previa | null>(null);
  const [abBusy, setAbBusy] = useState(false);
  const [abOpcoes, setAbOpcoes] = useState<{ palavra: string; opcoes: OpcaoPronunciaAb[] } | null>(null);

  const carregar = useCallback(async () => {
    try {
      setDados(await Voz.listar());
    } catch (e) {
      toast.err(erro(e, "Não foi possível carregar o dicionário."));
    }
  }, [toast]);
  useEffect(() => { void emSeguida(carregar); }, [carregar]);

  const perfil = useMemo(() => dados?.perfis.find((p) => p.id === escopo) ?? null, [dados, escopo]);
  // Trocou o perfil: os campos voltam aos valores dele (comparado na renderização, sem efeito).
  const [perfilVisto, setPerfilVisto] = useState(perfil);
  if (perfilVisto !== perfil) {
    setPerfilVisto(perfil);
    setCurto(perfil ? String(perfil.curto) : "");
    setLongo(perfil ? String(perfil.longo) : "");
  }

  const lista = useMemo(() => (dados?.pronuncias ?? []).filter((p) => p.profile_id === escopo), [dados, escopo]);

  async function adicionar() {
    if (!palavra.trim() || !fala.trim()) return toast.err("Preencha a palavra e como ela deve ser falada.");
    setBusy(true);
    try {
      await Voz.criar(palavra.trim(), fala.trim(), escopo);
      setPalavra(""); setFala("");
      toast.ok("Pronúncia salva.");
      await carregar();
    } catch (e) {
      toast.err(erro(e, "Não foi possível salvar."));
    } finally {
      setBusy(false);
    }
  }

  async function editar(p: Pronuncia) {
    const nova = await pedirTexto(`Como falar "${p.palavra}"`, { valor: p.fala, confirmar: "Salvar" });
    if (nova === null || !nova.trim() || nova.trim() === p.fala) return;
    try {
      await Voz.editar(p.id, { fala: nova.trim() });
      await carregar();
    } catch (e) {
      toast.err(erro(e, "Não foi possível salvar."));
    }
  }

  async function apagar(p: Pronuncia) {
    if (!(await confirmar(`Excluir a pronúncia de "${p.palavra}"?`, { confirmar: "Excluir", perigo: true }))) return;
    try {
      await Voz.apagar(p.id);
      await carregar();
    } catch (e) {
      toast.err(erro(e, "Não foi possível excluir."));
    }
  }

  async function salvarVelocidade(volta = false) {
    if (!perfil) return;
    setBusy(true);
    try {
      const v = await Voz.velocidade(perfil.id, volta ? { curto: null, longo: null } : { curto: Number(curto), longo: Number(longo) });
      setCurto(String(v.curto)); setLongo(String(v.longo));
      toast.ok(volta ? "Velocidade de volta ao padrão." : "Velocidade salva.");
      await carregar();
    } catch (e) {
      toast.err(erro(e, "Não foi possível salvar a velocidade."));
    } finally {
      setBusy(false);
    }
  }

  async function conferir() {
    if (!teste.trim()) return;
    try {
      setPrevia(await Voz.previa(teste, escopo));
    } catch (e) {
      toast.err(erro(e, "Não foi possível conferir o texto."));
    }
  }

  async function testar3Pronuncias() {
    const p = palavra.trim();
    if (!p) return toast.err("Digite a palavra escrita antes de testar as 3 pronúncias.");
    setAbBusy(true);
    try {
      const res = await Voz.testarAb(p, fala.trim() || undefined, escopo);
      setAbOpcoes({ palavra: res.palavra, opcoes: res.opcoes });
    } catch (e) {
      toast.err(erro(e, "Não foi possível gerar os 3 áudios de pronúncia."));
    } finally {
      setAbBusy(false);
    }
  }

  async function escolherVencedora(palavraAlvo: string, falaVencedora: string) {
    setBusy(true);
    try {
      const existente = lista.find((item) => item.palavra.toLowerCase() === palavraAlvo.toLowerCase());
      if (existente) {
        await Voz.editar(existente.id, { fala: falaVencedora });
      } else {
        await Voz.criar(palavraAlvo, falaVencedora, escopo);
      }
      setPalavra("");
      setFala("");
      setAbOpcoes(null);
      toast.ok(`Pronúncia "${palavraAlvo} → ${falaVencedora}" salva.`);
      await carregar();
    } catch (e) {
      toast.err(erro(e, "Não foi possível salvar a pronúncia escolhida."));
    } finally {
      setBusy(false);
    }
  }

  const lim = dados?.limites ?? { min: 0.7, max: 1.2 };
  const padrao = dados?.velocidadePadrao ?? { curto: 1.15, longo: 1 };

  return (
    <div className="card" style={{ maxWidth: 860 }}>
      <div className="body" style={{ gap: 18 }}>
        <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
          <span style={{ ...ICONE_CARD, background: "rgba(16,185,129,.16)", color: "#34d399" }}><SpellCheck size={18} /></span>
          <strong style={{ fontSize: "1.02rem" }}>Pronúncia e voz</strong>
        </div>
        <p className="txt" style={{ margin: 0, fontSize: ".84rem", color: "var(--muted)" }}>
          A voz recebe o texto com as suas trocas e com números, valores e horas por extenso. A legenda e o texto do post continuam com a grafia original.
        </p>

        <Etapa n={1} icone={UserRound} titulo="Vale para" ajuda="Marca inteira ou um perfil (o do perfil vence o da marca)">
          <select aria-label="Escopo" value={escopo ?? ""} onChange={(e) => setEscopo(e.target.value ? Number(e.target.value) : null)} style={{ ...SEL, maxWidth: 360 }}>
            <option value="">Marca inteira</option>
            {(dados?.perfis ?? []).map((p) => <option key={p.id} value={p.id}>{p.name}{p.is_default ? " (padrão)" : ""}</option>)}
          </select>
        </Etapa>

        <Etapa n={2} icone={BookA} titulo="Dicionário" ajuda="Palavra escrita → como falar">
          <div className="pronuncia-form">
            <input aria-label="Palavra escrita" placeholder="Ex.: IBGE" value={palavra} onChange={(e) => setPalavra(e.target.value)} maxLength={80} style={INP} disabled={busy} />
            <input aria-label="Como falar" placeholder="Ex.: i bê gê é" value={fala} onChange={(e) => setFala(e.target.value)} maxLength={160} style={INP} disabled={busy}
              onKeyDown={(e) => { if (e.key === "Enter") void adicionar(); }} />
            <button type="button" className="btn ok sm" onClick={adicionar} disabled={busy || !palavra.trim() || !fala.trim()}><Plus size={15} /> Adicionar</button>
          </div>
          <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
            <button type="button" className="btn edit sm" onClick={testar3Pronuncias} disabled={busy || abBusy || !palavra.trim()}>
              <Volume2 size={14} /> {abBusy ? "Gerando 3 áudios…" : "Testar 3 pronúncias"}
            </button>
            <span className="txt" style={{ fontSize: ".74rem", color: "var(--muted)" }}>
              Ouça 3 variantes curtas e salve a melhor em 1 clique.
            </span>
          </div>
          {abOpcoes && (
            <div style={{ display: "flex", flexDirection: "column", gap: 8, padding: 10, border: "1px solid var(--line)", borderRadius: 10 }}>
              <strong style={{ fontSize: ".82rem" }}>A/B de pronúncia para &ldquo;{abOpcoes.palavra}&rdquo;</strong>
              {abOpcoes.opcoes.map((op, i) => (
                <div key={`${op.fala}-${i}`} style={{ display: "flex", alignItems: "center", flexWrap: "wrap", gap: 8, padding: "6px 8px", borderRadius: 8, background: "rgba(255,255,255,.03)" }}>
                  <span className="txt" style={{ minWidth: 110, fontSize: ".82rem" }}><strong>#{i + 1}</strong> {op.fala}</span>
                  {op.audioUrl ? (
                    <audio controls preload="none" src={op.audioUrl} style={{ height: 32, flex: "1 1 180px" }} />
                  ) : (
                    <span className="txt" style={{ fontSize: ".76rem", color: "var(--muted)", flex: 1 }}>{op.erro || "Sem áudio"}</span>
                  )}
                  <button
                    type="button"
                    className="btn ok xs"
                    disabled={busy}
                    onClick={() => escolherVencedora(abOpcoes.palavra, op.fala)}
                  >
                    <Check size={13} /> Usar esta
                  </button>
                </div>
              ))}
            </div>
          )}
          <span className="txt" style={{ fontSize: ".74rem", color: "var(--muted)" }}>
            Acentue só o que a voz lê errado. Artigo e preposição (a, o, de, para…) não entram: acento neles muda o sentido.
          </span>
          {lista.length === 0 ? (
            <span className="txt" style={{ fontSize: ".82rem", color: "var(--muted)" }}>{dados ? "Nenhuma pronúncia neste escopo ainda." : "Carregando…"}</span>
          ) : (
            <ul aria-label="Pronúncias" style={{ listStyle: "none", margin: 0, padding: 0, display: "flex", flexDirection: "column", gap: 6 }}>
              {lista.map((p) => (
                <li key={p.id} style={{ display: "flex", alignItems: "center", flexWrap: "wrap", gap: 8, padding: "8px 10px", border: "1px solid var(--line)", borderRadius: 10 }}>
                  <span style={{ flex: 1, minWidth: 0, overflowWrap: "anywhere" }} className="txt"><strong>{p.palavra}</strong> → {p.fala}</span>
                  <button type="button" className="btn edit xs" onClick={() => editar(p)}>Editar</button>
                  <button type="button" className="btn perigo xs" aria-label={`Excluir ${p.palavra}`} onClick={() => apagar(p)}><Trash2 size={13} /></button>
                </li>
              ))}
            </ul>
          )}
        </Etapa>

        <Etapa n={3} icone={Gauge} titulo="Velocidade da narração" ajuda={`Vertical curto mais rápido que horizontal longo (de ${lim.min}× a ${lim.max}×)`}>
          {perfil ? (
            <>
              <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(min(190px, 100%), 1fr))", gap: 12 }}>
                <Campo icone={Gauge} rotulo="Vertical (short, reels)">
                  <input aria-label="Velocidade do vertical" type="number" step={0.05} min={lim.min} max={lim.max} value={curto} onChange={(e) => setCurto(e.target.value)} style={INP} disabled={busy} />
                </Campo>
                <Campo icone={Gauge} rotulo="Horizontal (vídeo longo)">
                  <input aria-label="Velocidade do horizontal" type="number" step={0.05} min={lim.min} max={lim.max} value={longo} onChange={(e) => setLongo(e.target.value)} style={INP} disabled={busy} />
                </Campo>
              </div>
              <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                <button type="button" className="btn ok sm" onClick={() => salvarVelocidade()} disabled={busy}>Salvar velocidade</button>
                {(perfil.curtoProprio || perfil.longoProprio) && (
                  <button type="button" className="btn sm" onClick={() => salvarVelocidade(true)} disabled={busy}>Voltar ao padrão</button>
                )}
              </div>
            </>
          ) : (
            <span className="txt" style={{ fontSize: ".82rem", color: "var(--muted)" }}>
              Padrão da marca: vertical {padrao.curto}× · horizontal {padrao.longo}×. Escolha um perfil acima para ajustar.
            </span>
          )}
        </Etapa>

        <Etapa n={4} icone={SpellCheck} titulo="Testar um texto" ajuda="Veja como a voz vai receber antes de gerar">
          <textarea aria-label="Texto de teste" value={teste} onChange={(e) => { setTeste(e.target.value); setPrevia(null); }} rows={3}
            placeholder="Ex.: O plano custa R$ 49,90 e cresceu 12% em 2026, segundo o IBGE." style={{ ...INP, resize: "vertical", lineHeight: 1.5 }} />
          <div style={RODAPE}>
            <button type="button" className="btn sm" onClick={conferir} disabled={!teste.trim()}><SpellCheck size={15} /> Conferir</button>
          </div>
          {previa && (previa.avisos.length || previa.falado !== teste.trim().replace(/\s+/g, " ")
            ? <AvisosVoz avisos={previa.avisos} falado={previa.falado} original={teste} />
            : <span className="txt" style={{ fontSize: ".82rem", color: "var(--muted)" }}>Nada a corrigir: a voz recebe o texto como está.</span>)}
        </Etapa>
      </div>
    </div>
  );
}
