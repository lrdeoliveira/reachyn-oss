import type { EstiloLegendaState } from "@/components/EstiloLegenda";
// Tipos das rotas /api/piloto* (console: PilotoController).

export type PecaDoPiloto = {
  formato: string;
  draft_id: number;
  fase: string;
  filme_url: string;
  /** O filme pronto não está mais na galeria da peça (foi apagado). */
  filme_sumiu?: boolean;
  agendada_para: string | null;
  /** Situação na Agenda: agendada, publicando, publicada, parcial, falhou ou cancelada. */
  situacao?: string | null;
  redes_falhas?: string[];
  /** Rede que não foi ao ar ⇒ motivo (só nos formatos publicados em parte ou que falharam). */
  falhas?: Record<string, string> | [];
  // O mesmo por destino (perfil + rede): é o que o reenvio recupera.
  falhas_destinos?: { profile_id: number | null; profile: string | null; platform: string; detail: string }[];
  pacote: { titulos?: string[]; titulo_escolhido?: string; descricao?: string; tags?: string[]; hashtags?: string[] } | null;
  avisos: unknown[];
  /** Só no portão dos quadros: o quadro parado de cada cena, com a fala dela. */
  quadros?: QuadroDaCena[];
};

export type QuadroDaCena = { index: number; frame_url: string; frame_fim_url: string; fala: string; pendente: boolean };

/** Nota do que o piloto aprendeu com o dono. Só as que viram regra entram no roteiro. */
export type Aprendizado = { id: string; texto: string; origem: string; tema: string; em: string; regra: boolean };

export const ORIGEM_DO_APRENDIZADO: Record<string, string> = {
  roteiro_recusado: "Roteiro recusado", video_recusado: "Vídeo recusado", quadros_recusados: "Quadros recusados",
  roteiro_editado: "Fala reescrita", aprovacao_recusada: "Recusada na aprovação", manual: "Escrita por você",
};

/** Previsão de créditos antes de produzir (PrevisaoDeCusto no console). */
export type Previsao = {
  total: number;
  incompleta: boolean;
  por_formato: Record<string, { cenas: number; cards: number; clipes: number; quadros: number; trilha: number; total: number }>;
};

/** Frase curta da previsão para o portão do roteiro. */
export function fraseDaPrevisao(p: Previsao): string {
  const formatos = Object.entries(p.por_formato);
  const cards = formatos.reduce((n, [, f]) => n + f.cards, 0);
  const partes = formatos.map(([f, v]) => `${(NOME_DO_FORMATO[f] ?? f).split(" (")[0]} ${v.total}`);
  return `Previsão: cerca de ${p.total} créditos para produzir${formatos.length > 1 ? ` (${partes.join(" + ")})` : ""}.`
    + (cards > 0 ? ` ${cards} ${cards === 1 ? "cena sai" : "cenas saem"} como card animado, sem custo.` : "")
    + (p.incompleta ? " Algum motor está sem preço no catálogo: o valor pode ser maior." : "");
}

/** Filme e destinos que entram na versão do pacote (PilotoController::materialDoPacote). */
export type MaterialDoPacote = {
  filmes: Record<string, string>;
  perfis: { id: number; nome: string }[];
  redes: Record<string, string[]>;
};

export type Rodada = {
  id: number;
  previsao?: Previsao | null;
  piloto_id: number;
  estado: string;
  estado_nome: string;
  tema: string | null;
  /** Versão do pacote que a tela mostra (aprovar-pacote recusa se mudou; só no portão do vídeo). */
  versao_pacote?: string | null;
  /** O que a versão cobre além do texto: filme de cada formato e destinos gravados (só no portão do vídeo). */
  material_pacote?: MaterialDoPacote | null;
  erro: string | null;
  gasto: number;
  /** Motivo da pausa pelo teto de gasto da semana (null = não está pausada). */
  pausa?: string | null;
  roteiro: { caption: string; script: string; image_prompt: string }[] | null;
  nota: { tema: string; nota: number; buscas: number; de: number; recentes?: number | null; multiplicador?: number | null } | null;
  videos: { titulo: string; url: string; canal: string; views: number; multiplicador: number }[];
  noticias: { titulo: string; url: string }[];
  fontes: { titulo: string; url: string }[];
  sem_fontes: boolean;
  sem_lastro: string[];
  estilo: { id: string; nome: string };
  andamento: string;
  pode_cancelar: boolean;
  dia: string | null;
  /** Variação da semana em que a peça nasceu ("A" a "D"); null = peça de antes das variações. */
  variacao?: string | null;
  /** Assunto com que o tema foi buscado; no automático começa com "automático: " (null = peça de antes do assunto por dia). */
  assunto?: string | null;
  assunto_automatico?: boolean;
  /** Para onde a peça vai: perfis de publicação (os do dia dela ou todos do piloto) e as redes de cada formato. */
  destino?: { perfis: { id: number; nome: string }[]; redes: { formato: string; redes: string[] }[] } | null;
  pecas: PecaDoPiloto[];
  agendada_para: string | null;
  /** Publicada: "completa" ou "parcial" (alguma rede falhou). */
  publicacao?: "completa" | "parcial" | null;
  /** "formato · rede" de cada entrega que falhou numa publicação parcial. */
  redes_falhas?: string[];
  atualizada_em: string | null;
};

/** Texto do desfecho de uma rodada publicada. Parcial diz quais redes faltaram. */
export function desfechoDaRodada(x: Pick<Rodada, "estado" | "publicacao" | "redes_falhas">): string | null {
  if (x.estado !== "publicada") return null;
  if (x.publicacao !== "parcial") return null;
  const falhas = x.redes_falhas ?? [];
  return `Publicado parcialmente${falhas.length ? `: falhou em ${falhas.join(", ")}` : ""}. Abra a peça no Estúdio e publique de novo: só os destinos que faltaram são enviados.`;
}

/** "vai ao ar …" só vale enquanto a rodada está agendada (cancelada ou publicada não vai mais). */
export function vaiAoAr(x: Pick<Rodada, "estado" | "agendada_para">): string | null {
  return x.estado === "agendada" && x.agendada_para ? x.agendada_para : null;
}

export type Piloto = {
  id: number;
  nome: string;
  assunto: string;
  ativo: boolean;
  /** Dias cujo estilo não foi escolhido e salvo; vazio = pode ligar. O servidor recusa ligar sem isso. */
  estilos_faltando?: string[];
  videos_por_semana: number;
  formatos: string[];
  profile_ids: number[];
  teto_semanal: number;
  gasto_semana: number;
  /** Créditos reservados agora por etapas em andamento (custo previsto, ainda sem lançamento no extrato). */
  reservado_agora?: number;
  config: { publico?: string; tom?: string; evitar?: string[]; pesquisar?: boolean; estilos?: string[]; voz?: string; legendas?: boolean; musica?: boolean; legenda_tamanho?: string; musica_volume?: number; musica_estilo?: string; musica_modelo?: string; musica_fonte?: "ia" | "faixa"; musica_url?: string; semana?: Semana; semanas?: Semana[]; semanas_inicio?: string | null; conferir_quadros?: boolean; estilo_do_canal?: boolean; regras?: string[]; filme?: number; cenas?: number; duracao?: string };
  aprendizados?: Aprendizado[];
  /** Estilo extraído de vídeos de referência no perfil principal (tela Paleta de cores). */
  estilo_do_canal?: { tem: boolean; resumo: string };
  aviso: string | null;
  estoque_dias: number;
  estoque_baixo: boolean;
  estoque_minimo_dias: number;
  esperando: number;
  /** O que o "Limpar peças" arquivaria agora (peças encerradas) e o que cancelaria a mais (em andamento, não agendadas). */
  para_limpar?: { encerradas: number; em_andamento: number };
  rodadas: Rodada[];
};

export type Perfil = { id: number; name: string; is_default: boolean };

export const NOME_DO_FORMATO: Record<string, string> = { "9:16": "Vertical (Shorts, Reels, TikTok)", "16:9": "Horizontal (YouTube)" };

export function dataHora(iso: string | null): string {
  if (!iso) return "";
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? "" : d.toLocaleString("pt-BR", { weekday: "short", day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" });
}

/** Estilos de vídeo do catálogo (GET /api/estilos?kind=video), para o seletor do piloto. */
export type GrupoDeEstilo = { familia: string; itens: { id: string; titulo: string }[] };
export const ESTILO_VOX = "formato-vox";

export async function buscarEstilos(busca: (url: string) => Promise<Response>): Promise<GrupoDeEstilo[]> {
  try {
    const r = await busca("/api/estilos?kind=video");
    if (!r.ok) return [];
    const d = (await r.json()) as { grupos?: GrupoDeEstilo[] };
    return d.grupos ?? [];
  } catch { return []; }
}

export function nomeDoEstilo(grupos: GrupoDeEstilo[], id: string): string {
  for (const g of grupos) for (const i of g.itens) if (i.id === id) return i.titulo;
  return id === ESTILO_VOX ? "Vox" : id;
}

/** Padrão da semana do piloto: como é o vídeo de cada dia (1 = segunda … 7 = domingo). */
/** Trilha de um dia: origem, IA ("montagem" = a embutida), estilo pedido, faixa pronta e volume. */
export type TrilhaDoDiaCfg = { fonte: "" | "ia" | "faixa"; modelo: string; estilo: string; url: string; volume: number };
/** Letras da legenda do dia: os campos do painel de legenda do Estúdio + a cor do realce. */
export type LegendaDoDia = Partial<EstiloLegendaState> & { accentColor?: string };
export type DiaDoPadrao = {
  estilo: string; legendas: boolean; musica: boolean; narracao?: boolean;
  /** Assunto, público e tom só deste dia. Vazio = o geral do piloto. */
  assunto?: string; publico?: string; tom?: string;
  /** Perfis de publicação só deste dia (subconjunto dos do piloto). Vazio = todos os do piloto. */
  perfis?: number[];
  idioma?: "pt-BR" | "en-US"; voz?: string; voz_modelo?: string; legenda?: LegendaDoDia; trilha?: TrilhaDoDiaCfg;
};
export type Semana = Record<number, DiaDoPadrao>;
export const DIA_PADRAO: DiaDoPadrao = { estilo: "", legendas: true, musica: true, narracao: true }; // estilo e idioma em branco: quem escolhe é você
export const DIAS_DA_SEMANA: [number, string][] = [[1, "Segunda"], [2, "Terça"], [3, "Quarta"], [4, "Quinta"], [5, "Sexta"], [6, "Sábado"], [7, "Domingo"]];

/** Placeholder de um campo do dia: em branco herda o geral do piloto; sem geral, o assunto é automático. */
export function placeholderDoDia(geral: string, semGeral = "Em branco = automático"): string {
  const g = geral.trim();
  return g ? `Em branco = geral (${g})` : semGeral;
}

/**
 * Dia que repete o geral volta em branco: o usuário quer herdar, não copiar. Vale para assunto,
 * público, tom e perfis (todos os do piloto = em branco).
 */
export function semanaSemHerdado(semana: Semana, geral: { assunto: string; publico: string; tom: string }, perfisGerais: number[]): Semana {
  const igual = (a: string | undefined, b: string) => b.trim() !== "" && (a ?? "").trim().toLowerCase() === b.trim().toLowerCase();
  const chave = (l: number[]) => [...l].sort((a, b) => a - b).join(",");
  const out: Semana = {};
  for (const [dia, d] of Object.entries(semana)) {
    const n: DiaDoPadrao = { ...d };
    for (const c of ["assunto", "publico", "tom"] as const) if (igual(n[c], geral[c])) n[c] = "";
    if ((n.perfis ?? []).length > 0 && chave(n.perfis ?? []) === chave(perfisGerais)) n.perfis = [];
    out[Number(dia)] = n;
  }
  return out;
}

/** "perfil A, perfil B (youtube, instagram)": para onde a peça vai, na lista de peças. */
export function destinoDaPeca(x: Pick<Rodada, "destino">): string {
  const d = x.destino;
  if (!d || d.perfis.length === 0) return "";
  const redes = [...new Set(d.redes.flatMap((r) => r.redes))];
  return `publica em ${d.perfis.map((p) => p.nome || `perfil ${p.id}`).join(", ")}${redes.length ? ` (${redes.join(", ")})` : ""}`;
}

/** Texto do seletor de perfis do dia: o que fica valendo para a peça deste dia. */
export function destinoDoDia(escolhidos: number[] | undefined, perfis: Perfil[], doPiloto: number[]): string {
  const nomes = (ids: number[]) => ids.map((i) => perfis.find((p) => p.id === i)?.name).filter(Boolean).join(", ");
  const uso = (escolhidos ?? []).filter((i) => doPiloto.includes(i));
  return uso.length > 0 ? `Só em: ${nomes(uso)}` : `Em branco = todos os perfis do piloto (${nomes(doPiloto) || "nenhum"})`;
}

/** Texto da confirmação do "Limpar peças": quantas serão arquivadas e o que NÃO acontece. */
export function mensagemDeLimpeza(p: { encerradas: number; em_andamento: number }): string {
  const enc = p.encerradas === 1 ? "1 peça encerrada (recusada, publicada ou com erro)" : `${p.encerradas} peças encerradas (recusadas, publicadas ou com erro)`;
  return `Limpar as peças do piloto?\n\nSerão arquivadas ${enc}. Elas somem desta lista, mas ficam guardadas: os temas já feitos não se repetem e o gasto da semana continua contando.\n\nPeças já agendadas na Agenda não são mexidas.`;
}

/** Rótulo da caixa "também cancelar as N em andamento". */
export function rotuloDaCaixaEmAndamento(n: number): string {
  return `Também cancelar ${n === 1 ? "a 1 peça" : `as ${n} peças`} em andamento (não gera mais nada nelas)`;
}
