// 📦 Pacote de publicação, checagem anti-estático, arquivo do canal e agenda em lote.
// Tipos do contrato com o console (console/app/Http/Controllers/Api/PacoteController.php) e as
// funções puras que as telas usam. Nada aqui chama IA nem gasta crédito.

export type Capitulo = { tempo: string; segundos: number; titulo: string };

export type Pacote = {
  titulos: string[];
  titulo_escolhido: string;
  descricao: string;
  capitulos: Capitulo[];
  capitulos_motivo: "" | "curto" | "vertical" | "poucas_cenas" | "sem_cenas";
  creditos: string[];
  tags: string[];
  hashtags: string[];
  longo_horizontal: boolean;
};

export type AvisoAntiEstatico = { regra: "estatico" | "silencio" | "mesmo_tipo" | "fonte"; cenas: number[]; mensagem: string; sugestao: string };

export type ResumoPlano = {
  origem: "" | "story" | "film";
  cenas: number;
  duracao: number;
  medida: boolean;
  musica: boolean;
  formato: { horizontal: boolean | null; duracao: number | null; video_url: string };
};

export type Canal = {
  link_padrao: string;
  horarios: string[];
  tempo_max_fonte: number;
  estatico_max: number;
  silencio_max: number;
  mesmo_tipo_max: number;
  backlog: string[];
};

export type ItemPauta = { tema: string; produzido: boolean; parecido_com: { id: number | string; tema: string; semelhanca: number } | null };

export const ROTULO_REGRA: Record<AvisoAntiEstatico["regra"], string> = {
  estatico: "Tela parada",
  silencio: "Silêncio",
  mesmo_tipo: "Sem quebra de ritmo",
  fonte: "Imagem repetida",
};

/** Por que o pacote não tem capítulos, em uma frase para a tela. */
export function motivoSemCapitulos(m: Pacote["capitulos_motivo"]): string {
  switch (m) {
    case "vertical": return "Sem capítulos: vídeo vertical (Short/Reels) não tem capítulos.";
    case "curto": return "Sem capítulos: só vídeos a partir de 1 minuto têm capítulos.";
    case "poucas_cenas": return "Sem capítulos: o YouTube pede pelo menos 3 capítulos de 10 segundos.";
    case "sem_cenas": return "Sem capítulos: este rascunho ainda não tem cenas com mídia.";
    default: return "";
  }
}

/** "#a #b" ou "a, b" → lista limpa, sem repetição. */
export function partirLista(texto: string, prefixo = ""): string[] {
  const vistos = new Set<string>();
  const out: string[] = [];
  for (const parte of texto.split(/[,\n]+|\s(?=#)/)) {
    const t = parte.trim().replace(/^#+/, "");
    if (!t) continue;
    const k = t.toLowerCase();
    if (vistos.has(k)) continue;
    vistos.add(k);
    out.push(prefixo + t);
  }
  return out;
}

/** Horários "12:00, 19:00" digitados → lista válida e ordenada (o servidor confere de novo). */
export function partirHorarios(texto: string): string[] {
  const out = new Set<string>();
  for (const p of texto.split(/[,;\s]+/)) {
    const m = p.trim().match(/^([01]?\d|2[0-3]):([0-5]\d)$/);
    if (m) out.add(`${m[1].padStart(2, "0")}:${m[2]}`);
  }
  return [...out].sort().slice(0, 6);
}

/** Data e hora curta em pt-BR para a lista de agendados. */
export function quandoCurto(iso: string): string {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? "" : d.toLocaleString("pt-BR", { weekday: "short", day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" });
}
