"use client";

// 🤖 PILOTO AUTOMÁTICO — o canal anda sozinho do tema à publicação e para duas vezes para o dono
// dizer sim: no roteiro e no vídeo pronto (três, com "Conferir os quadros das cenas" ligado). Esta tela configura (3 passos) e acompanha; os dois
// "sim" ficam na aba Aprovar desta página. Só operador.

import { GravadorDeVoz, type ProvedorDeVoz } from "@/components/GravadorDeVoz";
import { IA_DA_MONTAGEM, TRILHA_EM_BRANCO, TrilhaDoDia } from "./TrilhaDoDia";
import { catalogo as catalogoDeModelos, type ModeloInfo } from "@/components/Modelo";
import { EstiloLegenda, LEGENDA_DEFAULT, type EstiloLegendaState } from "@/components/EstiloLegenda";
import { NarradorSeletor } from "@/components/NarradorSeletor";
import { EstiloDoPiloto } from "./EstiloDoPiloto";
import type React from "react";
import { useCallback, useEffect, useRef, useState } from "react";
import { ArrowRight, Ban, Bot, Captions, CheckCircle2, Clapperboard, Clock, Images, Info, Mic, MonitorPlay, Music, Palette, Power, Search, Send, SlidersHorizontal, Smartphone, Target, Trash2, Users } from "lucide-react";
import { TAMANHOS_DO_FILME, fraseDoFilme } from "@/lib/tamanhoDoFilme";
import { confirmar, confirmarComCaixa } from "@/components/ui/Dialogo";
import { Campo, Etapa, ICONE_CARD, SEL_SM, INP, RODAPE, SEL } from "@/components/ui/Etapas";
import { SkeletonCards } from "@/components/ui/Spinner";
import { useToast } from "@/components/ui/Toast";
import { sfetch } from "@/lib/api";
import { emSeguida, useParametroDaUrl } from "@/lib/navegador";
import { AbasCriar } from "@/components/AbasCriar";
import { FilaDoPiloto } from "./FilaDoPiloto";
import { VariacoesDaSemana } from "./VariacoesDaSemana";
import { comVariacaoNova, nomeDaVariacao, rodizioDaTela, semVariacao } from "./variacoes";
import { confirmarCancelarAgendados, type Agendado } from "./agendados";
import { AprendizadosDoPiloto } from "./AprendizadosDoPiloto";
import { HistoricoDaPeca } from "./HistoricoDaPeca";
import { RecuperarDestinos, type PedidoDeConfirmacao } from "./RecuperarDestinos";
import { AplicarNasAprovadas, type Afetada, type CorpoDaAplicacao } from "./AplicarNasAprovadas";
import { netName } from "@/components/NetworkPreview";
import { buscarEstilos, dataHora, DIA_PADRAO, DIAS_DA_SEMANA, NOME_DO_FORMATO, nomeDoEstilo, type DiaDoPadrao, type GrupoDeEstilo, type Perfil, type Piloto, type Rodada, type Semana, type TrilhaDoDiaCfg, desfechoDaRodada, destinoDaPeca, destinoDoDia, mensagemDeLimpeza, placeholderDoDia, semanaSemHerdado, rotuloDaCaixaEmAndamento, vaiAoAr } from "./tipos";

type Resposta = { ok: boolean; ligado_no_servidor: boolean; pilotos: Piloto[]; perfis: Perfil[] };

const COR_DO_ESTADO: Record<string, string> = {
  aguardando_roteiro: "#fbbf24", fontes: "#60a5fa", aguardando_pacote: "#fbbf24", aguardando_quadros: "#fbbf24", falhou: "#f87171", recusada: "#9ca3af",
  publicada: "#34d399", agendada: "#60a5fa",
};

export function PilotoAutomatico() {
  const toast = useToast();
  const [dados, setDados] = useState<Resposta | null>(null);
  const [negado, setNegado] = useState(false);
  const [erro, setErro] = useState<string | null>(null);
  const [salvando, setSalvando] = useState(false);
  // Sobe a cada carga ou salvamento: marca o formulário daquele momento como o que está gravado.
  const [rebasear, setRebasear] = useState(0);

  // Formulário (um piloto por marca nesta fase: edita o primeiro, se existir).
  const [nome, setNome] = useState("");
  const [assunto, setAssunto] = useState("");
  const [formatos, setFormatos] = useState<string[]>(["9:16", "16:9"]);
  const [perfis, setPerfis] = useState<number[]>([]);
  const [teto, setTeto] = useState(0);
  const [publico, setPublico] = useState("");
  const [tom, setTom] = useState("");
  const [evitar, setEvitar] = useState("");
  const [pesquisar, setPesquisar] = useState(true);
  const [conferirQuadros, setConferirQuadros] = useState(false);
  // Tamanho do filme final (s; 0 = o número de cenas que já estava). A duração de cada cena não tem
  // campo aqui: volta como veio para o salvar não apagá-la.
  const [filme, setFilme] = useState(0);
  const [duracaoCena, setDuracaoCena] = useState("6");
  const [estiloDoCanal, setEstiloDoCanal] = useState(false);
  const [catalogo, setCatalogo] = useState<GrupoDeEstilo[]>([]);
  const [historicoDe, setHistoricoDe] = useState<Rodada | null>(null);
  const [voz, setVoz] = useState("");
  const [tamanho, setTamanho] = useState("pequena");
  // Variações da semana (1 a 4): cada uma é um padrão de dias. O piloto novo nasce sem NENHUM dia marcado.
  const [semanas, setSemanas] = useState<Semana[]>([{}]);
  const [abaSemana, setAbaSemana] = useState(0);
  const indiceDaAba = Math.min(abaSemana, semanas.length - 1);
  const semana = semanas[indiceDaAba] ?? {};
  const setSemana = (fn: (sm: Semana) => Semana) => setSemanas((ls) => ls.map((s, i) => (i === indiceDaAba ? fn(s) : s)));
  const diasAtivos = Object.keys(semana).length;
  const [ajustando, setAjustando] = useState(0); // dia com o painel de ajustes aberto (0 = nenhum)
  const mudarDia = (dia: number, patch: Partial<DiaDoPadrao>) => setSemana((sm) => (sm[dia] ? { ...sm, [dia]: { ...sm[dia], ...patch } } : sm));
  const [agora, setAgora] = useState(() => new Date()); // renovado a cada leitura do servidor (a semana vira na segunda)
  const irParaSemana = (i: number) => { setAbaSemana(i); setAjustando(0); };
  const formCarregado = useRef(false);

  const carregar = useCallback(async () => {
    try {
      const r = await sfetch("/api/piloto");
      if (r.status === 403) { setNegado(true); return; }
      if (!r.ok) throw new Error(`o servidor respondeu ${r.status}`);
      const d = (await r.json()) as Resposta;
      setDados(d);
      setErro(null);
      setAgora(new Date());
      // Preenche o formulário uma vez, com o piloto salvo (ou com o perfil padrão da marca).
      if (!formCarregado.current) {
        formCarregado.current = true;
        const p = d.pilotos[0];
        if (p) {
          setNome(p.nome); setAssunto(p.assunto);
          setFormatos(p.formatos); setPerfis(p.profile_ids.map(Number)); setTeto(p.teto_semanal);
          setPublico(p.config?.publico ?? ""); setTom(p.config?.tom ?? ""); setEvitar((p.config?.evitar ?? []).join(", ")); setPesquisar(p.config?.pesquisar ?? true); setConferirQuadros(p.config?.conferir_quadros ?? false); setFilme(p.config?.filme ?? 0); setDuracaoCena(p.config?.duracao ?? "6"); setEstiloDoCanal(p.config?.estilo_do_canal ?? false); setVoz(p.config?.voz ?? ""); setTamanho(p.config?.legenda_tamanho ?? "pequena"); const salvas = (p.config?.semanas?.length ? p.config.semanas : p.config?.semana ? [p.config.semana] : []).filter((x) => x && Object.keys(x).length);
          if (salvas.length) {
            // Dia sem trilha própria herda a geral do piloto (configuração de antes dos ajustes por dia).
            const geral: TrilhaDoDiaCfg = { fonte: p.config.musica_fonte === "faixa" ? "faixa" : "ia", modelo: p.config.musica_modelo || IA_DA_MONTAGEM, estilo: p.config.musica_estilo ?? "", url: p.config.musica_url ?? "", volume: p.config.musica_volume ?? 50 };
            setSemanas(salvas.map((sv) => {
              const carregada = Object.fromEntries(Object.entries(sv).map(([dia, d]) => {
                const t = d.trilha && "fonte" in d.trilha ? { ...d.trilha, modelo: d.trilha.modelo || IA_DA_MONTAGEM } : geral;
                return [dia, { ...d, trilha: t }];
              })) as Semana;
              // Dia com o mesmo valor do geral volta em branco: herda, não copia.
              return semanaSemHerdado(carregada, { assunto: p.assunto ?? "", publico: p.config?.publico ?? "", tom: p.config?.tom ?? "" }, p.profile_ids.map(Number));
            }));
          }
        } else {
          setPerfis(d.perfis.filter((x) => x.is_default).map((x) => x.id));
        }
        setRebasear((n) => n + 1);
      }
    } catch (e) {
      setErro((e as Error).message);
    }
  }, []);

  useEffect(() => {
    void buscarEstilos(sfetch).then(setCatalogo);
  }, []);

  useEffect(() => {
    void emSeguida(carregar);
    const t = setInterval(carregar, 30000);
    return () => clearInterval(t);
  }, [carregar]);

  const piloto = dados?.pilotos[0] ?? null;

  // Abas da página: visão geral (painel, configuração, peças) e o que espera o sim do dono.
  // ?aba=aprovar (link do e-mail) abre direto no que espera o sim; o clique desta visita manda.
  const [abaClicada, setAba] = useState<"geral" | "aprovar" | null>(null);
  const abaDaUrl = useParametroDaUrl("aba");
  const aba = abaClicada ?? (abaDaUrl === "aprovar" ? "aprovar" : "geral");
  const trocarAba = (m: "geral" | "aprovar") => {
    setAba(m);
    const u = new URL(window.location.href);
    if (m === "aprovar") u.searchParams.set("aba", "aprovar"); else u.searchParams.delete("aba");
    window.history.replaceState(null, "", u);
    window.scrollTo?.({ top: 0 });
  };

  function alterna<T>(lista: T[], item: T): T[] {
    return lista.includes(item) ? lista.filter((x) => x !== item) : [...lista, item];
  }

  // Alterações não salvas: o piloto só usa o que está gravado, então a tela avisa enquanto o
  // formulário difere do que foi carregado ou salvo por último (em 2026-12-12 um estilo escolhido
  // aqui e não salvo fez as peças nascerem no estilo antigo).
  const assinatura = JSON.stringify([nome, assunto, formatos, perfis, teto, publico, tom, evitar, pesquisar, conferirQuadros, estiloDoCanal, voz, tamanho, semanas]);
  const [base, setBase] = useState<string | null>(null);
  // Quando `rebasear` muda, o formulário atual vira a nova base (comparado na renderização, sem efeito).
  const [rebaseVisto, setRebaseVisto] = useState(0);
  if (rebasear !== rebaseVisto) {
    setRebaseVisto(rebasear);
    if (rebasear > 0) setBase(assinatura);
  }
  const naoSalvo = base !== null && base !== assinatura;
  // Ligar o automático exige o estilo de cada dia escolhido E salvo (o servidor também recusa).
  const faltando = piloto?.estilos_faltando ?? [];
  const travaDoLigar = naoSalvo
    ? "Salve as alterações antes de ligar o piloto."
    : faltando.length === 0 ? null
    : faltando[0] === "padrão da semana" ? "Escolha e salve o estilo de cada dia antes de ligar o piloto."
    : `Escolha e salve o estilo de ${faltando.map((f) => f.charAt(0).toLowerCase() + f.slice(1)).join(", ")} antes de ligar o piloto.`;
  useEffect(() => {
    if (!naoSalvo) return;
    const avisar = (e: BeforeUnloadEvent) => { e.preventDefault(); };
    window.addEventListener("beforeunload", avisar);
    return () => window.removeEventListener("beforeunload", avisar);
  }, [naoSalvo]);

  const rodizio = rodizioDaTela(piloto?.config?.semanas_inicio, piloto?.config?.semanas?.length ?? 0, semanas.length, agora);
  async function removerVariacao() {
    if (semanas.length <= 1) return;
    const nomeAba = nomeDaVariacao(indiceDaAba);
    const ok = await confirmar(`Remover a ${nomeAba}?\n\nOs dias e ajustes dela saem do formulário (só vale depois de salvar). As semanas seguintes mudam de letra e o rodízio recomeça na Semana A. Peças já aprovadas não mudam.`, { confirmar: "Remover", perigo: true });
    if (!ok) return;
    setSemanas((ls) => semVariacao(ls, indiceDaAba));
    setAbaSemana(Math.max(0, indiceDaAba - 1));
    setAjustando(0);
  }

  async function salvar() {
    // Assunto geral em branco = automático: o piloto escolhe a partir do que a marca já tem.
    if (assunto.trim() !== "" && assunto.trim().length < 3) { toast.err("O assunto precisa ter ao menos 3 letras (ou deixe em branco para o automático)."); return; }
    if (formatos.length === 0) { toast.err("Escolha ao menos um formato."); return; }
    if (perfis.length === 0) { toast.err("Escolha ao menos um perfil de publicação."); return; }
    const varias = semanas.length > 1;
    const nomeDoDia = (dia: number, i: number) => `${DIAS_DA_SEMANA.find(([n]) => n === dia)?.[1].toLowerCase() ?? ""}${varias ? ` (${nomeDaVariacao(i)})` : ""}`;
    for (const [i, sv] of semanas.entries()) {
      const dias = Object.entries(sv).map(([dia, d]) => [Number(dia), d] as const);
      const falha = (msg: string, dia = 0) => { toast.err(msg); setAbaSemana(i); setAjustando(dia); };
      if (dias.length === 0) { falha(varias ? `Marque ao menos um dia na ${nomeDaVariacao(i)}.` : "Marque ao menos um dia."); return; }
      const semEstilo = dias.find(([, d]) => !d.estilo);
      if (semEstilo) { falha(`Escolha o estilo de ${nomeDoDia(semEstilo[0], i)}.`); return; }
      const semIdioma = dias.find(([, d]) => !d.idioma);
      if (semIdioma) { falha(`Escolha o idioma de ${nomeDoDia(semIdioma[0], i)}.`); return; }
      for (const [dia, d] of dias) {
        if (!d.musica) continue;
        const t = d.trilha ?? TRILHA_EM_BRANCO;
        if (!t.fonte) { falha(`Escolha de onde vem a trilha de ${nomeDoDia(dia, i)} (em Ajustes).`, dia); return; }
        if (t.fonte === "ia" && !t.modelo) { falha(`Escolha a IA da trilha de ${nomeDoDia(dia, i)} (em Ajustes).`, dia); return; }
        if (t.fonte === "faixa" && !t.url) { falha(`Escolha a faixa da trilha de ${nomeDoDia(dia, i)} (em Ajustes).`, dia); return; }
      }
    }
    // O servidor guarda a IA embutida como modelo vazio; dia sem trilha ligada não manda a sua.
    const semanasParaSalvar = semanas.map((sv) => Object.fromEntries(Object.entries(sv).map(([dia, d]) => {
      const t = d.trilha;
      return [dia, { ...d, perfis: (d.perfis ?? []).filter((i) => perfis.includes(i)), trilha: d.musica && t?.fonte ? { ...t, modelo: t.modelo === IA_DA_MONTAGEM ? "" : t.modelo, estilo: t.estilo.trim() } : undefined }];
    })));
    const maiorSemana = Math.max(...semanas.map((sv) => Object.keys(sv).length));
    setSalvando(true);
    try {
      const r = await sfetch("/api/piloto", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ id: piloto?.id, nome: nome.trim(), assunto: assunto.trim(), videos_por_semana: Math.max(1, maiorSemana), formatos, profile_ids: perfis, teto_semanal: teto,
          config: { publico: publico.trim(), tom: tom.trim(), pesquisar, conferir_quadros: conferirQuadros, filme, duracao: duracaoCena, ...(filme ? {} : { cenas: piloto?.config?.cenas }), estilo_do_canal: estiloDoCanal, voz, legenda_tamanho: tamanho,  semanas: semanasParaSalvar, estilos: [...new Set(semanas.flatMap((sv) => Object.values(sv).map((d) => d.estilo)))], evitar: evitar.split(/[,;\n]/).map((x) => x.trim()).filter(Boolean).slice(0, 20) } }),
      });
      const d = await r.json().catch(() => null);
      if (!r.ok || !d?.ok) throw new Error(d?.error || d?.message || "não foi possível salvar");
      toast.ok("Configuração salva.");
      setAfetadas(Array.isArray(d.afetadas) ? d.afetadas : []);
      setVersaoAfetadas(String(d.versao ?? ""));
      setRebasear((n) => n + 1);
      await carregar();
    } catch (e) {
      toast.err((e as Error).message);
    }
    setSalvando(false);
  }

  async function ligar(ligado: boolean) {
    if (!piloto) return;
    if (ligado) {
      const ok = await confirmar(
        `Ligar o piloto${piloto.nome ? ` "${piloto.nome}"` : ""}${piloto.assunto ? ` (assunto: ${piloto.assunto})` : " (assunto automático)"}?\n\nEle escolhe temas e escreve roteiros sozinho. Só produz o vídeo depois do seu sim no roteiro, e só agenda depois do seu sim no vídeo pronto.`,
        { confirmar: "Ligar o piloto" },
      );
      if (!ok) return;
    }
    const r = await sfetch(`/api/piloto/${piloto.id}/ligar`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ ligado }) });
    if (r.ok) { toast.ok(ligado ? "Piloto ligado." : "Piloto desligado."); await carregar(); return; }
    const d = await r.json().catch(() => null);
    toast.err(d?.error || "Não foi possível mudar o piloto. Tente de novo.");
  }

  async function cancelarPeca(x: Rodada) {
    const produzindo = x.estado === "producao";
    const ok = await confirmar(
      `Cancelar a peça "${x.tema || "sem tema ainda"}"?\n\n${produzindo ? "A geração em curso é interrompida e o que já foi gerado fica na Galeria. " : ""}O tema não volta a ser escolhido, e o piloto abre outra peça no lugar.`,
      { perigo: true, confirmar: "Cancelar a peça", cancelar: "Voltar" },
    );
    if (!ok) return;
    const chamar = (cancelarAgendamentos: boolean) => sfetch(`/api/piloto/rodadas/${x.id}/cancelar`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ cancelar_agendamentos: cancelarAgendamentos }) });
    let r = await chamar(false);
    let d = (await r.json().catch(() => null)) as { error?: string; precisa_confirmar?: boolean; agendados?: Agendado[] } | null;
    // Ainda há horário marcado na Agenda: nada some em silêncio, a pessoa decide.
    if (r.status === 409 && d?.precisa_confirmar) {
      if (!(await confirmarCancelarAgendados(x.tema, d.agendados ?? []))) return;
      r = await chamar(true);
      d = (await r.json().catch(() => null)) as typeof d;
    }
    if (r.ok) { toast.ok("Peça cancelada."); await carregar(); }
    else toast.err(d?.error || "Não foi possível cancelar esta peça.");
  }

  // Limpar peças: arquiva as encerradas (não apaga) e, se o dono marcar, cancela as em andamento.
  async function limparPecas() {
    if (!piloto) return;
    const para = piloto.para_limpar ?? { encerradas: 0, em_andamento: 0 };
    const emAndamento = para.em_andamento;
    const msg = mensagemDeLimpeza(para);
    let incluir = false;
    if (emAndamento > 0) {
      const r = await confirmarComCaixa(msg, rotuloDaCaixaEmAndamento(emAndamento), { perigo: true, confirmar: "Limpar peças", cancelar: "Voltar" });
      if (!r.ok) return;
      incluir = r.marcada;
    } else if (!(await confirmar(msg, { perigo: true, confirmar: "Limpar peças", cancelar: "Voltar" }))) return;
    const limpar = async (cancelarAgendamentos: boolean) => {
      const r = await sfetch(`/api/piloto/${piloto.id}/limpar`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ incluir_em_andamento: incluir, cancelar_agendamentos: cancelarAgendamentos }) });
      return { r, d: (await r.json().catch(() => null)) as { ok?: boolean; arquivadas?: number; canceladas?: number; error?: string; com_agendamento?: { id: number; tema: string; agendados: Agendado[] }[] } | null };
    };
    let { r, d } = await limpar(false);
    // Peça com horário marcado ficou de fora: mostra quais formatos e só cancela com confirmação.
    const presas = d?.com_agendamento ?? [];
    if (r.ok && d?.ok && presas.length > 0) {
      toast.ok(`${d.arquivadas ?? 0} ${d.arquivadas === 1 ? "peça arquivada" : "peças arquivadas"}. ${presas.length === 1 ? "1 peça tem" : `${presas.length} peças têm`} publicação marcada e não foi mexida.`);
      if (await confirmarCancelarAgendados(presas.length === 1 ? presas[0].tema : `${presas.length} peças`, presas.flatMap((p) => p.agendados))) {
        ({ r, d } = await limpar(true));
      }
    }
    if (r.ok && d?.ok) {
      toast.ok(`${d.arquivadas ?? 0} ${d.arquivadas === 1 ? "peça arquivada" : "peças arquivadas"}${d.canceladas ? ` (${d.canceladas} cancelada${d.canceladas === 1 ? "" : "s"} no caminho)` : ""}.`);
      await carregar();
    } else toast.err(d?.error || "Não foi possível limpar as peças.");
  }

  // Seção 7, item 3: envia de novo só as redes que não foram ao ar neste formato. Quando o destino
  // original não existe mais, a API pede a decisão (422 precisa_confirmar): abre o diálogo por destino.
  // Cancelar o diálogo não chama a API; confirmar manda UMA tentativa com os pares escolhidos (`trocar`).
  const [confirmacao, setConfirmacao] = useState<{ rodada: Rodada; formato: string; pedido: PedidoDeConfirmacao } | null>(null);
  const [enviandoTroca, setEnviandoTroca] = useState(false);

  async function republicar(x: Rodada, formato: string, trocar?: Record<string, number>) {
    const r = await sfetch(`/api/piloto/rodadas/${x.id}/republicar`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(trocar ? { formato, trocar } : { formato }) });
    const d = await r.json().catch(() => ({}));
    if (r.ok && d.ok) { setConfirmacao(null); toast.ok(`Enviando de novo em ${(d.redes ?? []).map(netName).join(", ")}. A peça volta para a Agenda até o resultado.`); await carregar(); return; }
    if (r.status === 422 && d.precisa_confirmar && Array.isArray(d.destinos_confirmar) && d.destinos_confirmar.length > 0) {
      setConfirmacao({ rodada: x, formato, pedido: { error: d.error, perfis: d.perfis ?? [], destinos_confirmar: d.destinos_confirmar, destinos: Array.isArray(d.destinos) ? d.destinos : undefined } });
      return;
    }
    setConfirmacao(null);
    toast.err(d.error || "Não foi possível enviar de novo.");
  }

  // Peças aprovadas mantêm os destinos aprovados quando a configuração muda (revisão 8 B2). Aplicar a
  // configuração nova é decisão explícita, num diálogo com antes e depois por peça (revisão 9 C2 e C3).
  const [afetadas, setAfetadas] = useState<Afetada[]>([]);
  const [versaoAfetadas, setVersaoAfetadas] = useState("");
  const [aplicando, setAplicando] = useState(false);
  const [enviandoAplicar, setEnviandoAplicar] = useState(false);
  const [avisoAplicar, setAvisoAplicar] = useState<string | null>(null);
  // Abre o diálogo com a lista de agora (outra aba pode ter mudado a semana depois do salvamento).
  async function abrirAplicar() {
    if (!piloto) return;
    setAvisoAplicar(null);
    setAplicando(true);
    const r = await sfetch(`/api/piloto/${piloto.id}/aplicar-em-aprovadas`, { method: "POST", headers: { "Content-Type": "application/json" }, body: "{}" });
    const d = await r.json().catch(() => null);
    if (Array.isArray(d?.afetadas)) { setAfetadas(d.afetadas); setVersaoAfetadas(String(d.versao ?? "")); }
  }
  async function aplicarNasAprovadas(corpo: CorpoDaAplicacao) {
    if (!piloto) return;
    setEnviandoAplicar(true);
    try {
      const r = await sfetch(`/api/piloto/${piloto.id}/aplicar-em-aprovadas`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(corpo) });
      const d = await r.json().catch(() => null);
      if (r.ok && d?.ok) {
        toast.ok(`${d.aplicadas} ${d.aplicadas === 1 ? "peça atualizada" : "peças atualizadas"}.`);
        // O servidor devolve o que sobrou: continua à vista (nada de limpar a lista).
        const restantes: Afetada[] = Array.isArray(d.afetadas) ? d.afetadas : [];
        setAfetadas(restantes); setVersaoAfetadas(String(d.versao ?? "")); setAvisoAplicar(null);
        if (restantes.length === 0) setAplicando(false);
        await carregar();
        return;
      }
      // Lista desatualizada (409, ou 422 com a lista): mostra a lista nova e pede a revisão, sem perder as escolhas.
      if (Array.isArray(d?.afetadas)) {
        setAfetadas(d.afetadas); setVersaoAfetadas(String(d.versao ?? ""));
        setAvisoAplicar(d.error || "A lista mudou. Revise e confirme de novo.");
        return;
      }
      toast.err(d?.error || "Não foi possível aplicar a nova configuração.");
    } finally {
      setEnviandoAplicar(false);
    }
  }

  async function tentarDeNovo(x: Rodada) {
    const r = await sfetch(`/api/piloto/rodadas/${x.id}/tentar-de-novo`, { method: "POST" });
    if (r.ok) { toast.ok("A peça volta a andar no próximo ciclo (até 5 minutos)."); await carregar(); } else toast.err("Não foi possível retomar esta peça.");
  }

  if (negado) {
    return (
      <>
        <h1 className="h1">Piloto automático</h1>
        <p className="txt" style={{ color: "var(--muted)" }}>O piloto automático ainda não está liberado para esta conta.</p>
      </>
    );
  }

  const NOTA: React.CSSProperties = { background: "var(--panel2)", border: "1px solid var(--line2)", borderRadius: 12, padding: "12px 14px", fontSize: ".86rem", display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap" };
  const semanaPct = piloto && piloto.teto_semanal > 0 ? Math.min(100, Math.round((piloto.gasto_semana / piloto.teto_semanal) * 100)) : 0;

  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 16 }}>
      {/* Cabeçalho da página: título, o que é, e o interruptor do piloto. */}
      <header style={{ display: "flex", gap: 16, alignItems: "flex-start", justifyContent: "space-between", flexWrap: "wrap" }}>
        <div style={{ minWidth: 0, flex: "1 1 420px" }}>
          <h1 className="h1" style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap" }}>
            Piloto automático
            {piloto && (
              <span className="badge" style={{ fontSize: ".72rem", letterSpacing: 0, color: piloto.ativo ? "#34d399" : "var(--muted)", background: piloto.ativo ? "rgba(52,211,153,.14)" : "var(--panel2)" }}>
                {piloto.ativo ? "● Ligado" : "○ Desligado"}
              </span>
            )}
          </h1>
          <p className="txt" style={{ margin: 0, color: "var(--muted)", maxWidth: 720 }}>
            Ele escolhe o tema, escreve o roteiro, produz o vídeo e agenda. Para duas vezes para você dizer sim: no roteiro e no vídeo pronto.
          </p>
        </div>
        {piloto && (
          <div style={{ display: "flex", flexDirection: "column", alignItems: "flex-end", gap: 6, flex: "0 0 auto" }}>
            {piloto.ativo
              ? <button className="btn edit auto" onClick={() => ligar(false)}><Power size={15} /> Desligar</button>
              : <button className="btn ok auto" disabled={!!travaDoLigar} title={travaDoLigar ?? undefined} onClick={() => ligar(true)}><Power size={15} /> Ligar o piloto</button>}
            {!piloto.ativo && travaDoLigar && <span className="txt" role="note" style={{ fontSize: ".8rem", maxWidth: 300, textAlign: "right" }}>{travaDoLigar}</span>}
          </div>
        )}
      </header>

      {erro && <div className="err" style={{ margin: 0 }}>Não consegui carregar o piloto: {erro}.</div>}
      {!dados && !erro && <SkeletonCards n={1} />}

      {dados && !dados.ligado_no_servidor && (
        <div style={NOTA} role="status">
          <Info size={16} style={{ color: "var(--peach)", flex: "0 0 auto" }} />
          <span className="txt" style={{ flex: "1 1 300px" }}>O motor do piloto está desligado nesta instalação. Você pode configurar à vontade; nada é produzido até ele ser ligado no servidor.</span>
        </div>
      )}
      {piloto?.aviso && (
        <div style={{ ...NOTA, borderColor: "#fbbf24" }} role="status">
          <Info size={16} style={{ color: "#fbbf24", flex: "0 0 auto" }} />
          <span className="txt" style={{ flex: "1 1 300px" }}>{piloto.aviso}</span>
        </div>
      )}
      {piloto && piloto.esperando > 0 && (
        <div style={{ ...NOTA, borderColor: "#fbbf24" }}>
          <CheckCircle2 size={16} style={{ color: "#fbbf24", flex: "0 0 auto" }} />
          <span className="txt" style={{ flex: "1 1 300px" }}>
            <strong>{piloto.esperando === 1 ? "1 peça espera" : `${piloto.esperando} peças esperam`} o seu sim.</strong> O piloto fica parado nelas até você decidir.
          </span>
          {aba !== "aprovar" && <button type="button" className="btn ok sm" onClick={() => trocarAba("aprovar")}>Ver o que aprovar <ArrowRight size={14} /></button>}
        </div>
      )}

      {piloto && (
        <AbasCriar abas={[{ id: "geral", rotulo: "Visão geral" }, { id: "aprovar", rotulo: piloto.esperando > 0 ? `Aprovar (${piloto.esperando})` : "Aprovar" }]} aba={aba} onTrocar={trocarAba} />
      )}

      {piloto && aba === "aprovar" ? <FilaDoPiloto naAba onMudou={carregar} /> : (
      <>
      {/* Painel: só quando já existe piloto. */}
      {piloto && (
        <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(min(200px, 100%), 1fr))", gap: 12 }}>
          <Numero rotulo="Esperando o seu sim" valor={String(piloto.esperando)} destaque={piloto.esperando > 0} />
          <Numero rotulo="Estoque agendado" valor={`${String(piloto.estoque_dias).replace(".", ",")} ${piloto.estoque_dias === 1 ? "dia" : "dias"}`}
            nota={piloto.estoque_baixo ? `Baixo: o ideal é ${piloto.estoque_minimo_dias} dias ou mais` : `Mínimo: ${piloto.estoque_minimo_dias} dias`} destaque={piloto.estoque_baixo} />
          <Numero rotulo="Ritmo" valor={`${piloto.videos_por_semana} por semana`} nota={piloto.formatos.map((f) => (f === "9:16" ? "vertical" : "horizontal")).join(" + ")} />
          <Numero rotulo="Gasto desta semana" valor={`${piloto.gasto_semana} créditos`}
            nota={piloto.teto_semanal > 0 ? `${semanaPct}% do teto de ${piloto.teto_semanal} · reservado agora: ${piloto.reservado_agora ?? 0}` : "Sem teto definido"} destaque={piloto.teto_semanal > 0 && semanaPct >= 100} />
        </div>
      )}

      {dados && (
        <div className="card">
          <div className="body" style={{ gap: 20, padding: 20 }}>
            <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
              <span style={{ ...ICONE_CARD, background: "rgba(226,74,49,.16)", color: "var(--peach)" }}><Bot size={18} /></span>
              <strong style={{ fontSize: "1.02rem" }}>{piloto ? "Configuração" : "Criar o piloto"}</strong>
            </div>

            <Etapa n={1} icone={Target} titulo="Assunto" ajuda="Em branco, o piloto escolhe sozinho a partir do que a marca já tem">
              <div style={{ display: "grid", gridTemplateColumns: "minmax(0, 2fr) minmax(0, 1fr)", gap: 12 }} className="piloto-linha">
                <Campo icone={Target} rotulo="Assunto do canal">
                  <input style={INP} value={assunto} maxLength={120} placeholder="Em branco = automático (a partir do que a marca já tem)" onChange={(e) => setAssunto(e.target.value)} />
                </Campo>
                <Campo icone={Bot} rotulo="Nome do piloto">
                  <input style={INP} value={nome} maxLength={80} placeholder="Opcional (ex.: Canal da marca)" onChange={(e) => setNome(e.target.value)} />
                </Campo>
              </div>
            </Etapa>

            <Etapa n={2} icone={Users} titulo="Para quem e como" ajuda="Entra em todo roteiro que o piloto escreve">
              <div style={{ display: "grid", gridTemplateColumns: "minmax(0, 2fr) minmax(0, 1fr)", gap: 12 }} className="piloto-linha">
                <Campo icone={Users} rotulo="Público">
                  <input style={INP} value={publico} maxLength={200} placeholder="ex.: quem usa tecnologia no dia a dia e quer entender sem jargão" onChange={(e) => setPublico(e.target.value)} />
                </Campo>
                <Campo icone={Mic} rotulo="Tom de voz">
                  <input style={INP} value={tom} maxLength={120} placeholder="ex.: direto, curioso, sem gíria" onChange={(e) => setTom(e.target.value)} />
                </Campo>
              </div>
              <Campo icone={Ban} rotulo="Nunca abordar (separe por vírgula)">
                <input style={INP} value={evitar} placeholder="ex.: política, apostas" onChange={(e) => setEvitar(e.target.value)} />
              </Campo>
              <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
                <button type="button" className={pesquisar ? "chip on" : "chip"} aria-pressed={pesquisar} onClick={() => setPesquisar((v) => !v)}>
                  <Search size={14} /> Pesquisar fontes antes do roteiro
                </button>
                <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
                  {pesquisar ? "O roteiro só usa fatos que estão nas fontes. Cada pesquisa gasta créditos de texto." : "Sem pesquisa, o roteiro não cita números, datas nem nomes como fato."}
                </span>
              </div>
            </Etapa>

            <Etapa n={3} icone={Clapperboard} titulo="Formato e ritmo" ajuda="Cada formato é um vídeo próprio do mesmo roteiro">
              <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                <span className="txt" style={ROTULO}>Formatos</span>
                <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                  {Object.entries(NOME_DO_FORMATO).map(([f, rotulo]) => (
                    <button key={f} type="button" className={formatos.includes(f) ? "chip on" : "chip"} aria-pressed={formatos.includes(f)} onClick={() => setFormatos((l) => alterna(l, f))}>
                      {f === "9:16" ? <Smartphone size={14} /> : <MonitorPlay size={14} />} {rotulo}
                    </button>
                  ))}
                </div>
                {formatos.length === 2 && <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>Com os dois formatos, cada tema gera dois vídeos e gasta o dobro.</span>}
              </div>
              <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                <span className="txt" style={ROTULO}>Tamanho do filme</span>
                <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
                  {TAMANHOS_DO_FILME.map((t) => (
                    <button key={t} type="button" className={filme === t ? "chip on" : "chip"} aria-pressed={filme === t} onClick={() => setFilme(filme === t ? 0 : t)}>
                      <Clock size={14} /> {t} s
                    </button>
                  ))}
                </div>
                <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
                  {filme
                    ? `Cada vídeo sai com ${fraseDoFilme(filme, Number(duracaoCena) || 6)}. Mais cenas, mais créditos.`
                    : `Nenhum escolhido: ${piloto?.config?.cenas ?? 6} cenas de ${duracaoCena} s (≈ ${(piloto?.config?.cenas ?? 6) * (Number(duracaoCena) || 6)} s).`}
                </span>
              </div>
              <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                <span className="txt" style={ROTULO}>Antes de gastar com vídeo</span>
                <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
                  <button type="button" className={conferirQuadros ? "chip on" : "chip"} aria-pressed={conferirQuadros} onClick={() => setConferirQuadros((v) => !v)}>
                    <Images size={14} /> Conferir os quadros das cenas
                  </button>
                  <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
                    {conferirQuadros
                      ? "O piloto para uma terceira vez: mostra a imagem parada de cada cena e só gera os vídeos depois do seu sim. Refazer uma imagem custa bem menos que refazer um vídeo."
                      : "Desligado: o piloto gera imagem e vídeo de cada cena direto, e você vê o resultado no vídeo pronto."}
                  </span>
                </div>
                <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
                  <button type="button" className={estiloDoCanal ? "chip on" : "chip"} aria-pressed={estiloDoCanal} disabled={!piloto?.estilo_do_canal?.tem && !estiloDoCanal}
                    title={piloto?.estilo_do_canal?.tem ? "Usar nas cenas o estilo extraído dos seus vídeos de referência" : "Extraia o estilo em Paleta de cores primeiro"}
                    onClick={() => setEstiloDoCanal((v) => !v)}>
                    <Palette size={14} /> Usar o estilo do canal
                  </button>
                  <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
                    {piloto?.estilo_do_canal?.tem
                      ? <>Estilo extraído dos seus vídeos de referência{piloto.estilo_do_canal.resumo ? `: ${piloto.estilo_do_canal.resumo}` : ""}. Vale nos dias fora do Vox, que tem visual próprio. <a className="linkbtn" href="/paleta-de-cores">Trocar</a></>
                      : <>Nenhum estilo extraído no perfil principal. <a className="linkbtn" href="/paleta-de-cores">Extrair de vídeos de referência</a></>}
                  </span>
                </div>
              </div>
              <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
                <span className="txt" style={ROTULO}>Padrão da semana</span>
                <VariacoesDaSemana total={semanas.length} ativa={indiceDaAba} atual={rodizio.atual} proxima={rodizio.proxima}
                  onSelecionar={irParaSemana}
                  onAdicionar={() => { setSemanas((ls) => comVariacaoNova(ls)); irParaSemana(semanas.length); }}
                  onDuplicar={() => { setSemanas((ls) => comVariacaoNova(ls, indiceDaAba)); irParaSemana(semanas.length); }}
                  onRemover={() => void removerVariacao()} />
                <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                  {DIAS_DA_SEMANA.map(([dia, nomeDia]) => {
                    const d = semana[dia];
                    return (
                      <div key={dia} className="piloto-dia" style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
                        <button type="button" className={d ? "chip on" : "chip"} aria-pressed={!!d} style={{ minWidth: 92, justifyContent: "center" }}
                          title={d ? "Tirar este dia" : "Publicar neste dia"}
                          onClick={() => setSemana((sm) => { const n = { ...sm }; if (n[dia]) delete n[dia]; else n[dia] = { ...DIA_PADRAO }; return n; })}>
                          {nomeDia}
                        </button>
                        {d ? (
                          <>
                            <EstiloDoPiloto catalogo={catalogo} valor={d.estilo} nomeAtual={nomeDoEstilo(catalogo, d.estilo)} rotulo={nomeDia} onMudar={(id) => mudarDia(dia, { estilo: id })} />
                            <button type="button" className={d.narracao !== false ? "chip on" : "chip"} aria-pressed={d.narracao !== false} onClick={() => mudarDia(dia, { narracao: d.narracao === false })}><Mic size={14} /> Narração</button>
                            <button type="button" className={d.legendas ? "chip on" : "chip"} aria-pressed={d.legendas} onClick={() => mudarDia(dia, { legendas: !d.legendas })}><Captions size={14} /> Legenda</button>
                            <button type="button" className={d.musica ? "chip on" : "chip"} aria-pressed={d.musica} onClick={() => mudarDia(dia, { musica: !d.musica })}><Music size={14} /> Trilha</button>
                            <select style={{ ...SEL_SM, width: 130 }} aria-label={`Idioma de ${nomeDia}`} title="Idioma do roteiro, da narração e da legenda deste dia"
                              value={d.idioma ?? ""} onChange={(e) => mudarDia(dia, { idioma: e.target.value === "en-US" ? "en-US" : e.target.value === "pt-BR" ? "pt-BR" : undefined, voz: "" })}>
                              <option value="">Idioma</option>
                              <option value="pt-BR">Português</option>
                              <option value="en-US">Inglês</option>
                            </select>
                            <button type="button" className={ajustando === dia ? "chip on" : "chip"} aria-expanded={ajustando === dia} title="Narrador, letras da legenda e trilha deste dia"
                              onClick={() => setAjustando((a) => (a === dia ? 0 : dia))}>
                              <SlidersHorizontal size={14} /> Ajustes{ajustando === dia ? " ▴" : " ▾"}
                            </button>
                            <div style={{ flexBasis: "100%", display: "flex", gap: 8, flexWrap: "wrap" }}>
                              <input style={{ ...SEL_SM, flex: "1 1 200px" }} maxLength={200} aria-label={`Assunto de ${nomeDia}`} title="Sobre o que é o vídeo deste dia. Em branco usa o assunto geral e, sem ele, o automático."
                                value={d.assunto ?? ""} placeholder={placeholderDoDia(assunto)} onChange={(e) => mudarDia(dia, { assunto: e.target.value })} />
                              <input style={{ ...SEL_SM, flex: "1 1 200px" }} maxLength={200} aria-label={`Para quem é o vídeo de ${nomeDia}`} title="O público deste dia. Vazio usa o público geral do piloto."
                                value={d.publico ?? ""} placeholder={placeholderDoDia(publico, "Em branco = sem público definido")} onChange={(e) => mudarDia(dia, { publico: e.target.value })} />
                              <input style={{ ...SEL_SM, flex: "1 1 160px" }} maxLength={200} aria-label={`Tom de ${nomeDia}`} title="O tom de voz deste dia. Vazio usa o tom geral do piloto."
                                value={d.tom ?? ""} placeholder={placeholderDoDia(tom, "Em branco = sem tom definido")} onChange={(e) => mudarDia(dia, { tom: e.target.value })} />
                              {dados && perfis.length > 1 && (
                                <div role="group" aria-label={`Perfis de ${nomeDia}`} title={destinoDoDia(d.perfis, dados.perfis, perfis)} style={{ flexBasis: "100%", display: "flex", gap: 6, flexWrap: "wrap", alignItems: "center" }}>
                                  <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem" }}>{destinoDoDia(d.perfis, dados.perfis, perfis)}</span>
                                  {dados.perfis.filter((pf) => perfis.includes(pf.id)).map((pf) => {
                                    const on = (d.perfis ?? []).includes(pf.id);
                                    return (
                                      <button key={pf.id} type="button" className={on ? "chip on" : "chip"} aria-pressed={on}
                                        onClick={() => mudarDia(dia, { perfis: on ? (d.perfis ?? []).filter((i) => i !== pf.id) : [...(d.perfis ?? []), pf.id] })}>
                                        {pf.name}
                                      </button>
                                    );
                                  })}
                                </div>
                              )}
                            </div>
                            {ajustando === dia && <AjustesDoDia d={d} onMudar={(patch) => mudarDia(dia, patch)} />}
                          </>
                        ) : (
                          <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Sem vídeo</span>
                        )}
                      </div>
                    );
                  })}
                </div>
                <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
                  {diasAtivos === 0 ? "Marque ao menos um dia." : `${diasAtivos} ${diasAtivos === 1 ? "vídeo" : "vídeos"} por semana${semanas.length > 1 ? ` na ${nomeDaVariacao(indiceDaAba)}` : ""}. Cada peça nasce com o assunto, o público, o tom, o estilo, o idioma, o narrador, a legenda e a trilha do dia dela, e é agendada nesse dia. Campo do dia em branco usa o geral do piloto.`}
                </span>
              </div>
              <div style={{ display: "flex", flexDirection: "column", gap: 6, maxWidth: 260 }}>
                <span className="txt" style={ROTULO}>Teto de créditos por semana</span>
                <input style={INP} type="number" min={0} step={100} value={teto} aria-label="Teto de créditos por semana" onChange={(e) => setTeto(Math.max(0, Number(e.target.value) || 0))} />
                <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>{teto > 0 ? "Antes de cada etapa o piloto confere se o custo previsto cabe no que sobra. O custo previsto fica reservado enquanto a etapa roda, então duas etapas não passam do teto juntas; o gasto real do extrato substitui a reserva e pode diferir um pouco do previsto. A semana vai de segunda a domingo (horário de Brasília)." : "0 = sem limite de gasto."}</span>
              </div>
            </Etapa>

            <Etapa n={4} icone={Send} titulo="Onde publicar" ajuda="Os horários vêm do canal de cada perfil">
              {dados.perfis.length === 0
                ? <span className="txt" style={{ color: "var(--muted)", fontSize: ".84rem" }}>Nenhum perfil de publicação. Conecte as redes em Conexões.</span>
                : (
                  <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                    {dados.perfis.map((p) => (
                      <button key={p.id} type="button" className={perfis.includes(p.id) ? "chip on" : "chip"} aria-pressed={perfis.includes(p.id)} onClick={() => setPerfis((l) => alterna(l, p.id))}>
                        {p.name}{p.is_default ? " · padrão" : ""}
                      </button>
                    ))}
                  </div>
                )}
            </Etapa>

            {afetadas.length > 0 && (
              <div className="txt" role="status" style={{ background: "var(--panel2)", border: "1px solid #fbbf24", borderRadius: 12, padding: "10px 14px", fontSize: ".86rem", display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap" }}>
                <span style={{ flex: "1 1 320px" }}>
                  <strong>{afetadas.length} {afetadas.length === 1 ? "peça aprovada mantém" : "peças aprovadas mantêm"} os destinos aprovados</strong>
                  {" "}({afetadas.map((a) => a.tema || "sem tema").join("; ")}). A nova semana vale para as próximas peças.
                </span>
                <button type="button" className="btn edit xs" onClick={() => void abrirAplicar()}>Revisar e aplicar a nova configuração</button>
              </div>
            )}
            <div style={{ ...RODAPE, justifyContent: "flex-end", ...(naoSalvo ? { position: "sticky", bottom: 12, zIndex: 5, padding: "10px 14px", borderRadius: 12, border: "1px solid var(--red)", background: "var(--panel2)", boxShadow: "0 8px 24px rgba(0,0,0,.45)" } : {}) }}>
              {naoSalvo && <span className="txt" role="status" style={{ marginRight: "auto", fontSize: ".86rem" }}><strong>Alterações não salvas.</strong> O piloto continua usando a configuração anterior até você salvar.</span>}
              <button className="btn ok auto" style={{ minWidth: 190 }} disabled={salvando} onClick={salvar}>{salvando ? "Salvando…" : piloto ? "Salvar alterações" : "Criar o piloto"}</button>
            </div>
          </div>
        </div>
      )}

      {piloto && <AprendizadosDoPiloto rota={`/api/piloto/${piloto.id}/aprendizados`} inicial={piloto.aprendizados ?? []} />}

      {piloto && (
        <section style={{ display: "flex", flexDirection: "column", gap: 8 }}>
          <div style={{ display: "flex", gap: 10, alignItems: "center", justifyContent: "space-between", flexWrap: "wrap", margin: "8px 0 2px" }}>
            <h2 className="pc-bloco-titulo" style={{ margin: 0 }}>Peças do piloto</h2>
            <button type="button" className="btn edit xs" disabled={!piloto.para_limpar || piloto.para_limpar.encerradas + piloto.para_limpar.em_andamento === 0}
              title="Arquiva as peças encerradas (e, se você marcar, cancela as em andamento). Nada é apagado." onClick={limparPecas}>
              <Trash2 size={14} /> Limpar peças
            </button>
          </div>
          {piloto.rodadas.length === 0 && (
            <p className="txt" style={{ margin: 0, color: "var(--muted)", fontSize: ".86rem" }}>
              Nenhuma peça ainda. {piloto.ativo ? "A primeira aparece em até 5 minutos." : "Ligue o piloto para ele começar."}
            </p>
          )}
          {piloto.rodadas.map((x) => (
            <div key={x.id} style={{ display: "flex", gap: 12, alignItems: "center", flexWrap: "wrap", background: "var(--panel)", border: "1px solid var(--line)", borderRadius: 12, padding: "12px 14px" }}>
              <span aria-hidden style={{ width: 8, height: 8, borderRadius: "50%", flex: "0 0 auto", background: COR_DO_ESTADO[x.estado] ?? "var(--line2)" }} />
              <div style={{ flex: "1 1 320px", minWidth: 0, display: "flex", flexDirection: "column", gap: 3 }}>
                <strong style={{ fontSize: ".92rem", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{x.tema || "Escolhendo o tema…"}</strong>
                <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem" }}>
                  {[x.estado === "producao" ? x.andamento : "", x.dia ? `vídeo de ${x.dia.toLowerCase()}${x.variacao ? ` (Semana ${x.variacao})` : ""}` : "", x.assunto ? (x.assunto_automatico ? `assunto ${x.assunto}` : `assunto: ${x.assunto}`) : "", x.tema ? `estilo ${x.estilo.nome}` : "", vaiAoAr(x) ? `vai ao ar ${dataHora(vaiAoAr(x))}` : "", destinoDaPeca(x), x.gasto > 0 ? `${x.gasto} créditos` : "", `atualizada ${dataHora(x.atualizada_em)}`].filter(Boolean).join(" · ")}
                </span>
                {x.pausa && <span className="txt" role="status" style={{ color: "#fbbf24", fontSize: ".8rem" }}>Pausada: {x.pausa}</span>}
                {x.erro && <span className="txt" style={{ color: x.estado === "falhou" ? "#ff9b8a" : "var(--muted)", fontSize: ".8rem" }}>{x.erro}</span>}
                {desfechoDaRodada(x) && <span className="txt" role="status" style={{ color: "#fbbf24", fontSize: ".8rem" }}>{desfechoDaRodada(x)}</span>}
                {x.pecas.filter((pc) => (pc.falhas_destinos ?? []).length > 0 || Object.keys(pc.falhas ?? {}).length > 0).map((pc) => {
                  const destinos = pc.falhas_destinos ?? [];
                  const rotulo = (t: { platform: string; profile: string | null }) => `${netName(t.platform)}${t.profile ? ` (${t.profile})` : ""}`;
                  return (
                  <div key={pc.formato} style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
                    <span className="txt" style={{ color: "#ff9b8a", fontSize: ".78rem" }}>
                      {NOME_DO_FORMATO[pc.formato] ?? pc.formato}: {destinos.length > 0
                        ? destinos.map((t) => `${rotulo(t)} — ${t.detail}`).join("; ")
                        : Object.entries(pc.falhas ?? {}).map(([rede, motivo]) => `${netName(rede)} — ${motivo}`).join("; ")}
                    </span>
                    <button type="button" className="btn edit xs" onClick={() => republicar(x, pc.formato)}
                      title="Envia de novo só para o perfil e a rede que falharam; quem já recebeu a peça não recebe de novo, e perfil trocado na configuração não entra.">
                      Recuperar {destinos.length === 1 ? `no ${rotulo(destinos[0])}` : `${destinos.length || Object.keys(pc.falhas ?? {}).length} falhas`}
                    </button>
                  </div>
                  );
                })}
              </div>
              <span className="badge" style={{ color: x.publicacao === "parcial" ? "#fbbf24" : COR_DO_ESTADO[x.estado] ?? "var(--muted)", background: "var(--panel2)", flex: "0 0 auto" }}>{x.estado === "publicada" && x.publicacao === "parcial" ? "Publicada em parte" : x.estado_nome}</span>
              {x.estado === "falhou" && <button className="btn edit xs" onClick={() => tentarDeNovo(x)}>Tentar de novo</button>}
              <button type="button" className="btn edit xs" onClick={() => setHistoricoDe(x)}>Histórico</button>
              {x.pode_cancelar && <button className="btn perigo xs" onClick={() => cancelarPeca(x)}>Cancelar</button>}
              {(x.estado === "aguardando_roteiro" || x.estado === "aguardando_quadros" || x.estado === "aguardando_pacote") && <button type="button" className="btn ok xs" onClick={() => trocarAba("aprovar")}>Decidir</button>}
            </div>
          ))}
        </section>
      )}
      </>
      )}
      {confirmacao && (
        <RecuperarDestinos
          key={confirmacao.rodada.id + confirmacao.formato + (confirmacao.pedido.destinos ?? confirmacao.pedido.destinos_confirmar).map((d) => d.ref).join(",")}
          pedido={confirmacao.pedido} formato={NOME_DO_FORMATO[confirmacao.formato] ?? confirmacao.formato} enviando={enviandoTroca}
          onCancelar={() => setConfirmacao(null)}
          onConfirmar={async (trocar) => { setEnviandoTroca(true); try { await republicar(confirmacao.rodada, confirmacao.formato, trocar); } finally { setEnviandoTroca(false); } }}
        />
      )}
      {aplicando && (
        <AplicarNasAprovadas afetadas={afetadas} versao={versaoAfetadas} aviso={avisoAplicar} enviando={enviandoAplicar}
          onConfirmar={aplicarNasAprovadas} onFechar={() => setAplicando(false)} />
      )}
      {historicoDe && <HistoricoDaPeca rodadaId={historicoDe.id} tema={historicoDe.tema ?? ""} onClose={() => setHistoricoDe(null)} />}
    </div>
  );
}

const ROTULO: React.CSSProperties = { color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" };


function Numero({ rotulo, valor, nota, destaque }: { rotulo: string; valor: string; nota?: string; destaque?: boolean }) {
  return (
    <div style={{ background: "var(--panel)", border: `1px solid ${destaque ? "#fbbf24" : "var(--line)"}`, borderRadius: 12, padding: "14px 16px", display: "flex", flexDirection: "column", gap: 4, minWidth: 0 }}>
      <span className="txt" style={ROTULO}>{rotulo}</span>
      <strong style={{ fontSize: "1.25rem", letterSpacing: "-.01em" }}>{valor}</strong>
      {nota && <span className="txt" style={{ color: destaque ? "#fbbf24" : "var(--muted)", fontSize: ".76rem" }}>{nota}</span>}
    </div>
  );
}

// Ajustes de um dia do padrão: idioma do vídeo, narrador (com amostra) e letras da legenda, nos
// mesmos controles do Estúdio. O roteiro nasce no idioma do dia; narração e legenda o seguem.
function AjustesDoDia({ d, onMudar }: { d: DiaDoPadrao; onMudar: (patch: Partial<DiaDoPadrao>) => void }) {
  const idioma = d.idioma === "en-US" ? "en-US" : "pt-BR";
  const toast = useToast();
  // Modelos de narração do catálogo (ElevenLabs, HeyGen Voice…): cada um tem a sua lista de vozes.
  const [vozesIa, setVozesIa] = useState<ModeloInfo[]>([]);
  useEffect(() => { catalogoDeModelos("audio").then((l) => setVozesIa(l.filter((m) => (!m.subtype || m.subtype === "text_to_speech") && !m.maquina))).catch(() => {}); }, []);
  // Gravar ou enviar a própria voz e clonar (ElevenLabs ou HeyGen); a clonada passa a valer neste dia.
  const [clonarAberto, setClonarAberto] = useState(false);
  const [versaoVozes, setVersaoVozes] = useState(0);
  const heygenVoz = vozesIa.find((m) => m.slug.startsWith("audio-heygen"))?.slug ?? "";
  function vozClonada(provedor: ProvedorDeVoz, id: string, pendente: boolean) {
    setVersaoVozes((v) => v + 1);
    // ElevenLabs: a clonada é a voz padrão da conta. HeyGen: vale nos modelos HeyGen Voice.
    onMudar(provedor === "heygen" ? { voz_modelo: d.voz_modelo?.startsWith("audio-heygen") ? d.voz_modelo : heygenVoz, voz: id } : { voz_modelo: "", voz: "" });
    toast.ok(`Voz clonada${pendente ? " (ela termina de ficar pronta em instantes)" : ""} e escolhida neste dia. Salve as alterações.`);
    setClonarAberto(false);
  }
  const letras: EstiloLegendaState & { accentColor: string } = { ...LEGENDA_DEFAULT, size: 12, accentColor: "#FFD700", ...(d.legenda ?? {}) };
  return (
    <div style={{ flexBasis: "100%", display: "flex", flexDirection: "column", gap: 10, padding: "12px 14px", border: "1px solid var(--line2)", borderRadius: 10 }}>
      {d.narracao !== false
        ? (
          <>
          <NarradorSeletor lang={idioma} value={d.voz ?? ""} onChange={(id) => onMudar({ voz: id })} semModelo modelo={d.voz_modelo ?? ""} versao={versaoVozes}
            antes={
              <Campo icone={Mic} rotulo="De onde vem a voz">
                <select style={SEL} value={d.voz_modelo ?? ""} onChange={(e) => onMudar({ voz_modelo: e.target.value, voz: "" })}
                  title="O provedor da narração. A lista de narradores ao lado muda com ele.">
                  <option value="">Padrão da conta</option>
                  {d.voz_modelo && !vozesIa.some((m) => m.slug === d.voz_modelo) && <option value={d.voz_modelo}>{d.voz_modelo}</option>}
                  {vozesIa.map((m) => <option key={m.slug} value={m.slug}>{m.display_name}</option>)}
                </select>
              </Campo>
            }
            acoes={
              <button type="button" className="btn edit sm" onClick={() => setClonarAberto((v) => !v)}>{clonarAberto ? "Fechar a gravação" : "Gravar e clonar a minha voz"}</button>
            } />
          {clonarAberto && <GravadorDeVoz heygen={!!heygenVoz} onClonada={vozClonada} />}
          </>
        )
        : <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Narração desligada neste dia.</span>}
      {d.legendas ? (
        <EstiloLegenda estilo={letras} aspect="9:16" onChange={(patch) => onMudar({ legenda: { ...letras, ...patch } })}>
          <label className="leg-campo" title="Cor da barra que marca a palavra falada">
            <span style={{ color: "var(--muted)" }}>Cor do realce</span>
            <input type="color" value={letras.accentColor} onChange={(e) => onMudar({ legenda: { ...letras, accentColor: e.target.value } })} />
          </label>
        </EstiloLegenda>
      ) : <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Legenda desligada neste dia.</span>}
      {d.musica
        ? <TrilhaDoDia t={d.trilha ?? TRILHA_EM_BRANCO} onMudar={(patch) => onMudar({ trilha: { ...(d.trilha ?? TRILHA_EM_BRANCO), ...patch } })} />
        : <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Trilha desligada neste dia.</span>}
    </div>
  );
}
