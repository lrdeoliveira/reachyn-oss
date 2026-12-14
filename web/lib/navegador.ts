"use client";

// Leituras do navegador (localStorage e parâmetros da URL) sem `setState` dentro de efeito.
//
// Antes, cada tela fazia `useEffect(() => setX(localStorage.getItem(...)), [])`: renderizava com o
// padrão, montava e renderizava de novo — e o React Compiler marca isso (`set-state-in-effect`,
// revisão 6). `useSyncExternalStore` é o caminho do React para "valor que mora fora dele": no
// servidor e na hidratação usa o snapshot do servidor (null), e logo depois o do navegador, sem
// erro de hidratação. Bônus: duas telas que leem a mesma chave ficam sincronizadas na hora.

import { useCallback, useSyncExternalStore } from "react";

const ouvintes = new Set<() => void>();

function assinarArmazenamento(avisar: () => void): () => void {
  ouvintes.add(avisar);
  window.addEventListener("storage", avisar); // outra aba mudou
  return () => {
    ouvintes.delete(avisar);
    window.removeEventListener("storage", avisar);
  };
}

/** Lê a chave sem estourar em modo privado / storage bloqueado. */
export function lerArmazenado(chave: string): string | null {
  try {
    return window.localStorage.getItem(chave);
  } catch {
    return null;
  }
}

/** Grava (null = apaga) e avisa quem está lendo a mesma chave nesta aba. */
export function gravarArmazenado(chave: string, valor: string | null): void {
  try {
    if (valor === null) window.localStorage.removeItem(chave);
    else window.localStorage.setItem(chave, valor);
  } catch {
    /* navegador sem storage: vale só até recarregar */
  }
  ouvintes.forEach((f) => f());
}

/**
 * Valor cru (string) de uma chave do localStorage, e a função que grava. `null` no servidor, na
 * hidratação e quando a chave não existe. Quem precisa de JSON faz o parse com `useMemo` sobre a
 * string (a string é estável entre renderizações; um objeto novo a cada leitura não seria).
 */
export function useArmazenado(chave: string | null): [string | null, (v: string | null) => void] {
  const valor = useSyncExternalStore(
    assinarArmazenamento,
    () => (chave ? lerArmazenado(chave) : null),
    () => null,
  );
  const gravar = useCallback((v: string | null) => { if (chave) gravarArmazenado(chave, v); }, [chave]);
  return [valor, gravar];
}

function assinarUrl(avisar: () => void): () => void {
  window.addEventListener("popstate", avisar);
  return () => window.removeEventListener("popstate", avisar);
}

/** Parâmetro da URL atual (`?aba=aprovar`). `null` no servidor, na hidratação e quando ausente. */
export function useParametroDaUrl(nome: string): string | null {
  return useSyncExternalStore(
    assinarUrl,
    () => new URLSearchParams(window.location.search).get(nome),
    () => null,
  );
}

/** `true` só no navegador, depois da hidratação (para o que só faz sentido no cliente). */
export function useNoNavegador(): boolean {
  return useSyncExternalStore(assinarNada, () => true, () => false);
}
function assinarNada(): () => void {
  return () => {};
}

// Parâmetro "de entrada": lido da URL quando a tela abre e lembrado mesmo depois que a tela o
// apaga do endereço (com history.replaceState, para o aviso não voltar no recarregar).
const entradas = new Map<string, { caminho: string; valor: string }>();

function lerEntrada(nome: string): string | null {
  const atual = new URLSearchParams(window.location.search).get(nome);
  if (atual !== null) entradas.set(nome, { caminho: window.location.pathname, valor: atual });
  const e = entradas.get(nome);
  return e && e.caminho === window.location.pathname ? e.valor : null;
}

/** Como useParametroDaUrl, mas o valor sobrevive à limpeza da URL até `esquecerEntradas`. */
export function useParametroDeEntrada(nome: string): string | null {
  return useSyncExternalStore(assinarUrl, () => lerEntrada(nome), () => null);
}

/** Esquece os parâmetros de entrada (na saída da tela, para não reaparecerem numa volta sem eles). */
export function esquecerEntradas(...nomes: string[]): void {
  nomes.forEach((n) => entradas.delete(n));
}

/**
 * Dispara uma carga a partir de um efeito sem rodar nada dela de forma síncrona dentro do efeito.
 * As cargas do app são `async` e só mexem no estado depois do `await` da busca, mas o React
 * Compiler não enxerga essa fronteira e marca `useEffect(() => { carregar(); })` como setState
 * síncrono. Começar na microtarefa seguinte deixa a fronteira explícita (revisão 6).
 */
export function emSeguida<T>(fn: () => T | Promise<T>): Promise<T> {
  return Promise.resolve().then(fn);
}
