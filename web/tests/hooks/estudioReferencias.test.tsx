import { act, renderHook } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { useReferencias } from "@/components/studio/useReferencias";

describe("useReferencias (imagem de partida do Estúdio)", () => {
  it("referências extras: papel padrão = direção de arte, sem repetir e no máximo 2 (3 com a principal)", () => {
    const { result } = renderHook(() => useReferencias());
    act(() => result.current.adicionarRefExtra("a.png"));
    act(() => result.current.adicionarRefExtra("a.png"));
    act(() => result.current.adicionarRefExtra("b.png"));
    act(() => result.current.adicionarRefExtra("c.png"));
    expect(result.current.refsExtra).toEqual([{ url: "a.png", role: "estilo" }, { url: "b.png", role: "estilo" }]);
  });

  it("escolher da galeria: no alvo principal vira a base; no alvo extra vira referência; e fecha o seletor", () => {
    const { result } = renderHook(() => useReferencias());
    act(() => result.current.setPickerOpen(true));
    act(() => result.current.escolherDaGaleria("base.png"));
    expect(result.current.inputImageUrl).toBe("base.png");
    expect(result.current.inputImageSource).toBe("galeria");
    expect(result.current.pickerOpen).toBe(false);

    act(() => { result.current.setPickerAlvo("extra"); result.current.setPickerOpen(true); });
    act(() => result.current.escolherDaGaleria("extra.png"));
    expect(result.current.inputImageUrl).toBe("base.png");
    expect(result.current.refsExtra).toEqual([{ url: "extra.png", role: "estilo" }]);
    expect(result.current.pickerOpen).toBe(false);
  });

  it("imagem enviada do computador segue o mesmo alvo", () => {
    const { result } = renderHook(() => useReferencias());
    act(() => result.current.usarEnviada("up.png"));
    expect(result.current.inputImageUrl).toBe("up.png");
    expect(result.current.inputImageSource).toBe("upload");
    act(() => result.current.setPickerAlvo("extra"));
    act(() => result.current.usarEnviada("up2.png"));
    expect(result.current.refsExtra.map((r) => r.url)).toEqual(["up2.png"]);
  });

  it("usar só texto limpa a base, as extras e volta o papel para identidade", () => {
    const { result } = renderHook(() => useReferencias());
    act(() => { result.current.usarEnviada("up.png"); result.current.setRefRole("composicao"); result.current.adicionarRefExtra("x.png"); });
    act(() => result.current.limparInput());
    expect(result.current.inputImageUrl).toBe("");
    expect(result.current.inputImageSource).toBe("");
    expect(result.current.refsExtra).toEqual([]);
    expect(result.current.refRole).toBe("identidade");
  });
});
