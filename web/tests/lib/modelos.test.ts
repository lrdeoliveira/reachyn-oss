import { describe, expect, it } from "vitest";
import { grupoDoModelo, gruposDeModelo } from "@/lib/gruposModelo";
import { alfa, emOrdem } from "@/lib/ordem";
import { lugarDe, marcaMotor, nomeModelo, rotuloModelo } from "@/lib/motor";

describe("grupos do seletor de modelo", () => {
  it("o grupo sai do slug", () => {
    expect(grupoDoModelo("img-grok-imagine")).toBe("Assinatura");
    expect(grupoDoModelo("vid-cli-qualquer")).toBe("Assinatura");
    expect(grupoDoModelo("img-google-nano2")).toBe("API (crédito avulso)");
    expect(grupoDoModelo("vid-local-wan")).toBe("Local (ComfyUI)");
    expect(grupoDoModelo("coisa-nova")).toBe("Outros");
  });

  it("devolve só grupos com item, na ordem fixa, e ordena por nome dentro do grupo", () => {
    const g = gruposDeModelo(
      [{ slug: "x-novo", n: "Zeta" }, { slug: "img-local-b", n: "beta" }, { slug: "img-grok", n: "Grok" }, { slug: "img-local-a", n: "Álamo" }],
      (m) => m.n,
    );
    expect(g.map(([nome]) => nome)).toEqual(["Assinatura", "Local (ComfyUI)", "Outros"]);
    expect(g[1][1].map((m) => m.n)).toEqual(["Álamo", "beta"]);
  });
});

describe("ordem alfabética dos seletores", () => {
  it("ignora emoji do começo, acento e caixa", () => {
    expect(emOrdem(["🎬 Cinema", "anime", "Árvore", "Zebra"], (x) => x)).toEqual(["anime", "Árvore", "🎬 Cinema", "Zebra"]);
    expect(alfa("Cena 10", "Cena 2")).toBeGreaterThan(0);
  });
  it("não altera a lista original", () => {
    const l = ["b", "a"];
    emOrdem(l, (x) => x);
    expect(l).toEqual(["b", "a"]);
  });
});

describe("nome e origem do modelo (marca branca)", () => {
  it("cliente (sem real_name e sem origem) vê só o nome de exibição", () => {
    const m: { slug: string; display_name: string; origem?: string } = { slug: "img-google-nano2", display_name: "Imagem Premium" };
    expect(nomeModelo(m)).toBe("Imagem Premium");
    expect(marcaMotor(m)).toBe("");
    expect(rotuloModelo(m)).toBe("Imagem Premium");
    expect(lugarDe({})).toBe("nuvem");
  });
  it("operador vê a origem antes do nome, sem repetir a origem no fim", () => {
    const m = { slug: "vid-x", display_name: "Motor X · rápido (GPU pequena)", real_name: "motor-x", origem: "GPU pequena" };
    expect(rotuloModelo(m)).toBe("GPU pequena · Motor X · rápido");
  });
  it("origem com caractere especial de expressão regular não quebra a tela", () => {
    const m = { slug: "vid-y", display_name: "Motor Y · teste (API (beta))", real_name: "motor-y", origem: "API (beta)" };
    expect(() => nomeModelo(m)).not.toThrow();
    expect(nomeModelo(m)).toBe("Motor Y · teste");
  });
});
