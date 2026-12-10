import { redirect } from "next/navigation";

// Personagens agora moram na BIBLIOTECA do Vídeo (2026-12-07). Rota preservada por redirect.
export default function Page() { redirect("/biblioteca?sec=personagens"); }
