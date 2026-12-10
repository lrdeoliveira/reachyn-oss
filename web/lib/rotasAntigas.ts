// 🔀 ROTAS ANTIGAS — endereços que já existiram no app e hoje moram dentro de outra tela.
//
// Até 2026-12-10 cada uma tinha uma pasta em app/(dash)/<rota>/page.tsx só para chamar redirect().
// Agora a lista vive aqui e o next.config.ts a transforma em redirecionamentos (307), resolvidos
// antes de qualquer tela carregar. Link salvo, favorito, e-mail antigo e a Central de Tarefas
// continuam funcionando; a pasta da rota deixou de existir.
//
// Regra: rota nova não entra aqui. Só entra endereço que JÁ foi publicado e mudou de lugar.
// O teste tests/lib/rotasAntigas.test.ts confere que o destino existe e que nada no código
// ainda aponta para a rota antiga.

export type RotaAntiga = {
  /** Endereço antigo, sem barra no fim. */
  de: string;
  /** Para onde vai (pode levar ?modo=… da tela nova). */
  para: string;
  /** Quando e por que mudou, para quem ler o histórico. */
  motivo: string;
};

export const ROTAS_ANTIGAS: readonly RotaAntiga[] = [
  { de: "/pesquisar", para: "/", motivo: "A Pesquisa virou a tela inicial do painel." },
  { de: "/conteudo", para: "/editar", motivo: "O passo Conteúdo virou a tela Texto e legendas." },
  { de: "/config", para: "/chaves-api", motivo: "Chaves de pesquisa entraram em Chaves API (operador)." },
  { de: "/aprovacoes", para: "/aprovar", motivo: "As duas telas de aprovação viraram uma só (2026-12-10); a fila fica no fim de /aprovar." },
  { de: "/carrossel", para: "/imagem?modo=carrossel", motivo: "Carrossel virou aba da tela Imagem (2026-12-05)." },
  { de: "/jetson", para: "/imagem", motivo: "A aba Jetson virou a chave Onde rodar, no topo do grupo Criar (2026-12-05)." },
  { de: "/musica", para: "/audio?modo=musica", motivo: "Música virou aba da tela Áudio (2026-12-05)." },
  { de: "/motion", para: "/video?modo=motion", motivo: "Motion virou a aba Animar foto da tela Vídeo." },
  { de: "/cortes", para: "/video?modo=cortes", motivo: "Cortes virou aba da tela Vídeo (2026-12-05)." },
  { de: "/vox", para: "/video", motivo: "O Vox virou um estilo dentro do fluxo de Vídeo (2026-08-06)." },
  { de: "/escaleta", para: "/video?modo=filme&etapa=roteiro", motivo: "A Escaleta virou a etapa Roteiro do Filme (2026-12-07)." },
  { de: "/roteiro", para: "/video?modo=filme&etapa=montar&painel=canvas", motivo: "O canvas de cenas entrou na etapa Montar vídeo do Filme (2026-12-07)." },
  { de: "/personagens", para: "/biblioteca?sec=personagens", motivo: "Personagens moram na Biblioteca (2026-12-10)." },
  { de: "/cenarios", para: "/biblioteca?sec=cenarios", motivo: "Cenários moram na Biblioteca (2026-12-10)." },
  { de: "/elementos", para: "/biblioteca?sec=elementos", motivo: "Elementos moram na Biblioteca (2026-12-10)." },
];

/** Formato que o next.config.ts devolve em redirects(). 307: o endereço pode voltar a ser usado. */
export function redirecionamentos() {
  return ROTAS_ANTIGAS.map((r) => ({ source: r.de, destination: r.para, permanent: false }));
}
