import { fileURLToPath } from "node:url";
import react from "@vitejs/plugin-react";
import { configDefaults, defineConfig } from "vitest/config";

// Testes do web (Vitest + Testing Library). `@/` aponta para a raiz do web, como no tsconfig.
export default defineConfig({
  plugins: [react()],
  resolve: { alias: { "@": fileURLToPath(new URL(".", import.meta.url)).replace(/\/$/, "") } },
  test: {
    environment: "jsdom",
    globals: true,
    setupFiles: ["./tests/setup.ts"],
    include: ["tests/**/*.test.{ts,tsx}"],
    // e2e/ é do Playwright (navegador real, `npm run e2e`) — o Vitest não deve nem tentar carregar.
    exclude: [...configDefaults.exclude, "e2e/**"],
    restoreMocks: true,
  },
});
