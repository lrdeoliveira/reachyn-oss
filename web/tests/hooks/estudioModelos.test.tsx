import { act, renderHook, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const catalogo: Record<string, unknown[]> = {};
vi.mock("@/lib/api", () => ({ sfetch: vi.fn() }));
import { sfetch } from "@/lib/api";
import { useModelosDeMidia } from "@/components/studio/useModelosDeMidia";

const q = (key: string) => ({ key, label: key, p5: 1, p10: 2 });

beforeEach(() => {
  catalogo.video = [
    { slug: "vid-plano", display_name: "Só plano", cost_credits: 1, min_plan: "studio" },
    { slug: "vid-a", display_name: "A", cost_credits: 9, qualities: [q("720p"), q("1080p")], default_quality: "1080p" },
    { slug: "vid-b", display_name: "B", cost_credits: 3 },
  ];
  catalogo.image = [
    { slug: "img-cara", display_name: "Cara", cost_credits: 8, subtype: "text_to_image" },
    { slug: "img-edit", display_name: "Edição", cost_credits: 0, subtype: "image_to_image" },
    { slug: "img-barata", display_name: "Barata", cost_credits: 2, subtype: "text_to_image", qualities: [q("1k"), q("2k")] },
  ];
  vi.mocked(sfetch).mockImplementation(async (url: string) => {
    const kind = new URL(url, "http://x").searchParams.get("kind") ?? "";
    return { json: async () => ({ data: catalogo[kind] ?? [] }) } as Response;
  });
});

describe("useModelosDeMidia (catálogo de modelos do Estúdio)", () => {
  it("vídeo: ignora os de plano, começa no 1º e na qualidade padrão dele", async () => {
    const { result } = renderHook(() => useModelosDeMidia());
    await waitFor(() => expect(result.current.videoModel).toBe("vid-a"));
    expect(result.current.videoModels.map((m) => m.slug)).toEqual(["vid-a", "vid-b"]);
    await waitFor(() => expect(result.current.videoQuality).toBe("1080p"));
    act(() => result.current.setVideoModel("vid-b"));
    await waitFor(() => expect(result.current.videoQuality).toBe(""));
  });

  it("imagem: só texto→imagem, e o padrão é o MAIS BARATO (não o 1º da lista), na 1ª qualidade", async () => {
    const { result } = renderHook(() => useModelosDeMidia());
    await waitFor(() => expect(result.current.imageModel).toBe("img-barata"));
    expect(result.current.imageModels.map((m) => m.slug)).toEqual(["img-cara", "img-barata"]);
    await waitFor(() => expect(result.current.imageQuality).toBe("1k"));
  });

  it("falha de rede deixa o catálogo vazio, sem quebrar", async () => {
    vi.mocked(sfetch).mockRejectedValue(new Error("rede"));
    const { result } = renderHook(() => useModelosDeMidia());
    await act(async () => {});
    expect(result.current.videoModels).toEqual([]);
    expect(result.current.imageModel).toBe("");
  });
});
