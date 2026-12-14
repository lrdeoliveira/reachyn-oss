"use client";

// 📦 PACOTE DE PUBLICAÇÃO — a revisão do que acompanha o vídeo antes de ir ao ar.
//
// Mostra e deixa editar o pacote que o console monta do próprio rascunho (sem IA, sem crédito):
// 2 títulos, descrição (roteiro + link do canal + capítulos + créditos), tags e hashtags. Abaixo,
// os avisos da checagem anti-estático — avisos, não trava: quem decide é o usuário.
//
// Mora FORA do Studio.tsx de propósito: a tela Aprovar renderiza o Studio e este painel logo
// abaixo, ligados pelo mesmo rascunho corrente (localStorage "reachyn_draft").

import { useCallback, useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { type AvisoAntiEstatico, type Pacote, type ResumoPlano, ROTULO_REGRA, motivoSemCapitulos, partirLista } from "@/lib/pacote";
import { emSeguida } from "@/lib/navegador";

const KEY = "reachyn_draft";

export function AvisosAntiEstatico({ avisos }: { avisos: AvisoAntiEstatico[] }) {
  if (avisos.length === 0) {
    return <p className="txt" style={{ margin: 0, color: "var(--green)" }}>✅ Nenhum trecho parado: tem movimento, som e troca de plano em todo o vídeo.</p>;
  }
  return (
    <ul style={{ listStyle: "none", padding: 0, margin: 0, display: "flex", flexDirection: "column", gap: 8 }} aria-label="Avisos de tela parada">
      {avisos.map((a, i) => (
        <li key={i} style={{ border: "1px solid rgba(227,160,8,.4)", background: "rgba(227,160,8,.07)", borderRadius: 10, padding: "8px 12px" }}>
          <span className="badge">{ROTULO_REGRA[a.regra] ?? a.regra}</span>{" "}
          <span className="txt">{a.mensagem}</span>
          <div className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>💡 {a.sugestao}</div>
        </li>
      ))}
    </ul>
  );
}

export function PacotePublicacao({ draftId: idProp }: { draftId?: string }) {
  const [draftId, setDraftId] = useState<string | null>(idProp ?? null);
  const [pacote, setPacote] = useState<Pacote | null>(null);
  const [avisos, setAvisos] = useState<AvisoAntiEstatico[]>([]);
  const [plano, setPlano] = useState<ResumoPlano | null>(null);
  const [editado, setEditado] = useState(false);
  const [tagsTxt, setTagsTxt] = useState("");
  const [hashTxt, setHashTxt] = useState("");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState("");

  const carregar = useCallback(async (regerar = false) => {
    const id = idProp ?? (typeof window !== "undefined" ? localStorage.getItem(KEY) : null);
    setDraftId(id);
    if (!id) return;
    setBusy(true); setMsg("");
    const r = await sfetch(`/api/studio/pacote?draftId=${encodeURIComponent(id)}${regerar ? "&regerar=1" : ""}`).catch(() => null);
    const j = r?.ok ? await r.json().catch(() => null) : null;
    setBusy(false);
    if (!j?.ok) { setMsg("❌ Não foi possível montar o pacote agora."); return; }
    setPacote(j.pacote); setAvisos(j.avisos ?? []); setPlano(j.plano ?? null); setEditado(!!j.editado);
    setTagsTxt((j.pacote.tags ?? []).join(", ")); setHashTxt((j.pacote.hashtags ?? []).join(" "));
    if (regerar) setMsg("Pacote refeito a partir do rascunho. Salve para guardar.");
  }, [idProp]);

  useEffect(() => { void emSeguida(carregar); }, [carregar]);

  async function salvar(aplicarYoutube = false) {
    if (!pacote || !draftId) return;
    setBusy(true); setMsg("");
    const corpo = { draftId, titulos: pacote.titulos, titulo_escolhido: pacote.titulo_escolhido, descricao: pacote.descricao, tags: partirLista(tagsTxt), hashtags: partirLista(hashTxt), aplicar_youtube: aplicarYoutube };
    const r = await sfetch("/api/studio/pacote", { method: "PATCH", headers: { "Content-Type": "application/json" }, body: JSON.stringify(corpo) }).catch(() => null);
    const j = r ? await r.json().catch(() => null) : null;
    setBusy(false);
    if (!j?.ok) { setMsg(`❌ ${j?.error || "Não foi possível salvar o pacote."}`); return; }
    setEditado(true);
    setMsg(aplicarYoutube ? "✅ Pacote salvo e descrição aplicada ao texto do YouTube." : "✅ Pacote salvo. O título escolhido vai para o YouTube se você não escrever outro ao publicar.");
  }

  async function copiar() {
    if (!pacote) return;
    try { await navigator.clipboard.writeText(pacote.descricao); setMsg("Descrição copiada."); } catch { setMsg("Não foi possível copiar; selecione o texto e copie."); }
  }

  if (!draftId) return null;
  const mudar = (p: Partial<Pacote>) => setPacote((a) => (a ? { ...a, ...p } : a));

  return (
    <section className="card" style={{ padding: 16, marginTop: 16, display: "flex", flexDirection: "column", gap: 12 }} aria-label="Pacote de publicação">
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
        <h2 className="h2" style={{ margin: 0 }}>📦 Pacote de publicação {editado && <span className="badge">editado</span>}</h2>
        <div style={{ display: "flex", gap: 8 }}>
          <button className="btn edit sm" disabled={busy} onClick={() => carregar(true)}>Refazer do rascunho</button>
          <button className="btn edit sm" disabled={busy} onClick={() => carregar()}>Atualizar</button>
        </div>
      </div>
      {busy && !pacote && <p className="txt" style={{ color: "var(--muted)", margin: 0 }}>Montando o pacote…</p>}
      {pacote && (
        <>
          <fieldset style={{ border: 0, padding: 0, margin: 0, display: "flex", flexDirection: "column", gap: 6 }}>
            <legend className="txt" style={{ color: "var(--muted)", fontSize: ".85rem", marginBottom: 4 }}>Títulos (escolha um)</legend>
            {[0, 1].map((i) => (
              <label key={i} style={{ display: "flex", gap: 8, alignItems: "center" }}>
                <input type="radio" name="titulo-pacote" aria-label={`Usar o título ${i + 1}`} checked={!!pacote.titulos[i] && pacote.titulo_escolhido === pacote.titulos[i]} onChange={() => mudar({ titulo_escolhido: pacote.titulos[i] ?? "" })} />
                <input className="campo" aria-label={`Título ${i + 1}`} maxLength={100} value={pacote.titulos[i] ?? ""} placeholder={`Título ${i + 1}`}
                  onChange={(e) => {
                    const t = [...pacote.titulos]; const antigo = t[i]; t[i] = e.target.value;
                    mudar({ titulos: t, titulo_escolhido: pacote.titulo_escolhido === antigo ? e.target.value : pacote.titulo_escolhido });
                  }} />
              </label>
            ))}
          </fieldset>
          <label style={{ display: "flex", flexDirection: "column", gap: 4 }}>
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Descrição (roteiro falado + link do canal + capítulos + créditos)</span>
            <textarea className="campo" rows={10} maxLength={5000} value={pacote.descricao} onChange={(e) => mudar({ descricao: e.target.value })} />
          </label>
          <p className="txt" style={{ margin: 0, color: "var(--muted)", fontSize: ".85rem" }}>
            {pacote.capitulos.length > 0 ? `🕘 ${pacote.capitulos.length} capítulos calculados dos tempos das cenas${plano?.medida ? "" : " (parte dos tempos é estimada pela fala)"}.` : motivoSemCapitulos(pacote.capitulos_motivo)}
          </p>
          <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(min(240px, 100%), 1fr))", gap: 10 }}>
            <label style={{ display: "flex", flexDirection: "column", gap: 4 }}>
              <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Tags (separadas por vírgula)</span>
              <input className="campo" value={tagsTxt} onChange={(e) => setTagsTxt(e.target.value)} />
            </label>
            <label style={{ display: "flex", flexDirection: "column", gap: 4 }}>
              <span className="txt" style={{ color: "var(--muted)", fontSize: ".85rem" }}>Hashtags (até 5)</span>
              <input className="campo" value={hashTxt} onChange={(e) => setHashTxt(e.target.value)} />
            </label>
          </div>
          <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
            <button className="btn ok sm" disabled={busy} onClick={() => salvar(false)}>Salvar pacote</button>
            <button className="btn edit sm" disabled={busy} onClick={() => salvar(true)}>Salvar e usar no texto do YouTube</button>
            <button className="btn edit sm" disabled={busy} onClick={copiar}>Copiar descrição</button>
          </div>
          <div style={{ borderTop: "1px solid var(--line)", paddingTop: 12, display: "flex", flexDirection: "column", gap: 8 }}>
            <h3 className="txt" style={{ margin: 0, fontWeight: 700 }}>🚫🖼️ Checagem de tela parada {plano && plano.cenas > 0 && <span style={{ color: "var(--muted)", fontWeight: 400 }}>· {plano.cenas} cenas, ~{Math.round(plano.duracao)} s{plano.musica ? ", com trilha" : ", sem trilha"}</span>}</h3>
            {plano && plano.cenas === 0
              ? <p className="txt" style={{ margin: 0, color: "var(--muted)" }}>Sem cenas com mídia ainda — a checagem roda quando o vídeo tiver cenas.</p>
              : <AvisosAntiEstatico avisos={avisos} />}
          </div>
        </>
      )}
      {msg && <p className="txt" role="status" style={{ margin: 0 }}>{msg}</p>}
    </section>
  );
}
