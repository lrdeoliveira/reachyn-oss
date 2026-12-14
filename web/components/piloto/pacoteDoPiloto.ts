// Portão do vídeo: o que mudou entre o pacote que a pessoa abriu e o que o servidor tem agora (C4, revisão 9).
//
// A versão do pacote (`versao_pacote`) cobre o rascunho, o texto, o filme e os destinos. A fila
// renova a cada 30 s; se a versão nova for diferente da que a pessoa começou a editar, a edição
// continua presa à versão ANTIGA (é ela que o servidor confere ao aprovar), o texto digitado é
// preservado e a tela lista as diferenças. Só depois de "revisei" a edição passa à versão nova.

import { NOME_DO_FORMATO, type PecaDoPiloto, type Rodada } from "./tipos";

export type EdicaoDoPacote = Record<string, { titulo_escolhido: string; descricao: string }>;

/** O texto que o servidor guarda hoje para a peça (o ponto de partida do que se digita). */
export function textoDoServidor(p: PecaDoPiloto): { titulo_escolhido: string; descricao: string } {
  return { titulo_escolhido: p.pacote?.titulo_escolhido || p.pacote?.titulos?.[0] || "", descricao: p.pacote?.descricao || "" };
}

export function edicaoInicial(x: Rodada): EdicaoDoPacote {
  return Object.fromEntries(x.pecas.map((p) => [p.formato, textoDoServidor(p)]));
}

const nomeCurto = (f: string) => (NOME_DO_FORMATO[f] ?? f).split(" (")[0];
const lista = (v: string[]) => (v.length ? v.join(", ") : "nenhum");
const filmeDe = (x: Rodada, f: string) => x.material_pacote?.filmes[f] ?? x.pecas.find((p) => p.formato === f)?.filme_url ?? "";

/**
 * Diferenças, em frases, entre o que a pessoa abriu (`antes`) e o que há agora (`agora`):
 * filme, destinos e texto. `edicao` é o que ela já digitou: texto que ela mexeu e o servidor também
 * mudou é dito (a dela é mantida).
 */
export function diferencasDoPacote(antes: Rodada, agora: Rodada, edicao: EdicaoDoPacote): string[] {
  const out: string[] = [];
  const formatos = [...new Set([...antes.pecas.map((p) => p.formato), ...agora.pecas.map((p) => p.formato)])];
  for (const f of formatos) {
    const a = antes.pecas.find((p) => p.formato === f);
    const b = agora.pecas.find((p) => p.formato === f);
    if (!a || !b) { out.push(`${nomeCurto(f)}: ${b ? "entrou um formato novo" : "o formato saiu do pacote"}.`); continue; }
    if (filmeDe(antes, f) !== filmeDe(agora, f) || a.draft_id !== b.draft_id) out.push(`Filme ${nomeCurto(f)}: o arquivo foi trocado. Veja o filme novo antes de aprovar.`);
    const ta = textoDoServidor(a);
    const tb = textoDoServidor(b);
    for (const [campo, rotulo] of [["titulo_escolhido", "título"], ["descricao", "descrição"]] as const) {
      if (ta[campo] === tb[campo]) continue;
      const minhaMexida = (edicao[f]?.[campo] ?? ta[campo]) !== ta[campo];
      out.push(`Texto ${nomeCurto(f)}: o ${rotulo} mudou no servidor.${minhaMexida ? " O que você digitou foi mantido." : ""}`);
    }
  }
  const pa = (antes.material_pacote?.perfis ?? []).map((p) => p.nome || `#${p.id}`);
  const pb = (agora.material_pacote?.perfis ?? []).map((p) => p.nome || `#${p.id}`);
  if (JSON.stringify([...pa].sort()) !== JSON.stringify([...pb].sort())) out.push(`Perfis de publicação: antes ${lista(pa)}; agora ${lista(pb)}.`);
  for (const f of formatos) {
    const ra = antes.material_pacote?.redes[f] ?? [];
    const rb = agora.material_pacote?.redes[f] ?? [];
    if (JSON.stringify(ra) !== JSON.stringify(rb)) out.push(`Redes do ${nomeCurto(f)}: antes ${lista(ra)}; agora ${lista(rb)}.`);
  }
  return out;
}

/**
 * Edição depois do "revisei": campo que a pessoa não mexeu adota o texto novo do servidor; o que
 * ela digitou fica. Formato novo entra com o texto do servidor.
 */
export function edicaoAposRevisar(antes: Rodada, agora: Rodada, edicao: EdicaoDoPacote): EdicaoDoPacote {
  const novo: EdicaoDoPacote = {};
  for (const p of agora.pecas) {
    const velho = antes.pecas.find((q) => q.formato === p.formato);
    const ta = velho ? textoDoServidor(velho) : null;
    const tb = textoDoServidor(p);
    const minha = edicao[p.formato];
    novo[p.formato] = {
      titulo_escolhido: minha && ta && minha.titulo_escolhido !== ta.titulo_escolhido ? minha.titulo_escolhido : tb.titulo_escolhido,
      descricao: minha && ta && minha.descricao !== ta.descricao ? minha.descricao : tb.descricao,
    };
  }
  return novo;
}
