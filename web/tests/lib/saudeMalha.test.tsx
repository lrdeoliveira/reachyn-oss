import { renderHook, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { lerSaudeMalha, saudeDe } from "@/lib/saudeMalha";

const resp = (corpo: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: async () => corpo }) as Response;

describe("lerSaudeMalha", () => {
  it("200 saudável devolve gerador, render e nuvem", async () => {
    expect(await lerSaudeMalha(async () => resp({ ok: true, render: true, nuvem: ["tripo"] }))).toEqual({ falhou: false, estado: "pronto", gerador: true, render: true, nuvem: ["tripo"] });
  });

  it("200 com gerador desligado NÃO é falha", async () => {
    expect(await lerSaudeMalha(async () => resp({ ok: false, render: false, nuvem: [] }))).toEqual({ falhou: false, estado: "desligado", gerador: false, render: false, nuvem: [] });
  });

  it("estado explícito do console: pronto, desligado e indisponivel", async () => {
    expect(await lerSaudeMalha(async () => resp({ ok: true, estado: "pronto", render: false, nuvem: [] }))).toMatchObject({ falhou: false, estado: "pronto", gerador: true });
    expect(await lerSaudeMalha(async () => resp({ ok: false, estado: "desligado", render: true, nuvem: [] }))).toMatchObject({ falhou: false, estado: "desligado", gerador: false, render: true });
    expect(await lerSaudeMalha(async () => resp({ ok: false, estado: "indisponivel", render: false, nuvem: [] }))).toMatchObject({ falhou: false, estado: "indisponivel", gerador: false });
  });

  it("5xx vira falha, não 'saudável' nem 'desligado'", async () => {
    expect(await lerSaudeMalha(async () => resp({ ok: true }, 503))).toEqual({ falhou: true });
  });

  it("erro de rede e corpo fora do formato viram falha", async () => {
    expect(await lerSaudeMalha(async () => { throw new TypeError("Failed to fetch"); })).toEqual({ falhou: true });
    expect(saudeDe(null)).toEqual({ falhou: true });
    expect(saudeDe([1])).toEqual({ falhou: true });
  });
});

describe("useSaudeMalha", () => {
  async function montar(corpo: unknown, status = 200) {
    vi.resetModules();
    const sfetch = vi.fn(async () => resp(corpo, status));
    vi.doMock("@/lib/api", () => ({ sfetch }));
    const { useSaudeMalha } = await import("@/lib/hooks/useSaudeMalha");
    return { sfetch, ...renderHook(() => useSaudeMalha()) };
  }

  it("falha na leitura (5xx) marca indisponível e mantém o gerador desligado sem quebrar", async () => {
    const { result } = await montar({ message: "x" }, 502);
    await waitFor(() => expect(result.current.indisponivel).toBe(true));
    expect(result.current.gerador).toBe(false);
    expect(result.current.desligado).toBe(false);
    vi.doUnmock("@/lib/api");
  });

  it("estado pronto: gerador ligado, sem aviso", async () => {
    const { result, sfetch } = await montar({ ok: true, estado: "pronto", render: true, nuvem: [] });
    await waitFor(() => expect(result.current.gerador).toBe(true));
    expect(result.current.indisponivel).toBe(false);
    expect(result.current.desligado).toBe(false);
    expect(sfetch).toHaveBeenCalledTimes(1);
    vi.doUnmock("@/lib/api");
  });

  it("estado desligado: não é falha e NÃO tenta de novo", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const { result, sfetch } = await montar({ ok: false, estado: "desligado", render: true, nuvem: [] });
    await waitFor(() => expect(result.current.desligado).toBe(true));
    expect(result.current.indisponivel).toBe(false);
    expect(result.current.gerador).toBe(false);
    await vi.advanceTimersByTimeAsync(120_000);
    expect(sfetch).toHaveBeenCalledTimes(1);
    vi.useRealTimers();
    vi.doUnmock("@/lib/api");
  });

  it("estado indisponivel (200): marca indisponível e tenta de novo com recuo", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const { result, sfetch } = await montar({ ok: false, estado: "indisponivel", render: false, nuvem: [] });
    await waitFor(() => expect(result.current.indisponivel).toBe(true));
    expect(result.current.desligado).toBe(false);
    expect(result.current.gerador).toBe(false);
    await vi.advanceTimersByTimeAsync(120_000);
    expect(sfetch.mock.calls.length).toBeGreaterThan(1);
    vi.useRealTimers();
    vi.doUnmock("@/lib/api");
  });
});
