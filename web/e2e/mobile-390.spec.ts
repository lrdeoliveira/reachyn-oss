// Responsividade mobile (390×844 px): visita as principais rotas de criação e suas abas,
// garantindo zero erros de console/página e ausência de estouro horizontal.
import { test, expect } from "./support/fixtures";

const ROTAS_MOBILE: { rota: string; rotulo: string }[] = [
  { rota: "/video?modo=filme", rotulo: "Vídeo · Filme" },
  { rota: "/video?modo=montar", rotulo: "Vídeo · Montar clipes" },
  { rota: "/video?modo=apresentador", rotulo: "Vídeo · Apresentador" },
  { rota: "/video?modo=rapido", rotulo: "Vídeo · Clipe rápido" },
  { rota: "/video?modo=motion", rotulo: "Vídeo · Animar foto" },
  { rota: "/video?modo=cortes", rotulo: "Vídeo · Cortes" },
  { rota: "/imagem?modo=completo", rotulo: "Imagem · Imagem" },
  { rota: "/imagem?modo=gif", rotulo: "Imagem · GIF" },
  { rota: "/imagem?modo=logo", rotulo: "Imagem · Logo" },
  { rota: "/imagem?modo=carrossel", rotulo: "Imagem · Carrossel" },
  { rota: "/audio?modo=narracao", rotulo: "Áudio · Narração" },
  { rota: "/audio?modo=musica", rotulo: "Áudio · Música" },
  { rota: "/acabamento?modo=redimensionar", rotulo: "Acabamento · Redimensionar" },
  { rota: "/acabamento?modo=juntar", rotulo: "Acabamento · Juntar clipes" },
  { rota: "/acabamento?modo=legendar", rotulo: "Acabamento · Legendar" },
  { rota: "/acabamento?modo=texto", rotulo: "Acabamento · Texto animado" },
  { rota: "/acabamento?modo=dublar", rotulo: "Acabamento · Dublar" },
  { rota: "/aprovar", rotulo: "Aprovar" },
  { rota: "/pronuncia", rotulo: "Pronúncia e voz" },
];

test("telas de criação sem estouro horizontal nem erros em mobile 390×844", async ({ page, sim, vigias }) => {
  test.setTimeout(180_000);
  await page.setViewportSize({ width: 390, height: 844 });

  const problemas: string[] = [];

  for (const { rota, rotulo } of ROTAS_MOBILE) {
    await test.step(rotulo, async () => {
      const antesConsole = vigias.errosConsole.length;
      await page.goto(rota);
      await sim.aguardarSilencio();

      await expect(page.getByText("Não foi possível abrir esta tela")).toHaveCount(0);
      await expect(page.getByText(/Application error|This page couldn.t load/)).toHaveCount(0);

      const medicao = await page.evaluate(() => {
        const innerWidth = window.innerWidth;
        const scrollWidth = document.documentElement.scrollWidth;
        const estourados: string[] = [];
        const cortados: string[] = [];
        if (scrollWidth > innerWidth + 2) {
          for (const el of Array.from(document.querySelectorAll("*"))) {
            const r = el.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) continue;
            if (r.right > innerWidth + 2) {
              const cls = typeof el.className === "string" && el.className.trim() ? `.${el.className.trim().replace(/\s+/g, ".")}` : "";
              estourados.push(`${el.tagName.toLowerCase()}${cls}[right=${Math.round(r.right)},w=${Math.round(r.width)}]`);
              if (estourados.length >= 6) break;
            }
          }
        }
        // Controles dentro de main não podem ser cortados pelo overflow:hidden de .card
        // (exceto botões dentro de [role="tablist"], que rolam horizontalmente de forma contida).
        for (const el of Array.from(document.querySelectorAll("main input, main select, main textarea, main button, main [role='tablist']"))) {
          if (el.closest("[role='tablist']") && !el.matches("[role='tablist']")) continue;
          const r = el.getBoundingClientRect();
          if (r.width === 0 || r.height === 0) continue;
          if (r.right > innerWidth + 2) {
            const cls = typeof el.className === "string" && el.className.trim() ? `.${el.className.trim().replace(/\s+/g, ".")}` : "";
            cortados.push(`${el.tagName.toLowerCase()}${cls}[right=${Math.round(r.right)},w=${Math.round(r.width)}]`);
            if (cortados.length >= 6) break;
          }
        }
        return { innerWidth, scrollWidth, estourados, cortados };
      });

      if (medicao.scrollWidth > medicao.innerWidth + 2) {
        problemas.push(`${rota}: scrollWidth=${medicao.scrollWidth} > innerWidth=${medicao.innerWidth} (${medicao.estourados.join(", ")})`);
      }
      if (medicao.cortados.length > 0) {
        problemas.push(`${rota}: controles cortados fora de ${medicao.innerWidth}px (${medicao.cortados.join(", ")})`);
      }

      for (const e of vigias.errosConsole.slice(antesConsole)) {
        problemas.push(`${rota}: console.error → ${e}`);
      }
    });
  }

  expect(problemas, "problemas de responsividade mobile 390×844").toEqual([]);
});
