// 🗣️ Pronúncia e voz do canal (live do Antares, 2026-12-10): cliente dos endpoints /api/pronuncias.
// Dicionário "palavra escrita → como falar" por marca ou perfil, prévia do texto que vai para a voz
// e velocidade da narração por formato. Nada aqui gasta crédito.
import { sfetch } from "@/lib/api";

export type Pronuncia = { id: number; profile_id: number | null; palavra: string; fala: string };
export type PerfilVoz = { id: number; name: string; is_default: boolean; curto: number; longo: number; curtoProprio: boolean; longoProprio: boolean };
export type AvisoVoz = { tipo: "numero" | "sigla" | "curta" | "estrangeirismo" | "acento" | string; trecho: string; mensagem: string };
export type DadosVoz = {
  pronuncias: Pronuncia[];
  perfis: PerfilVoz[];
  velocidadePadrao: { curto: number; longo: number };
  limites: { min: number; max: number };
};
export type Previa = { falado: string; avisos: AvisoVoz[] };
export type OpcaoPronunciaAb = { fala: string; audioUrl: string | null; erro?: string };
export type ResultadoPronunciaAb = { ok: boolean; palavra: string; opcoes: OpcaoPronunciaAb[] };

async function chamar<T>(path: string, init?: RequestInit): Promise<T> {
  const r = await sfetch(`/api${path}`, init);
  const d = (await r.json().catch(() => ({}))) as T & { error?: string; message?: string };
  if (!r.ok) throw new Error(d.error ?? d.message ?? `Falha (${r.status}).`);
  return d;
}

export const Voz = {
  listar: () => chamar<DadosVoz>("/pronuncias"),
  criar: (palavra: string, fala: string, profileId: number | null) =>
    chamar<{ pronuncia: Pronuncia }>("/pronuncias", { method: "POST", body: JSON.stringify({ palavra, fala, profileId }) }),
  editar: (id: number, dados: { palavra?: string; fala?: string }) =>
    chamar<{ pronuncia: Pronuncia }>(`/pronuncias/${id}`, { method: "PATCH", body: JSON.stringify(dados) }),
  apagar: (id: number) => chamar<{ ok: boolean }>(`/pronuncias/${id}`, { method: "DELETE" }),
  previa: (texto: string, profileId?: number | null, lang?: string) =>
    chamar<Previa>("/pronuncias/previa", { method: "POST", body: JSON.stringify({ texto, profileId: profileId ?? null, lang }) }),
  testarAb: (palavra: string, fala?: string, profileId?: number | null, variantes?: string[]) =>
    chamar<ResultadoPronunciaAb>("/pronuncias/testar-ab", {
      method: "POST",
      body: JSON.stringify({ palavra, fala: fala || undefined, profileId: profileId ?? null, variantes }),
    }),
  velocidade: (profileId: number, dados: { curto?: number | null; longo?: number | null }) =>
    chamar<{ curto: number; longo: number }>(`/pronuncias/perfis/${profileId}/velocidade`, { method: "PATCH", body: JSON.stringify(dados) }),
};

/** Rótulo curto de cada tipo de aviso, para a lista na tela. */
export const ROTULO_AVISO: Record<string, string> = {
  numero: "Número",
  sigla: "Sigla",
  curta: "Frase curta",
  estrangeirismo: "Palavra estrangeira",
  acento: "Acento",
};
