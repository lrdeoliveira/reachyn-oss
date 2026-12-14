import { describe, expect, it } from "vitest";
import { listaDe, lerJsonOk, lerListaOk } from "@/lib/leituraJson";

const resp = (corpo: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: async () => corpo }) as Response;

describe("lerJsonOk", () => {
  it("200 devolve os dados", async () => {
    expect(await lerJsonOk(async () => resp([1]))).toEqual({ ok: true, dados: [1] });
  });

  it("503 com objeto de erro NÃO vira dado: é falha http", async () => {
    expect(await lerJsonOk(async () => resp({ message: "indisponível" }, 503))).toEqual({ ok: false, causa: "http", status: 503 });
  });

  it("falha de transporte vira causa rede, sem estourar", async () => {
    expect(await lerJsonOk(async () => { throw new TypeError("Failed to fetch"); })).toEqual({ ok: false, causa: "rede" });
  });

  it("200 com corpo que não é JSON vira formato", async () => {
    const r = { ok: true, status: 200, json: async () => { throw new SyntaxError("x"); } } as unknown as Response;
    expect(await lerJsonOk(async () => r)).toEqual({ ok: false, causa: "formato", status: 200 });
  });
});

describe("listaDe / lerListaOk", () => {
  it("aceita array puro e { data }", () => {
    expect(listaDe([1, 2])).toEqual([1, 2]);
    expect(listaDe({ data: [3] })).toEqual([3]);
  });

  it("objeto de erro não é lista (e portanto não é 'vazio')", () => {
    expect(listaDe({ message: "x" })).toBeNull();
    expect(listaDe(null)).toBeNull();
  });

  it("lista vazia VÁLIDA continua sendo ok com []", async () => {
    expect(await lerListaOk(async () => resp([]))).toEqual({ ok: true, dados: [] });
  });

  it("200 com objeto sem data é falha de formato, não lista vazia", async () => {
    expect(await lerListaOk(async () => resp({ ok: false }))).toEqual({ ok: false, causa: "formato" });
  });
});
