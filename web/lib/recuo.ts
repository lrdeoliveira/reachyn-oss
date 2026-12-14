// Recuo exponencial + acompanhamento que sobrevive a falha de transporte (A6, revisão 7).

/** Atraso (ms) antes da próxima tentativa depois de `falhas` falhas seguidas: base, 2×, 4×… até o teto. */
export function atrasoDoRecuo(falhas: number, base = 2000, teto = 30000): number {
  if (falhas <= 0) return base;
  return Math.min(teto, base * 2 ** (falhas - 1));
}

export type ResultadoLeitura<T> = { ok: true; valor: T } | { ok: false };

/**
 * Consulta periódica de algo que o servidor está fazendo (ex.: malha em geração).
 *
 *  - leitura válida → `decidir` devolve o desfecho (encerra) ou `undefined` (continua);
 *  - leitura que FALHOU (rede, 5xx) → NÃO encerra e NÃO decide nada: espera com recuo e tenta de
 *    novo, avisando por `aoFalhar`. O trabalho (e a cobrança) já está no servidor; falha de
 *    consulta não é "sumiu" nem "falhou", e a tela não pode sugerir refazer a geração;
 *  - só leituras VÁLIDAS contam para o limite `maxLeituras`; a falha respeita apenas `vivo()`.
 */
export async function acompanharComRecuo<T, R>(o: {
  ler: () => Promise<ResultadoLeitura<T>>;
  decidir: (valor: T) => R | undefined;
  esperar: (ms: number) => Promise<void>;
  vivo: () => boolean;
  intervaloMs?: number;
  maxLeituras?: number;
  aoFalhar?: (seguidas: number) => void;
  aoVoltar?: () => void;
}): Promise<R | "timeout" | "cancelado"> {
  const intervalo = o.intervaloMs ?? 5000;
  const max = o.maxLeituras ?? 420;
  let validas = 0;
  let seguidas = 0;
  while (o.vivo()) {
    await o.esperar(seguidas > 0 ? atrasoDoRecuo(seguidas, intervalo, 60000) : intervalo);
    if (!o.vivo()) break;
    const r = await o.ler();
    if (!r.ok) {
      seguidas++;
      o.aoFalhar?.(seguidas);
      continue;
    }
    if (seguidas > 0) o.aoVoltar?.();
    seguidas = 0;
    const fim = o.decidir(r.valor);
    if (fim !== undefined) return fim;
    if (++validas >= max) return "timeout";
  }
  return "cancelado";
}
