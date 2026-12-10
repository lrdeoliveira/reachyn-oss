import { renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { usePolling } from "@/lib/hooks/usePolling";

beforeEach(() => { vi.useFakeTimers(); });
afterEach(() => { vi.useRealTimers(); });

describe("usePolling", () => {
  it("consulta no intervalo e para quando a função devolve true", async () => {
    const fn = vi.fn().mockResolvedValueOnce(false).mockResolvedValueOnce(true);
    renderHook(() => usePolling(fn, { interval: 1000, enabled: true }));
    expect(fn).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(1000);
    await vi.advanceTimersByTimeAsync(1000);
    await vi.advanceTimersByTimeAsync(5000);
    expect(fn).toHaveBeenCalledTimes(2);
  });

  it("erro na consulta não mata o laço", async () => {
    const fn = vi.fn().mockRejectedValueOnce(new Error("rede")).mockResolvedValue(false);
    renderHook(() => usePolling(fn, { interval: 500, enabled: true }));
    await vi.advanceTimersByTimeAsync(1600);
    expect(fn).toHaveBeenCalledTimes(3);
  });

  it("para ao desmontar e não roda desligado", async () => {
    const fn = vi.fn().mockResolvedValue(false);
    const { unmount, rerender } = renderHook(({ on }) => usePolling(fn, { interval: 500, enabled: on }), { initialProps: { on: false } });
    await vi.advanceTimersByTimeAsync(2000);
    expect(fn).not.toHaveBeenCalled();
    rerender({ on: true });
    await vi.advanceTimersByTimeAsync(600);
    unmount();
    await vi.advanceTimersByTimeAsync(5000);
    expect(fn).toHaveBeenCalledTimes(1);
  });

  it("estourado o prazo avisa uma vez e para", async () => {
    const fn = vi.fn().mockResolvedValue(false);
    const onTimeout = vi.fn();
    renderHook(() => usePolling(fn, { interval: 1000, enabled: true, timeoutMs: 2500, onTimeout }));
    await vi.advanceTimersByTimeAsync(10000);
    expect(onTimeout).toHaveBeenCalledTimes(1);
    expect(fn).toHaveBeenCalledTimes(3);
  });
});
