// Tamanho do filme final → número de cenas (espelho de console/app/Support/TamanhoDoFilme.php).
// O dono escolhe quanto o vídeo dura; as cenas saem da divisão pela duração de cada cena,
// dentro do limite do roteiro (2 a 12). Quando o limite corta, `frase` mostra a duração real.

export const TAMANHOS_DO_FILME = [15, 30, 45, 60, 90] as const;
export const CENAS_MIN = 2;
export const CENAS_MAX = 12;

export function cenasDoFilme(segundos: number, duracaoDaCena: number): number {
  const dur = duracaoDaCena > 0 ? duracaoDaCena : 6;
  return Math.min(CENAS_MAX, Math.max(CENAS_MIN, Math.round(segundos / dur)));
}

/** "6 cenas de 5 s ≈ 30 s"; avisa quando o pedido não cabe no limite de cenas. */
export function fraseDoFilme(segundos: number, duracaoDaCena: number): string {
  const n = cenasDoFilme(segundos, duracaoDaCena);
  const real = Math.round(n * duracaoDaCena);
  const base = `${n} cenas de ${duracaoDaCena} s ≈ ${real} s`;
  return Math.abs(real - segundos) > duracaoDaCena / 2
    ? `${base} (o máximo é ${CENAS_MAX} cenas; para chegar a ${segundos} s, use cenas mais longas)`
    : base;
}
