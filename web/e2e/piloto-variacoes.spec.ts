// Piloto novo: nenhum dia vem marcado e as variações de semana (até 4) aparecem como abas.
import { test, expect, capturar } from "./support/fixtures";

test("piloto novo nasce sem dias marcados e aceita até 4 variações de semana", async ({ page, sim }, info) => {
  void sim; // instala o console simulado
  await page.goto("/piloto");
  const abas = page.getByRole("tablist", { name: "Variações da semana" });
  await expect(abas).toBeVisible();
  await expect(abas.getByRole("tab")).toHaveCount(1);

  for (const dia of ["Segunda", "Terça", "Quarta", "Quinta", "Sexta", "Sábado", "Domingo"]) {
    await expect(page.getByRole("button", { name: dia, exact: true })).toHaveAttribute("aria-pressed", "false");
  }
  await expect(page.getByText("Marque ao menos um dia.")).toBeVisible();
  await capturar(page, info, "1-piloto-novo-sem-dias", { fullPage: true });

  const variacao = page.getByRole("button", { name: "Variação" });
  for (let n = 2; n <= 4; n++) {
    await variacao.click();
    await expect(abas.getByRole("tab")).toHaveCount(n);
  }
  await expect(variacao).toHaveCount(0); // na 4ª o botão some
  await page.mouse.move(5, 5);
  // Só uma aba destacada: a selecionada.
  await page.waitForTimeout(600); // fim da transição de cor da aba anterior
  await expect(abas.locator("button.chip.on")).toHaveCount(1);
  await expect(abas.getByRole("tab", { selected: true })).toHaveText("Semana D");
  await capturar(page, info, "2-quatro-variacoes", { fullPage: true });
});
