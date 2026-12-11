import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { Carrossel } from "@/components/Carrossel";

const { sfetch } = vi.hoisted(() => ({ sfetch: vi.fn() }));

vi.mock("@/lib/api", async (orig) => ({
  ...(await orig<typeof import("@/lib/api")>()),
  sfetch,
}));
vi.mock("@/components/TextModelSelect", () => ({ TextModelSelect: () => null }));
vi.mock("@/components/SeletorModeloImagem", () => ({ SeletorModeloImagem: () => null }));

const json = (body: unknown) => ({ ok: true, status: 200, json: async () => body }) as Response;

const CARROSSEL = {
  status: "ready", mode: "editorial", format: "retrato", tone: "light",
  headline: "A cidade travou",
  slides: [
    { index: 1, role: "capa", blocks: ["Título da capa"], status: "ready", image_url: "https://s3.example.com/f1.jpg", slide_url: "https://s3.example.com/s1.png" },
    { index: 2, role: "hook", blocks: ["Texto do gancho"], status: "ready", image_url: "https://s3.example.com/f2.jpg", slide_url: "https://s3.example.com/s2.png", enhanced: true },
  ],
};

function rotas(extra: (url: string, init?: RequestInit) => Response | null = () => null) {
  sfetch.mockImplementation(async (alvo?: string, init?: RequestInit) => {
    const url = String(alvo ?? "");
    const r = extra(url, init);
    if (r) return r;
    if (url.startsWith("/api/gen-models")) return json([]);
    if (url.startsWith("/api/studio/draft")) return json({ ok: true, draft: { id: 585, carousel: CARROSSEL, media: [] } });
    return json({ ok: false });
  });
}

describe("Carrossel", () => {
  beforeEach(() => sfetch.mockReset());

  // Regressão de 2026-12-10: ao reabrir a página os cartões sumiam, e como a grade de baixo não
  // repete mais os slides, o carrossel pronto (com o texto) não aparecia em lugar nenhum.
  it("ao abrir com um rascunho que já tem carrossel, mostra os slides e o texto", async () => {
    rotas();
    render(<Carrossel draftId="585" card={{}} />);

    expect(await screen.findByText("A cidade travou")).toBeTruthy();
    expect(screen.getByText("Título da capa")).toBeTruthy();
    expect(screen.getByText("Texto do gancho")).toBeTruthy();
    expect(document.querySelectorAll('img[src="https://s3.example.com/s1.png"]').length).toBe(1);
    // Um slide já melhorado não oferece melhorar de novo; o outro oferece.
    expect((screen.getByText("✨ Melhorado") as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByText("✨ Melhorar") as HTMLButtonElement).disabled).toBe(false);
  });

  it("melhorar chama a rota do slide e troca o cartão pelo resultado", async () => {
    const melhorado = { ...CARROSSEL, slides: [{ ...CARROSSEL.slides[0], slide_url: "https://s3.example.com/s1-2x.png", enhanced: true }, CARROSSEL.slides[1]] };
    const chamadas: unknown[] = [];
    rotas((url, init) => {
      if (url !== "/api/studio/carousel-enhance") return null;
      chamadas.push(JSON.parse(String(init?.body)));
      return json({ ok: true, carousel: melhorado, media: [] });
    });
    const onMedia = vi.fn();
    render(<Carrossel draftId="585" card={{}} onMedia={onMedia} />);

    fireEvent.click(await screen.findByText("✨ Melhorar"));

    await waitFor(() => expect(document.querySelectorAll('img[src="https://s3.example.com/s1-2x.png"]').length).toBe(1));
    expect(chamadas).toEqual([{ draftId: "585", index: 0 }]);
    expect(onMedia).toHaveBeenCalled();
    expect(screen.getAllByText("✨ Melhorado").length).toBe(2);
  });
});
