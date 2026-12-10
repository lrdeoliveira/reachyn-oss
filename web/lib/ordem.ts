// 🔤 Ordem alfabética dos seletores (pedido de 2026-12-08: "tá bagunçado"). Compara em pt-BR,
// sem diferenciar maiúscula/acento, e ignora o emoji ou símbolo do começo do rótulo — senão
// "🎬 Cinema" e "Anime" cairiam fora de ordem. Só muda a ORDEM exibida: o padrão de cada tela
// continua sendo escolhido como antes.
const semPrefixo = (s: string) => s.replace(/^[^\p{L}\p{N}]+/u, "");

export const alfa = (a: string, b: string) =>
  semPrefixo(a).localeCompare(semPrefixo(b), "pt-BR", { sensitivity: "base", numeric: true });

/** Cópia ordenada por um rótulo. */
export function emOrdem<T>(lista: readonly T[], rotulo: (x: T) => string): T[] {
  return [...lista].sort((a, b) => alfa(rotulo(a), rotulo(b)));
}
