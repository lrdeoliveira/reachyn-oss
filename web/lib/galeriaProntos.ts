// 🎬 VÍDEOS PRONTOS da galeria — a peça montada (história, filme, Vox) separada dos clipes de
// cena, imagens e áudios que a compõem. Um rascunho de vídeo tem dezenas de mídias e só uma ou
// duas são o vídeo final; sem este recorte, ele some no meio dos ingredientes.

export type MidiaDaGaleria = { id: string; url: string; draft_id: number; date: string; w?: number | null; h?: number | null };

/**
 * Quando a mídia nasceu, em milissegundos. O nome do arquivo começa com o instante do envio
 * (`1797104268556-e5b512fb.mp4`); a data do rascunho é a reserva, porque ela é a mesma para todas
 * as mídias dele e muda a cada edição.
 */
export function momentoDaMidia(it: Pick<MidiaDaGaleria, "url" | "date">): number {
  const m = /\/(\d{13})-[^/]*$/.exec(it.url || "");
  if (m) return Number(m[1]);
  const t = Date.parse(it.date || "");
  return Number.isFinite(t) ? t : 0;
}

const orientacao = (it: Pick<MidiaDaGaleria, "w" | "h">): string =>
  !it.w || !it.h ? "?" : it.w > it.h ? "deitado" : it.w < it.h ? "em-pe" : "quadrado";

/**
 * Versões anteriores: quando o mesmo rascunho tem mais de um vídeo pronto no mesmo formato
 * (remontagem), só o mais novo é o atual. Devolve as chaves `rascunho-id` dos outros.
 */
export function versoesAnteriores<T extends MidiaDaGaleria>(prontos: T[]): Set<string> {
  const maisNovo = new Map<string, T>();
  for (const it of prontos) {
    const g = `${it.draft_id}|${orientacao(it)}`;
    const atual = maisNovo.get(g);
    if (!atual || momentoDaMidia(it) > momentoDaMidia(atual)) maisNovo.set(g, it);
  }
  const antigas = new Set<string>();
  for (const it of prontos) {
    if (maisNovo.get(`${it.draft_id}|${orientacao(it)}`) !== it) antigas.add(`${it.draft_id}-${it.id}`);
  }
  return antigas;
}

/** Do mais novo para o mais antigo, pelo instante de cada vídeo (não pela data do rascunho). */
export function maisNovosPrimeiro<T extends MidiaDaGaleria>(itens: T[]): T[] {
  return [...itens].sort((a, b) => momentoDaMidia(b) - momentoDaMidia(a));
}
