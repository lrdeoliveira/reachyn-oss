import { describe, expect, it } from "vitest";
import { chaveDispensaOnboarding, montarPassos } from "@/lib/onboarding";

const base = { researched: false, connected: false, media: false, published: false, publish_failed: false };

describe("chaveDispensaOnboarding", () => {
  it("separa por usuário e por marca", () => {
    const a = chaveDispensaOnboarding(1, 10);
    expect(a).not.toBe(chaveDispensaOnboarding(1, 11));
    expect(a).not.toBe(chaveDispensaOnboarding(2, 10));
    expect(a).toBe(chaveDispensaOnboarding(1, 10));
  });
  it("sem usuário ou marca não há chave (nada é lido nem gravado)", () => {
    expect(chaveDispensaOnboarding(null, 10)).toBeNull();
    expect(chaveDispensaOnboarding(1, undefined)).toBeNull();
  });
});

describe("montarPassos", () => {
  it("a primeira ação é pesquisar/resumir, antes de conectar rede", () => {
    const keys = montarPassos(base).map((p) => p.key);
    expect(keys[0]).toBe("researched");
    expect(keys.indexOf("researched")).toBeLessThan(keys.indexOf("connected"));
  });
  it("só falhas: vira Resolver publicação, apontando ao histórico, e não conta como feito", () => {
    const p = montarPassos({ ...base, publish_failed: true }).find((x) => x.key === "published")!;
    expect(p.label).toBe("Resolver publicação");
    expect(p.href).toBe("/publicacoes");
    expect(p.feito).toBe(false);
  });
  it("com entrega real reconhece o avanço e mantém as pendências", () => {
    const passos = montarPassos({ ...base, published: true });
    expect(passos.find((x) => x.key === "published")).toMatchObject({ feito: true, label: "Aprove e publique" });
    expect(passos.filter((x) => !x.feito).length).toBe(3);
  });
});
