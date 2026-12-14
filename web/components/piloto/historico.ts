// Linha do tempo de uma peça do piloto (GET /api/piloto/rodadas/{id}/historico). O servidor grava
// eventos curtos; aqui eles viram frases. Puro, para testar sem tela.

export type EventoDaPeca = {
  em: string;
  tipo: "estado" | "erro" | "gasto" | "decisao" | "agenda" | string;
  de?: string;
  para?: string;
  texto?: string;
  quem?: string;
  formato?: string;
  creditos?: number;
};

const SITUACAO: Record<string, string> = {
  agendada: "agendado", publicando: "enviando", publicada: "publicado", parcial: "publicado em parte",
  falhou: "falhou", cancelada: "cancelado na Agenda",
};

const NOME_DO_FORMATO: Record<string, string> = { "9:16": "Vertical", "16:9": "Horizontal", "1:1": "Quadrado" };

function quando(iso: string): string {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? "" : d.toLocaleString("pt-BR", { day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" });
}

/** Uma frase por evento; `nomes` = nome de cada etapa vindo do servidor (Estados::NOMES). */
export function fraseDoEvento(e: EventoDaPeca, nomes: Record<string, string>): string {
  const etapa = (k?: string) => (k ? nomes[k] ?? k : "");
  switch (e.tipo) {
    case "estado":
      if (e.texto) return e.texto;
      return e.de ? `${etapa(e.de)} → ${etapa(e.para)}` : etapa(e.para);
    case "decisao":
      return `${e.texto ?? "Decisão"}${e.quem ? ` (${e.quem})` : ""}`;
    case "erro":
      return `Erro: ${e.texto ?? ""}`;
    case "gasto":
      return `Gastou ${e.creditos ?? 0} créditos`;
    case "agenda": {
      const f = NOME_DO_FORMATO[e.formato ?? ""] ?? e.formato ?? "";
      if (e.texto === "Remarcado") return `${f}: remarcado para ${quando(e.para ?? "")}`;
      const sit = SITUACAO[e.para ?? ""] ?? e.para ?? "";
      return `${f}: ${sit}${e.texto ? ` — ${e.texto}` : ""}`;
    }
    default:
      return e.texto ?? e.tipo;
  }
}

export { quando as quandoDoEvento };
