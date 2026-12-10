// (g) PASSEIO por todas as rotas do menu lateral, clicando como o usuário. Em cada tela:
// sem a tela de erro do app, sem exceção na página, sem `console.error` e sem chamar rota do
// console que não exista no simulador. Uma captura por tela em e2e/__capturas__/.
import { test, expect, capturar, irPeloMenu } from "./support/fixtures";

// Espelho do GROUPS de components/SideNav.tsx (para um CLIENTE; o grupo Operador não aparece).
const MENU: [grupo: string, item: string, rota: string][] = [
  ["Conteúdo", "Esteira", "/esteira"],
  ["Conteúdo", "Pesquisar", "/"],
  ["Conteúdo", "Resumo", "/resumo"],
  ["Conteúdo", "Texto e legendas", "/editar"],
  ["Conteúdo", "Mídia do post", "/midia"],
  ["Conteúdo", "Aprovar", "/aprovar"],
  ["Conteúdo", "Publicar", "/publicar"],
  ["Criar", "Biblioteca", "/biblioteca"],
  ["Criar", "Imagem", "/imagem"],
  ["Criar", "Vídeo", "/video"],
  ["Criar", "Áudio", "/audio"],
  ["Criar", "Acabamento", "/acabamento"],
  ["Jogos e 3D", "Sprites", "/sprite"],
  ["Jogos e 3D", "3D", "/3d"],
  ["Jogos e 3D", "Animação", "/animacao"],
  ["Galeria", "Galeria", "/galeria"],
  ["Redes", "Histórico", "/publicacoes"],
  ["Redes", "Conexões", "/conexoes"],
  ["Conta", "Marca e prompts", "/prompts"],
  ["Conta", "Pronúncia e voz", "/pronuncia"],
  ["Conta", "Paleta de Cores", "/paleta-de-cores"],
  ["Conta", "Plano e uso", "/plano"],
  ["Conta", "Minha conta", "/conta"],
  ["Conta", "Modelos", "/modelos"],
  ["Conta", "Manual", "/ajuda"],
];

test("passeio por todas as rotas do menu sem erro de console nem tela de erro", async ({ page, sim, vigias }, info) => {
  test.setTimeout(240_000);
  // O menu da página precisa bater com a lista acima (item novo no SideNav sem passeio = falha).
  await page.goto("/galeria");
  const lateral = page.locator("aside.side");
  for (const [grupo, item] of MENU) {
    if (!(await lateral.getByRole("link", { name: item, exact: true }).isVisible())) {
      await lateral.getByRole("button", { name: grupo, exact: true }).click();
    }
  }
  const nomes = await lateral.locator("nav a").allInnerTexts();
  expect(nomes.map((n) => n.trim()).sort()).toEqual(MENU.map(([, item]) => item).sort());
  await capturar(page, info, "00-menu-todo-aberto");
  await page.reload(); // volta o acordeão ao estado de quem acabou de entrar

  const problemas: string[] = [];
  for (const [i, [grupo, item, rota]] of MENU.entries()) {
    await test.step(`${grupo} › ${item}`, async () => {
      const antesConsole = vigias.errosConsole.length;
      const antesNaoSimuladas = sim.naoSimuladas.size;
      await irPeloMenu(page, grupo, item);
      await expect(page).toHaveURL(new RegExp(`^[^?#]*${rota === "/" ? "/" : rota}([?#].*)?$`));
      await expect(lateral.getByRole("link", { name: item, exact: true })).toHaveAttribute("aria-current", "page");
      await sim.aguardarSilencio();

      await expect(page.getByText("Não foi possível abrir esta tela")).toHaveCount(0);
      await expect(page.getByText(/Application error|This page couldn.t load/)).toHaveCount(0);
      // Tela de verdade, não casca vazia: um título, as abas da tela ou (no Manual) o iframe carregado.
      if (rota === "/pronuncia") {
        await expect(page.locator("main").getByText("Pronúncia e voz", { exact: true })).toBeVisible();
      } else {
        await expect(page.locator("main").locator("h1, h2, iframe, [role=tablist]").first()).toBeVisible();
      }
      if (rota === "/ajuda") await expect(page.frameLocator("main iframe").locator("h1, h2").first()).toBeVisible();
      await capturar(page, info, `${String(i + 1).padStart(2, "0")}${rota === "/" ? "-pesquisar" : rota.replace(/\//g, "-")}`, { fullPage: true });

      for (const e of vigias.errosConsole.slice(antesConsole)) {
        problemas.push(`${rota}: console.error → ${e}`);
      }
      if (sim.naoSimuladas.size > antesNaoSimuladas) problemas.push(`${rota}: rotas do console não simuladas → ${[...sim.naoSimuladas].slice(antesNaoSimuladas).join(", ")}`);
    });
  }
  // Cliente nunca deve chamar /api/provider-credit (rota exclusiva do operador → dava 403).
  expect(sim.chamadas.filter((c) => c.includes("/api/provider-credit"))).toEqual([]);
  expect(problemas, "problemas encontrados no passeio").toEqual([]);
});

for (const janela of [
  { nome: "1366x768", width: 1366, height: 768 },
  { nome: "1280x600", width: 1280, height: 600 },
]) {
  test(`menu lateral rola internamente com todos os grupos abertos e mantém rodapé visível (${janela.nome})`, async ({ page, sim }) => {
    void sim;
    await page.setViewportSize({ width: janela.width, height: janela.height });
    await page.goto("/galeria");
    const lateral = page.locator("aside.side");
    const areaLista = lateral.locator(".side-nav");
    const rodape = lateral.locator(".foot");

    // Abre TODOS os grupos ao mesmo tempo: a lista precisa rolar sem empurrar o rodapé para fora.
    for (const [grupo, item] of MENU) {
      if (!(await lateral.getByRole("link", { name: item, exact: true }).isVisible())) {
        await lateral.getByRole("button", { name: grupo, exact: true }).click();
      }
    }
    const rola = await areaLista.evaluate((el) => el.scrollHeight > el.clientHeight);
    expect(rola).toBe(true);

    // Rodapé (e-mail + Sair) continua dentro da viewport.
    const boxRodape = (await rodape.boundingBox())!;
    expect(boxRodape.y + boxRodape.height).toBeLessThanOrEqual(janela.height);
    await expect(rodape.getByRole("button", { name: "Sair" })).toBeInViewport();

    // Último item (Conta › Manual) é alcançável e clicável sem recolher nenhum grupo.
    const manual = lateral.getByRole("link", { name: "Manual", exact: true });
    await manual.scrollIntoViewIfNeeded();
    await expect(manual).toBeInViewport();
    await manual.click();
    await expect(page).toHaveURL(/\/ajuda$/);
  });
}
