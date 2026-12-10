"use client";

import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";

/**
 * Vídeo "Premium com áudio nativo": aparece SÓ quando o modelo premium está ATIVO no catálogo.
 *
 * Até 2026-12-10 era uma constante fixa (`PREMIUM_DISPONIVEL = false` no Studio), escondida porque
 * o Veo 3.1 preview saiu do ar em 22/10/2026. O substituto (Gemini Omni 1.2 Flash, slug abaixo)
 * entra INATIVO e o operador liga no Filament depois do teste real; o catálogo
 * (`GET /api/gen-models?kind=video`) só devolve modelo ativo e marca o premium com `premium: true`.
 *
 * Mesmo slug do console (GenModel::PREMIUM_VIDEO): o botão ⭐ manda `premium: true` sem modelo e o
 * console resolve exatamente este. Outro modelo com a marca premium (o vid-premium do Veo, se
 * alguém o religar) NÃO acende o botão, porque o console não o usaria.
 */
export const SLUG_PREMIUM = "vid-google-omni";

type ItemCatalogo = { slug?: unknown; premium?: unknown };

/** Modelo premium de vídeo (Veo legado ou Gemini Omni): entra só por escolha explícita, nunca padrão automático. */
export function ehModeloPremium(m: { slug?: string; premium?: boolean } | null | undefined): boolean {
  return !!m && (m.premium === true || m.slug === SLUG_PREMIUM || m.slug === "vid-premium");
}

/** Padrão automático de vídeo: 1º modelo estável e não-premium na ordem do catálogo (ex.: vid-grok). */
export function padraoVideoCatalogo<T extends { slug: string; premium?: boolean; is_unstable?: boolean }>(lista: T[]): T | undefined {
  const naoPremium = lista.filter((m) => !ehModeloPremium(m));
  return naoPremium.find((m) => !m.is_unstable) ?? naoPremium[0] ?? lista.find((m) => !m.is_unstable) ?? lista[0];
}

/** A lista do catálogo (array ou `{data: [...]}`) tem o modelo premium ativo? */
export function premiumDisponivel(catalogo: unknown): boolean {
  const lista = Array.isArray(catalogo)
    ? catalogo
    : Array.isArray((catalogo as { data?: unknown } | null)?.data)
      ? (catalogo as { data: unknown[] }).data
      : [];
  return lista.some((m) => {
    const item = m as ItemCatalogo | null;
    return !!item && item.slug === SLUG_PREMIUM && item.premium === true;
  });
}

/** Hook: consulta o catálogo de vídeo e diz se o premium pode aparecer. Falha de rede = escondido. */
export function usePremiumDisponivel(): boolean {
  const [ok, setOk] = useState(false);
  useEffect(() => {
    let vivo = true;
    sfetch("/api/gen-models?kind=video")
      .then((r) => r.json())
      .then((j) => { if (vivo) setOk(premiumDisponivel(j)); })
      .catch(() => { if (vivo) setOk(false); });
    return () => { vivo = false; };
  }, []);
  return ok;
}
