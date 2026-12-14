import { describe, expect, it } from "vitest";
import { maisNovosPrimeiro, momentoDaMidia, versoesAnteriores } from "@/lib/galeriaProntos";

const v = (id: string, draft_id: number, ms: number, w = 1080, h = 1920) => ({
  id, draft_id, w, h, date: "2026-12-12 10:00:00", url: `https://s3.exemplo/videos/${ms}-abc.mp4`,
});

describe("vídeos prontos da galeria", () => {
  it("lê o instante do nome do arquivo e cai na data do rascunho", () => {
    expect(momentoDaMidia(v("a", 1, 1797104268556))).toBe(1797104268556);
    expect(momentoDaMidia({ url: "https://s3.exemplo/videos/filme.mp4", date: "2026-12-12T10:00:00Z" })).toBe(Date.parse("2026-12-12T10:00:00Z"));
    expect(momentoDaMidia({ url: "", date: "" })).toBe(0);
  });

  it("marca como anterior a remontagem mais velha do mesmo rascunho e formato", () => {
    const itens = [v("a", 616, 1797100660558), v("b", 616, 1797103531401), v("c", 616, 1797104268556)];
    expect([...versoesAnteriores(itens)].sort()).toEqual(["616-a", "616-b"]);
  });

  it("formatos diferentes e rascunhos diferentes não competem", () => {
    const itens = [v("em-pe", 616, 1797104268556), v("deitado", 616, 1797102601207, 1920, 1080), v("outro", 617, 1797000000000)];
    expect(versoesAnteriores(itens).size).toBe(0);
  });

  it("ordena do mais novo para o mais antigo", () => {
    const itens = [v("a", 1, 1797100660558), v("c", 2, 1797104268556), v("b", 3, 1797103531401)];
    expect(maisNovosPrimeiro(itens).map((i) => i.id)).toEqual(["c", "b", "a"]);
  });
});
