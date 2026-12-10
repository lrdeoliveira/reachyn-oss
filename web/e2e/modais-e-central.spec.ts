// (e) MODAIS fecham com Esc. (f) O painel da Central de tarefas abre PARA BAIXO e cabe na janela.
import { test, expect, capturar, abrirCentral } from "./support/fixtures";
import { ConsoleSimulado } from "./support/console-simulado";

/** Deixa N tarefas "em andamento" no navegador antes da página abrir (como depois de um F5). */
async function comTarefas(page: import("@playwright/test").Page, n: number) {
  const tarefas = ConsoleSimulado.tarefasNoNavegador(n);
  await page.addInitScript((t) => {
    if (!window.sessionStorage.getItem("e2e.semeado")) {
      window.localStorage.setItem("reachyn.jobs", JSON.stringify(t));
      window.sessionStorage.setItem("e2e.semeado", "1");
    }
  }, tarefas);
}

test("modais fecham com Esc: visualizador da Galeria e confirmação de cancelamento", async ({ page, sim }, info) => {
  sim.semear("image", "vitrine da cafeteria ao entardecer");
  await comTarefas(page, 1);
  await page.goto("/galeria");

  // 1) Visualizador "Ver maior" da Galeria.
  const card = page.getByRole("img", { name: "vitrine da cafeteria ao entardecer" });
  await expect(card).toBeVisible();
  await page.getByRole("button", { name: "Ver maior" }).click();
  const visualizador = page.locator("div[style*='position: fixed']").filter({ has: page.getByText("vitrine da cafeteria ao entardecer", { exact: true }) });
  await expect(visualizador).toBeVisible();
  await capturar(page, info, "1-visualizador-aberto");
  await page.keyboard.press("Escape");
  await expect(visualizador).toBeHidden();

  // 2) Confirmação de cancelamento: Esc = "Voltar" (não cancela nada no servidor).
  const painel = await abrirCentral(page);
  await painel.locator(".jobs-item").first().getByRole("button", { name: "Cancelar" }).click();
  const dialogo = page.getByRole("dialog");
  await expect(dialogo).toBeVisible();
  await capturar(page, info, "2-confirmacao-aberta");
  await page.keyboard.press("Escape");
  await expect(dialogo).toBeHidden();
  await expect(painel.locator(".jobs-item").first().locator(".jobs-meta")).toContainText("gerando…");
  expect(sim.cancelados).toEqual([]);
});

for (const janela of [
  { nome: "notebook 1366x768", width: 1366, height: 768 },
  { nome: "janela baixa 1280x600", width: 1280, height: 600 },
]) {
  test(`Central de tarefas abre para baixo e cabe na janela (${janela.nome}, 12 tarefas)`, async ({ page, sim }, info) => {
    void sim;
    await page.setViewportSize({ width: janela.width, height: janela.height });
    await comTarefas(page, 12);
    await page.goto("/galeria");

    const botao = page.getByRole("button", { name: "Central de tarefas" });
    await expect(botao.locator(".jobs-badge")).toHaveText("12");
    const painel = await abrirCentral(page);
    await expect(painel.locator(".jobs-item")).toHaveCount(12);
    await capturar(page, info, `${janela.width}x${janela.height}`);

    const b = (await botao.boundingBox())!;
    const p = (await painel.boundingBox())!;
    // Para BAIXO: o topo do painel fica abaixo do botão (antes abria para cima e saía da tela).
    expect(p.y).toBeGreaterThanOrEqual(b.y + b.height);
    // Dentro da janela, nos quatro lados.
    expect(p.x).toBeGreaterThanOrEqual(0);
    expect(p.y).toBeGreaterThanOrEqual(0);
    expect(p.x + p.width).toBeLessThanOrEqual(janela.width);
    expect(p.y + p.height).toBeLessThanOrEqual(janela.height);
    // Muitas tarefas não esticam o painel: ele rola por dentro e a última é alcançável.
    const rola = await painel.evaluate((el) => el.scrollHeight > el.clientHeight);
    expect(rola).toBe(true);
    const ultima = painel.locator(".jobs-item").last();
    await ultima.scrollIntoViewIfNeeded();
    await expect(ultima).toBeInViewport();
  });
}
