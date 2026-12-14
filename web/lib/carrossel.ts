// Estado do carrossel lido SLIDE A SLIDE (A5, revisão 7).
//
// O plano tem um `status` geral, mas ele não diz se cada slide saiu. Escolher a mensagem final
// por esse status mostrava "Pronto" com slide em erro. Aqui a mensagem e as ações saem dos
// próprios slides: quantos estão prontos, quais falharam e — se foi a capa — quais dependentes
// foram canceladas e quanto custa retomar.

export type SlideCarrossel = {
  index?: number;
  role?: string;
  slide_url?: string;
  image_url?: string;
  status?: string;
  error?: string;
  cancelado?: boolean;
};

export type PlanoCarrossel = {
  status?: string;
  error?: string;
  slides?: SlideCarrossel[];
};

export type ResumoCarrossel = {
  total: number;
  /** Slides com imagem entregável e sem erro. */
  prontos: number;
  renderizando: number;
  /** Posições (0-based) em erro, na ordem. */
  erros: number[];
  /** Posições canceladas porque a capa falhou (subconjunto de `erros`). */
  canceladas: number[];
  capaFalhou: boolean;
  /** Imagens gastas para retomar todos os slides em erro (1 por slide). */
  custoRetomada: number;
  gerandoPlano: boolean;
};

export function resumirCarrossel(plano: PlanoCarrossel | null | undefined): ResumoCarrossel {
  const slides = plano?.slides ?? [];
  const erros: number[] = [];
  const canceladas: number[] = [];
  let prontos = 0;
  let renderizando = 0;
  slides.forEach((s, i) => {
    if (s.status === "error") {
      erros.push(i);
      if (i > 0 && (s.cancelado || /^cancelado/i.test(s.error ?? ""))) canceladas.push(i);
    } else if (s.status === "rendering") renderizando++;
    else if (s.slide_url) prontos++;
  });
  return {
    total: slides.length,
    prontos,
    renderizando,
    erros,
    canceladas,
    capaFalhou: slides[0]?.status === "error",
    custoRetomada: erros.length,
    gerandoPlano: plano?.status === "generating",
  };
}

/** "3", "3 e 4", "2, 3 e 5" — posições 1-based para a pessoa. */
export function listarSlides(indices: number[]): string {
  const n = indices.map((i) => String(i + 1));
  if (n.length <= 1) return n.join("");
  return `${n.slice(0, -1).join(", ")} e ${n[n.length - 1]}`;
}

/** Mensagem do estado atual. `fim` = ninguém está renderizando nem escrevendo. */
export function mensagemDoCarrossel(plano: PlanoCarrossel | null | undefined): string {
  const r = resumirCarrossel(plano);
  if (r.gerandoPlano) return "✍️ Escrevendo o carrossel — headline, narrativa e direção de arte…";
  if (plano?.status === "error") return `❌ ${plano.error || "falhou"}`;
  if (r.renderizando > 0) return `🎨 Renderizando… ${r.prontos}/${r.total} slides prontos`;
  if (r.erros.length > 0) {
    if (r.capaFalhou && r.canceladas.length > 0) {
      return `⚠️ ${r.prontos} de ${r.total} prontos · a capa falhou e cancelou os slides ${listarSlides(r.canceladas)}, que dependem dela. `
        + `Retomar a capa e os dependentes custa ${r.custoRetomada} ${r.custoRetomada === 1 ? "imagem" : "imagens"}.`;
    }
    const onde = r.erros.length === 1 ? `o slide ${listarSlides(r.erros)}` : `os slides ${listarSlides(r.erros)}`;
    return `⚠️ ${r.prontos} de ${r.total} prontos · tentar novamente ${onde} (${r.custoRetomada} ${r.custoRetomada === 1 ? "imagem" : "imagens"}).`;
  }
  if (r.total > 0 && r.prontos === r.total) return "✅ Pronto.";
  if (r.total > 0) return `${r.prontos} de ${r.total} slides prontos.`;
  return "";
}

/** O acompanhamento só termina quando não há plano sendo escrito nem slide renderizando. */
export function acompanhamentoTerminou(plano: PlanoCarrossel | null | undefined): boolean {
  const r = resumirCarrossel(plano);
  return !r.gerandoPlano && r.renderizando === 0;
}

// Uma única leitura ativa por rascunho: iniciar de novo cancela a anterior (mesmo que a resposta
// dela ainda esteja a caminho — a geração marca qual é a vigente).
const ativas = new Map<string, { geracao: number; cancelar: () => void }>();
let contador = 0;

/**
 * Lê o rascunho a cada `intervaloMs` até `aoLer` devolver true (terminou) ou `maxLeituras`.
 * Encadeia com setTimeout (a próxima só agenda depois que a anterior respondeu — nunca duas
 * leituras do mesmo rascunho ao mesmo tempo) e substitui qualquer acompanhamento anterior do
 * mesmo rascunho. Devolve a função que cancela.
 */
export function acompanharRascunho<T>(o: {
  draftId: string;
  ler: () => Promise<T | null>;
  aoLer: (valor: T | null) => boolean;
  aoEstourar?: () => void;
  intervaloMs?: number;
  maxLeituras?: number;
}): () => void {
  ativas.get(o.draftId)?.cancelar();
  const geracao = ++contador;
  let vivo = true;
  let timer: ReturnType<typeof setTimeout> | null = null;
  const cancelar = () => {
    vivo = false;
    if (timer) clearTimeout(timer);
    if (ativas.get(o.draftId)?.geracao === geracao) ativas.delete(o.draftId);
  };
  ativas.set(o.draftId, { geracao, cancelar });
  const intervalo = o.intervaloMs ?? 4000;
  const max = o.maxLeituras ?? 120;
  let n = 0;
  const passo = async () => {
    if (!vivo) return;
    n++;
    let valor: T | null = null;
    try { valor = await o.ler(); } catch { valor = null; }
    if (!vivo) return; // cancelado (ou substituído) enquanto a resposta vinha
    if (o.aoLer(valor)) { cancelar(); return; }
    if (n >= max) { cancelar(); o.aoEstourar?.(); return; }
    timer = setTimeout(passo, intervalo);
  };
  timer = setTimeout(passo, intervalo);
  return cancelar;
}

/** Há acompanhamento ativo deste rascunho? (a carga inicial não abre um segundo.) */
export function acompanhandoRascunho(draftId: string): boolean {
  return ativas.has(draftId);
}
