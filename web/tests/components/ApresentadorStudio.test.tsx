import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ApresentadorStudio } from "@/components/video/ApresentadorStudio";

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

const CATALOGO = {
  ok: true,
  avatars: [
    { id: "av-ana", name: "Ana Clara", gender: "female", default_voice_id: "v-pt", preview_image_url: "https://cdn.example/ana.jpg" },
    { id: "av-bruno", name: "Bruno Silva", gender: "male", default_voice_id: "v-en", preview_image_url: "https://cdn.example/bruno.jpg" },
  ],
  voices: [
    { voice_id: "v-pt", name: "Clara BR", language: "pt-BR", gender: "female", preview_audio_url: "https://cdn.example/clara.mp3" },
    { voice_id: "v-en", name: "John US", language: "en-US", gender: "male" },
  ],
  engines: [
    { id: "heygen-avatar-6-turbo", label: "Avatar 6 Turbo", creditsPorSegundo: { "1080p": 10, "2k": 17.5 }, desc: "Rápido com lip sync natural" },
    { id: "heygen-avatar-6-pro", label: "Avatar 6 Pro", creditsPorSegundo: { "1080p": 20, "2k": 29 }, desc: "Máxima qualidade facial" },
  ],
};

describe("ApresentadorStudio", () => {
  beforeEach(() => {
    sfetch.mockReset();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it("carrega catálogo, filtra avatares por nome e mantém white-label", async () => {
    sfetch.mockImplementation(async (path: string) => {
      if (path === "/api/studio/apresentadores") return respostaJson(CATALOGO);
      if (path === "/api/media/list") return respostaJson({ ok: true, items: [] });
      return respostaJson({}, false, 404);
    });

    const { container } = render(<ApresentadorStudio />);

    expect(await screen.findByText("Ana Clara")).toBeInTheDocument();
    expect(screen.getByText("Bruno Silva")).toBeInTheDocument();
    expect(container.textContent).not.toMatch(/heygen/i);

    fireEvent.change(screen.getByLabelText("Buscar apresentador"), { target: { value: "bruno" } });
    expect(screen.queryByText("Ana Clara")).not.toBeInTheDocument();
    expect(screen.getByText("Bruno Silva")).toBeInTheDocument();
  });

  it("mostra erro ao falhar o carregamento e recarrega ao clicar em Tentar de novo", async () => {
    let tentativas = 0;
    sfetch.mockImplementation(async (path: string) => {
      if (path === "/api/studio/apresentadores") {
        tentativas += 1;
        if (tentativas === 1) return respostaJson({ ok: false, error: "Serviço indisponível" }, false, 503);
        return respostaJson(CATALOGO);
      }
      if (path === "/api/media/list") return respostaJson({ ok: true, items: [] });
      return respostaJson({}, false, 404);
    });

    render(<ApresentadorStudio />);

    expect(await screen.findByText("Serviço indisponível")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Tentar de novo" }));
    expect(await screen.findByText("Ana Clara")).toBeInTheDocument();
    expect(tentativas).toBe(2);
  });

  it("envia geração de apresentador, faz polling até concluir e exibe vídeo salvo na Galeria", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    let polls = 0;
    sfetch.mockImplementation(async (path: string, init?: RequestInit) => {
      if (path === "/api/studio/apresentadores") return respostaJson(CATALOGO);
      if (path === "/api/media/list") return respostaJson({ ok: true, items: [] });
      if (path === "/api/studio/apresentador" && init?.method === "POST") {
        return respostaJson({ ok: true, jobId: "job-123", status: "queued" });
      }
      if (path === "/api/studio/apresentador/job-123") {
        polls += 1;
        if (polls === 1) return respostaJson({ status: "processing" });
        return respostaJson({ status: "done", url: "https://cdn.example/apresentador.mp4" });
      }
      return respostaJson({}, false, 404);
    });

    const { container } = render(<ApresentadorStudio />);
    expect(await screen.findByText("Ana Clara")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: /Bruno Silva/ }));
    fireEvent.change(screen.getByLabelText("Roteiro falado"), { target: { value: "Olá, bem-vindo ao estúdio!" } });
    fireEvent.change(screen.getByLabelText("Motor"), { target: { value: "heygen-avatar-6-pro" } });
    fireEvent.change(screen.getByLabelText("Resolução"), { target: { value: "2k" } });
    fireEvent.change(screen.getByLabelText("Formato"), { target: { value: "16:9" } });
    fireEvent.change(screen.getByLabelText("Direção de gestos"), { target: { value: "sorriso confiante" } });

    fireEvent.click(screen.getByRole("button", { name: "Gerar vídeo com apresentador" }));

    await waitFor(() => {
      const postCall = sfetch.mock.calls.find(([p, i]) => p === "/api/studio/apresentador" && i?.method === "POST");
      expect(postCall).toBeTruthy();
      expect(JSON.parse(String(postCall?.[1]?.body))).toEqual({
        mode: "avatar",
        avatarId: "av-bruno",
        script: "Olá, bem-vindo ao estúdio!",
        voiceId: "v-en",
        engine: "heygen-avatar-6-pro",
        resolution: "2k",
        motionPrompt: "sorriso confiante",
        aspect: "16:9",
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

    const video = container.querySelector("video");
    expect(video).toBeInTheDocument();
    expect(video).toHaveAttribute("src", "https://cdn.example/apresentador.mp4");
    expect(screen.getByText(/salvo na/i)).toBeInTheDocument();

    // Confirma que o intervalo foi limpo após concluir
    await act(async () => {
      await vi.advanceTimersByTimeAsync(8000);
    });
    expect(polls).toBe(2);
  });

  it("permite alternar para Foto da Galeria e Áudio pronto", async () => {
    sfetch.mockImplementation(async (path: string, init?: RequestInit) => {
      if (path === "/api/studio/apresentadores") return respostaJson(CATALOGO);
      if (path === "/api/media/list") return respostaJson({ ok: true, items: [] });
      if (path === "/api/studio/apresentador" && init?.method === "POST") {
        return respostaJson({ ok: true, jobId: "job-img", status: "queued" });
      }
      return respostaJson({}, false, 404);
    });

    const { unmount } = render(<ApresentadorStudio />);
    expect(await screen.findByText("Ana Clara")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: /Foto da Galeria/ }));
    fireEvent.change(screen.getByLabelText("URL da foto do apresentador"), { target: { value: "https://cdn.example/foto.png" } });

    fireEvent.click(screen.getByRole("button", { name: /Áudio pronto/ }));
    fireEvent.change(screen.getByLabelText("URL do áudio pronto"), { target: { value: "https://cdn.example/fala.mp3" } });

    fireEvent.click(screen.getByRole("button", { name: "Gerar vídeo com apresentador" }));

    await waitFor(() => {
      const postCall = sfetch.mock.calls.find(([p, i]) => p === "/api/studio/apresentador" && i?.method === "POST");
      expect(postCall).toBeTruthy();
      expect(JSON.parse(String(postCall?.[1]?.body))).toEqual({
        mode: "image",
        imageUrl: "https://cdn.example/foto.png",
        audioUrl: "https://cdn.example/fala.mp3",
        engine: "heygen-avatar-6-turbo",
        resolution: "1080p",
        aspect: "9:16",
      });
    });

    unmount();
  });

  it("ajusta motor automaticamente e avisa quando o avatar informa supported_api_engines", async () => {
    const catalogoComRestricao = {
      ...CATALOGO,
      avatars: [
        { id: "av-ana", name: "Ana Clara", gender: "female", default_voice_id: "v-pt" },
        {
          id: "av-restrito",
          name: "Carlos IV",
          gender: "male",
          default_voice_id: "v-pt",
          supported_api_engines: ["avatar_iv"],
        },
      ],
      engines: [
        ...CATALOGO.engines,
        { id: "avatar_iv", label: "Avatar IV · Versátil", creditsPorSegundo: { image: 7.7, avatar: 16.1 } },
      ],
    };

    sfetch.mockImplementation(async (path: string) => {
      if (path === "/api/studio/apresentadores") return respostaJson(catalogoComRestricao);
      if (path === "/api/media/list") return respostaJson({ ok: true, items: [] });
      return respostaJson({}, false, 404);
    });

    render(<ApresentadorStudio />);
    expect(await screen.findByText("Carlos IV")).toBeInTheDocument();

    const selectMotor = screen.getByLabelText("Motor") as HTMLSelectElement;
    expect(selectMotor.value).toBe("heygen-avatar-6-turbo");

    // Seleciona avatar restrito → ajusta automaticamente para avatar_iv e mostra aviso
    fireEvent.click(screen.getByRole("button", { name: /Carlos IV/ }));
    expect(selectMotor.value).toBe("avatar_iv");
    expect(screen.getByRole("status")).toHaveTextContent(/Avatar IV/i);

    // Se o usuário escolher manualmente um motor incompatível, mostra alerta claro
    fireEvent.change(selectMotor, { target: { value: "heygen-avatar-6-pro" } });
    expect(screen.getByRole("alert")).toHaveTextContent(/não suporta o motor selecionado/i);
    expect(screen.getByRole("alert")).toHaveTextContent(/Avatar IV/i);
  });
});

describe("creditosEstimados (preço por segundo do apresentador)", () => {
  it("multiplica os segundos da fala pelos créditos por segundo da resolução", async () => {
    const { creditosEstimados } = await import("@/components/video/ApresentadorStudio");
    const m = { id: "heygen-avatar-6-turbo", label: "x", creditsPorSegundo: { "1080p": 10, "2k": 17.5 } };
    // 122 caracteres = 10 s de fala
    expect(creditosEstimados(m, "1080p", "avatar", "a".repeat(122))).toBe(100);
    expect(creditosEstimados(m, "2k", "avatar", "a".repeat(122))).toBe(175);
    // fala curta: mínimo de 5 s
    expect(creditosEstimados(m, "1080p", "avatar", "oi")).toBe(50);
    // sem roteiro (áudio enviado): 30 s
    expect(creditosEstimados(m, "1080p", "avatar", "")).toBe(300);
    // motor sem tabela: sem estimativa
    expect(creditosEstimados({ id: "x", label: "x" }, "1080p", "avatar", "oi")).toBeNull();
  });
});
