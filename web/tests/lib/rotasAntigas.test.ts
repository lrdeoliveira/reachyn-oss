import { existsSync, readdirSync, readFileSync, statSync } from "node:fs";
import { join, relative } from "node:path";
import { describe, expect, it } from "vitest";
import nextConfig from "@/next.config";
import { ROTAS_ANTIGAS, redirecionamentos } from "@/lib/rotasAntigas";

// 🔀 Rotas antigas: o endereço velho continua funcionando (redirect no next.config), a pasta dele
// não existe mais e nada no app ainda manda o usuário para lá.

const RAIZ = join(__dirname, "..", "..");
const DASH = join(RAIZ, "app", "(dash)");
const paginaDe = (rota: string) => join(DASH, rota === "/" ? "" : rota, "page.tsx");
const caminho = (url: string) => url.split(/[?#]/)[0];

function arquivos(dir: string): string[] {
  return readdirSync(dir).flatMap((n) => {
    const p = join(dir, n);
    return statSync(p).isDirectory() ? arquivos(p) : /\.tsx?$/.test(n) ? [p] : [];
  });
}

describe("rotas antigas", () => {
  it("o next.config devolve um redirecionamento 307 para cada rota antiga", async () => {
    const r = await nextConfig.redirects!();
    expect(r).toEqual(redirecionamentos());
    expect(r).toHaveLength(ROTAS_ANTIGAS.length);
    for (const x of r) expect(x.permanent).toBe(false);
    // As do plano de revisão (14) + a segunda tela de aprovação.
    expect(r.map((x) => x.source).sort()).toEqual([
      "/aprovacoes", "/carrossel", "/cenarios", "/config", "/conteudo", "/cortes", "/elementos", "/escaleta",
      "/jetson", "/motion", "/musica", "/personagens", "/pesquisar", "/roteiro", "/vox",
    ]);
  });

  it("cada destino é uma tela que existe, e nenhum destino é outra rota antiga (sem corrente)", () => {
    const antigas = new Set(ROTAS_ANTIGAS.map((r) => r.de));
    for (const r of ROTAS_ANTIGAS) {
      expect(existsSync(paginaDe(caminho(r.para))), `${r.de} → ${r.para}: destino sem page.tsx`).toBe(true);
      expect(antigas.has(caminho(r.para)), `${r.de} → ${r.para}: destino também é rota antiga`).toBe(false);
    }
    expect(antigas.size).toBe(ROTAS_ANTIGAS.length);
  });

  it("a pasta da rota antiga não existe mais (o redirect do next.config é o único caminho)", () => {
    for (const r of ROTAS_ANTIGAS) expect(existsSync(join(DASH, r.de)), `sobrou app/(dash)${r.de}`).toBe(false);
  });

  it("nenhum link do app aponta para rota antiga", () => {
    const fontes = [...arquivos(join(RAIZ, "app")), ...arquivos(join(RAIZ, "components")), ...arquivos(join(RAIZ, "lib"))]
      .filter((p) => !p.endsWith(join("lib", "rotasAntigas.ts")));
    const nomes = ROTAS_ANTIGAS.map((r) => r.de.slice(1)).join("|");
    // Aspas/crase + /rota + fim do endereço. "/roteiro/render" (API) e "/api/..." não casam.
    const rx = new RegExp(`["'\`]/(${nomes})(["'\`?#])`);
    const achados = fontes.flatMap((p) => readFileSync(p, "utf8").split("\n")
      .flatMap((l, i) => (rx.test(l) && !/^\s*(\/\/|\*|\/\*)/.test(l) ? [`${relative(RAIZ, p)}:${i + 1}`] : [])));
    expect(achados).toEqual([]);
  });

  it("todo item do menu lateral leva a uma tela que existe", () => {
    const nav = readFileSync(join(RAIZ, "components", "SideNav.tsx"), "utf8");
    const hrefs = [...nav.matchAll(/href: "([^"]+)"/g)].map((m) => m[1]);
    expect(hrefs.length).toBeGreaterThan(15);
    for (const h of hrefs) expect(existsSync(paginaDe(h)), `menu aponta para ${h} sem page.tsx`).toBe(true);
    expect(hrefs).toContain("/aprovar");
  });
});
