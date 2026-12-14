import { describe, expect, it } from "vitest";
import { fraseDoEvento } from "@/components/piloto/historico";

const nomes = { roteiro: "Escrevendo o roteiro", aguardando_roteiro: "Roteiro para aprovar", agendada: "Agendado" };

describe("fraseDoEvento", () => {
  it("troca de etapa usa os nomes do servidor", () => {
    expect(fraseDoEvento({ em: "2026-12-13T10:00:00Z", tipo: "estado", de: "roteiro", para: "aguardando_roteiro" }, nomes))
      .toBe("Escrevendo o roteiro → Roteiro para aprovar");
    expect(fraseDoEvento({ em: "x", tipo: "estado", para: "tema", texto: "Peça aberta" }, nomes)).toBe("Peça aberta");
  });

  it("decisão mostra quem decidiu", () => {
    expect(fraseDoEvento({ em: "x", tipo: "decisao", texto: "Roteiro aprovado", quem: "Ana" }, nomes)).toBe("Roteiro aprovado (Ana)");
  });

  it("Agenda por formato com o motivo da falha", () => {
    expect(fraseDoEvento({ em: "x", tipo: "agenda", formato: "9:16", de: "agendada", para: "falhou", texto: "A publicação falhou: token" }, nomes))
      .toBe("Vertical: falhou — A publicação falhou: token");
    expect(fraseDoEvento({ em: "x", tipo: "agenda", formato: "16:9", para: "parcial" }, nomes)).toBe("Horizontal: publicado em parte");
  });

  it("gasto e erro", () => {
    expect(fraseDoEvento({ em: "x", tipo: "gasto", creditos: 12 }, nomes)).toBe("Gastou 12 créditos");
    expect(fraseDoEvento({ em: "x", tipo: "erro", texto: "sem saldo" }, nomes)).toBe("Erro: sem saldo");
  });
});

import { fraseDaPrevisao } from "@/components/piloto/tipos";

describe("fraseDaPrevisao", () => {
  it("soma os formatos e avisa das cenas em card grátis", () => {
    const f = fraseDaPrevisao({ total: 100, incompleta: false, por_formato: {
      "9:16": { cenas: 3, cards: 1, clipes: 2, quadros: 3, trilha: 0, total: 50 },
      "16:9": { cenas: 3, cards: 1, clipes: 2, quadros: 3, trilha: 0, total: 50 } } });
    expect(f).toContain("cerca de 100 créditos");
    expect(f).toContain("2 cenas saem como card animado, sem custo");
  });
  it("avisa quando falta preço", () => {
    expect(fraseDaPrevisao({ total: 0, incompleta: true, por_formato: {} })).toContain("pode ser maior");
  });
});
