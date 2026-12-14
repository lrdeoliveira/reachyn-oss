import { describe, expect, it } from "vitest";
import { envelopeDaTrilha, envelopeDeAtaques, melhorInicio, paraOitoKhz, planoDaTrilha, posicaoNaFaixa, QUADRO_RITMO, TAXA_RITMO, trocasDeTrecho } from "@/lib/acabamento/ritmo";

/** Cliques a cada 0,5 s desde 0,13 s, 40 s a 8 kHz, com ruído leve. O MESMO sinal do teste do
 *  servidor: o ritmo.py devolve 9.65 e soma de envelope 77.89772 em 1250 quadros. */
function cliques(): Float32Array {
  const T = TAXA_RITMO;
  const a = new Float32Array(40 * T);
  for (let k = 0; k < 80; k++) {
    const st = Math.trunc((0.13 + k * 0.5) * T);
    for (let i = 0; i < 400; i++) a[st + i] = Math.fround(0.8 * Math.exp(-i / 80) * Math.sin(i * 0.9));
  }
  let s = 1;
  for (let i = 0; i < a.length; i++) { s = (s * 16807) % 2147483647; a[i] = Math.fround(a[i] + (s / 2147483647 - 0.5) * 0.002); }
  return a;
}

describe("ritmo do Acabamento", () => {
  it("dá o mesmo resultado do servidor (ritmo.py)", () => {
    const env = envelopeDeAtaques(cliques());
    expect(env.length).toBe(1250);
    expect(env.reduce((s, v) => s + v, 0)).toBeCloseTo(77.89772, 2);
    expect(melhorInicio(env, QUADRO_RITMO / TAXA_RITMO, [7.5, 15, 22.5], 10)).toBe(9.65);
  });

  it("plano: faixa longa é casada pelo fim e recua para o ritmo com 3 trechos ou mais", () => {
    const env = envelopeDeAtaques(cliques());
    expect(planoDaTrilha(40, [7.5, 7.5, 7.5, 7.5], env)).toEqual({ modo: "cortar_inicio", inicio: 9.65, noRitmo: true });
    // Dois trechos (uma troca só): sem ritmo, corte padrão.
    expect(planoDaTrilha(40, [15, 15], env)).toEqual({ modo: "cortar_inicio", inicio: 10, noRitmo: false });
    // Faixa mais curta que o vídeo: repete.
    expect(planoDaTrilha(20, [15, 15], env)).toEqual({ modo: "repetir", inicio: 0, noRitmo: false });
  });

  it("trocas de trecho e posição na faixa", () => {
    expect(trocasDeTrecho([2, 3, 4])).toEqual([2, 5]);
    expect(posicaoNaFaixa(5, 40, { modo: "cortar_inicio", inicio: 9.65, noRitmo: true })).toBeCloseTo(14.65, 6);
    expect(posicaoNaFaixa(25, 20, { modo: "repetir", inicio: 0, noRitmo: false })).toBe(5);
  });

  it("volume: entra em 0,8 s, sobe 2 dB no fim da faixa longa e sai com fade na repetida", () => {
    const longa = { modo: "cortar_inicio" as const, inicio: 3, noRitmo: false };
    expect(envelopeDaTrilha(0, 30, longa)).toBe(0);
    expect(envelopeDaTrilha(0.4, 30, longa)).toBeCloseTo(0.5, 6);
    expect(envelopeDaTrilha(10, 30, longa)).toBe(1);
    expect(envelopeDaTrilha(30, 30, longa)).toBeCloseTo(10 ** (2 / 20), 6);
    const curta = { modo: "repetir" as const, inicio: 0, noRitmo: false };
    expect(envelopeDaTrilha(29, 30, curta)).toBeCloseTo(0.5, 6);
    expect(envelopeDaTrilha(30, 30, curta)).toBe(0);
  });

  it("reduz para 8 kHz pela média", () => {
    const x = new Float32Array(48).fill(0.5);
    expect(Array.from(paraOitoKhz(x, 48000))).toEqual(Array(8).fill(0.5));
  });
});
