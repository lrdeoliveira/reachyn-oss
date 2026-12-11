import { describe, expect, it } from "vitest";
import { agrupar, type Palavra } from "@/lib/acabamento/camadas";

/** Palavras em sequência, 0,3 s cada, sem pausa. */
const fala = (texto: string): Palavra[] =>
  texto.split(" ").map((t, i) => ({ texto: t, inicio: i * 0.3, fim: i * 0.3 + 0.28 }) as Palavra);
const blocos = (texto: string) => agrupar(fala(texto)).map((b) => b.map((p) => p.texto).join(" "));

describe("agrupar (blocos da legenda)", () => {
  // Visto em produção em 2026-12-11: "O PLANO CUSTA R$" / "1.500 POR ANO, COM".
  it("não separa o símbolo de moeda do número", () => {
    expect(blocos("O plano custa R$ 1.500 por ano")).toEqual(["O plano custa R$ 1.500", "por ano"]);
  });

  it("não deixa preposição curta pendurada no fim do bloco", () => {
    expect(blocos("Ela saiu cedo com o time inteiro hoje")[0]).toBe("Ela saiu cedo com o");
  });

  it("continua fechando em 4 palavras no caso comum e em fim de frase", () => {
    expect(blocos("um dois. três quatro cinco seis sete")).toEqual(["um dois.", "três quatro cinco seis", "sete"]);
  });

  it("pausa longa fecha o bloco mesmo depois de palavra presa", () => {
    const p = fala("O plano custa R$ 1.500");
    p[4] = { ...p[4], inicio: 5, fim: 5.3 };
    expect(agrupar(p).map((b) => b.length)).toEqual([4, 1]);
  });
});
