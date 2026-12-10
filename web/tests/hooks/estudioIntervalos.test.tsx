import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useIntervalos } from "@/components/studio/useIntervalos";
import { JobCenterProvider, useJobs } from "@/lib/jobs";
import { ToastProvider } from "@/components/ui/Toast";

beforeEach(() => { window.localStorage.clear(); vi.useFakeTimers(); });
afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks(); });

describe("useIntervalos (acompanhamentos do Estúdio)", () => {
  it("roda no intervalo e para TODOS ao sair da tela", () => {
    const a = vi.fn();
    const b = vi.fn();
    const { result, unmount } = renderHook(() => useIntervalos());
    result.current(a, 1000);
    result.current(b, 4000);
    vi.advanceTimersByTime(4000);
    expect(a).toHaveBeenCalledTimes(4);
    expect(b).toHaveBeenCalledTimes(1);
    unmount();
    vi.advanceTimersByTime(20000);
    expect(a).toHaveBeenCalledTimes(4);
    expect(b).toHaveBeenCalledTimes(1);
  });

  it("devolve o id: quem chamou ainda pode parar o seu antes", () => {
    const a = vi.fn();
    const { result } = renderHook(() => useIntervalos());
    const id = result.current(a, 1000);
    vi.advanceTimersByTime(2000);
    window.clearInterval(id);
    vi.advanceTimersByTime(5000);
    expect(a).toHaveBeenCalledTimes(2);
  });

  it("para o intervalo e chama onCancel quando a tarefa é cancelada pela Central", async () => {
    vi.spyOn(globalThis, "fetch").mockResolvedValue(
      new Response(JSON.stringify({ ok: true, cancelados: [77] }), { status: 200, headers: { "Content-Type": "application/json" } }),
    );
    const wrapper = ({ children }: { children: React.ReactNode }) => (
      <ToastProvider><JobCenterProvider>{children}</JobCenterProvider></ToastProvider>
    );
    const { result } = renderHook(() => ({ intervalo: useIntervalos(), jobs: useJobs() }), { wrapper });
    const tick = vi.fn();
    const onCancel = vi.fn();
    let jobId = "";
    act(() => {
      jobId = result.current.jobs.registerJob({ type: "draft-media", label: "🎬 Vídeo — teste", href: "/galeria", draftId: 77, baseline: 0 });
      result.current.intervalo(tick, 1000, { jobId, onCancel });
    });
    vi.advanceTimersByTime(2000);
    expect(tick).toHaveBeenCalledTimes(2);

    await act(async () => { await result.current.jobs.cancelar([jobId]); });
    expect(onCancel).toHaveBeenCalledTimes(1);
    vi.advanceTimersByTime(10000);
    expect(tick).toHaveBeenCalledTimes(2);
  });
});
