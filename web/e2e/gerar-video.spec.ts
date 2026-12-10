// (b) VÍDEO de ponta a ponta no navegador — o par do JornadaGerarVideoTest do console:
// escrever o pedido, NÃO escolher modelo, gerar → a tarefa aparece na Central → conclui →
// a Galeria mostra o clipe com a etiqueta de quem gerou.
// (c) CANCELAR uma tarefa em andamento pela Central.
import { test, expect, capturar, abrirCentral } from "./support/fixtures";
import { MODELOS_VIDEO } from "./support/console-simulado";

const PEDIDO = "uma xícara de café fumegante numa mesa de madeira, luz da manhã";

async function pedirVideo(page: import("@playwright/test").Page) {
  await page.goto("/video");
  await page.getByRole("tab", { name: "Clipe rápido" }).click();
  await expect(page.getByRole("tab", { name: "Clipe rápido" })).toHaveAttribute("aria-selected", "true");
  const prompt = page.getByPlaceholder(/a empresária caminhando pela loja/);
  await prompt.fill(PEDIDO);
  // O seletor de modelo NÃO é tocado: vale o padrão que a tela escolhe sozinha.
  const pedido = page.waitForResponse((r) => r.url().endsWith("/api/studio/media") && r.request().method() === "POST");
  await page.getByRole("button", { name: "Gerar vídeo" }).click();
  return (await pedido).request().postDataJSON() as Record<string, unknown>;
}

test("vídeo sem escolher modelo: gera, acompanha na Central, conclui e aparece na Galeria com quem gerou", async ({ page, sim }, info) => {
  const corpo = await pedirVideo(page);

  // O pedido saiu com o texto escrito e com o motor PADRÃO do catálogo (o 1º, a ponte) —
  // nunca um motor de máquina local.
  expect(corpo).toMatchObject({ kind: "video", prompt: PEDIDO, model: MODELOS_VIDEO[0].slug });
  expect(String(corpo.model)).not.toMatch(/jetson|mac|colab/);
  const draftId = sim.pedidos[0].draftId;

  // Botão trava enquanto gera (evita pedido duplicado) e a tela explica o que acontece.
  await expect(page.getByRole("button", { name: /Gerando vídeo/ })).toBeDisabled();
  await expect(page.getByText("Vídeo em geração — aparece na galeria em alguns minutos.")).toBeVisible();

  // Central de tarefas: 1 em andamento.
  const sino = page.getByRole("button", { name: "Central de tarefas" });
  await expect(sino.locator(".jobs-badge")).toHaveText("1");
  const painel = await abrirCentral(page);
  const item = painel.locator(".jobs-item").first();
  await expect(item.locator(".jobs-label")).toContainText("🎬 Vídeo");
  await expect(item.locator(".jobs-label")).not.toContainText("sem título");
  await expect(item.locator(".jobs-label")).toContainText("uma xícara de café");
  await expect(item.locator(".jobs-meta")).toContainText("gerando…");
  await capturar(page, info, "1-central-gerando");

  // O worker termina: a mídia entra no rascunho. A Central percebe sozinha no próximo ciclo (8 s).
  sim.concluir(draftId);
  await expect(item.locator(".jobs-meta")).toHaveText("pronto", { timeout: 20_000 });
  await expect(page.getByRole("status").getByText(/pronto!/)).toBeVisible();
  await expect(sino.locator(".jobs-badge")).toHaveText("✓");
  await capturar(page, info, "2-central-pronto");

  // "Ver" da tarefa leva à Galeria, onde o clipe está com a etiqueta do motor que o gerou.
  await item.getByRole("link", { name: "Ver" }).click();
  await expect(page).toHaveURL(/\/galeria$/);
  const card = page.locator("div", { has: page.getByTitle(PEDIDO.slice(0, 60), { exact: true }) }).filter({ has: page.locator("video") }).last();
  await expect(card).toBeVisible();
  await expect(card.getByTitle(`Modelo: ${MODELOS_VIDEO[0].display_name}`)).toBeVisible();
  await expect(card.getByTitle(`Modelo: ${MODELOS_VIDEO[0].display_name}`)).toContainText(MODELOS_VIDEO[0].display_name);
  await expect(card.locator("video")).toHaveAttribute("src", /\/e2e-midia\/.+\.mp4$/);
  // O clipe carregou de verdade (metadados lidos), não é o cartão de "mídia quebrada".
  await expect.poll(() => card.locator("video").evaluate((v: HTMLVideoElement) => v.readyState)).toBeGreaterThan(0);
  await capturar(page, info, "3-galeria");
});

test("cancelar pela Central: confirma, o servidor recebe o pedido e a tarefa fica como cancelada", async ({ page, sim }, info) => {
  await pedirVideo(page);
  const draftId = sim.pedidos[0].draftId;

  const painel = await abrirCentral(page);
  const item = painel.locator(".jobs-item").first();
  await expect(item.locator(".jobs-meta")).toContainText("gerando…");
  await item.getByRole("button", { name: "Cancelar" }).click();

  // Confirmação antes de descartar (perigo): título com o nome da tarefa e o aviso da cota.
  const dialogo = page.getByRole("dialog");
  await expect(dialogo).toBeVisible();
  await expect(dialogo).toContainText("O que já estiver gerando é descartado e a cota volta.");
  await capturar(page, info, "1-confirmar");
  await dialogo.getByRole("button", { name: "Cancelar tarefa" }).click();
  await expect(dialogo).toBeHidden();

  await expect(item.locator(".jobs-meta")).toHaveText("cancelada");
  await expect(page.getByRole("status").getByText("Tarefa cancelada.")).toBeVisible();
  await expect(painel.getByRole("button", { name: /Cancelar a tarefa em andamento/ })).toHaveCount(0);
  expect(sim.cancelados).toEqual([draftId]);
  await capturar(page, info, "2-cancelada");

  // Após cancelar pela Central, o acompanhamento local do Estúdio para e o botão volta a ficar clicável.
  await expect(page.getByRole("button", { name: "Gerar vídeo" })).toBeEnabled();
  await expect(page.getByRole("button", { name: /Gerando vídeo/ })).toHaveCount(0);
});
