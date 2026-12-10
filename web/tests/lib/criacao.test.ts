import { describe, expect, it } from "vitest";
import { MAX_FRASES, parseFrases, telaEstaticaPrompt } from "@/lib/motion";
import { avisoFala, duracaoFala } from "@/lib/roteiro";
import { isOwnMedia, MEDIA_ORIGIN, mediaUrl } from "@/lib/media";
import { familiaDe, montarGrupos, resolverEstilo, tituloLimpo } from "@/lib/estilos";

describe("motion", () => {
  it("frases: uma por linha, sem vazias, no teto", () => {
    expect(parseFrases(" a \n\n b \n")).toEqual(["a", "b"]);
    expect(parseFrases(Array.from({ length: 10 }, (_, i) => `f${i}`).join("\n"))).toHaveLength(MAX_FRASES);
  });
  it("a tela estática descreve um quadro parado, nunca uma animação", () => {
    for (const e of ["camadas", "cartelas"]) {
      const p = telaEstaticaPrompt("como funciona o café", e, ['Diga "oi"']);
      expect(p).toMatch(/static/);
      expect(p).toMatch(/still frame, not a video still/);
    }
  });
  it("cartela: aspas da frase não quebram o pedido", () => {
    const p = telaEstaticaPrompt("", "cartelas", ['Diga "oi"']);
    expect(p).toContain(`reading exactly: "Diga 'oi'"`);
  });
});

describe("régua da fala", () => {
  it("texto vazio dura zero e não avisa", () => {
    expect(duracaoFala("   ")).toBe(0);
    expect(avisoFala("", "5")).toBe("");
  });
  it("fica com a maior das duas estimativas (palavra longa conta por caractere)", () => {
    expect(duracaoFala("a a a a a a a a a a a a")).toBeCloseTo(12 / 2.4);
    expect(duracaoFala("transmissor frequência")).toBeCloseTo(22 / 12.2);
  });
  it("fala que cabe não avisa; fala que cabe em 10s sugere 10s; fala maior que tudo manda dividir", () => {
    expect(avisoFala("uma frase curta aqui", "5")).toBe("");
    const dezesseis = Array(16).fill("pa").join(" ");
    expect(avisoFala(dezesseis, "5")).toMatch(/troque a duração para 10s/);
    const quarenta = Array(40).fill("pa").join(" ");
    expect(avisoFala(quarenta, "10")).toMatch(/divida em duas cenas/);
  });
});

describe("mídia própria", () => {
  it("arquivo nosso em host antigo é servido do storage atual", () => {
    expect(mediaUrl("https://tunel-morto.example/public/reachyn/a.png?v=1")).toBe(`${MEDIA_ORIGIN}/public/reachyn/a.png?v=1`);
    expect(isOwnMedia("https://tunel-morto.example/public/reachyn/a.png")).toBe(true);
  });
  it("host de fora com o nosso domínio só no texto não passa por nosso", () => {
    expect(isOwnMedia("https://evil.example/?x=example.com")).toBe(false);
    expect(isOwnMedia("https://example.com.evil.example/a.png")).toBe(false);
    expect(mediaUrl("https://fal.media/files/x.png")).toBe("https://fal.media/files/x.png");
  });
  it("texto que não é URL de http não quebra", () => {
    expect(isOwnMedia("javascript:alert(1)")).toBe(false);
    expect(isOwnMedia("data:text/html,<script>1</script>")).toBe(false);
  });
});

describe("estilos", () => {
  const catalogo = [{ familia: "Animação", itens: [{ id: "pixar", titulo: "3D", tecnica: "3d" }] }];
  it("família e título saem do prefixo", () => {
    expect(familiaDe("🎨 Animação: Aquarela")).toBe("Animação");
    expect(tituloLimpo("🎨 Animação: Aquarela")).toBe("Aquarela");
    expect(familiaDe("Sem família")).toBe("Outros");
  });
  it("persona de Cor fica de fora, a da família conhecida entra nela, as outras vão para Meus estilos, e a técnica pura fecha a lista", () => {
    const g = montarGrupos(catalogo, [{ id: 1, title: "Cor: Quente" }, { id: 2, title: "Animação: Recorte" }, { id: 3, title: "Meu jeito" }, { id: 4, title: "🎬 Diretor de Fotografia" }], [["realista", "Realista"]]);
    expect(g.map((x) => x.rotulo)).toEqual(["Foto e cinema", "Animação", "Meus estilos", "Só a técnica"]);
    expect(g[0].itens[0]).toEqual({ value: "p:4", label: "🎬 Diretor de Fotografia" });
    expect(g[1].itens.map((i) => i.value)).toEqual(["e:pixar", "p:2"]);
    expect(g[2].itens.map((i) => i.value)).toEqual(["p:3"]);
    expect(g.flatMap((x) => x.itens).some((i) => i.value === "p:1")).toBe(false);
  });
  it("traduz a escolha do seletor no que o pedido envia", () => {
    expect(resolverEstilo("e:pixar", catalogo, "realista")).toEqual({ style: "3d", estiloId: "pixar" });
    expect(resolverEstilo("e:sumiu", catalogo, "realista")).toEqual({ style: "realista", estiloId: "sumiu" });
    expect(resolverEstilo("p:9", catalogo, "realista")).toEqual({ style: "realista", personaId: "9" });
    expect(resolverEstilo("t:anime", catalogo, "realista")).toEqual({ style: "anime", semPersona: true });
    expect(resolverEstilo("", catalogo, "cinematografico")).toEqual({ style: "cinematografico" });
  });
});
