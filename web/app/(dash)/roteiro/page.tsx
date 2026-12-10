import { redirect } from "next/navigation";

// O canvas de cenas (antiga Montagem) entrou na etapa MONTAR VÍDEO do Vídeo (2026-12-07). O grafo
// salvo no navegador (localStorage) continua o mesmo — nada se perde. Rota preservada por redirect.
export default function Page() { redirect("/video?modo=filme&etapa=montar&painel=canvas"); }
