// (a) ENTRAR: sem sessão, o painel manda para a tela de login do console; o login certo traz de
// volta ao painel com a conta carregada na barra lateral.
import { test, expect, capturar } from "./support/fixtures";
import { USUARIA } from "./support/console-simulado";

test("sem sessão vai para o login e, ao entrar, chega ao painel com a conta carregada", async ({ page, sim }, info) => {
  sim.logado = false;
  await page.goto("/");

  // O layout pergunta /api/me, recebe 401 e leva à tela de login do console.
  await expect(page).toHaveURL(/\/app\/login$/);
  await expect(page.getByRole("heading", { name: "Entre na sua conta" })).toBeVisible();

  // Senha errada: continua no login, com o aviso do console.
  await page.getByLabel("E-mail").fill(USUARIA.email);
  await page.getByLabel("Senha").fill("senha-errada");
  await page.getByRole("button", { name: "Entrar" }).click();
  await expect(page.getByRole("alert")).toContainText("credenciais não correspondem");
  expect(sim.logado).toBe(false);

  await page.getByLabel("E-mail").fill(USUARIA.email);
  await page.getByLabel("Senha").fill(USUARIA.senha);
  await capturar(page, info, "1-login");
  await page.getByRole("button", { name: "Entrar" }).click();

  // Painel: endereço da home, conta na barra lateral, menu e a primeira etapa (Pesquisar).
  await expect(page).toHaveURL(/\/$/);
  const lateral = page.locator("aside.side");
  await expect(lateral.getByText(USUARIA.email)).toBeVisible();
  await expect(lateral.getByRole("link", { name: "Pesquisar" })).toHaveAttribute("aria-current", "page");
  await expect(lateral.getByRole("button", { name: "Sair" })).toBeVisible();
  await expect(page.locator("main h1").first()).toBeVisible();
  await capturar(page, info, "2-painel");
});
