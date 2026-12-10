import { describe, expect, it } from "vitest";
import { lerAlvoReddit, perfisPadrao, resumoPublicacao } from "@/components/studio/publicacao";

const perfil = (id: string, is_default = false) => ({ id, name: id, is_default, accounts: [] });

describe("regras da publicação do Estúdio", () => {
  it("perfis por padrão: só os principais; sem principal, o primeiro; sem perfis, nenhum", () => {
    expect(perfisPadrao([perfil("a"), perfil("b", true), perfil("c", true)])).toEqual(["b", "c"]);
    expect(perfisPadrao([perfil("a"), perfil("b")])).toEqual(["a"]);
    expect(perfisPadrao([])).toEqual([]);
  });

  it("só diz Publicado quando todas as redes foram", () => {
    expect(resumoPublicacao([{ platform: "x", ok: true }, { platform: "linkedin", ok: true, skipped: true, profile: "Loja" }]))
      .toBe("🚀 Publicado: x ✅  Loja · linkedin ✅ (já estava no ar)");
    expect(resumoPublicacao([{ platform: "x", ok: true }, { platform: "reddit", ok: false, detail: "banido" }]))
      .toBe("⚠️ Publicado em parte: x ✅  reddit ❌ (banido) — publique de novo para tentar só as que falharam.");
    expect(resumoPublicacao([{ platform: "x", ok: false }])).toBe("❌ Não publicou: x ❌");
    expect(resumoPublicacao([])).toBe("❌ Não publicou: nenhuma rede elegível");
  });

  it("alvo do Reddit lembrado: separa r/ e u/; valor antigo sem prefixo fica sem alvo (a tela mantém r/)", () => {
    expect(lerAlvoReddit("u/RedFox")).toEqual({ alvo: "u", nome: "RedFox" });
    expect(lerAlvoReddit(" R/brasil ")).toEqual({ alvo: "r", nome: "brasil" });
    expect(lerAlvoReddit("brasil")).toEqual({ alvo: null, nome: "brasil" });
  });
});
