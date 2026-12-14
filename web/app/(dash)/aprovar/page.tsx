import { Studio } from "@/components/Studio";
import { FilaAprovacao } from "@/components/aprovacao/FilaAprovacao";
import { PacotePublicacao } from "@/components/publicar/PacotePublicacao";

// ✅ APROVAR — a única tela de aprovação (2026-12-10). Em cima, a revisão do rascunho aberto:
// texto por rede, mídia por rede, rejeitar/descartar e o caminho para /publicar. Logo abaixo, o
// 📦 pacote de publicação do mesmo rascunho (títulos, descrição, capítulos, créditos). No fim, a
// fila de peças que chegaram por automação (era /aprovacoes, que agora redireciona para cá).
// O que o 🤖 piloto automático espera fica na aba Aprovar de /piloto (2026-12-12).
export default function Page() {
  return (
    <>
      <Studio step="approve" />
      <PacotePublicacao />
      <FilaAprovacao />
    </>
  );
}
