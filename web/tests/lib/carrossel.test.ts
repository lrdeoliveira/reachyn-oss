import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
  acompanhamentoTerminou, acompanharRascunho, acompanhandoRascunho, mensagemDoCarrossel, resumirCarrossel,
} from "@/lib/carrossel";

const pronto = (n: number) => ({ index: n, status: "ready", slide_url: `https://x/${n}.png` });
const erro = (n: number, extra = {}) => ({ index: n, status: "error", error: "a imagem do slide não foi gerada", ...extra });

describe("mensagem por slide (A5)", () => {
  it("plano 'ready' com 4 prontos e 1 erro NÃO diz Pronto", () => {
    const plano = { status: "ready", slides: [pronto(1), pronto(2), erro(3), pronto(4), pronto(5)] };
    const msg = mensagemDoCarrossel(plano);
    expect(msg).toContain("4 de 5 prontos");
    expect(msg).toContain("tentar novamente o slide 3");
    expect(msg).not.toContain("Pronto");
    expect(resumirCarrossel(plano).erros).toEqual([2]);
    expect(acompanhamentoTerminou(plano)).toBe(true);
  });

  it("tudo pronto diz Pronto", () => {
    expect(mensagemDoCarrossel({ status: "ready", slides: [pronto(1), pronto(2)] })).toBe("✅ Pronto.");
  });

  it("capa falhou: lista as canceladas e o custo da retomada", () => {
    const plano = {
      status: "ready",
      slides: [erro(1), erro(2, { cancelado: true }), erro(3, { error: "cancelado: a capa falhou" }), pronto(4)],
    };
    const r = resumirCarrossel(plano);
    expect(r.capaFalhou).toBe(true);
    expect(r.canceladas).toEqual([1, 2]);
    expect(r.custoRetomada).toBe(3);
    const msg = mensagemDoCarrossel(plano);
    expect(msg).toContain("slides 2 e 3");
    expect(msg).toContain("custa 3 imagens");
  });

  it("enquanto renderiza ou escreve, não termina", () => {
    const rend = { status: "ready", slides: [pronto(1), { index: 2, status: "rendering" }] };
    expect(acompanhamentoTerminou(rend)).toBe(false);
    expect(mensagemDoCarrossel(rend)).toContain("1/2");
    expect(acompanhamentoTerminou({ status: "generating", slides: [] })).toBe(false);
  });
});

describe("uma leitura ativa por rascunho", () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  it("iniciar de novo cancela a anterior; a resposta atrasada da antiga é ignorada", async () => {
    let soltar: (v: string) => void = () => {};
    const antigaLer = vi.fn(() => new Promise<string>((r) => { soltar = r; }));
    const antigaAoLer = vi.fn(() => false);
    acompanharRascunho({ draftId: "1", ler: antigaLer, aoLer: antigaAoLer, intervaloMs: 10 });
    await vi.advanceTimersByTimeAsync(10); // leitura da antiga em voo
    expect(antigaLer).toHaveBeenCalledTimes(1);

    const novaLer = vi.fn(async () => "nova");
    const novaAoLer = vi.fn(() => true);
    acompanharRascunho({ draftId: "1", ler: novaLer, aoLer: novaAoLer, intervaloMs: 10 });
    soltar("antiga"); // a resposta da antiga chega depois de ela ter sido substituída
    await vi.advanceTimersByTimeAsync(50);

    expect(antigaAoLer).not.toHaveBeenCalled();
    expect(novaAoLer).toHaveBeenCalledTimes(1);
    expect(antigaLer).toHaveBeenCalledTimes(1); // nunca agendou a segunda
    expect(acompanhandoRascunho("1")).toBe(false); // terminou e se removeu
  });

  it("não sobrepõe leituras: a próxima só é agendada depois que a atual responde", async () => {
    let soltar: () => void = () => {};
    const ler = vi.fn(() => new Promise<null>((r) => { soltar = () => r(null); }));
    const cancelar = acompanharRascunho({ draftId: "2", ler, aoLer: () => false, intervaloMs: 10 });
    await vi.advanceTimersByTimeAsync(100);
    expect(ler).toHaveBeenCalledTimes(1);
    soltar();
    await vi.advanceTimersByTimeAsync(10);
    expect(ler).toHaveBeenCalledTimes(2);
    cancelar();
  });

  it("estourar o limite avisa e para", async () => {
    const aoEstourar = vi.fn();
    acompanharRascunho({ draftId: "3", ler: async () => null, aoLer: () => false, aoEstourar, intervaloMs: 10, maxLeituras: 3 });
    await vi.advanceTimersByTimeAsync(100);
    expect(aoEstourar).toHaveBeenCalledTimes(1);
    expect(acompanhandoRascunho("3")).toBe(false);
  });
});
