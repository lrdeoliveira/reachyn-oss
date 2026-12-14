import { describe, expect, it, vi } from "vitest";
import { acompanharComRecuo, atrasoDoRecuo } from "@/lib/recuo";

describe("atrasoDoRecuo", () => {
  it("dobra a cada falha e respeita o teto", () => {
    expect([1, 2, 3, 4, 5, 6].map((n) => atrasoDoRecuo(n))).toEqual([2000, 4000, 8000, 16000, 30000, 30000]);
    expect(atrasoDoRecuo(0)).toBe(2000);
  });
});

describe("acompanharComRecuo (consulta da malha)", () => {
  const base = () => ({ esperar: vi.fn(async (_ms: number) => {}), vivo: () => true });

  it("erro de transporte NÃO encerra: tenta de novo e só decide numa leitura válida", async () => {
    const leituras = [{ ok: false as const }, { ok: false as const }, { ok: true as const, valor: "gerando" }, { ok: true as const, valor: null }];
    const aoFalhar = vi.fn();
    const aoVoltar = vi.fn();
    const o = base();
    const fim = await acompanharComRecuo<string | null, string | null>({
      ...o,
      ler: async () => leituras.shift()!,
      decidir: (v) => (v === "gerando" ? undefined : v),
      aoFalhar,
      aoVoltar,
    });
    expect(fim).toBeNull(); // malha pronta (status limpo) — não "sumiu", não "falhou"
    expect(aoFalhar).toHaveBeenCalledTimes(2);
    expect(aoFalhar).toHaveBeenLastCalledWith(2);
    expect(aoVoltar).toHaveBeenCalledTimes(1);
    // recuo crescente nas falhas, e volta ao intervalo normal depois da leitura válida
    expect(o.esperar.mock.calls.map((c) => c[0])).toEqual([5000, 5000, 10000, 5000]);
  });

  it("falhas não consomem o limite de leituras válidas", async () => {
    let i = 0;
    const fim = await acompanharComRecuo<string, string>({
      ...base(),
      maxLeituras: 2,
      ler: async () => (i++ < 5 ? { ok: false } : { ok: true, valor: "gerando" }),
      decidir: () => undefined,
    });
    expect(fim).toBe("timeout");
    expect(i).toBe(7); // 5 falhas + 2 leituras válidas
  });

  it("para quando a tela sai (vivo = false)", async () => {
    let vivo = true;
    const fim = await acompanharComRecuo<string, string>({
      esperar: async () => { vivo = false; },
      vivo: () => vivo,
      ler: async () => ({ ok: false }),
      decidir: () => undefined,
    });
    expect(fim).toBe("cancelado");
  });
});
