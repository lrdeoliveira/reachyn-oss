import { renderHook, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { ehModeloPremium, padraoVideoCatalogo, premiumDisponivel, SLUG_PREMIUM, usePremiumDisponivel } from "@/lib/premium";

vi.mock("@/lib/api", () => ({ sfetch: vi.fn() }));
import { sfetch } from "@/lib/api";

const resposta = (corpo: unknown) => ({ json: async () => corpo }) as Response;

describe("premium depende do catálogo", () => {
  it("aparece só com o modelo premium ativo na lista", () => {
    expect(premiumDisponivel([{ slug: SLUG_PREMIUM, premium: true }])).toBe(true);
    expect(premiumDisponivel({ data: [{ slug: "vid-grok", premium: false }, { slug: SLUG_PREMIUM, premium: true }] })).toBe(true);
  });

  it("some sem o modelo (inativo não vem no catálogo) ou sem a marca premium", () => {
    expect(premiumDisponivel([])).toBe(false);
    expect(premiumDisponivel({ data: [{ slug: "vid-grok", premium: false }] })).toBe(false);
    expect(premiumDisponivel([{ slug: SLUG_PREMIUM, premium: false }])).toBe(false);
  });

  it("outro modelo marcado premium (o Veo antigo) não acende o botão", () => {
    expect(premiumDisponivel([{ slug: "vid-premium", premium: true }])).toBe(false);
  });

  it("resposta torta não quebra", () => {
    expect(premiumDisponivel(null)).toBe(false);
    expect(premiumDisponivel({ ok: false })).toBe(false);
    expect(premiumDisponivel([null, 3, "x"])).toBe(false);
  });
});

describe("usePremiumDisponivel", () => {
  it("consulta o catálogo de vídeo e liga quando o premium está ativo", async () => {
    vi.mocked(sfetch).mockResolvedValue(resposta({ data: [{ slug: SLUG_PREMIUM, premium: true }] }));
    const { result } = renderHook(() => usePremiumDisponivel());
    expect(result.current).toBe(false);
    await waitFor(() => expect(result.current).toBe(true));
    expect(sfetch).toHaveBeenCalledWith("/api/gen-models?kind=video");
  });

  it("falha de rede deixa escondido", async () => {
    vi.mocked(sfetch).mockRejectedValue(new Error("rede"));
    const { result } = renderHook(() => usePremiumDisponivel());
    await waitFor(() => expect(sfetch).toHaveBeenCalled());
    expect(result.current).toBe(false);
  });
});

describe("padraoVideoCatalogo (padrão automático nunca promove premium)", () => {
  it("mantém vid-grok mesmo quando vid-premium e vid-google-omni estão no catálogo", () => {
    const lista = [
      { slug: "vid-grok", premium: false },
      { slug: "vid-kie-seedance-pro", premium: false },
      { slug: "vid-premium", premium: true },
      { slug: SLUG_PREMIUM, premium: true },
    ];
    expect(padraoVideoCatalogo(lista)?.slug).toBe("vid-grok");
  });

  it("ignora vid-google-omni e vid-premium mesmo que venham primeiro na lista", () => {
    const lista = [
      { slug: SLUG_PREMIUM, premium: true },
      { slug: "vid-premium", premium: true },
      { slug: "vid-grok", premium: false },
    ];
    expect(padraoVideoCatalogo(lista)?.slug).toBe("vid-grok");
    expect(ehModeloPremium(lista[0])).toBe(true);
    expect(ehModeloPremium(lista[2])).toBe(false);
  });

  it("evita modelo instável antes de cair no restante", () => {
    const lista = [
      { slug: "vid-instavel", premium: false, is_unstable: true },
      { slug: "vid-grok", premium: false, is_unstable: false },
    ];
    expect(padraoVideoCatalogo(lista)?.slug).toBe("vid-grok");
  });
});
