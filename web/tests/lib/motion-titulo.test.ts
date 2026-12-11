import { describe, expect, it } from "vitest";
import { linhasDoTitulo, telaEstaticaPrompt } from "@/lib/motion";

// Texto na tela do Motion (2026-12-11): vai por código por cima do clipe; a tela sai sem letras.
describe("texto na tela do Motion", () => {
  it("usa só as duas primeiras linhas, sem espaços sobrando", () => {
    expect(linhasDoTitulo("  Do clique   à porta \n\n em 24 horas \n terceira")).toEqual(["Do clique à porta", "em 24 horas"]);
  });
  it("com título, a tela é pedida sem texto", () => {
    expect(telaEstaticaPrompt("entrega", "camadas", [], true)).toContain("Draw NO text");
    expect(telaEstaticaPrompt("entrega", "camadas", [], false)).not.toContain("Draw NO text");
  });
});
