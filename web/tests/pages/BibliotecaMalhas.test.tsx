import { act, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import AnimacaoPage from "@/app/(dash)/animacao/page";
import TresDPage from "@/app/(dash)/3d/page";

const { sfetch } = vi.hoisted(() => ({ sfetch: vi.fn() }));

vi.mock("@/lib/api", async (orig) => ({ ...(await orig<typeof import("@/lib/api")>()), sfetch }));
vi.mock("@/components/Viewer3D", () => ({ Viewer3D: () => null }));
vi.mock("@/lib/renderMalha", () => ({ renderMalha: vi.fn() }));
vi.mock("@/lib/maquina", () => ({ useMaquina: () => ({ maquina: null }) }));
vi.mock("@/components/ui/Toast", () => ({ useToast: () => ({ ok: vi.fn(), err: vi.fn() }) }));

const resp = (corpo: unknown, status = 200) =>
  ({ ok: status < 300, status, json: async () => corpo }) as Response;

const PERSONAGENS = [{ id: 1, name: "Mel", mesh_url: "https://s3.example.com/mel.glb", base_url: "https://s3.example.com/mel.png" }];
const ELEMENTOS = [{ id: 9, name: "Espada", mesh_url: "https://s3.example.com/espada.glb", image_url: "https://s3.example.com/espada.png" }];

/** characters sempre 200; elements falha (503) nas primeiras `falhas` leituras e depois volta. */
function rotas(falhasElementos: number, personagens: unknown = PERSONAGENS) {
  let n = 0;
  sfetch.mockImplementation(async (url: string) => {
    if (url === "/api/characters") return resp(personagens);
    if (url === "/api/elements") return n++ < falhasElementos ? resp({ message: "indisponível" }, 503) : resp(ELEMENTOS);
    if (url === "/api/mesh-health") return resp({ ok: false });
    return resp({});
  });
}

describe("A6 — Animação: uma fonte indisponível não vira lista vazia", () => {
  beforeEach(() => { sfetch.mockReset(); window.history.replaceState(null, "", "/animacao"); });
  afterEach(() => vi.useRealTimers());

  it("200 em personagens + 503 em elementos: mantém a parte válida, avisa, e retoma com recuo", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    rotas(1);
    render(<AnimacaoPage />);

    expect(await screen.findByText(/Seus elementos estão indisponíveis agora/)).toBeTruthy();
    expect(screen.getByRole("option", { name: "Mel" })).toBeTruthy();
    expect(screen.queryByText(/Nenhum personagem com modelo 3D/)).toBeNull();

    // O recuo (2 s) dispara a nova leitura; o elemento aparece e o aviso some.
    await act(async () => { await vi.advanceTimersByTimeAsync(2100); });
    await waitFor(() => expect(screen.getByRole("option", { name: "Espada (elemento)" })).toBeTruthy());
    expect(screen.queryByText(/indisponíveis agora/)).toBeNull();
  });

  it("as duas fontes fora: não mostra 'vazio' nem 'Carregando' eterno", async () => {
    sfetch.mockImplementation(async () => resp({ message: "x" }, 503));
    render(<AnimacaoPage />);
    expect(await screen.findByText(/Seus personagens e Seus elementos estão indisponíveis|Seus personagens e seus elementos|indisponíveis agora/)).toBeTruthy();
    expect(screen.queryByText(/Nenhum personagem com modelo 3D/)).toBeNull();
  });

  it("vazio só depois de leituras válidas", async () => {
    sfetch.mockImplementation(async () => resp([]));
    render(<AnimacaoPage />);
    expect(await screen.findByText(/Nenhum personagem com modelo 3D/)).toBeTruthy();
  });
});

describe("A6 — 3D: biblioteca e seleção sobrevivem a 503", () => {
  beforeEach(() => { sfetch.mockReset(); });
  afterEach(() => vi.useRealTimers());

  it("503 em elementos: mantém personagens, avisa, não diz que não há nada, e retoma", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    rotas(1);
    render(<TresDPage />);

    expect(await screen.findByText(/Seus elementos estão indisponíveis agora/)).toBeTruthy();
    expect(screen.getByText("Mel")).toBeTruthy();
    expect(screen.queryByText(/Nenhum personagem ou elemento ainda/)).toBeNull();

    await act(async () => { await vi.advanceTimersByTimeAsync(2100); });
    await waitFor(() => expect(screen.getByText("Espada")).toBeTruthy());
    expect(screen.queryByText(/indisponíveis agora/)).toBeNull();
  });

  it("sem nenhuma leitura válida não anuncia 'Nenhum personagem ou elemento ainda'", async () => {
    sfetch.mockImplementation(async () => resp({ message: "x" }, 503));
    render(<TresDPage />);
    await screen.findByText(/indisponíveis agora/);
    expect(screen.queryByText(/Nenhum personagem ou elemento ainda/)).toBeNull();
  });
});
