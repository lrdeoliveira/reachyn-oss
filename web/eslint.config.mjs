import { defineConfig, globalIgnores } from "eslint/config";
import nextVitals from "eslint-config-next/core-web-vitals";
import nextTs from "eslint-config-next/typescript";

const eslintConfig = defineConfig([
  ...nextVitals,
  ...nextTs,
  {
    rules: {
      // `set-state-in-effect` e `refs` (React Compiler, react-hooks v6): zerados na revisão 6
      // (2026-12-13) e agora reprovam. Caminhos usados no app — siga o mesmo ao escrever código novo:
      // - valor do navegador (localStorage, ?parâmetro da URL): `useArmazenado`, `useParametroDaUrl`,
      //   `useParametroDeEntrada` (lib/navegador, sobre useSyncExternalStore, seguros no SSR);
      // - carga de dados ao montar: `emSeguida(carregar)` — as cargas são async e só mexem no estado
      //   depois da busca (o tenant mora no localStorage, então buscar no cliente é obrigatório);
      // - estado que acompanha uma prop: ajuste na renderização (`if (prop !== antes) {…}`), ou derive;
      // - "última versão" em ref: atualize a ref num efeito, nunca durante a renderização.
      "react-hooks/set-state-in-effect": "error",
      "react-hooks/refs": "error",
      // `<img>` é a escolha certa aqui: tudo o que o app mostra é mídia gerada pelo usuário, de
      // URL dinâmica no S3 (e de outras origens), e o app não usa o otimizador de imagem do Next
      // (sem `images.remotePatterns`; o `next/image` exigiria liberar origens e largura/altura
      // conhecidas de antemão). Desligada para não esconder avisos reais entre 27 falsos
      // (revisão de 2026-12-13).
      "@next/next/no-img-element": "off",
      // Convenção: parâmetro com `_` na frente existe só para manter a assinatura (ex.: ComfyStatus).
      "@typescript-eslint/no-unused-vars": ["warn", { argsIgnorePattern: "^_" }],
    },
  },
  {
    // No Playwright, `use` é o parâmetro das fixtures, não o hook do React.
    files: ["e2e/**"],
    rules: { "react-hooks/rules-of-hooks": "off" },
  },
  // Override default ignores of eslint-config-next.
  globalIgnores([
    // Default ignores of eslint-config-next:
    ".next/**",
    "out/**",
    "build/**",
    "next-env.d.ts",
  ]),
]);

export default eslintConfig;
