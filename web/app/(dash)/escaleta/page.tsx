import { redirect } from "next/navigation";

// A Escaleta virou a etapa ROTEIRO do Vídeo (2026-12-07). Rota preservada por redirect.
export default function Page() { redirect("/video?modo=filme&etapa=roteiro"); }
