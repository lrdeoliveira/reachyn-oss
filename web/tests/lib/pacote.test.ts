import { describe, expect, it } from "vitest";
import { motivoSemCapitulos, partirHorarios, partirLista, ROTULO_REGRA } from "@/lib/pacote";

describe("pacote: funções puras", () => {
  it("partirLista aceita vírgula, quebra de linha e hashtags coladas, sem repetir", () => {
    expect(partirLista("mar, ciência,\nMar , ")).toEqual(["mar", "ciência"]);
    expect(partirLista("#MarSalgado #ciencia #marsalgado")).toEqual(["MarSalgado", "ciencia"]);
    expect(partirLista("a, b", "#")).toEqual(["#a", "#b"]);
  });

  it("partirHorarios só aceita HH:MM válido, ordena e completa o zero", () => {
    expect(partirHorarios("19:00, 9:30 25:00 meio-dia 12:00 19:00")).toEqual(["09:30", "12:00", "19:00"]);
    expect(partirHorarios("")).toEqual([]);
  });

  it("explica por que não há capítulos e nomeia cada regra", () => {
    expect(motivoSemCapitulos("vertical")).toMatch(/vertical/);
    expect(motivoSemCapitulos("poucas_cenas")).toMatch(/3 capítulos/);
    expect(motivoSemCapitulos("")).toBe("");
    expect(Object.keys(ROTULO_REGRA).sort()).toEqual(["estatico", "fonte", "mesmo_tipo", "silencio"]);
  });
});
