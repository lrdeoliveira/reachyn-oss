"use client";

// 🧠 O QUE O PILOTO APRENDEU — cada recusa com motivo e cada fala reescrita no portão vira uma nota.
// O dono decide quais viram regra; só as regras entram no pedido de roteiro (até 8).

import { useState } from "react";
import { Check, Pencil, Plus, Trash2 } from "lucide-react";
import { confirmar, pedirTexto } from "@/components/ui/Dialogo";
import { INP } from "@/components/ui/Etapas";
import { useToast } from "@/components/ui/Toast";
import { sfetch } from "@/lib/api";
import { dataHora, ORIGEM_DO_APRENDIZADO, type Aprendizado } from "./tipos";

const MAX_REGRAS = 8;
const MAX_TEXTO = 160;

/** Lista das notas da marca. `rota`: a do piloto ou `/api/canal/aprendizados` (sem piloto). */
export function AprendizadosDoPiloto({ rota, inicial, titulo = "O que o piloto aprendeu" }: { rota: string; inicial: Aprendizado[]; titulo?: string }) {
  const toast = useToast();
  const [lista, setLista] = useState<Aprendizado[]>(inicial);
  const [nova, setNova] = useState("");
  const [agindo, setAgindo] = useState(false);
  const regras = lista.filter((n) => n.regra).length;
  // A página recarrega a cada 30 s; nota nova (de uma recusa no portão) aparece sem recarregar.
  const chave = JSON.stringify(inicial);
  const [vista, setVista] = useState(chave);
  if (vista !== chave) { setVista(chave); setLista(inicial); }

  async function agir(corpo: Record<string, unknown>, feito?: string): Promise<boolean> {
    setAgindo(true);
    try {
      const r = await sfetch(rota, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(corpo) });
      const d = await r.json().catch(() => null);
      if (!r.ok || d?.ok === false) throw new Error(d?.error || d?.message || "o servidor recusou");
      setLista(Array.isArray(d?.aprendizados) ? d.aprendizados : []);
      if (feito) toast.ok(feito);
      return true;
    } catch (e) {
      toast.err(`Não foi possível salvar: ${(e as Error).message}`);
      return false;
    } finally {
      setAgindo(false);
    }
  }

  async function editar(n: Aprendizado) {
    const t = await pedirTexto("Texto da nota", { valor: n.texto, titulo: "Editar a nota", confirmar: "Salvar" });
    if (t === null || t.trim() === "" || t.trim() === n.texto) return;
    await agir({ acao: "editar", id: n.id, texto: t.trim().slice(0, MAX_TEXTO) }, "Nota salva.");
  }

  async function apagar(n: Aprendizado) {
    if (!(await confirmar(`Apagar esta nota?\n\n"${n.texto}"`, { perigo: true, confirmar: "Apagar" }))) return;
    await agir({ acao: "apagar", id: n.id }, "Nota apagada.");
  }

  async function criar() {
    const t = nova.trim();
    if (!t) return;
    if (await agir({ acao: "criar", texto: t.slice(0, MAX_TEXTO) }, "Regra criada. Ela entra no próximo roteiro.")) setNova("");
  }

  return (
    <section aria-labelledby="aprendeu-titulo" style={{ display: "flex", flexDirection: "column", gap: 8 }}>
      <h2 id="aprendeu-titulo" className="pc-bloco-titulo" style={{ margin: "8px 0 2px" }}>{titulo}</h2>
      <p className="txt" style={{ margin: 0, color: "var(--muted)", fontSize: ".84rem" }}>
        Cada recusa com motivo e cada fala que você reescreve no roteiro vira uma nota aqui. Só as notas marcadas como regra entram nos próximos roteiros, textos de post, histórias e carrosséis da marca ({regras} de {MAX_REGRAS}).
      </p>
      {lista.length === 0 && (
        <p className="txt" style={{ margin: 0, color: "var(--muted)", fontSize: ".84rem" }}>Nenhuma nota ainda. Ao recusar uma peça, diga o porquê: o piloto anota.</p>
      )}
      {lista.slice().reverse().map((n) => (
        <div key={n.id} style={{ display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap", background: "var(--panel)", border: `1px solid ${n.regra ? "var(--green)" : "var(--line)"}`, borderRadius: 12, padding: "10px 12px" }}>
          <div style={{ flex: "1 1 320px", minWidth: 0, display: "flex", flexDirection: "column", gap: 3 }}>
            <span style={{ fontSize: ".9rem" }}>{n.texto}</span>
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem" }}>
              {[ORIGEM_DO_APRENDIZADO[n.origem] ?? n.origem, n.tema ? `tema "${n.tema}"` : "", dataHora(n.em)].filter(Boolean).join(" · ")}
            </span>
          </div>
          <button type="button" className={n.regra ? "chip on" : "chip"} aria-pressed={n.regra} disabled={agindo || (!n.regra && regras >= MAX_REGRAS)}
            title={!n.regra && regras >= MAX_REGRAS ? `Já são ${MAX_REGRAS} regras. Desligue uma antes.` : n.regra ? "Deixar de usar nos roteiros" : "Usar nos próximos roteiros"}
            onClick={() => agir({ acao: "regra", id: n.id, regra: !n.regra }, n.regra ? "A nota deixou de ser regra." : "Virou regra. Entra no próximo roteiro.")}>
            <Check size={14} /> {n.regra ? "É regra" : "Virar regra"}
          </button>
          <button type="button" className="btn edit xs" disabled={agindo} aria-label="Editar a nota" title="Editar" onClick={() => editar(n)}><Pencil size={14} /></button>
          <button type="button" className="btn perigo xs" disabled={agindo} aria-label="Apagar a nota" title="Apagar" onClick={() => apagar(n)}><Trash2 size={14} /></button>
        </div>
      ))}
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
        <input style={{ ...INP, flex: "1 1 320px" }} value={nova} maxLength={MAX_TEXTO} placeholder="Escreva uma regra sua, ex.: termine sempre com uma pergunta para o público"
          aria-label="Nova regra" onChange={(e) => setNova(e.target.value)} onKeyDown={(e) => { if (e.key === "Enter") void criar(); }} />
        <button type="button" className="btn ok auto" disabled={agindo || !nova.trim() || regras >= MAX_REGRAS} onClick={() => void criar()}><Plus size={14} /> Criar regra</button>
      </div>
    </section>
  );
}
