This is a [Next.js](https://nextjs.org) project bootstrapped with [`create-next-app`](https://nextjs.org/docs/app/api-reference/cli/create-next-app).

## Getting Started

First, run the development server:

```bash
npm run dev
# or
yarn dev
# or
pnpm dev
# or
bun dev
```

Open [http://localhost:3000](http://localhost:3000) with your browser to see the result.

You can start editing the page by modifying `app/page.tsx`. The page auto-updates as you edit the file.

This project uses [`next/font`](https://nextjs.org/docs/app/building-your-application/optimizing/fonts) to automatically optimize and load [Geist](https://vercel.com/font), a new font family for Vercel.

## Testes

| Comando | O quê |
|---|---|
| `npm test` | Vitest (unidade, jsdom) — `tests/**` |
| `npm run typecheck` | `tsc --noEmit` (inclui `e2e/`) |
| `npm run e2e` | Jornadas no navegador (Playwright) — `e2e/**` |

### Jornadas no navegador (`e2e/`)

O que o console testa no servidor (ex.: `JornadaGerarVideoTest`) aqui é testado **clicando**:
entrar, gerar vídeo sem escolher modelo e acompanhar na Central de tarefas até a Galeria,
cancelar pela Central, gerar imagem, fechar modais com Esc, posição do painel de tarefas e um
passeio por todas as rotas do menu.

```bash
npm run e2e            # build de produção + next start na porta 3997, roda tudo (~45 s a 1,5 min, conforme o cache do build)
npm run e2e:dev        # mesmo, com next dev (sem build; cada rota compila na 1ª visita)
npx playwright test e2e/gerar-video.spec.ts   # um arquivo só
npm run e2e:relatorio  # abre o relatório HTML da última rodada
```

- **Sem console, sem internet.** O console Laravel não sobe: `e2e/support/console-simulado.ts`
  responde `/api/**`, `/sanctum/**`, `/logout` e o login do painel (`/app/login`) com os mesmos
  formatos do console, com estado em memória por teste. Qualquer pedido para fora do servidor
  local é bloqueado e **reprova** o teste; rota do console sem simulação responde 404 e aparece
  no passeio. Nunca use credencial real nem aponte para produção.
- **Navegador:** o Microsoft Edge instalado no Mac (`channel: "msedge"`), sem download. Sem Edge:
  `npx playwright install chromium` e `E2E_CHROMIUM=1 npm run e2e`.
- **Porta:** 3997 (`E2E_PORT=xxxx` troca). Precisa estar livre — o servidor sobe e desce a cada rodada.
- **Capturas** para conferência visual: `e2e/__capturas__/` (git-ignoradas). Falhas deixam
  trace e captura em `e2e/__resultados__/`.
- **Defeitos conhecidos** não reprovam: viram anotação `defeito` no relatório (lista
  `CONHECIDOS` em `e2e/passeio-menu.spec.ts` e anotações nos testes). Corrigiu, tire da lista.
- Rota nova no menu (`components/SideNav.tsx`) exige linha nova em `MENU` no passeio — o teste
  compara as duas listas.

## Learn More

To learn more about Next.js, take a look at the following resources:

- [Next.js Documentation](https://nextjs.org/docs) - learn about Next.js features and API.
- [Learn Next.js](https://nextjs.org/learn) - an interactive Next.js tutorial.

You can check out [the Next.js GitHub repository](https://github.com/vercel/next.js) - your feedback and contributions are welcome!

## Deploy on Vercel

The easiest way to deploy your Next.js app is to use the [Vercel Platform](https://vercel.com/new?utm_medium=default-template&filter=next.js&utm_source=create-next-app&utm_campaign=create-next-app-readme) from the creators of Next.js.

Check out our [Next.js deployment documentation](https://nextjs.org/docs/app/building-your-application/deploying) for more details.
