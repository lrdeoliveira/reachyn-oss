// Extrair a ficha da foto leva ~2 min (duas chamadas de IA em série) e o Cloudflare corta a
// resposta em ~100 s (524) — mas o servidor termina e grava. Nesse caso a tela não pode dizer
// "não foi possível": relê o personagem e mostra a ficha se ela foi gravada.

export type FichaRef = { lock?: string | null; bible?: unknown; description?: string | null };

/** A ficha mudou (lock ou bíblia novos)? Compara com o retrato de antes do clique. */
export function fichaMudou(antes: FichaRef | undefined, depois: FichaRef | undefined): boolean {
  if (!depois) return false;
  const lockDepois = (depois.lock ?? "").trim();
  if (lockDepois === "" && !depois.bible) return false;
  return lockDepois !== (antes?.lock ?? "").trim() || JSON.stringify(depois.bible ?? null) !== JSON.stringify(antes?.bible ?? null);
}

/** Resposta perdida no transporte? O corpo do Cloudflare 524/5xx de borda não é JSON ("error code:
 *  524"); recusa do nosso servidor (402/422/502 com {error}) é JSON e deve ser mostrada como está. */
export function respostaPerdida(_status: number, corpoJson: boolean): boolean {
  return !corpoJson;
}
