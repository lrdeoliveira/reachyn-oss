// Variações da semana do piloto (até 4): rodízio por semana do calendário e edição da lista.
// Espelha PadraoDaSemana (console): a semana vai de segunda a domingo, no fuso America/Sao_Paulo, e a
// variação da semana é "semanas desde a âncora (config.semanas_inicio), módulo o total".

import type { Semana } from "./tipos";

export const MAX_VARIACOES = 4;
const FUSO = "America/Sao_Paulo";

/** "A" … "D". */
export const letraDaVariacao = (i: number): string => String.fromCharCode(65 + Math.max(0, Math.min(MAX_VARIACOES - 1, i)));
/** "Semana A" … "Semana D". */
export const nomeDaVariacao = (i: number): string => `Semana ${letraDaVariacao(i)}`;

/** Ano, mês e dia de um instante no fuso de São Paulo, como dias corridos desde 1970 (UTC puro, sem horário de verão). */
function diaCorrido(agora: Date): number {
  const p = Object.fromEntries(new Intl.DateTimeFormat("en-CA", { timeZone: FUSO, year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(agora).map((x) => [x.type, x.value]));
  return Math.floor(Date.UTC(Number(p.year), Number(p.month) - 1, Number(p.day)) / 86400000);
}

/** Dias corridos da segunda-feira da semana (segunda a domingo, São Paulo) do instante. */
function segundaCorrida(agora: Date): number {
  const d = diaCorrido(agora);
  return d - ((d + 3) % 7); // 1970-01-01 foi quinta: (d + 3) % 7 = 0 na segunda
}

/** Segunda-feira (AAAA-MM-DD) da semana do instante, no fuso de São Paulo. */
export function segundaDaSemana(agora: Date): string {
  return new Date(segundaCorrida(agora) * 86400000).toISOString().slice(0, 10);
}

/** Qual variação vale na semana do instante. Sem âncora, conta de uma segunda fixa (1970-01-05), como o servidor. */
export function indiceDaSemana(inicio: string | null | undefined, total: number, agora: Date): number {
  if (total <= 1) return 0;
  const ancora = inicio && /^\d{4}-\d{2}-\d{2}$/.test(inicio) ? Math.floor(Date.parse(`${inicio}T00:00:00Z`) / 86400000) : 4;
  const semanas = Math.floor((segundaCorrida(agora) - (ancora - ((ancora + 3) % 7))) / 7);
  return ((semanas % total) + total) % total;
}

/**
 * Variação desta semana e da próxima, como a tela mostra. O servidor reinicia a âncora (esta semana
 * passa a ser a Semana A) ao salvar com outro número de variações: enquanto o formulário tem um número
 * diferente do salvo, a conta já é a do que será salvo.
 */
export function rodizioDaTela(inicioSalvo: string | null | undefined, totalSalvo: number, total: number, agora: Date): { atual: number; proxima: number } {
  const atual = total === totalSalvo ? indiceDaSemana(inicioSalvo, total, agora) : 0;
  return { atual, proxima: (atual + 1) % Math.max(1, total) };
}

/** Cópia independente de uma semana (para "Duplicar esta"). */
export const copiarSemana = (s: Semana): Semana => JSON.parse(JSON.stringify(s)) as Semana;

/** Variação nova, vazia (sem dias marcados) ou cópia da que está aberta; no limite, a lista não muda. */
export function comVariacaoNova(lista: Semana[], copiarDe?: number): Semana[] {
  if (lista.length >= MAX_VARIACOES) return lista;
  return [...lista, copiarDe === undefined ? {} : copiarSemana(lista[copiarDe] ?? {})];
}

/** Lista sem a variação i; a última nunca sai. */
export function semVariacao(lista: Semana[], i: number): Semana[] {
  if (lista.length <= 1 || i < 0 || i >= lista.length) return lista;
  return lista.filter((_, k) => k !== i);
}

/** "Esta semana usa a Semana A · a próxima usa a Semana B". */
export const avisoDoRodizio = (atual: number, proxima: number): string => `Esta semana usa a ${nomeDaVariacao(atual)} · a próxima usa a ${nomeDaVariacao(proxima)}`;
