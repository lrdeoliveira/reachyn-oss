import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/lib/api", () => ({ sfetch: vi.fn() }));
import { sfetch } from "@/lib/api";
import { gerarMidia, tituloTarefa, type DepsGerarMidia } from "@/components/studio/gerarMidia";
import type { OpcoesIntervalo } from "@/components/studio/useIntervalos";

beforeEach(() => { vi.clearAllMocks(); });
afterEach(() => { vi.restoreAllMocks(); });

describe("tituloTarefa", () => {
  it("prefere o keyword do rascunho quando preenchido", () => {
    expect(tituloTarefa("Lançamento de junho", "um vídeo de café")).toBe("Lançamento de junho");
  });

  it("usa o começo do pedido escrito (truncado) quando não há keyword", () => {
    const longo = "uma xícara de café fumegante numa mesa de madeira, luz da manhã no campo";
    const t = tituloTarefa("", longo);
    expect(t).not.toContain("sem título");
    expect(t.startsWith("uma xícara de café")).toBe(true);
    expect(t.endsWith("…")).toBe(true);
    expect(t.length).toBeLessThanOrEqual(48);
  });

  it("normaliza espaços e cai em 'sem título' quando ambos são vazios", () => {
    expect(tituloTarefa("   ", "  café\n\tespecial  ")).toBe("café especial");
    expect(tituloTarefa("", "")).toBe("sem título");
  });
});

describe("gerarMidia (vídeo — laço e cancelamento)", () => {
  function criarDeps(prompt: string) {
    const setBusy = vi.fn();
    const setMsg = vi.fn();
    const setMedia = vi.fn();
    const registerJob = vi.fn(() => "job-1");
    let tickFn: (() => Promise<void> | void) | null = null;
    let tickOpts: OpcoesIntervalo | undefined;
    const intervalo = vi.fn((fn: () => void, _ms: number, opts?: OpcoesIntervalo) => {
      tickFn = fn;
      tickOpts = opts;
      return 123;
    });
    const deps = {
      ctx: {
        draftId: null, keyword: "", media: [], setMedia, mediaNets: [], adotarDraft: vi.fn(),
        setBusy, setMsg, intervalo,
        jobs: { jobs: [], running: 0, registerJob, clearFinished: vi.fn(), dismiss: vi.fn(), cancelar: vi.fn(), onCancel: vi.fn(() => () => {}) },
      },
      modelos: { videoModel: "vid-grok", videoQuality: "", imageModel: "", imageQuality: "", gifVideoModel: "" },
      estilos: { estiloSel: "", estilosImg: [], personaText: "", corId: "", vidEstiloSel: "", estilosVid: [], vidPersonaText: "" },
      refs: { refsExtra: [], refRole: "identidade" },
      img: { imagePrompt: "", imgAspect: "9:16", imgStyle: "realista", logoPreset: "minimalista", camLente: { tipo: "", lente: "", movimento: "", angulo: "" } },
      vid: {
        videoPrompt: prompt, vidAspect: "9:16", vidStyle: "cinematografico", grain: 0, scenes: 1, duration: "5",
        narration: false, subtitles: false, music: false, premium: false, voice: "", lang: "pt-BR",
        legenda: {}, subtitleAnim: "", subtitleAccentColor: "",
      },
      grade: "",
      genChar: "",
    } as unknown as DepsGerarMidia;
    return { deps, setBusy, setMsg, registerJob, getTick: () => tickFn!, getOpts: () => tickOpts };
  }

  it("registra o título a partir do prompt e, se concluir na 61ª consulta, mantém 'pronto' (não troca por 'demorando')", async () => {
    const clearSpy = vi.spyOn(window, "clearInterval");
    let consultas = 0;
    vi.mocked(sfetch).mockImplementation(async (url: string) => {
      if (url === "/api/studio/media") {
        return { json: async () => ({ ok: true, draftId: 501, message: "Vídeo em geração." }) } as Response;
      }
      consultas++;
      const media = consultas >= 61 ? [{ id: "m1", kind: "video", url: "/v.mp4" }] : [];
      return { json: async () => ({ ok: true, draft: { media } }) } as Response;
    });

    const { deps, setBusy, setMsg, registerJob, getTick } = criarDeps("uma xícara de café fumegante");
    await gerarMidia(deps, "video");
    expect(registerJob).toHaveBeenCalledWith(expect.objectContaining({ label: "🎬 Vídeo — uma xícara de café fumegante" }));

    for (let i = 0; i < 61; i++) await getTick()();
    expect(setMsg).toHaveBeenLastCalledWith("✅ Vídeo pronto na galeria!");
    expect(setBusy).toHaveBeenLastCalledWith(null);
    expect(clearSpy).toHaveBeenCalledWith(123);
  });

  it("ao cancelar pela Central (onCancel), libera busy e ignora resposta atrasada em voo", async () => {
    vi.mocked(sfetch).mockResolvedValueOnce({ json: async () => ({ ok: true, draftId: 502, message: "Vídeo em geração." }) } as Response);
    const { deps, setBusy, setMsg, getOpts } = criarDeps("clipe cancelado");
    await gerarMidia(deps, "video");

    expect(getOpts()?.jobId).toBe("job-1");
    getOpts()?.onCancel?.();
    expect(setBusy).toHaveBeenLastCalledWith(null);
    expect(setMsg).toHaveBeenLastCalledWith("Tarefa cancelada.");
  });
});
