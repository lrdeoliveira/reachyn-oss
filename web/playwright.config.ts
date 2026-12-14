import { defineConfig, devices } from "@playwright/test";

// 🧭 Jornadas no NAVEGADOR (e2e/). O console Laravel NÃO sobe: cada teste simula o console com
// page.route (e2e/support/console-simulado.ts) e qualquer pedido para fora do servidor local
// reprova o teste. Nada de credencial real nem de site de produção.
//
// Servidor: build de produção + `next start` numa porta própria (3997), com
// NEXT_PUBLIC_CONSOLE_URL="" — o web chama o console por caminho relativo, igual em produção
// (mesma origem). E2E_DEV=1 troca por `next dev` (mais rápido para iterar, mais lento por rota).
// Navegador: o Microsoft Edge instalado na máquina (channel "msedge"), sem baixar browser.
// E2E_CANAL troca o canal (o CI na VPS usa "chrome": a montagem no navegador codifica H.264 por
// WebCodecs, e o Chromium de código aberto não traz o codificador, só o Chrome e o Edge).
// E2E_CHROMIUM=1 usa o Chromium do Playwright (exige `npx playwright install chromium`).
const PORTA = Number(process.env.E2E_PORT ?? 3997);
const BASE = `http://localhost:${PORTA}`;
const dev = process.env.E2E_DEV === "1";

export default defineConfig({
  testDir: "./e2e",
  outputDir: "./e2e/__resultados__",
  // Jornadas compartilham o mesmo servidor, mas cada teste tem o seu contexto e o seu console
  // simulado — dá para rodar em paralelo sem um pisar no outro.
  fullyParallel: true,
  workers: process.env.CI ? 2 : 4,
  forbidOnly: !!process.env.CI,
  retries: 0, // instabilidade tem de aparecer, não ser escondida por nova tentativa
  timeout: 90_000,
  expect: { timeout: 10_000 },
  reporter: [["list"], ["html", { outputFolder: "./e2e/__relatorio__", open: "never" }]],
  use: {
    baseURL: BASE,
    ...devices["Desktop Chrome"],
    viewport: { width: 1366, height: 768 },
    channel: process.env.E2E_CANAL || (process.env.E2E_CHROMIUM === "1" ? undefined : "msedge"),
    locale: "pt-BR",
    timezoneId: "America/Sao_Paulo",
    // Sem service worker: o page.route precisa enxergar todo pedido.
    serviceWorkers: "block",
    trace: "retain-on-failure",
    screenshot: "only-on-failure",
  },
  webServer: {
    command: dev ? `npx next dev -p ${PORTA}` : `npx next build && npx next start -p ${PORTA}`,
    url: BASE,
    timeout: 240_000,
    reuseExistingServer: false,
    env: {
      NEXT_PUBLIC_CONSOLE_URL: "",
      NEXT_TELEMETRY_DISABLED: "1",
    },
  },
});
