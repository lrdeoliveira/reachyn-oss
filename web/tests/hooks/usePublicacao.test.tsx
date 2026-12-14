import { act, renderHook, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const sfetch = vi.fn();
vi.mock("@/lib/api", () => ({ sfetch: (...a: unknown[]) => sfetch(...a) }));
vi.mock("@/components/ui/Dialogo", () => ({ confirmar: () => Promise.resolve(true) }));

import { usePublicacao } from "@/components/studio/usePublicacao";

const json = (corpo: unknown, status = 200) => new Response(JSON.stringify(corpo), { status, headers: { "Content-Type": "application/json" } });
const conta = (platform: string) => ({ platform, name: platform });
const conexoes = { ok: true, accounts: [], connections: [], networks: [], profiles: [
  { id: "1", name: "Perfil A", is_default: true, accounts: [conta("instagram")] },
  { id: "2", name: "Perfil B", is_default: false, accounts: [conta("instagram")] },
] };

function montar() {
  const setBusy = vi.fn();
  const setMsg = vi.fn();
  const h = renderHook(() => usePublicacao({ step: "publish", draftId: "9", keyword: "tema", texts: { instagram: "legenda" }, pubPlatforms: ["instagram"], setBusy, setMsg }));
  return { ...h, setBusy, setMsg };
}

beforeEach(() => { sfetch.mockReset(); });
afterEach(() => { vi.useRealTimers(); });

/** Rotas padrão: conexões e nota do título; o resto cada teste define. */
function rotas(extra: (url: string, init?: RequestInit) => Response | Promise<Response> | undefined) {
  sfetch.mockImplementation(async (url: string, init?: RequestInit) => {
    const r = extra(url, init);
    if (r !== undefined) return r;
    if (url.startsWith("/api/connections")) return json(conexoes);
    if (url.startsWith("/api/studio/title-score")) return json({ ok: false });
    throw new Error("rota sem mock: " + url);
  });
}

describe("usePublicacao — queda de rede no envio", () => {
  it("fetch rejeitado e o servidor sem o envio: confere o estado, libera o botão e diz que nada saiu", async () => {
    rotas((url) => {
      if (url === "/api/studio/submit") throw new TypeError("Failed to fetch");
      if (url.startsWith("/api/studio/publish-status")) return json({ ok: true, publish: null });
    });
    const { result, setBusy, setMsg } = montar();
    await waitFor(() => expect(result.current.selectedProfiles).toEqual(["1"]));

    await act(async () => { await result.current.publicar(); });

    expect(sfetch.mock.calls.some(([u]) => String(u).startsWith("/api/studio/publish-status"))).toBe(true); // consultou antes de liberar
    expect(setBusy).toHaveBeenLastCalledWith(null); // botão liberado
    expect(setMsg).toHaveBeenLastCalledWith(expect.stringContaining("não chegou ao servidor"));
  });

  it("fetch rejeitado mas o servidor aceitou e está publicando: segue acompanhando até fechar", async () => {
    let consultas = 0;
    rotas((url) => {
      if (url === "/api/studio/submit") throw new TypeError("Failed to fetch");
      if (url.startsWith("/api/studio/publish-status")) {
        consultas++;
        // 1ª consulta (conferência): rodando · polling seguinte: terminou
        return consultas === 1
          ? json({ ok: true, publish: { state: "running" } })
          : json({ ok: true, publish: { state: "done", results: [{ platform: "instagram", ok: true }] }, published_deliveries: [{ profile_id: 1, platform: "instagram" }] });
      }
    });
    const { result, setBusy, setMsg } = montar();
    await waitFor(() => expect(result.current.selectedProfiles).toEqual(["1"]));
    vi.useFakeTimers({ shouldAdvanceTime: true });

    await act(async () => { await result.current.publicar(); });
    expect(setMsg).toHaveBeenLastCalledWith(expect.stringContaining("em andamento")); // ainda ocupado: sem liberar às cegas
    expect(setBusy).not.toHaveBeenLastCalledWith(null);

    await act(async () => { await vi.advanceTimersByTimeAsync(3500); });
    expect(setBusy).toHaveBeenLastCalledWith(null);
    expect(setMsg).toHaveBeenLastCalledWith(expect.stringContaining("Publicado"));
    expect(result.current.atendidos.map((d) => d.profile)).toEqual(["Perfil A"]); // a entrega voltou pra tela
  });

  it("5xx de gateway não é falha definitiva: confere o estado em vez de afirmar que falhou", async () => {
    rotas((url) => {
      if (url === "/api/studio/submit") return new Response("<html>Bad Gateway</html>", { status: 502 });
      if (url.startsWith("/api/studio/publish-status")) return json({ ok: true, publish: null });
    });
    const { result, setMsg } = montar();
    await waitFor(() => expect(result.current.selectedProfiles).toEqual(["1"]));
    await act(async () => { await result.current.publicar(); });
    expect(setMsg).toHaveBeenLastCalledWith(expect.stringContaining("não chegou ao servidor"));
  });

  it("recusa do servidor (422) é definitiva: mostra o erro sem consultar", async () => {
    rotas((url) => {
      if (url === "/api/studio/submit") return json({ ok: false, error: "Perfil não encontrado nesta marca: 7." }, 422);
    });
    const { result, setBusy, setMsg } = montar();
    await waitFor(() => expect(result.current.selectedProfiles).toEqual(["1"]));
    await act(async () => { await result.current.publicar(); });
    expect(setBusy).toHaveBeenLastCalledWith(null);
    expect(setMsg).toHaveBeenLastCalledWith("❌ Perfil não encontrado nesta marca: 7.");
    expect(sfetch.mock.calls.some(([u]) => String(u).startsWith("/api/studio/publish-status"))).toBe(false);
  });
});

describe("usePublicacao — destino por perfil", () => {
  it("entrega no perfil A não bloqueia o B: botão conta a rede e a autorização só alcança o A", async () => {
    rotas(() => undefined);
    const { result } = montar();
    await waitFor(() => expect(result.current.selectedProfiles).toEqual(["1"]));
    act(() => { result.current.carregarDoRascunho({ published_deliveries: [{ profile_id: 1, profile: "Perfil A", platform: "instagram" }] }); });
    act(() => { result.current.toggleProfile("2"); }); // A e B marcados

    expect(result.current.aEnviar).toEqual(["instagram"]); // habilitado: o B ainda não recebeu
    expect(result.current.atendidos.map((d) => d.profile)).toEqual(["Perfil A"]);

    let corpo: Record<string, unknown> = {};
    sfetch.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url === "/api/studio/submit") { corpo = JSON.parse(String(init?.body)); return json({ ok: false, error: "x" }, 422); }
      return json({ ok: false });
    });
    act(() => { result.current.setRepublicar(true); });
    await act(async () => { await result.current.publicar(); });
    expect(corpo.profiles).toEqual(["1", "2"]);
    expect(corpo.republish_destinos).toEqual([{ profile_id: 1, platform: "instagram" }]); // só o A
    expect(corpo).not.toHaveProperty("republish");
  });
});
