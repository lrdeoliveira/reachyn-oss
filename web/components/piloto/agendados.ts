import { confirmar } from "@/components/ui/Dialogo";
import { NOME_DO_FORMATO } from "./tipos";

/** Formato ainda com horário marcado na Agenda (resposta 409 `precisa_confirmar` do cancelar/recusar/limpar). */
export type Agendado = { formato: string; draft_id: number; quando: string; quando_texto: string };

/** Rota da tela onde a Agenda cancela publicação por publicação. */
export const ROTA_DA_AGENDA = "/publicacoes";

export function frasesDosAgendados(l: Agendado[]): string {
  return l.map((a) => `• ${(NOME_DO_FORMATO[a.formato] ?? a.formato).split(" (")[0]} (${a.formato}): ${a.quando_texto}`).join("\n");
}

/**
 * A peça ainda tem publicação marcada. Nada é cancelado em silêncio: a pessoa vê quais formatos e
 * horários e escolhe entre ir à Agenda ou cancelar também os agendamentos. Devolve true só quando
 * confirma o cancelamento explícito dos horários.
 */
export async function confirmarCancelarAgendados(tema: string | null, agendados: Agendado[]): Promise<boolean> {
  const ok = await confirmar(
    `A peça "${tema || "sem tema"}" ainda tem publicação marcada:\n\n${frasesDosAgendados(agendados)}\n\nSe você seguir, esses horários são cancelados e nada disso vai ao ar. Para conferir ou cancelar um a um, abra a Agenda.`,
    { perigo: true, confirmar: "Cancelar também os agendamentos", cancelar: "Ver na Agenda" },
  );
  if (!ok && typeof window !== "undefined") window.location.href = new URL(ROTA_DA_AGENDA, window.location.origin).href;
  return ok;
}
