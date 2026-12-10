// (d) IMAGEM: escrever o pedido, gerar e ver a peça na Galeria com o motor que a gerou.
import { test, expect, capturar, irPeloMenu } from "./support/fixtures";
import { MODELOS_IMAGEM } from "./support/console-simulado";

const PEDIDO = "pacote de café especial sobre saco de juta, foto de produto";

test("imagem: gera com o motor padrão e a peça aparece na Galeria", async ({ page, sim }, info) => {
  await page.goto("/imagem");
  await expect(page.getByRole("tab", { name: "Imagem" })).toHaveAttribute("aria-selected", "true");
  await page.getByPlaceholder(/pequena empresária sorrindo no balcão/).fill(PEDIDO);

  const pedido = page.waitForResponse((r) => r.url().endsWith("/api/studio/media") && r.request().method() === "POST");
  await page.getByRole("button", { name: "Gerar imagem" }).click();
  const corpo = (await pedido).request().postDataJSON() as Record<string, unknown>;

  // Padrão da tela = o motor MAIS BARATO do catálogo (Studio.tsx), sem o usuário escolher.
  const barato = [...MODELOS_IMAGEM].sort((a, b) => a.cost_credits - b.cost_credits)[0];
  expect(corpo).toMatchObject({ kind: "image", prompt: PEDIDO, model: barato.slug });

  // Resposta síncrona: o botão volta e a imagem nova já aparece na própria tela.
  await expect(page.getByRole("button", { name: "Gerar imagem" })).toBeEnabled();
  await expect(page.locator(`main img[src^="/e2e-midia/"]`).first()).toBeVisible();
  await capturar(page, info, "1-tela-imagem");

  await irPeloMenu(page, "Galeria", "Galeria");
  await expect(page).toHaveURL(/\/galeria$/);
  const img = page.getByRole("img", { name: PEDIDO.slice(0, 60) });
  await expect(img).toBeVisible();
  await expect(img).toHaveJSProperty("naturalWidth", 256); // a mídia carregou de verdade (não é ícone de quebrado)
  await expect(page.getByTitle(`Modelo: ${barato.display_name}`)).toBeVisible();
  expect(sim.pedidos).toHaveLength(1);
  await capturar(page, info, "2-galeria");
});
