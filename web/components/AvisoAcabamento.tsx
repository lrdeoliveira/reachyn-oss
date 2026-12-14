// Selo discreto de "acabamento pendente": o GenerateVideoJob grava a mídia original assim que ela
// chega e, se o corte da música / o acabamento / o quadro do GIF falharem ou estourarem o tempo,
// marca o item com `pendente` (etapas) + `aviso`. A mídia continua tocável e já foi paga.

import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";

export type ComAcabamento = { pendente?: string[] | null; aviso?: string | null };
/** O que o item precisa ter para a nova tentativa: o rascunho dele, o id e o tipo (para o player). */
export type ItemRefazivel = ComAcabamento & { id?: string; kind?: string; url?: string; draft_id?: number | string | null; refazendo?: boolean | null };

const ETAPAS: Record<string, string> = { audio: "corte da música", acabamento: "acabamento", quadro: "quadro inicial" };

/** Texto do aviso, ou null quando o item não tem acabamento pendente. */
export function textoAcabamento(m: ComAcabamento): string | null {
  const etapas = Array.isArray(m.pendente) ? m.pendente.filter(Boolean) : [];
  const aviso = (m.aviso ?? "").trim();
  if (etapas.length === 0 && !aviso) return null;
  const nomes = etapas.map((e) => ETAPAS[e] ?? e).join(" e ");
  const base = "Acabamento pendente — o arquivo original está salvo.";
  return [base, nomes ? `Etapa: ${nomes}.` : "", aviso].filter(Boolean).join(" ");
}

export function AvisoAcabamento({ item, draftId, aoAtualizar }: {
  item: ItemRefazivel;
  /** Rascunho do item quando o item não traz `draft_id` (Estúdio). */
  draftId?: number | string | null;
  /** Relê a lista: usado para acompanhar o andamento e mostrar o resultado. */
  aoAtualizar?: () => void;
}) {
  const texto = textoAcabamento(item);
  const [fase, setFase] = useState<"ocioso" | "andamento">(item.refazendo ? "andamento" : "ocioso");
  const [erro, setErro] = useState<string | null>(null);
  const [verOriginal, setVerOriginal] = useState(false);
  // Estado que acompanha a prop: ajuste na renderização, sem setState em efeito.
  const [refazendoAntes, setRefazendoAntes] = useState(!!item.refazendo);
  const [viuAndamento, setViuAndamento] = useState(!!item.refazendo);
  const [avisoAntes, setAvisoAntes] = useState(item.aviso ?? "");
  if (!!item.refazendo !== refazendoAntes) {
    setRefazendoAntes(!!item.refazendo);
    if (item.refazendo) { setFase("andamento"); setViuAndamento(true); }
    else if (viuAndamento) { setFase("ocioso"); setViuAndamento(false); }
  }
  if ((item.aviso ?? "") !== avisoAntes) {
    setAvisoAntes(item.aviso ?? "");
    if (fase === "andamento" && !item.refazendo) setFase("ocioso"); // terminou e voltou a falhar
  }

  // Enquanto refaz, relê a lista a cada 5 s; desiste depois de 15 min e deixa tentar de novo.
  useEffect(() => {
    if (fase !== "andamento" || !aoAtualizar) return;
    const inicio = Date.now();
    const t = setInterval(() => {
      if (Date.now() - inicio > 15 * 60_000) {
        setFase("ocioso");
        setErro("Está demorando mais que o normal. Confira a Galeria em instantes ou tente de novo.");
        return;
      }
      aoAtualizar();
    }, 5000);
    return () => clearInterval(t);
  }, [fase, aoAtualizar]);

  if (!texto) return null;
  const rascunho = item.draft_id ?? draftId ?? null;
  const podeRefazer = !!item.id && rascunho !== null && rascunho !== "";

  async function refazer() {
    setErro(null);
    setFase("andamento");
    try {
      const res = await sfetch("/api/media/refazer-acabamento", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ draft_id: Number(rascunho), id: item.id }),
      });
      // 409 = já está sendo refeito (duplo clique ou outra aba): só acompanha.
      if (res.status === 409) { aoAtualizar?.(); return; }
      if (!res.ok) {
        const j = await res.json().catch(() => null);
        setFase("ocioso");
        setErro(res.status >= 500 ? "O servidor não respondeu agora. Tente de novo em instantes." : (j?.error as string | undefined) ?? "Não foi possível refazer o acabamento.");
        return;
      }
      aoAtualizar?.();
    } catch {
      setFase("ocioso");
      setErro("Sem conexão com o servidor. Tente de novo em instantes.");
    }
  }

  const refazendo = fase === "andamento";
  const original = item.url ?? "";
  return (
    <div role="status" title={texto} style={{ fontSize: ".68rem", color: "var(--peach)", border: "1px solid var(--red)55", background: "var(--red)14", borderRadius: 8, padding: "4px 8px", lineHeight: 1.35, marginTop: 5 }}>
      <div>⚠️ {texto}</div>
      {original && (
        <div style={{ marginTop: 4 }}>
          <button type="button" className="btn sm" onClick={() => setVerOriginal((v) => !v)} aria-expanded={verOriginal}>
            {verOriginal ? "Esconder o original" : "Ver o original"}
          </button>
          {verOriginal && (
            item.kind === "audio" ? <audio src={original} controls preload="none" style={{ width: "100%", marginTop: 4 }} />
              : item.kind === "image" ? <img src={original} alt="Original sem acabamento" style={{ width: "100%", borderRadius: 6, marginTop: 4 }} />
                : <video src={original} controls preload="none" style={{ width: "100%", borderRadius: 6, marginTop: 4 }} />
          )}
        </div>
      )}
      {podeRefazer && (
        <div style={{ marginTop: 4, display: "flex", flexWrap: "wrap", gap: 6, alignItems: "center" }}>
          <button type="button" className="btn ok sm" disabled={refazendo} onClick={() => void refazer()}>
            {refazendo ? "Refazendo o acabamento…" : "Refazer só o acabamento"}
          </button>
          <span style={{ color: "var(--muted)" }}>Não gera de novo e não cobra.</span>
        </div>
      )}
      {erro && <div role="alert" style={{ marginTop: 4, color: "var(--peach)" }}>❌ {erro}</div>}
    </div>
  );
}
