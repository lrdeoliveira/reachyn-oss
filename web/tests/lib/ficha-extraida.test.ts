import { describe, expect, it } from "vitest";
import { fichaMudou, respostaPerdida } from "@/lib/fichaExtraida";

describe("fichaExtraida", () => {
  it("detecta ficha nova gravada depois do 524", () => {
    expect(fichaMudou({ lock: "", bible: null }, { lock: "gato laranja", bible: { a: 1 } })).toBe(true);
  });
  it("não confunde com ficha igual ou ainda vazia", () => {
    expect(fichaMudou({ lock: "x", bible: { a: 1 } }, { lock: "x", bible: { a: 1 } })).toBe(false);
    expect(fichaMudou({ lock: "", bible: null }, { lock: "", bible: null })).toBe(false);
    expect(fichaMudou({ lock: "x" }, undefined)).toBe(false);
  });
  it("reextração que troca o lock conta como mudança", () => {
    expect(fichaMudou({ lock: "velho", bible: { a: 1 } }, { lock: "novo", bible: { a: 1 } })).toBe(true);
  });
  it("524 e corpo não-JSON são resposta perdida; 422 com JSON é recusa de verdade", () => {
    expect(respostaPerdida(524, false)).toBe(true);
    expect(respostaPerdida(200, false)).toBe(true);
    expect(respostaPerdida(502, true)).toBe(false);
    expect(respostaPerdida(422, true)).toBe(false);
    expect(respostaPerdida(402, true)).toBe(false);
  });
});
