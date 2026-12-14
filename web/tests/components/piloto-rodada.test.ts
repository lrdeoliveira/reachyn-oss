import { describe, expect, it } from "vitest";
import { desfechoDaRodada, destinoDaPeca, destinoDoDia, mensagemDeLimpeza, placeholderDoDia, rotuloDaCaixaEmAndamento, semanaSemHerdado, vaiAoAr } from "@/components/piloto/tipos";

describe("textos da rodada do piloto", () => {
  it("vai ao ar só enquanto agendada (revisão 2026-12-13: cancelada mostrava o horário)", () => {
    expect(vaiAoAr({ estado: "agendada", agendada_para: "2026-12-16T22:00:00Z" })).toBe("2026-12-16T22:00:00Z");
    expect(vaiAoAr({ estado: "recusada", agendada_para: "2026-12-16T22:00:00Z" })).toBeNull();
    expect(vaiAoAr({ estado: "publicada", agendada_para: "2026-12-16T22:00:00Z" })).toBeNull();
  });

  it("publicada em parte diz quais redes faltaram; completa não diz nada", () => {
    expect(desfechoDaRodada({ estado: "publicada", publicacao: "parcial", redes_falhas: ["9:16 · instagram"] })).toContain("falhou em 9:16 · instagram");
    expect(desfechoDaRodada({ estado: "publicada", publicacao: "completa", redes_falhas: [] })).toBeNull();
    expect(desfechoDaRodada({ estado: "agendada", publicacao: null })).toBeNull();
  });
});

describe("assunto por dia e limpar peças", () => {
  it("placeholder do dia mostra o geral e diz que vazio usa o geral", () => {
    expect(placeholderDoDia("  tecnologia ")).toBe("Em branco = geral (tecnologia)");
    expect(placeholderDoDia("")).toBe("Em branco = automático");
    expect(placeholderDoDia("", "Em branco = sem tom definido")).toBe("Em branco = sem tom definido");
  });

  it("dia igual ao geral volta em branco; diferente e perfis próprios ficam", () => {
    const dia = { estilo: "vox", legendas: true, musica: true };
    const s = semanaSemHerdado(
      { 1: { ...dia, assunto: " Tecnologia ", publico: "iniciantes", tom: "leve", perfis: [2, 1] }, 3: { ...dia, assunto: "culinária", perfis: [2] } },
      { assunto: "tecnologia", publico: "iniciantes", tom: "direto" }, [1, 2]);
    expect([s[1].assunto, s[1].publico, s[1].tom, s[1].perfis]).toEqual(["", "", "leve", []]);
    expect([s[3].assunto, s[3].perfis]).toEqual(["culinária", [2]]);
    // Sem geral não há o que herdar: o valor do dia fica.
    expect(semanaSemHerdado({ 1: { ...dia, assunto: "x" } }, { assunto: "", publico: "", tom: "" }, [1])[1].assunto).toBe("x");
  });

  it("o seletor de perfis do dia explica o em branco e a escolha", () => {
    const perfis = [{ id: 1, name: "Canal A", is_default: true }, { id: 2, name: "Canal B", is_default: false }];
    expect(destinoDoDia([], perfis, [1, 2])).toBe("Em branco = todos os perfis do piloto (Canal A, Canal B)");
    expect(destinoDoDia([2, 9], perfis, [1, 2])).toBe("Só em: Canal B");
  });

  it("a lista de peças mostra perfis e redes de destino", () => {
    expect(destinoDaPeca({ destino: { perfis: [{ id: 2, nome: "Canal B" }], redes: [{ formato: "9:16", redes: ["youtube", "tiktok"] }, { formato: "16:9", redes: ["youtube"] }] } })).toBe("publica em Canal B (youtube, tiktok)");
    expect(destinoDaPeca({ destino: null })).toBe("");
  });

  it("a confirmação de limpar diz quantas serão arquivadas e que nada é apagado", () => {
    const um = mensagemDeLimpeza({ encerradas: 1, em_andamento: 0 });
    expect(um).toContain("1 peça encerrada");
    expect(um).toContain("ficam guardadas");
    expect(um).toContain("agendadas");
    expect(mensagemDeLimpeza({ encerradas: 7, em_andamento: 2 })).toContain("7 peças encerradas");
  });

  it("a caixa de cancelar em andamento traz a quantidade", () => {
    expect(rotuloDaCaixaEmAndamento(1)).toBe("Também cancelar a 1 peça em andamento (não gera mais nada nelas)");
    expect(rotuloDaCaixaEmAndamento(3)).toContain("as 3 peças em andamento");
  });
});
