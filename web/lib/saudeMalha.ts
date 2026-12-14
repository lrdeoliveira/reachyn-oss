// Leitura de GET /api/mesh-health (gerador de malha, render e nuvem) que exige sucesso HTTP.
//
// Antes cada tela fazia `.then(r => r.json())` sem olhar `res.ok`: um 5xx (corpo de erro) virava
// "sem gerador" em silêncio e o botão sumia sem explicação; uma resposta não-JSON quebrava a
// cadeia. Aqui o erro tem forma própria (`falhou`) e NÃO é tratado como "gerador desligado" nem
// como saudável.
//
// O console devolve `estado` (pronto | desligado | indisponivel) em 200: "desligado" é decisão do
// ambiente (sem nova tentativa); "indisponivel" é o serviço fora do ar (nova tentativa com recuo).
// Corpo antigo, sem `estado`, cai em pronto/desligado pelo `ok`.
import { sfetch } from "@/lib/api";
import { lerJsonOk } from "@/lib/leituraJson";

export type EstadoMalha = "pronto" | "desligado" | "indisponivel";

export type SaudeMalha = { falhou: false; estado: EstadoMalha; gerador: boolean; render: boolean; nuvem: string[] } | { falhou: true };

export const MALHA_INDISPONIVEL = "O serviço 3D está fora do ar agora. Tentando de novo em instantes.";
export const MALHA_DESLIGADA = "A geração 3D não está ativa nesta conta/ambiente.";

/** Interpreta o corpo; só o formato esperado (objeto) vale como leitura. */
export function saudeDe(corpo: unknown): SaudeMalha {
  if (!corpo || typeof corpo !== "object" || Array.isArray(corpo)) return { falhou: true };
  const d = corpo as { ok?: unknown; estado?: unknown; render?: unknown; nuvem?: unknown };
  const estado: EstadoMalha =
    d.estado === "pronto" || d.estado === "desligado" || d.estado === "indisponivel" ? d.estado : d.ok === true ? "pronto" : "desligado";
  return {
    falhou: false,
    estado,
    gerador: estado === "pronto",
    render: d.render === true,
    nuvem: Array.isArray(d.nuvem) ? d.nuvem.filter((x): x is string => typeof x === "string") : [],
  };
}

export async function lerSaudeMalha(chamada: () => Promise<Response> = () => sfetch("/api/mesh-health")): Promise<SaudeMalha> {
  const r = await lerJsonOk(chamada);
  return r.ok ? saudeDe(r.dados) : { falhou: true };
}
