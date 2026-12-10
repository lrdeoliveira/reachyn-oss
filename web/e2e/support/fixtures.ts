// Base dos testes de navegador: cada teste ganha um console simulado novo e três vigias.
//  1) REDE: qualquer pedido que saia do servidor local é BLOQUEADO e reprova o teste.
//  2) ERROS: exceção não tratada na página reprova; `console.error` fica anotado (o passeio pelo
//     menu exige zero).
//  3) CSRF: mutação sem X-XSRF-TOKEN reprova (o console real responderia 419).
import { test as base, expect, type Page, type TestInfo } from "@playwright/test";
import { mkdirSync } from "node:fs";
import path from "node:path";
import { ConsoleSimulado } from "./console-simulado";

export const CAPTURAS = path.join(__dirname, "..", "__capturas__");

type Vigias = { externos: string[]; errosPagina: string[]; errosConsole: string[] };

export const test = base.extend<{ sim: ConsoleSimulado; vigias: Vigias }>({
  vigias: [async ({ context, baseURL }, use) => {
    const origem = new URL(baseURL!).origin;
    const v: Vigias = { externos: [], errosPagina: [], errosConsole: [] };
    // Regra no CONTEXTO (vale para toda aba e todo worker): o que não é da origem local, aborta.
    await context.route((u) => u.origin !== origem && (u.protocol === "http:" || u.protocol === "https:"), (route) => {
      v.externos.push(`${route.request().method()} ${route.request().url()}`);
      return route.abort("blockedbyclient");
    });
    await context.routeWebSocket((u) => u.origin.replace(/^ws/, "http") !== origem, (ws) => {
      v.externos.push(`WS ${ws.url()}`);
      return ws.close();
    });
    await use(v);
    expect(v.externos, "pedidos para fora do servidor local (proibido no e2e)").toEqual([]);
    expect(v.errosPagina, "exceções não tratadas na página").toEqual([]);
  }, { auto: true }],

  sim: async ({ page, baseURL, vigias }, use) => {
    page.on("pageerror", (e) => vigias.errosPagina.push(`${e.name}: ${e.message}`));
    page.on("console", (msg) => { if (msg.type() === "error") vigias.errosConsole.push(`${msg.text()} @ ${msg.location().url}`); });
    const sim = new ConsoleSimulado(new URL(baseURL!).origin);
    await sim.instalar(page);
    await use(sim);
    expect(sim.semCsrf, "mutações sem X-XSRF-TOKEN (o console real devolveria 419)").toEqual([]);
  },
});

export { expect };

/** Captura de tela para conferência visual (git-ignorada). Nome = arquivo do teste + rótulo. */
export async function capturar(page: Page, info: TestInfo, rotulo: string, opts: { fullPage?: boolean } = {}) {
  mkdirSync(CAPTURAS, { recursive: true });
  const arq = path.join(CAPTURAS, `${path.basename(info.file, ".spec.ts")}--${rotulo}.png`);
  await page.screenshot({ path: arq, fullPage: opts.fullPage ?? false });
  return arq;
}

/** Abre a Central de tarefas (o sino só existe quando há alguma tarefa na lista). */
export async function abrirCentral(page: Page) {
  const botao = page.getByRole("button", { name: "Central de tarefas" });
  await expect(botao).toBeVisible();
  const painel = page.locator(".jobs-panel");
  if (!(await painel.isVisible())) await botao.click();
  await expect(painel).toBeVisible();
  return painel;
}

/** Navega pelo MENU lateral como o usuário: abre o grupo (acordeão) se preciso, rola na lista
 *  interna (.side-nav) se o item estiver abaixo da dobra e clica — sem precisar recolher nada. */
export async function irPeloMenu(page: Page, grupo: string, item: string): Promise<void> {
  const lateral = page.locator("aside.side");
  const link = lateral.getByRole("link", { name: item, exact: true });
  if (!(await link.isVisible())) await lateral.getByRole("button", { name: grupo, exact: true }).click();
  await expect(link).toBeVisible();
  await link.scrollIntoViewIfNeeded();
  await link.click();
}
