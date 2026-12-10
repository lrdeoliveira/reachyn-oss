// Seletores de modelo organizados por ONDE o modelo roda (2026-12-10, pedido do dono: "faça a
// separação como estava no personagem"). Nasceu no "Modelo da base" do Personagem; agora vale para
// todos os seletores de imagem e vídeo. O grupo sai do slug; o que não casar cai em "Outros", no fim.
// Dentro do grupo, ordem alfabética pelo nome mostrado.

export const GRUPOS_MODELO: [string, (slug: string) => boolean][] = [
  ["Assinatura", (sl) => ["img-grok", "img-agy", "img-cli-", "vid-grok", "vid-cli-"].some((p) => sl.startsWith(p))],
  ["API (crédito avulso)", (sl) => /^(img|vid|edit)-(api|google|higgsfield|kie|heygen)-/.test(sl)],
  ["Local (ComfyUI)", (sl) => sl.includes("-local-") || sl.includes("-comfy-")],
];

export function grupoDoModelo(slug: string, _maquina?: string): string {
  return GRUPOS_MODELO.find(([, casa]) => casa(slug))?.[0] ?? "Outros";
}

export function gruposDeModelo<T extends { slug: string; maquina?: string }>(list: T[], nome: (m: T) => string): [string, T[]][] {
  const ordem = [...GRUPOS_MODELO.map(([g]) => g), "Outros"];
  const out = ordem.map((g) => [g, [] as T[]] as [string, T[]]);
  for (const m of list) out[ordem.indexOf(grupoDoModelo(m.slug, m.maquina))][1].push(m);
  for (const [, itens] of out) itens.sort((a, b) => nome(a).localeCompare(nome(b), "pt-BR"));
  return out.filter(([, itens]) => itens.length > 0);
}
