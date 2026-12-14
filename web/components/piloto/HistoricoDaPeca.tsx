"use client";

// Modal com a linha do tempo de uma peça: etapas, decisões do dono, erros, gasto e Agenda.

import { useEffect, useState } from "react";
import { Modal } from "@/components/ui/Modal";
import { sfetch } from "@/lib/api";
import { fraseDoEvento, quandoDoEvento, type EventoDaPeca } from "./historico";

const COR: Record<string, string> = { erro: "var(--red)", decisao: "#34d399", gasto: "var(--muted)", agenda: "#60a5fa" };

export function HistoricoDaPeca({ rodadaId, tema, onClose }: { rodadaId: number; tema: string; onClose: () => void }) {
  const [dados, setDados] = useState<{ historico: EventoDaPeca[]; nomes: Record<string, string> } | null>(null);
  const [erro, setErro] = useState("");

  useEffect(() => {
    let vivo = true;
    sfetch(`/api/piloto/rodadas/${rodadaId}/historico`)
      .then(async (r) => {
        const d = await r.json().catch(() => null);
        if (!vivo) return;
        if (!r.ok || !d?.ok) setErro("Não foi possível carregar o histórico.");
        else setDados({ historico: d.historico ?? [], nomes: d.nomes ?? {} });
      })
      .catch(() => vivo && setErro("Não foi possível carregar o histórico."));
    return () => { vivo = false; };
  }, [rodadaId]);

  const eventos = dados ? [...dados.historico].reverse() : [];
  return (
    <Modal onClose={onClose} label={`Histórico de ${tema || "peça"}`} maxWidth={620}>
      <div className="card" style={{ padding: 18 }}>
        <h3 style={{ margin: "0 0 4px" }}>Histórico</h3>
        <p className="txt" style={{ margin: "0 0 14px", fontSize: ".86rem" }}>{tema || "Peça sem tema ainda"} · mais recente primeiro</p>
        {erro && <p className="txt" role="alert">{erro}</p>}
        {!dados && !erro && <p className="txt">Carregando…</p>}
        {dados && eventos.length === 0 && <p className="txt">Sem eventos registrados. Peças anteriores a 13/12/2026 não têm histórico.</p>}
        <ol style={{ listStyle: "none", margin: 0, padding: 0, maxHeight: "60vh", overflowY: "auto" }}>
          {eventos.map((e, i) => (
            <li key={i} style={{ display: "flex", gap: 12, padding: "7px 0", borderBottom: "1px solid var(--line)", fontSize: ".88rem" }}>
              <span style={{ flex: "0 0 92px", color: "var(--muted)" }}>{quandoDoEvento(e.em)}</span>
              <span style={{ color: COR[e.tipo] ?? "inherit" }}>{fraseDoEvento(e, dados?.nomes ?? {})}</span>
            </li>
          ))}
        </ol>
        <div style={{ display: "flex", justifyContent: "flex-end", marginTop: 14 }}>
          <button type="button" className="btn edit auto" onClick={onClose}>Fechar</button>
        </div>
      </div>
    </Modal>
  );
}
