"use client";

// Recuperar no Piloto quando o destino original não existe mais (perfil excluído, conta desconectada
// ou registro antigo sem perfil gravado). A API devolve 422 `precisa_confirmar` com os destinos que
// pedem decisão; aqui a pessoa escolhe, por destino, a conta que recebe a peça, ou reconecta.
// Cada destino (rede de um perfil) tem a SUA referência, gerada pelo servidor: trocar o Instagram de um
// perfil não leva o YouTube do mesmo perfil junto. A lista de pares finais fica à vista antes de enviar.
// Cancelar não envia nada. Confirmar manda UMA tentativa com exatamente os pares mostrados.

import { useState } from "react";
import { Modal } from "@/components/ui/Modal";
import { getActiveTenant } from "@/lib/api";
import { netName } from "@/components/NetworkPreview";

export type DestinoParaConfirmar = {
  /** Referência do destino (uma por tentativa, formato, perfil e rede), gerada pelo servidor. */
  ref: string;
  platform: string;
  rede?: string;
  profile_id: number | null;
  profile: string | null;
  motivo: "sem_perfil" | "perfil_removido" | "desconectada";
};

export type PerfilDaMarca = { id: number; name: string };

/** Um par da tentativa, com o perfil que o recebe hoje (`final`), pedindo decisão ou não. */
export type DestinoDaTentativa = Omit<DestinoParaConfirmar, "motivo"> & { motivo?: DestinoParaConfirmar["motivo"] | null; pendente: boolean; final_id: number | null; final: string | null };

/** `destinos` = todos os pares da tentativa; sem ele (servidor antigo) vale só a lista que pede decisão. */
export type PedidoDeConfirmacao = { error?: string; perfis: PerfilDaMarca[]; destinos_confirmar: DestinoParaConfirmar[]; destinos?: DestinoDaTentativa[] };

const MOTIVO: Record<DestinoParaConfirmar["motivo"], string> = {
  sem_perfil: "Este envio antigo não registrou o perfil de destino.",
  perfil_removido: "O perfil de destino não existe mais.",
  desconectada: "A conta desta rede está desconectada neste perfil.",
};

/** Link para Conexões com a marca ativa na query (navegação de página inteira não leva o X-Tenant-Id). */
export function linkDeConexoes(tenant: string): string {
  return tenant ? `/conexoes?__tenant=${encodeURIComponent(tenant)}` : "/conexoes";
}

export function RecuperarDestinos({ pedido, formato, onCancelar, onConfirmar, enviando }: {
  pedido: PedidoDeConfirmacao;
  formato: string;
  onCancelar: () => void;
  onConfirmar: (trocar: Record<string, number>) => void;
  enviando?: boolean;
}) {
  // Todos os pares da tentativa, cada um com a sua referência. Os que pedem decisão começam sem conta.
  const pares: DestinoDaTentativa[] = pedido.destinos && pedido.destinos.length > 0
    ? pedido.destinos
    : pedido.destinos_confirmar.map((d) => ({ ...d, pendente: true, final_id: null, final: null }));
  const pendentes = new Set(pedido.destinos_confirmar.map((d) => d.ref));
  const precisa = (d: DestinoDaTentativa) => d.pendente || pendentes.has(d.ref);
  // Escolha por destino (ref -> id do perfil). Vazia: a conta nova é decisão explícita; quem não
  // precisa de decisão fica onde estava, a menos que a pessoa troque.
  const [escolhas, setEscolhas] = useState<Record<string, number>>({});
  const completo = pares.filter(precisa).every((d) => escolhas[d.ref] !== undefined);
  const nomeDe = (id: number) => pedido.perfis.find((p) => p.id === id)?.name ?? `perfil ${id}`;
  const destinoFinal = (d: DestinoDaTentativa): string => {
    if (escolhas[d.ref] !== undefined) return nomeDe(escolhas[d.ref]);
    if (precisa(d)) return "escolha uma conta";
    return d.final || (d.profile_id ? `perfil ${d.profile_id}` : "conta atual");
  };

  return (
    <Modal onClose={onCancelar} label="Recuperar envio" maxWidth={620}>
      <div className="card" style={{ display: "flex", flexDirection: "column", gap: 12 }}>
        <h2 className="h2" style={{ margin: 0 }}>Para onde reenviar?</h2>
        <p className="txt" style={{ margin: 0, color: "var(--muted)", fontSize: ".86rem" }}>
          {pedido.error ?? "Alguns destinos precisam da sua decisão antes de enviar."} Nada foi enviado ainda. Escolha a conta que recebe a peça ({formato}) em cada destino, ou reconecte a conta original e tente de novo.
        </p>
        {pares.map((d) => (
          <div key={d.ref} role="group" aria-label={`Destino ${netName(d.platform)}${d.profile ? ` de ${d.profile}` : ""}`} style={{ display: "flex", flexDirection: "column", gap: 6, border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px" }}>
            <strong style={{ fontSize: ".92rem" }}>{netName(d.platform)}</strong>
            <span className="txt" style={{ fontSize: ".82rem", color: "var(--muted)" }}>
              Conta anterior: {d.profile || (d.profile_id ? `perfil ${d.profile_id}` : "não registrada")}. {precisa(d) && d.motivo ? MOTIVO[d.motivo] : "A conta continua válida."}
            </span>
            <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
              <label className="txt" style={{ fontSize: ".82rem" }}>
                Usar esta conta{" "}
                <select aria-label={`Conta para ${netName(d.platform)}${d.profile ? ` de ${d.profile}` : ""}`} value={escolhas[d.ref] ?? ""} onChange={(e) => {
                  const v = e.target.value;
                  setEscolhas((o) => {
                    const n = { ...o };
                    if (v === "") delete n[d.ref]; else n[d.ref] = Number(v);
                    return n;
                  });
                }}>
                  <option value="">{precisa(d) ? "Escolher…" : "Manter a conta atual"}</option>
                  {pedido.perfis.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                </select>
              </label>
              {precisa(d) && <a className="btn edit xs" href={linkDeConexoes(getActiveTenant())} target="_blank" rel="noreferrer">Reconectar</a>}
            </div>
          </div>
        ))}
        <div role="region" aria-label="Pares que serão enviados" style={{ border: "1px dashed var(--line)", borderRadius: 10, padding: "10px 12px" }}>
          <strong style={{ fontSize: ".86rem" }}>Será enviado exatamente para</strong>
          <ul style={{ margin: "6px 0 0", paddingLeft: 18 }}>
            {pares.map((d) => (
              <li key={d.ref} className="txt" style={{ fontSize: ".84rem" }}>{netName(d.platform)} vai para «{destinoFinal(d)}».</li>
            ))}
          </ul>
        </div>
        <div style={{ display: "flex", gap: 8, justifyContent: "flex-end" }}>
          <button type="button" className="btn edit auto" onClick={onCancelar}>Cancelar</button>
          <button type="button" className="btn ok auto" disabled={!completo || enviando} onClick={() => onConfirmar(escolhas)}>
            {enviando ? "Enviando…" : "Confirmar e enviar"}
          </button>
        </div>
      </div>
    </Modal>
  );
}
