import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { PrevizStudio, creditosFinal, montarPedido } from "@/components/video/PrevizStudio";

const { sfetch } = vi.hoisted(() => ({ sfetch: vi.fn() }));
vi.mock("@/lib/api", async (orig) => ({ ...(await orig<typeof import("@/lib/api")>()), sfetch }));

const resposta = (body: unknown, ok = true) => ({ ok, status: ok ? 200 : 502, json: async () => body }) as Response;

describe("Prévia em blocos", () => {
  beforeEach(() => sfetch.mockReset());

  it("separa o plano numérico (Blender) dos nomes e textos (só prompt)", () => {
    const p = montarPedido({
      duracao: 6, aspecto: "9:16", cenario: "rua", movimento: "tracking", lente: 35, distancia: 5, alturaCam: 1.5,
      alvo: "1", tremida: true,
      atores: [
        { nome: "Ana", altura: 1.7, acao: "corre", de: [0, -5], para: [0, 10], inicio: 0, fim: 4, olhar: 0 },
        { nome: "Leo", altura: 1.2, acao: "parado", de: [2, 1], para: [9, 9], inicio: 0, fim: 6, olhar: 180 },
      ],
      objetos: [{ nome: "a lantern", forma: "cilindro", tamanho: 0.2, pos: [0.4, 0, 1] }],
      veiculos: [], eventos: [{ segundo: 2, texto: "" }, { segundo: 3, texto: "Ana jumps." }], visual: "Night rain.",
    });
    expect(p.plano.atores.map((a) => a.cor)).toEqual(["laranja", "branco"]);
    expect(p.plano.atores[1].para).toEqual([2, 1]); // parado não anda, mesmo com "para" sobrando
    expect(p.plano.objetos[0].cor).toBe("amarelo");
    expect(p.plano.camera).toMatchObject({ movimento: "tracking", alvo: "1", tremida: true });
    expect(JSON.stringify(p.plano)).not.toMatch(/Ana|lantern|Night/);
    expect(p.nomes.atores).toEqual(["Ana", "Leo"]);
    expect(p.eventos).toEqual([{ segundo: 3, texto: "Ana jumps." }]);
  });

  it("renderiza, mostra o vídeo, os avisos e o prompt", async () => {
    sfetch.mockImplementation(async (url: string) => url === "/api/previz/final"
      ? resposta({ ok: true, disponivel: false, padrao: null, modelos: [] })
      : resposta({ ok: true, video: "https://s3.example.com/p.mp4", prompt: "Generate a new film whose camera and motion follow video 1 exactly.", avisos: ["rápido demais"] }));
    render(<PrevizStudio />);
    fireEvent.change(screen.getByLabelText("Nome"), { target: { value: "Ana" } });
    fireEvent.click(screen.getByRole("button", { name: /Renderizar prévia/ }));
    await waitFor(() => expect(screen.getByLabelText("Prompt gerado")).toBeTruthy());
    expect((screen.getByLabelText("Prompt gerado") as HTMLTextAreaElement).value).toMatch(/follow video 1 exactly/);
    expect(screen.getByRole("status").textContent).toMatch(/rápido demais/);
    const [url, init] = sfetch.mock.calls.find(([u]) => u === "/api/previz")!;
    expect(url).toBe("/api/previz");
    expect(JSON.parse(init.body).nomes.atores).toEqual(["Ana"]);
  });

  it("mostra o erro do servidor", async () => {
    sfetch.mockResolvedValue(resposta({ ok: false, error: "A prévia não renderizou agora." }, false));
    render(<PrevizStudio />);
    fireEvent.click(screen.getByRole("button", { name: /Renderizar prévia/ }));
    await waitFor(() => expect(screen.getByRole("alert").textContent).toMatch(/não renderizou/));
  });

  const MODELOS = [
    { slug: "vid-higgsfield-seedance-20", nome: "Seedance 2.0", nota: "Mais barato", imagensMax: 8, duracaoMax: 12,
      faixas: [{ key: "480p", label: "480p", creditosPorSegundo: 19.82 }, { key: "720p", label: "720p", creditosPorSegundo: 42.56 }] },
    { slug: "vid-higgsfield-kling-omni", nome: "Kling Omni", nota: "Até 4 fichas", imagensMax: 4, duracaoMax: 10,
      faixas: [{ key: "std", label: "720p", creditosPorSegundo: 18.9 }, { key: "pro", label: "1080p", creditosPorSegundo: 25.04 }] },
  ];

  it("calcula o custo do vídeo final como o console (US$/s × 200, até o teto do modelo)", () => {
    expect(creditosFinal(MODELOS[0], "480p", 5)).toBe(100);
    expect(creditosFinal(MODELOS[0], "720p", 5)).toBe(213);
    expect(creditosFinal(MODELOS[1], "std", 12)).toBe(189); // Kling corta em 10 s
    expect(creditosFinal(null, "480p", 5)).toBeNull();
  });

  it("gera o vídeo final com o modelo escolhido, a prévia e a resolução", async () => {
    sfetch.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url === "/api/previz/final" && !init) return resposta({ ok: true, disponivel: true, padrao: "vid-higgsfield-seedance-20", modelos: MODELOS });
      if (url === "/api/previz/final") return resposta({ ok: true, jobId: "j1", creditos: 95 });
      return resposta({ ok: true, video: "https://s3.example.com/p.mp4", prompt: "Generate a new film whose camera and motion follow video 1 exactly.", avisos: [] });
    });
    render(<PrevizStudio />);
    fireEvent.click(screen.getByRole("button", { name: /Renderizar prévia/ }));
    await screen.findByRole("button", { name: /Gerar vídeo final \(5 s · 100 créditos\)/ });
    fireEvent.change(screen.getByLabelText("Modelo do vídeo final"), { target: { value: "vid-higgsfield-kling-omni" } });
    const botao = await screen.findByRole("button", { name: /Gerar vídeo final \(5 s · 95 créditos\)/ });
    fireEvent.click(botao);
    await waitFor(() => expect(sfetch.mock.calls.some(([u, i]) => u === "/api/previz/final" && i?.method === "POST")).toBe(true));
    const [, init] = sfetch.mock.calls.find(([u, i]) => u === "/api/previz/final" && i?.method === "POST")!;
    expect(JSON.parse(init.body)).toMatchObject({ modelo: "vid-higgsfield-kling-omni", video: "https://s3.example.com/p.mp4", duracao: 5, aspecto: "16:9", resolucao: "std", imagens: [] });
  });
});
