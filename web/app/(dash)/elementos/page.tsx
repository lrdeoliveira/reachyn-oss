import { redirect } from "next/navigation";

// Elementos agora moram na BIBLIOTECA do Vídeo (2026-12-07). Rota preservada por redirect.
export default function Page() { redirect("/biblioteca?sec=elementos"); }
