"use client";

// 🤖 O QUE O PILOTO ESPERA — os dois portões do piloto automático, na aba Aprovar de /piloto.
// 1) Roteiro: aprovar libera a produção do vídeo (é aqui que o gasto começa).
// 1b) Quadros (só com "Conferir os quadros das cenas" ligado): aprovar libera os clipes.
// 2) Vídeo pronto: aprovar agenda a publicação no próximo dia livre da cadência.
// Recusar pede o motivo: ele vira nota em "O que o piloto aprendeu".
// Só aparece para operador e só quando há algo esperando.

import { useCallback, useEffect, useState } from "react";
import { pedirTexto } from "@/components/ui/Dialogo";
import { INP } from "@/components/ui/Etapas";
import { useToast } from "@/components/ui/Toast";
import { sfetch } from "@/lib/api";
import { NOME_DO_FORMATO, type QuadroDaCena, type Rodada, fraseDaPrevisao } from "./tipos";
import { emSeguida } from "@/lib/navegador";
import { lerJsonOk } from "@/lib/leituraJson";
import { useRetomadaComRecuo } from "@/lib/hooks/useRetomadaComRecuo";
import { confirmarCancelarAgendados, type Agendado } from "./agendados";
import { diferencasDoPacote, edicaoAposRevisar, edicaoInicial, type EdicaoDoPacote } from "./pacoteDoPiloto";

// C8 (revisão 9): a leitura da fila tem quatro desfechos, e só um deles é "nada esperando".
//  carregando     → ainda não houve resposta;
//  ok             → leitura válida (lista vazia aqui SIM é "vazia confirmada");
//  sem_permissao  → 403: a conta não aprova peças do piloto;
//  indisponivel   → 5xx, rede ou corpo inválido. Com leitura anterior, mantém a última lista
//                   válida, marcada como desatualizada com o horário em que foi lida.
type Fila = { itens: Rodada[]; estado: "carregando" | "ok" | "sem_permissao" | "indisponivel"; lidaEm: number | null; falhas: number };

const hora = (ms: number) => new Date(ms).toLocaleTimeString("pt-BR", { hour: "2-digit", minute: "2-digit" });

export function FilaDoPiloto({ naAba, onMudou }: { naAba?: boolean; onMudou?: () => void } = {}) {
  const toast = useToast();
  const [fila, setFila] = useState<Fila>({ itens: [], estado: "carregando", lidaEm: null, falhas: 0 });
  const [agindo, setAgindo] = useState<number | null>(null);
  const { itens } = fila;
  const desatualizada = fila.estado === "indisponivel" && fila.lidaEm !== null;

  const carregar = useCallback(async () => {
    const l = await lerJsonOk(() => sfetch("/api/piloto/aprovar"));
    if (l.ok) {
      const lista = (l.dados as { itens?: unknown } | null)?.itens;
      if (Array.isArray(lista)) { setFila({ itens: lista as Rodada[], estado: "ok", lidaEm: Date.now(), falhas: 0 }); return; }
    } else if (l.causa === "http" && l.status === 403) {
      setFila({ itens: [], estado: "sem_permissao", lidaEm: null, falhas: 0 });
      return;
    }
    // Falha de leitura NÃO é lista vazia: mantém o que já estava e conta a falha para o recuo.
    setFila((f) => ({ ...f, estado: "indisponivel", falhas: f.falhas + 1 }));
  }, []);

  useEffect(() => {
    void emSeguida(carregar);
    const t = setInterval(carregar, 30000);
    return () => clearInterval(t);
  }, [carregar]);
  // Depois de uma falha, tenta de novo antes dos 30 s (recuo 2 s, 4 s, 8 s… até 30 s).
  useRetomadaComRecuo(fila.falhas, carregar);

  useEffect(() => {
    if (itens.length > 0 && window.location.hash === "#piloto") document.getElementById("piloto")?.scrollIntoView?.({ block: "start" });
  }, [itens.length]);

  if (itens.length === 0) {
    if (!naAba) return null;
    if (fila.estado === "carregando") return <p className="txt" role="status" style={{ color: "var(--muted)", margin: 0 }}>Carregando o que espera o seu sim…</p>;
    if (fila.estado === "sem_permissao") return <p className="txt" role="note" style={{ color: "var(--muted)", margin: 0 }}>Você não tem permissão para aprovar peças do piloto automático nesta marca.</p>;
    if (fila.estado === "indisponivel") {
      return (
        <div role="alert" className="txt" style={{ margin: 0, padding: "10px 12px", borderRadius: 10, border: "1px solid var(--red)", fontSize: ".86rem" }}>
          Não consegui consultar o que espera o seu sim agora. Isso não quer dizer que não há nada: o servidor não respondeu. Tentando de novo.
          {" "}<button type="button" className="btn edit xs" onClick={() => { void carregar(); }}>Tentar agora</button>
        </div>
      );
    }
    return <p className="txt" style={{ color: "var(--muted)", margin: 0 }}>Nada esperando o seu sim agora. Quando um roteiro ou um vídeo ficar pronto, ele aparece aqui. {fila.lidaEm !== null && <span style={{ fontSize: ".78rem" }}>Conferido às {hora(fila.lidaEm)}.</span>}</p>;
  }

  async function enviar(x: Rodada, caminho: string, corpo: unknown, feito: string) {
    setAgindo(x.id);
    try {
      const chamar = (extra: object) => sfetch(`/api/piloto/rodadas/${x.id}/${caminho}`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ ...(corpo as object ?? {}), ...extra }) });
      let r = await chamar({});
      let d = await r.json().catch(() => null);
      // Recusa com horário ainda marcado na Agenda: a pessoa vê os formatos e decide.
      if (r.status === 409 && d?.precisa_confirmar) {
        if (!(await confirmarCancelarAgendados(x.tema, (d.agendados ?? []) as Agendado[]))) { setAgindo(null); return; }
        r = await chamar({ cancelar_agendamentos: true });
        d = await r.json().catch(() => null);
      }
      // O servidor exige a versão do pacote que a tela mostrou: sem ela, relê a fila e pede nova revisão.
      if (r.status === 422 && d?.precisa_versao) {
        toast.err("A tela estava sem a versão do pacote. Atualizei a fila: confira o material e aprove de novo.");
        void carregar();
        setAgindo(null);
        return;
      }
      if (!r.ok || d?.ok === false) throw new Error(d?.error || d?.message || "o servidor recusou");
      setFila((f) => ({ ...f, itens: f.itens.filter((i) => i.id !== x.id) }));
      // Estilo trocado entre Vox e outro: o roteiro é reescrito no estilo novo e volta para cá.
      toast.ok(d?.reescrever ? `Estilo trocado para ${d.estilo ?? "o novo"}. O roteiro está sendo reescrito nesse estilo e volta para você aprovar em alguns minutos.` : feito);
      onMudou?.();
    } catch (e) {
      toast.err(`Não foi possível concluir: ${(e as Error).message}. A peça continua aqui.`);
    }
    setAgindo(null);
  }

  async function recusar(x: Rodada) {
    // O motivo é opcional; com ele, o piloto anota e você decide se vira regra.
    const motivo = await pedirTexto("Por quê? (opcional; o piloto aprende com isso)", {
      titulo: `Recusar "${x.tema || "esta peça"}"? O piloto descarta esta peça e segue para outro tema.`,
      placeholder: "ex.: abertura fraca, assunto repetido, tom muito formal", confirmar: "Recusar",
    });
    if (motivo === null) return;
    await enviar(x, "recusar", { motivo: motivo.trim().slice(0, 300) }, motivo.trim() ? "Peça recusada. O motivo foi anotado em O que o piloto aprendeu." : "Peça recusada.");
  }

  return (
    <section id="piloto" aria-labelledby="piloto-titulo" style={naAba ? undefined : { marginTop: 32, paddingTop: 20, borderTop: "1px solid var(--line)" }}>
      <h2 id="piloto-titulo" className="pc-bloco-titulo" style={{ margin: "0 0 4px" }}>{naAba ? `Esperando o seu sim (${itens.length})` : `Piloto automático (${itens.length})`}</h2>
      <p className="txt" style={{ color: "var(--muted)", fontSize: ".85rem", margin: "0 0 14px" }}>
        O piloto parou aqui e espera o seu sim. Aprovar um roteiro inicia a produção do vídeo; aprovar os quadros libera os clipes; aprovar um vídeo agenda a publicação.
        {fila.lidaEm !== null && !desatualizada && <> <span style={{ fontSize: ".78rem" }}>Lida às {hora(fila.lidaEm)}.</span></>}
      </p>
      {desatualizada && fila.lidaEm !== null && (
        <p className="txt" role="alert" style={{ margin: "0 0 14px", padding: "8px 12px", borderRadius: 10, border: "1px solid #fbbf24", fontSize: ".84rem" }}>
          Lista desatualizada: não consegui consultar o servidor agora. Esta é a leitura das {hora(fila.lidaEm)}. Uma peça pode já ter sido decidida ou ter mudado. Tentando de novo.
          {" "}<button type="button" className="btn edit xs" onClick={() => { void carregar(); }}>Tentar agora</button>
        </p>
      )}
      <div style={{ display: "flex", flexDirection: "column", gap: 14 }}>
        {itens.map((x) => x.estado === "aguardando_roteiro"
          ? <RoteiroParaAprovar key={x.id} x={x} travado={agindo !== null} onAprovar={(beats) => enviar(x, "aprovar-roteiro", { beats }, "Roteiro aprovado. O piloto começa a produzir o vídeo.")} onRecusar={() => recusar(x)} />
          : x.estado === "aguardando_quadros"
          ? <QuadrosParaAprovar key={x.id} x={x} travado={agindo !== null} onRecarregar={carregar} onAprovar={() => enviar(x, "aprovar-quadros", {
              // O que está na tela: o servidor recusa se alguma imagem mudou desde então.
              vistos: x.pecas.flatMap((p) => (p.quadros ?? []).map((q) => ({ draft_id: p.draft_id, index: q.index, frame_url: q.frame_url, frame_fim_url: q.frame_fim_url }))),
            }, "Quadros aprovados. O piloto gera os vídeos das cenas.")} onRecusar={() => recusar(x)} />
          : <VideoParaAprovar key={x.id} x={x} travado={agindo !== null} onAprovar={(pacotes, versao) => enviar(x, "aprovar-pacote", { pacotes, versao }, "Vídeo aprovado. O piloto agenda no próximo dia livre.")} onRecusar={() => recusar(x)} />)}
      </div>
    </section>
  );
}

function RoteiroParaAprovar({ x, travado, onAprovar, onRecusar }: { x: Rodada; travado: boolean; onAprovar: (beats: { caption: string; script: string }[]) => void; onRecusar: () => void }) {
  const [falas, setFalas] = useState<string[]>(() => (x.roteiro ?? []).map((b) => b.script));
  const vazia = falas.some((f) => f.trim() === "");

  return (
    <article className="pc-bloco">
      <div style={{ display: "flex", gap: 8, alignItems: "baseline", flexWrap: "wrap" }}>
        <span className="badge" style={{ color: "#fbbf24" }}>1º sim · roteiro</span>
        <strong style={{ fontSize: ".95rem" }}>{x.tema}</strong>
      </div>
      {x.previsao && <span className="txt" role="note" style={{ fontSize: ".82rem" }}>💳 {fraseDaPrevisao(x.previsao)}</span>}
      {x.nota && (
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>
          Nota do tema: <strong style={{ color: "var(--text)" }}>{x.nota.nota}</strong> de 100. Apareceu em {x.nota.buscas} de {x.nota.de} buscas do assunto.
          {typeof x.nota.recentes === "number" && <> {x.nota.recentes === 0 ? "Nenhuma notícia no último mês." : `${x.nota.recentes >= 20 ? "20 ou mais" : x.nota.recentes} ${x.nota.recentes === 1 ? "notícia" : "notícias"} no último mês.`}</>}
        </span>
      )}
      {x.videos.length > 0 && (
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>
          Vídeo fora da curva: {/^https:\/\//.test(x.videos[0].url) ? <a href={x.videos[0].url} target="_blank" rel="noopener noreferrer">{x.videos[0].titulo}</a> : x.videos[0].titulo}
          {" "}({x.videos[0].canal}), {x.videos[0].views.toLocaleString("pt-BR")} visualizações, <strong style={{ color: x.videos[0].multiplicador >= 3 ? "#34d399" : "var(--text)" }}>{String(x.videos[0].multiplicador).replace(".", ",")} vezes</strong> o tamanho do canal.
        </span>
      )}
      {x.nota && x.nota.multiplicador === 0 && (
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Nenhum vídeo recente deste tema em canal com mais de mil inscritos.</span>
      )}
      {x.sem_fontes
        ? <span className="txt" style={{ color: "#fbbf24", fontSize: ".8rem" }}>Roteiro escrito sem pesquisa: confira qualquer fato antes de aprovar.</span>
        : x.fontes.length > 0 && (
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>
            Fontes: {x.fontes.map((f, i) => (
              <span key={f.url || i}>{i > 0 ? " · " : ""}{/^https:\/\//.test(f.url) ? <a href={f.url} target="_blank" rel="noopener noreferrer">{f.titulo || f.url}</a> : f.titulo}</span>
            ))}
          </span>
        )}
      {x.sem_lastro.length > 0 && (
        <div className="txt" style={{ color: "#fbbf24", fontSize: ".8rem" }}>
          Fatos que não achei nas fontes:
          <ul style={{ margin: "4px 0 0 18px", padding: 0 }}>{x.sem_lastro.map((f, i) => <li key={i}>{f}</li>)}</ul>
        </div>
      )}
      <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Edite as falas se quiser. Cada linha é uma cena; a imagem da cena acompanha o texto original.</span>
      {(x.roteiro ?? []).map((b, i) => (
        <label key={i} style={{ display: "flex", flexDirection: "column", gap: 4 }}>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".72rem" }}>Cena {i + 1}{b.caption ? ` · ${b.caption}` : ""}</span>
          <textarea style={{ ...INP, minHeight: 58, resize: "vertical" }} value={falas[i] ?? ""} maxLength={600}
            onChange={(e) => setFalas((l) => l.map((f, j) => (j === i ? e.target.value : f)))} />
        </label>
      ))}
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", justifyContent: "flex-end", alignItems: "center", paddingTop: 10, borderTop: "1px solid var(--line)" }}>
        <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap", marginRight: "auto" }}>
          {/* O estilo é definido só na página do piloto (padrão da semana); aqui ele é mostrado. */}
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Estilo do vídeo: <strong style={{ color: "var(--txt, inherit)" }}>{x.estilo.nome}</strong> · definido no <a className="linkbtn" href="/piloto">piloto automático</a></span>
        </div>
        <button className="btn ok auto" disabled={travado || vazia} onClick={() => onAprovar((x.roteiro ?? []).map((b, i) => ({ caption: b.caption, script: falas[i].trim() })))}>Aprovar e produzir o vídeo</button>
        <button className="btn no auto" disabled={travado} onClick={onRecusar}>Recusar</button>
      </div>
    </article>
  );
}

function VideoParaAprovar({ x, travado, onAprovar, onRecusar }: { x: Rodada; travado: boolean; onAprovar: (pacotes: EdicaoDoPacote, versao: string) => void; onRecusar: () => void }) {
  // C4 (revisão 9): a edição fica presa à versão que a pessoa abriu (`visto`). A fila renova a cada
  // 30 s e `x` pode ser outra versão (filme, destinos ou texto trocados em outra aba/rotina): o texto
  // digitado é mantido, as diferenças aparecem e a aprovação espera o "revisei". A aprovação manda a
  // versão de `visto`, nunca a mais nova com o texto antigo; o servidor recusa se ela já não vale.
  const [visto, setVisto] = useState<Rodada>(x);
  const [edicao, setEdicao] = useState<EdicaoDoPacote>(() => edicaoInicial(x));
  const mudou = (x.versao_pacote ?? null) !== (visto.versao_pacote ?? null);
  const diferencas = mudou ? diferencasDoPacote(visto, x, edicao) : [];
  const muda = (formato: string, campo: "titulo_escolhido" | "descricao", valor: string) =>
    setEdicao((e) => ({ ...e, [formato]: { ...e[formato], [campo]: valor } }));
  const semTitulo = x.pecas.some((p) => (edicao[p.formato]?.titulo_escolhido ?? "").trim() === "");
  function revisei() {
    setEdicao((e) => edicaoAposRevisar(visto, x, e));
    setVisto(x);
  }

  return (
    <article className="pc-bloco">
      <div style={{ display: "flex", gap: 8, alignItems: "baseline", flexWrap: "wrap" }}>
        <span className="badge" style={{ color: "#fbbf24" }}>2º sim · vídeo pronto</span>
        <strong style={{ fontSize: ".95rem" }}>{x.tema}</strong>
      </div>
      {mudou && (
        <div role="alert" className="txt" style={{ padding: "10px 12px", borderRadius: 10, border: "1px solid #fbbf24", fontSize: ".84rem", display: "flex", flexDirection: "column", gap: 6 }}>
          <strong>O material mudou desde que você abriu esta peça.</strong>
          <ul style={{ margin: 0, paddingLeft: 18 }}>
            {(diferencas.length ? diferencas : ["O pacote foi regravado."]).map((d) => <li key={d}>{d}</li>)}
          </ul>
          <span>O que você digitou foi mantido. Confira o material abaixo e confirme para poder aprovar.</span>
          <div><button type="button" className="btn edit xs" onClick={revisei}>Revisei, usar o material novo</button></div>
        </div>
      )}
      <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(min(280px, 100%), 1fr))", gap: 14 }}>
        {x.pecas.map((p) => (
          <div key={p.formato} style={{ display: "flex", flexDirection: "column", gap: 8, minWidth: 0 }}>
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem" }}>{NOME_DO_FORMATO[p.formato] ?? p.formato}</span>
            {p.filme_sumiu
              ? <p className="txt" role="alert" style={{ margin: 0, padding: "10px 12px", borderRadius: 10, border: "1px solid var(--red)", fontSize: ".84rem" }}>Este filme foi apagado da Galeria. <a className="linkbtn" href="/galeria?lixeira=1">Restaure na lixeira</a> para poder aprovar, ou recuse a peça.</p>
              : p.filme_url && <video src={p.filme_url} controls preload="metadata" style={{ width: "100%", maxHeight: 420, borderRadius: 10, background: "#000" }} />}
            <input style={INP} aria-label={`Título ${p.formato}`} value={edicao[p.formato]?.titulo_escolhido ?? ""} maxLength={200} placeholder="Título"
              onChange={(e) => muda(p.formato, "titulo_escolhido", e.target.value)} />
            {(p.pacote?.titulos?.length ?? 0) > 1 && (
              <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
                {p.pacote!.titulos!.slice(0, 5).map((t) => (
                  <button key={t} type="button" className="btn edit xs" title="Usar este título" onClick={() => muda(p.formato, "titulo_escolhido", t)}>{t}</button>
                ))}
              </div>
            )}
            <textarea style={{ ...INP, minHeight: 90, resize: "vertical" }} aria-label={`Descrição ${p.formato}`} value={edicao[p.formato]?.descricao ?? ""}
              onChange={(e) => muda(p.formato, "descricao", e.target.value)} />
            {(p.pacote?.hashtags?.length ?? 0) > 0 && <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem" }}>{p.pacote!.hashtags!.join(" ")}</span>}
          </div>
        ))}
      </div>
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", justifyContent: "flex-end", paddingTop: 10, borderTop: "1px solid var(--line)" }}>
        <button className="btn ok auto" disabled={travado || semTitulo || mudou || !visto.versao_pacote} title={mudou ? "Revise o que mudou antes de aprovar" : undefined} onClick={() => { if (visto.versao_pacote) onAprovar(edicao, visto.versao_pacote); }}>Aprovar e agendar</button>
        <button className="btn no auto" disabled={travado} onClick={onRecusar}>Recusar</button>
      </div>
    </article>
  );
}

function QuadrosParaAprovar({ x, travado, onAprovar, onRecusar, onRecarregar }: { x: Rodada; travado: boolean; onAprovar: () => void; onRecusar: () => void; onRecarregar: () => Promise<void> }) {
  const toast = useToast();
  const [refazendo, setRefazendo] = useState<string | null>(null);
  const gerando = x.pecas.some((p) => (p.quadros ?? []).some((q) => q.pendente));

  // Enquanto algum quadro é refeito, a fila pergunta de novo a cada 8 s.
  useEffect(() => {
    if (!gerando) return;
    const t = setInterval(() => { void onRecarregar(); }, 8000);
    return () => clearInterval(t);
  }, [gerando, onRecarregar]);

  async function refazer(draftId: number, q: QuadroDaCena) {
    const chave = `${draftId}:${q.index}`;
    setRefazendo(chave);
    try {
      // Mesma rota do botão "Refazer quadro" do estúdio (custa uma imagem).
      const r = await sfetch("/api/studio/cena-quadro", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftId, index: q.index }) });
      const d = await r.json().catch(() => null);
      if (!r.ok || d?.ok === false) throw new Error(d?.error || d?.message || "o servidor recusou");
      toast.ok(`Refazendo o quadro da cena ${q.index + 1}. Ele aparece aqui em instantes.`);
      await onRecarregar();
    } catch (e) {
      toast.err(`Não foi possível refazer: ${(e as Error).message}`);
    }
    setRefazendo(null);
  }

  return (
    <article className="pc-bloco">
      <div style={{ display: "flex", gap: 8, alignItems: "baseline", flexWrap: "wrap" }}>
        <span className="badge" style={{ color: "#fbbf24" }}>Quadros das cenas</span>
        <strong style={{ fontSize: ".95rem" }}>{x.tema}</strong>
      </div>
      <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>
        Esta é a imagem parada de cada cena. O vídeo de cada cena parte dela. Refaça a que não gostou antes de aprovar: refazer uma imagem custa bem menos que refazer um vídeo.
      </span>
      {x.erro && <span className="txt" role="alert" style={{ color: "#fbbf24", fontSize: ".82rem" }}>{x.erro}</span>}
      {x.pecas.filter((p) => (p.quadros ?? []).length > 0).map((p) => (
        <div key={p.formato} style={{ display: "flex", flexDirection: "column", gap: 8 }}>
          {x.pecas.length > 1 && <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem" }}>{NOME_DO_FORMATO[p.formato] ?? p.formato}</span>}
          <div style={{ display: "grid", gridTemplateColumns: `repeat(auto-fill, minmax(${(p.formato === "16:9" ? 220 : 140) * ((p.quadros ?? []).some((q) => q.frame_fim_url) ? 2 : 1)}px, 1fr))`, gap: 10 }}>
            {(p.quadros ?? []).map((q) => (
              <figure key={q.index} style={{ margin: 0, display: "flex", flexDirection: "column", gap: 6, minWidth: 0 }}>
                {/* Cena com quadro final: os dois lado a lado, porque o clipe vai de um ao outro. */}
                <div style={{ display: "grid", gridTemplateColumns: q.frame_fim_url ? "1fr 1fr" : "1fr", gap: 4 }}>
                  {[{ url: q.frame_url, rotulo: "Início" }, ...(q.frame_fim_url ? [{ url: q.frame_fim_url, rotulo: "Fim" }] : [])].map((f) => (
                    <div key={f.rotulo} style={{ position: "relative", aspectRatio: p.formato === "16:9" ? "16 / 9" : "9 / 16", borderRadius: 10, overflow: "hidden", background: "var(--bg2)", border: "1px solid var(--line)" }}>
                      {f.url && /^https:\/\//.test(f.url) && (
                        <img src={f.url} alt={`Quadro ${f.rotulo.toLowerCase()} da cena ${q.index + 1}`} style={{ width: "100%", height: "100%", objectFit: "cover", opacity: q.pendente ? 0.35 : 1 }} />
                      )}
                      {q.frame_fim_url && <span className="badge" style={{ position: "absolute", top: 4, left: 4, fontSize: ".66rem" }}>{f.rotulo}</span>}
                      {q.pendente && <span className="txt" role="status" style={{ position: "absolute", inset: 0, display: "grid", placeItems: "center", fontSize: ".8rem" }}>Refazendo…</span>}
                    </div>
                  ))}
                </div>
                <figcaption className="txt" style={{ fontSize: ".74rem", color: "var(--muted)" }}>Cena {q.index + 1}{q.fala ? `: ${q.fala}` : ""}</figcaption>
                <button type="button" className="btn edit xs" disabled={travado || q.pendente || refazendo !== null} onClick={() => refazer(p.draft_id, q)}>
                  {refazendo === `${p.draft_id}:${q.index}` ? "Pedindo…" : "Refazer"}
                </button>
              </figure>
            ))}
          </div>
        </div>
      ))}
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", justifyContent: "flex-end", alignItems: "center", paddingTop: 10, borderTop: "1px solid var(--line)" }}>
        {gerando && <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", marginRight: "auto" }}>Espere os quadros refeitos ficarem prontos para aprovar.</span>}
        <button className="btn ok auto" disabled={travado || gerando} onClick={onAprovar}>Aprovar e gerar os vídeos</button>
        <button className="btn no auto" disabled={travado} onClick={onRecusar}>Recusar</button>
      </div>
    </article>
  );
}
