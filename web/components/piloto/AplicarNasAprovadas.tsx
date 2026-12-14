"use client";

// Aplicar a configuração nova às peças já aprovadas (revisão 8 B2, revisão 9 C2 e C3). Mostra, por peça,
// o que está aprovado e o que passaria a valer; dia que saiu da semana pede o novo dia ou a confirmação
// de que a data fica; formato acrescentado depois da aprovação é uma confirmação à parte da distribuição,
// com o custo adicional. A confirmação leva a versão da lista exibida: se a configuração mudou em outra
// aba o servidor recusa (409), a tela recebe a lista nova e mantém tudo à vista.

import { useState } from "react";
import { Modal } from "@/components/ui/Modal";
import { netName } from "@/components/NetworkPreview";
import { NOME_DO_FORMATO } from "./tipos";

export type DestinoResumo = { dia: string | null; perfis: { id: number; nome: string }[]; redes: { formato: string; redes: string[] }[] };

export type Afetada = {
  id: number;
  tema: string;
  estado?: string;
  dia: string | null;
  mudou?: string[];
  dia_saiu?: boolean;
  dias_disponiveis?: { dia: number; nome: string; perfis: { id: number; nome: string }[] }[];
  formatos_novos?: { formato: string; redes: string[]; custo_adicional: number | null }[];
  antes?: DestinoResumo;
  depois?: DestinoResumo;
};

export type CorpoDaAplicacao = { confirmar: boolean; produzir_formatos: boolean; versao: string; rodadas: number[]; dias: Record<string, number | "manter"> };

const NOME_FORMATO = (f: string) => NOME_DO_FORMATO[f] ?? f;
const lista = (v: string[]) => (v.length ? v.map(netName).join(", ") : "nenhuma rede");

function Resumo({ titulo, r, dia }: { titulo: string; r?: DestinoResumo; dia?: string }) {
  if (!r) return null;
  return (
    <div style={{ flex: "1 1 220px", fontSize: ".82rem" }}>
      <strong>{titulo}</strong>
      <div className="txt">Dia: {dia ?? r.dia ?? "sem dia"}</div>
      <div className="txt">Perfis: {r.perfis.length ? r.perfis.map((p) => p.nome || `perfil ${p.id}`).join(", ") : "nenhum"}</div>
      {r.redes.map((x) => <div key={x.formato} className="txt">{NOME_FORMATO(x.formato)}: {lista(x.redes)}</div>)}
    </div>
  );
}

export function AplicarNasAprovadas({ afetadas, versao, aviso, enviando, onConfirmar, onFechar }: {
  afetadas: Afetada[];
  versao: string;
  /** Mensagem do servidor quando a lista mudou (409): a lista nova já está em `afetadas`. */
  aviso?: string | null;
  enviando?: boolean;
  onConfirmar: (corpo: CorpoDaAplicacao) => void;
  onFechar: () => void;
}) {
  const [marcadas, setMarcadas] = useState<Record<number, boolean>>({});
  const [dias, setDias] = useState<Record<number, number | "manter" | undefined>>({});
  const [distribuir, setDistribuir] = useState(false);
  const [produzir, setProduzir] = useState(false);
  const marcada = (a: Afetada) => marcadas[a.id] ?? true;
  const escolhidas = afetadas.filter(marcada);
  const haFormatoNovo = afetadas.some((a) => (a.formatos_novos?.length ?? 0) > 0);
  const custo = escolhidas.flatMap((a) => a.formatos_novos ?? []).reduce((s, f) => s + (f.custo_adicional ?? 0), 0);
  const semDia = distribuir && escolhidas.some((a) => a.dia_saiu && dias[a.id] === undefined);
  const nada = !distribuir && !(produzir && haFormatoNovo);

  const enviar = () => {
    const diasEscolhidos: Record<string, number | "manter"> = {};
    for (const a of escolhidas) {
      const d = dias[a.id];
      if (distribuir && a.dia_saiu && d !== undefined) diasEscolhidos[String(a.id)] = d;
    }
    onConfirmar({ confirmar: distribuir, produzir_formatos: produzir && haFormatoNovo, versao, rodadas: escolhidas.map((a) => a.id), dias: diasEscolhidos });
  };

  return (
    <Modal onClose={onFechar} label="Aplicar a configuração nova às peças aprovadas" maxWidth={760}>
      <div className="card" style={{ display: "flex", flexDirection: "column", gap: 12 }}>
        <h2 className="h2" style={{ margin: 0 }}>Aplicar a configuração nova?</h2>
        {aviso && <p role="alert" className="txt" style={{ margin: 0, border: "1px solid #fbbf24", borderRadius: 10, padding: "8px 12px", fontSize: ".86rem" }}>{aviso}</p>}
        <p className="txt" style={{ margin: 0, color: "var(--muted)", fontSize: ".86rem" }}>
          Estas peças foram aprovadas com os destinos abaixo e continuam com eles. Nada muda sem a sua confirmação. Peças já agendadas não entram.
        </p>
        {afetadas.length === 0 && <p className="txt" role="status" style={{ margin: 0 }}>Nenhuma peça aprovada diverge da configuração agora.</p>}
        {afetadas.map((a) => (
          <div key={a.id} role="group" aria-label={`Peça ${a.tema || "sem tema"}`} style={{ display: "flex", flexDirection: "column", gap: 8, border: "1px solid var(--line)", borderRadius: 10, padding: "10px 12px" }}>
            <label className="txt" style={{ display: "flex", gap: 8, alignItems: "center", fontWeight: 600 }}>
              <input type="checkbox" checked={marcada(a)} onChange={(e) => setMarcadas((m) => ({ ...m, [a.id]: e.target.checked }))} aria-label={`Incluir ${a.tema || "sem tema"}`} />
              {a.tema || "sem tema"}
            </label>
            <div style={{ display: "flex", gap: 14, flexWrap: "wrap" }}>
              <Resumo titulo="Aprovado" r={a.antes} />
              <Resumo titulo="Passaria a ser" r={a.depois} dia={a.dia_saiu ? (dias[a.id] === "manter" ? `${a.antes?.dia ?? ""} (data mantida)` : typeof dias[a.id] === "number" ? a.dias_disponiveis?.find((d) => d.dia === dias[a.id])?.nome : "escolha abaixo") : undefined} />
            </div>
            {a.dia_saiu && (
              <fieldset style={{ border: "1px solid #fbbf24", borderRadius: 8, padding: "8px 10px" }}>
                <legend className="txt" style={{ fontSize: ".82rem" }}>{a.antes?.dia ?? "O dia aprovado"} saiu da semana</legend>
                <label className="txt" style={{ fontSize: ".82rem" }}>
                  Novo dia{" "}
                  <select aria-label={`Novo dia de ${a.tema || "sem tema"}`} value={typeof dias[a.id] === "number" ? String(dias[a.id]) : ""} onChange={(e) => setDias((d) => ({ ...d, [a.id]: e.target.value ? Number(e.target.value) : undefined }))}>
                    <option value="">Escolher…</option>
                    {(a.dias_disponiveis ?? []).map((d) => <option key={d.dia} value={d.dia}>{d.nome}</option>)}
                  </select>
                </label>
                <label className="txt" style={{ fontSize: ".82rem", display: "flex", gap: 6, alignItems: "center", marginTop: 4 }}>
                  <input type="checkbox" checked={dias[a.id] === "manter"} onChange={(e) => setDias((d) => ({ ...d, [a.id]: e.target.checked ? "manter" : undefined }))} />
                  Manter a data de {a.antes?.dia ?? "antes"} mesmo fora da semana
                </label>
              </fieldset>
            )}
            {(a.formatos_novos ?? []).map((f) => (
              <span key={f.formato} className="txt" style={{ fontSize: ".82rem" }}>
                Formato novo: {NOME_FORMATO(f.formato)} ({lista(f.redes)}).{" "}
                {f.custo_adicional === null ? "Custo adicional sem previsão." : `Custo adicional previsto: ${f.custo_adicional} créditos.`}
              </span>
            ))}
          </div>
        ))}
        <label className="txt" style={{ display: "flex", gap: 8, alignItems: "center" }}>
          <input type="checkbox" checked={distribuir} onChange={(e) => setDistribuir(e.target.checked)} />
          Liberar a distribuição: perfis, redes e dia da configuração nova
        </label>
        {haFormatoNovo && (
          <label className="txt" style={{ display: "flex", gap: 8, alignItems: "center" }}>
            <input type="checkbox" checked={produzir} onChange={(e) => setProduzir(e.target.checked)} />
            Produzir o formato novo (custo adicional de cerca de {custo} créditos). Separado da distribuição: sem ela, o formato é gerado e não vai a nenhuma rede.
          </label>
        )}
        {semDia && <span role="status" className="txt" style={{ fontSize: ".82rem", color: "var(--muted)" }}>Escolha o novo dia, ou mantenha a data, em cada peça com o dia fora da semana.</span>}
        <div style={{ display: "flex", gap: 8, justifyContent: "flex-end" }}>
          <button type="button" className="btn edit auto" onClick={onFechar}>Manter como aprovado</button>
          <button type="button" className="btn ok auto" disabled={nada || semDia || enviando || escolhidas.length === 0} onClick={enviar}>
            {enviando ? "Aplicando…" : "Aplicar"}
          </button>
        </div>
      </div>
    </Modal>
  );
}
