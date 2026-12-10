import { redirect } from "next/navigation";

// Desde 2026-12-05 esta aba mora dentro de outra tela do grupo Criar. Rota preservada por redirect.
export default function Page() { redirect("/imagem?modo=carrossel"); }
