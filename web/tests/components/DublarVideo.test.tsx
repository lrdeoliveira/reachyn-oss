import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { DublarVideo } from "@/components/acabamento/DublarVideo";

const { sfetch } = vi.hoisted(() => ({
  sfetch: vi.fn(),
}));

vi.mock("@/lib/api", async (orig) => ({
  ...(await orig<typeof import("@/lib/api")>()),
  sfetch,
}));

function respostaJson(body: unknown, ok = true, status = 200): Response {
  return {
    ok,
    status,
    json: async () => body,
  } as Response;
}

const IDIOMAS = { ok: true, languages: ["English", "Spanish", "French", "Portuguese"] };
const GALERIA = {
  ok: true,
  items: [
    { id: "v1", kind: "video", url: "https://cdn.example/lancamento.mp4", keyword: "Vídeo de lançamento", scene: null },
    { id: "i1", kind: "image", url: "https://cdn.example/capa.png", keyword: "Capa", scene: null },
  ],
};

describe("DublarVideo", () => {
  beforeEach(() => {
    sfetch.mockReset();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it("carrega idiomas e vídeos da galeria, filtra idioma e mantém white-label", async () => {
    sfetch.mockImplementation(async (path: string) => {
      if (path === "/api/studio/dublagem/idiomas") return respostaJson(IDIOMAS);
      if (path === "/api/media/list") return respostaJson(GALERIA);
      return respostaJson({}, false, 404);
    });

    const { container } = render(<DublarVideo />);

    expect(await screen.findByLabelText("Idioma de destino")).toBeInTheDocument();
    expect(await screen.findByText("Vídeo de lançamento")).toBeInTheDocument();
    expect(container.textContent).not.toMatch(/heygen/i);

    fireEvent.change(screen.getByLabelText("Buscar idioma"), { target: { value: "span" } });
    expect(screen.getByLabelText("Idioma de destino")).toHaveValue("Spanish");
  });

  it("trata erro ao carregar idiomas e permite tentar novamente", async () => {
    let tentativas = 0;
    sfetch.mockImplementation(async (path: string) => {
      if (path === "/api/studio/dublagem/idiomas") {
        tentativas += 1;
        if (tentativas === 1) return respostaJson({ ok: false, error: "Falha ao listar idiomas" }, false, 500);
        return respostaJson(IDIOMAS);
      }
      if (path === "/api/media/list") return respostaJson(GALERIA);
      return respostaJson({}, false, 404);
    });

    render(<DublarVideo />);
    expect(await screen.findByText("Falha ao listar idiomas")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Tentar de novo" }));
    expect(await screen.findByLabelText("Idioma de destino")).toBeInTheDocument();
    expect(tentativas).toBe(2);
  });

  it("envia dublagem, faz polling até concluir e mostra vídeo + links SRT e VTT", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    let polls = 0;
    sfetch.mockImplementation(async (path: string, init?: RequestInit) => {
      if (path === "/api/studio/dublagem/idiomas") return respostaJson(IDIOMAS);
      if (path === "/api/media/list") return respostaJson(GALERIA);
      if (path === "/api/studio/dublagem" && init?.method === "POST") {
        return respostaJson({ ok: true, jobId: "dub-456", status: "queued" });
      }
      if (path === "/api/studio/dublagem/dub-456") {
        polls += 1;
        if (polls === 1) return respostaJson({ status: "processing" });
        return respostaJson({
          status: "done",
          url: "https://cdn.example/dublado.mp4",
          srtUrl: "https://cdn.example/dublado.srt",
          vttUrl: "https://cdn.example/dublado.vtt",
        });
      }
      return respostaJson({}, false, 404);
    });

    const { container } = render(<DublarVideo />);
    expect(await screen.findByText("Vídeo de lançamento")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: /Vídeo de lançamento/ }));
    fireEvent.change(screen.getByLabelText("Idioma de destino"), { target: { value: "Spanish" } });
    fireEvent.click(screen.getByRole("button", { name: "Alta precisão labial · 70 créditos" }));
    fireEvent.change(screen.getByLabelText("Título da dublagem"), { target: { value: "Lançamento ES" } });

    fireEvent.click(screen.getByRole("button", { name: "Dublar com lip sync" }));

    await waitFor(() => {
      const postCall = sfetch.mock.calls.find(([p, i]) => p === "/api/studio/dublagem" && i?.method === "POST");
      expect(postCall).toBeTruthy();
      expect(JSON.parse(String(postCall?.[1]?.body))).toEqual({
        videoUrl: "https://cdn.example/lancamento.mp4",
        outputLanguage: "Spanish",
        mode: "precision",
        title: "Lançamento ES",
      });
    });

    await act(async () => {
      await vi.advanceTimersByTimeAsync(4000);
    });
    expect(polls).toBe(1);

    await act(async () => {
      await vi.advanceTimersByTimeAsync(4000);
    });
    expect(polls).toBe(2);

    const videos = container.querySelectorAll("video");
    const resultado = Array.from(videos).find((v) => v.getAttribute("src") === "https://cdn.example/dublado.mp4");
    expect(resultado).toBeTruthy();
    expect(screen.getByRole("link", { name: /Baixar SRT/ })).toHaveAttribute("href", "https://cdn.example/dublado.srt");
    expect(screen.getByRole("link", { name: /Baixar VTT/ })).toHaveAttribute("href", "https://cdn.example/dublado.vtt");

    // Confirma que o intervalo parou
    await act(async () => {
      await vi.advanceTimersByTimeAsync(8000);
    });
    expect(polls).toBe(2);
  });

  it("exibe erro quando o polling retorna status failed", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    sfetch.mockImplementation(async (path: string, init?: RequestInit) => {
      if (path === "/api/studio/dublagem/idiomas") return respostaJson(IDIOMAS);
      if (path === "/api/media/list") return respostaJson(GALERIA);
      if (path === "/api/studio/dublagem" && init?.method === "POST") {
        return respostaJson({ ok: true, jobId: "dub-err", status: "queued" });
      }
      if (path === "/api/studio/dublagem/dub-err") {
        return respostaJson({ status: "failed", error: "Áudio sem fala detectada" });
      }
      return respostaJson({}, false, 404);
    });

    render(<DublarVideo />);
    expect(await screen.findByLabelText("URL do vídeo")).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText("URL do vídeo"), { target: { value: "https://cdn.example/mudo.mp4" } });
    fireEvent.click(screen.getByRole("button", { name: "Dublar com lip sync" }));

    await act(async () => {
      await vi.advanceTimersByTimeAsync(4000);
    });

    expect(await screen.findByText("Áudio sem fala detectada")).toBeInTheDocument();
  });
});
