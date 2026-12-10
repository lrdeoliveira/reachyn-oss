import { beforeEach, describe, expect, it, vi } from "vitest";
import { consumeSsoCode, getActiveTenant, getToken, setActiveTenant, setToken, sfetch } from "@/lib/api";

const resposta = (corpo: unknown, ok = true, status = 200) => ({ ok, status, json: async () => corpo }) as Response;

beforeEach(() => {
  setToken("");
  setActiveTenant(null);
  document.cookie = "XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT";
  window.history.replaceState({}, "", "/");
});

describe("sessão do Studio", () => {
  it("o token do acesso fica só na memória: nada em localStorage nem sessionStorage", () => {
    setToken("segredo-de-teste");
    expect(getToken()).toBe("segredo-de-teste");
    const guardado = JSON.stringify({ ...localStorage }) + JSON.stringify({ ...sessionStorage }) + document.cookie;
    expect(guardado).not.toContain("segredo-de-teste");
  });

  it("o código de acesso da URL é trocado pelo token e some da barra de endereço, mantendo o resto", async () => {
    window.history.replaceState({}, "", "/video?code=abc123&modo=clipe");
    const f = vi.spyOn(globalThis, "fetch").mockResolvedValue(resposta({ token: "tok" }));
    await consumeSsoCode();
    expect(f).toHaveBeenCalledWith(expect.stringContaining("/api/studio/sso-exchange"), expect.objectContaining({ method: "POST", body: JSON.stringify({ code: "abc123" }) }));
    expect(getToken()).toBe("tok");
    expect(window.location.search).toBe("?modo=clipe");
  });

  it("o código some da URL mesmo quando a troca falha", async () => {
    window.history.replaceState({}, "", "/?code=ruim");
    vi.spyOn(globalThis, "fetch").mockRejectedValue(new Error("rede"));
    await consumeSsoCode();
    expect(window.location.search).toBe("");
    expect(getToken()).toBe("");
  });

  it("a marca ativa sobrevive à recarga e vai no cabeçalho de toda chamada", async () => {
    setActiveTenant(7);
    expect(localStorage.getItem("reachyn.activeTenant")).toBe("7");
    expect(getActiveTenant()).toBe("7");
    setToken("tok");
    const f = vi.spyOn(globalThis, "fetch").mockResolvedValue(resposta({}));
    await sfetch("/api/gen-models?kind=video");
    const init = f.mock.calls[0][1] as RequestInit;
    expect(init.headers).toMatchObject({ "X-Tenant-Id": "7", Authorization: "Bearer tok" });
    expect(init.credentials).toBe("include");
    expect(init.cache).toBe("no-store");
  });

  it("alteração sem token leva a proteção contra requisição forjada; leitura não", async () => {
    document.cookie = "XSRF-TOKEN=xyz%3D";
    const f = vi.spyOn(globalThis, "fetch").mockResolvedValue(resposta({}));
    await sfetch("/api/drafts", { method: "POST", body: "{}" });
    expect((f.mock.calls[0][1] as RequestInit).headers).toMatchObject({ "X-XSRF-TOKEN": "xyz=", "Content-Type": "application/json" });
    await sfetch("/api/drafts");
    expect((f.mock.calls[1][1] as RequestInit).headers).not.toHaveProperty("X-XSRF-TOKEN");
  });

  it("geração concluída avisa o saldo; leitura e falha não", async () => {
    setToken("tok");
    const aviso = vi.fn();
    window.addEventListener("reachyn:credits", aviso);
    const f = vi.spyOn(globalThis, "fetch").mockResolvedValue(resposta({}));
    await sfetch("/api/studio/video", { method: "POST", body: "{}" });
    expect(aviso).toHaveBeenCalledTimes(1);
    await sfetch("/api/studio/video");
    f.mockResolvedValue(resposta({}, false, 402));
    await sfetch("/api/studio/video", { method: "POST", body: "{}" });
    expect(aviso).toHaveBeenCalledTimes(1);
    window.removeEventListener("reachyn:credits", aviso);
  });

  it("sessão expirada (401) avisa a tela uma única vez; a checagem inicial de sessão não conta", async () => {
    const expirou = vi.fn();
    window.addEventListener("reachyn:sessao-expirada", expirou);
    const f = vi.spyOn(globalThis, "fetch").mockResolvedValue(resposta({ message: "Unauthenticated." }, false, 401));
    await sfetch("/api/me");
    expect(expirou).not.toHaveBeenCalled();
    await sfetch("/api/studio/draft?id=1");
    await sfetch("/api/gen-models?kind=video");
    expect(expirou).toHaveBeenCalledTimes(1);
    expect(f).toHaveBeenCalledTimes(3);
    window.removeEventListener("reachyn:sessao-expirada", expirou);
  });
});
