import { describe, expect, it } from "vitest";
import {
  ROTEIRO_INICIAL,
  extrairPreambuloRoteiro,
  parseDirectiveItems,
  parseRoteiroTeleprompter,
  serializeRoteiroTeleprompter,
} from "@/lib/teleprompter";

describe("teleprompter markdown parser", () => {
  it("interpreta e serializa os 3 layouts (camera, thirds, full) sem perda", () => {
    const slides = parseRoteiroTeleprompter(ROTEIRO_INICIAL);
    expect(slides).toHaveLength(3);
    expect(slides[0].layout).toBe("camera");
    expect(slides[1].layout).toBe("thirds");
    expect(slides[1].directive).toBe("linha: Roteiro, Gravação, Publicação");
    expect(slides[2].layout).toBe("full");

    const roundtrip = parseRoteiroTeleprompter(serializeRoteiroTeleprompter(slides));
    expect(roundtrip).toEqual(slides);
  });

  it("extrai itens das diretivas de animação", () => {
    expect(parseDirectiveItems("linha: A, B, C")).toEqual({ kind: "linha", items: ["A", "B", "C"] });
    expect(parseDirectiveItems("compara: Antes | Depois")).toEqual({ kind: "compara", items: ["Antes", "Depois"] });
  });

  it("preserva o preâmbulo antes do primeiro ## no roundtrip", () => {
    const md = `Notas da aula: gravar em 1 take.\n\n${ROTEIRO_INICIAL}`;
    const slides = parseRoteiroTeleprompter(md);
    expect(slides).toHaveLength(3);
    const pre = extrairPreambuloRoteiro(md);
    expect(pre).toBe("Notas da aula: gravar em 1 take.");
    const out = serializeRoteiroTeleprompter(slides, pre);
    expect(out.startsWith("Notas da aula")).toBe(true);
    expect(parseRoteiroTeleprompter(out)).toEqual(slides);
    expect(extrairPreambuloRoteiro(out)).toBe(pre);
    expect(extrairPreambuloRoteiro(ROTEIRO_INICIAL)).toBe("");
  });
});
