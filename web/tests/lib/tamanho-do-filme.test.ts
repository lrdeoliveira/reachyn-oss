import { describe, expect, it } from "vitest";
import { cenasDoFilme, fraseDoFilme } from "@/lib/tamanhoDoFilme";

describe("tamanho do filme → cenas", () => {
  it("divide o tamanho pela duração da cena", () => {
    expect(cenasDoFilme(30, 5)).toBe(6);
    expect(cenasDoFilme(45, 6)).toBe(8);
    expect(cenasDoFilme(60, 10)).toBe(6);
    expect(cenasDoFilme(90, 8)).toBe(11);
  });
  it("respeita o limite de 2 a 12 cenas", () => {
    expect(cenasDoFilme(15, 10)).toBe(2);
    expect(cenasDoFilme(90, 5)).toBe(12);
  });
  it("avisa quando o filme sai mais curto que o pedido", () => {
    expect(fraseDoFilme(30, 5)).toBe("6 cenas de 5 s ≈ 30 s");
    expect(fraseDoFilme(90, 5)).toContain("máximo é 12 cenas");
  });
});
