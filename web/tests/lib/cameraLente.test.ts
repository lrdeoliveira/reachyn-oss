import { describe, expect, it } from "vitest";
import { ABERTURAS, CAMERAS, CAMERA_LENTE_VAZIA, FOCAIS, LENTES, comCameraLente, textoCameraLente } from "@/lib/cameraLente";

describe("câmera e lente", () => {
  it("sem escolha não mexe no pedido", () => {
    expect(textoCameraLente(CAMERA_LENTE_VAZIA)).toBe("");
    expect(comCameraLente("  um gato  ", CAMERA_LENTE_VAZIA)).toBe("  um gato  ");
  });

  it("soma as escolhas em inglês, na ordem câmera, lente, focal, abertura", () => {
    const t = textoCameraLente({ camera: "filme-35", lente: "anamorfica", focal: "85", abertura: "f1.4" });
    expect(t.startsWith("Camera and lens: ")).toBe(true);
    expect(t.endsWith(".")).toBe(true);
    const pos = ["35mm motion picture film", "anamorphic lens", "85mm", "f/1.4"].map((p) => t.indexOf(p));
    expect(pos.every((p) => p > 0)).toBe(true);
    expect([...pos].sort((a, b) => a - b)).toEqual(pos);
  });

  it("escolha parcial entra sozinha e o pedido vem aparado, com uma linha em branco antes", () => {
    expect(comCameraLente("  um gato  ", { ...CAMERA_LENTE_VAZIA, focal: "24" })).toBe("um gato\n\nCamera and lens: 24mm wide-angle perspective.");
  });

  it("valor desconhecido (lista mudou, estado antigo guardado) é ignorado", () => {
    expect(textoCameraLente({ camera: "nao-existe", lente: "", focal: "", abertura: "" })).toBe("");
  });

  it("nenhuma opção usa o vocabulário polido que o Reachyn evita, e os valores não se repetem", () => {
    for (const lista of [CAMERAS, LENTES, FOCAIS, ABERTURAS]) {
      expect(new Set(lista.map((o) => o.v)).size).toBe(lista.length);
      for (const o of lista) {
        expect(o.rotulo.trim()).not.toBe("");
        expect(o.en).not.toMatch(/8k|ultra-detailed|professional photography|masterpiece/i);
      }
    }
  });
});
