// Leitura de JSON que EXIGE sucesso HTTP (A6, revisão 7).
//
// `sfetch` devolve a Response crua, inclusive 503/500. Quem fazia `.json().catch(() => [])` e
// tratava o resultado como lista transformava "servidor indisponível" em "você não tem nada":
// a biblioteca aparecia vazia, a seleção sumia e a tela orientava a criar tudo de novo. Aqui a
// falha tem forma própria (`ok: false` + causa) e a lista só existe quando a leitura foi válida.

export type Leitura<T> =
  | { ok: true; dados: T }
  | { ok: false; causa: "rede" | "http" | "formato"; status?: number };

/** Faz a chamada e lê o JSON só se a resposta for 2xx. Falha de transporte vira `causa: "rede"`. */
export async function lerJsonOk(chamada: () => Promise<Response>): Promise<Leitura<unknown>> {
  let res: Response;
  try {
    res = await chamada();
  } catch {
    return { ok: false, causa: "rede" };
  }
  if (!res.ok) return { ok: false, causa: "http", status: res.status };
  try {
    return { ok: true, dados: await res.json() };
  } catch {
    return { ok: false, causa: "formato", status: res.status };
  }
}

/** Lista de um corpo `[...]` ou `{ data: [...] }`. null = o corpo não é uma lista (não vale como "vazio"). */
export function listaDe<T>(corpo: unknown): T[] | null {
  if (Array.isArray(corpo)) return corpo as T[];
  const d = (corpo as { data?: unknown } | null)?.data;
  return Array.isArray(d) ? (d as T[]) : null;
}

/** `lerJsonOk` + `listaDe`: a lista só chega quando a leitura foi válida de ponta a ponta. */
export async function lerListaOk<T>(chamada: () => Promise<Response>): Promise<Leitura<T[]>> {
  const r = await lerJsonOk(chamada);
  if (!r.ok) return r;
  const lista = listaDe<T>(r.dados);
  return lista ? { ok: true, dados: lista } : { ok: false, causa: "formato" };
}
