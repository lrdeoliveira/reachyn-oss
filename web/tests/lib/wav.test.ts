import { describe, expect, it } from "vitest";
import { codificarWav, misturarEmMono } from "@/lib/wav";

describe("wav", () => {
  it("monta o cabeçalho de um WAV mono de 16 bits", () => {
    const v = new DataView(codificarWav(new Float32Array([0, 0.5, -0.5, 1]), 48000));
    const txt = (p: number) => String.fromCharCode(v.getUint8(p), v.getUint8(p + 1), v.getUint8(p + 2), v.getUint8(p + 3));
    expect([txt(0), txt(8), txt(12), txt(36)]).toEqual(["RIFF", "WAVE", "fmt ", "data"]);
    expect(v.byteLength).toBe(44 + 8);
    expect(v.getUint32(4, true)).toBe(36 + 8);
    expect(v.getUint16(20, true)).toBe(1); // PCM
    expect(v.getUint16(22, true)).toBe(1); // mono
    expect(v.getUint32(24, true)).toBe(48000);
    expect(v.getUint32(28, true)).toBe(96000);
    expect(v.getUint16(34, true)).toBe(16);
    expect(v.getUint32(40, true)).toBe(8);
    expect([v.getInt16(44, true), v.getInt16(46, true), v.getInt16(48, true), v.getInt16(50, true)]).toEqual([0, 16384, -16384, 32767]);
  });

  it("corta no limite o que passa de -1..1", () => {
    const v = new DataView(codificarWav(new Float32Array([2, -3]), 44100));
    expect([v.getInt16(44, true), v.getInt16(46, true)]).toEqual([32767, -32768]);
  });

  it("mistura os canais pela média", () => {
    expect(Array.from(misturarEmMono([new Float32Array([1, 0]), new Float32Array([0, 0.5])]))).toEqual([0.5, 0.25]);
    const um = new Float32Array([0.25]);
    expect(misturarEmMono([um])).toBe(um);
    expect(misturarEmMono([]).length).toBe(0);
  });
});

import { limparVoz, passaAlta } from "@/lib/wav";
import { frasesDaLimpeza } from "@/components/GravadorDeVoz";

const TAXA = 16000;
/** Monta um sinal: trechos de "fala" (seno 220 Hz) e de silêncio com ruído baixo. */
function sinal(partes: Array<[tipo: "fala" | "pausa", segundos: number]>, fala = 0.3, ruido = 0.001): Float32Array {
  const total = partes.reduce((t, [, s]) => t + Math.round(s * TAXA), 0);
  const x = new Float32Array(total);
  let p = 0, semente = 1;
  const aleatorio = () => { semente = (semente * 16807) % 2147483647; return semente / 2147483647 - 0.5; };
  for (const [tipo, s] of partes) {
    const n = Math.round(s * TAXA);
    for (let i = 0; i < n; i++) x[p + i] = (tipo === "fala" ? fala * Math.sin((2 * Math.PI * 220 * (p + i)) / TAXA) : 0) + ruido * aleatorio();
    p += n;
  }
  return x;
}
const pico = (x: Float32Array) => x.reduce((m, v) => Math.max(m, Math.abs(v)), 0);

describe("limparVoz", () => {
  it("corta o silêncio das pontas, encurta a pausa longa e mantém a curta", () => {
    const x = sinal([["pausa", 2], ["fala", 3], ["pausa", 0.4], ["fala", 2], ["pausa", 3], ["fala", 2], ["pausa", 2]]);
    const l = limparVoz(x, TAXA);
    expect(l.semFala).toBe(false);
    expect(l.antes).toBeCloseTo(14.4, 1);
    // 7 s de fala + pausa curta (0,4) + pausa longa encurtada (~0,5) + margens (0,2 + 0,3) − emenda.
    expect(l.depois).toBeGreaterThan(8.3);
    expect(l.depois).toBeLessThan(8.5);
  });

  it("leva o pico a −1 dBFS, com ganho limitado a +20 dB", () => {
    const l = limparVoz(sinal([["fala", 2]], 0.1), TAXA);
    expect(pico(l.amostras)).toBeCloseTo(10 ** (-1 / 20), 2);
    const baixo = limparVoz(sinal([["fala", 2]], 0.01, 0.0001), TAXA);
    expect(baixo.ganhoDb).toBeLessThanOrEqual(20);
  });

  it("mede o barulho de fundo", () => {
    expect(limparVoz(sinal([["pausa", 1], ["fala", 2], ["pausa", 1]], 0.3, 0.001), TAXA).folgaDb).toBeGreaterThan(30);
    expect(limparVoz(sinal([["pausa", 1], ["fala", 2], ["pausa", 1]], 0.3, 0.2), TAXA).folgaDb).toBeLessThan(20);
  });

  it("fala contínua ou fundo barulhento: não corta nada, só filtra e ajusta o volume", () => {
    const corrida = limparVoz(sinal([["fala", 3]], 0.2), TAXA);
    expect(corrida.semFala).toBe(false);
    expect(corrida.depois).toBeCloseTo(3, 2);
    const barulho = limparVoz(sinal([["pausa", 1], ["fala", 2], ["pausa", 1]], 0.3, 0.2), TAXA);
    expect(barulho.depois).toBeCloseTo(4, 2);
  });

  it("sem fala devolve o áudio como veio", () => {
    const x = new Float32Array(TAXA * 2);
    const l = limparVoz(x, TAXA);
    expect(l.semFala).toBe(true);
    expect(l.amostras).toBe(x);
  });

  it("passa-alta tira o DC e deixa a voz", () => {
    const dc = passaAlta(new Float32Array(TAXA).fill(0.5), TAXA);
    expect(Math.abs(dc[TAXA - 1])).toBeLessThan(0.001);
    expect(pico(passaAlta(sinal([["fala", 1]]), TAXA).subarray(TAXA / 2))).toBeGreaterThan(0.28);
  });

  it("emenda sem salto: nenhuma amostra pula mais que a própria fala permite", () => {
    const l = limparVoz(sinal([["fala", 1], ["pausa", 2], ["fala", 1]]), TAXA);
    let salto = 0;
    for (let i = 1; i < l.amostras.length; i++) salto = Math.max(salto, Math.abs(l.amostras[i] - l.amostras[i - 1]));
    // Seno de 220 Hz no pico −1 dBFS sobe no máximo ~0,08 por amostra a 16 kHz.
    expect(salto).toBeLessThan(0.1);
  });
});

describe("frasesDaLimpeza", () => {
  const base = { antes: 60, depois: 52.3, ruidoDb: -70, folgaDb: 40, ganhoDb: 6, semFala: false };
  it("conta o que fez", () => {
    expect(frasesDaLimpeza(base)).toEqual({ feito: "Áudio limpo: tirei 7,7 s de silêncio e aumentei o volume.", aviso: "" });
    expect(frasesDaLimpeza({ ...base, depois: 59.9, ganhoDb: 1 }).feito).toBe("");
  });
  it("avisa barulho e áudio sem fala", () => {
    expect(frasesDaLimpeza({ ...base, folgaDb: 12 }).aviso).toMatch(/barulho de fundo/);
    expect(frasesDaLimpeza({ ...base, semFala: true }).aviso).toMatch(/achar a fala/);
  });
});
