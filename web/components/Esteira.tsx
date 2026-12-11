"use client";

// 🧭 ESTEIRA — todos os rascunhos da marca, cada um na etapa em que está, com o próximo passo.
//
// Por que existe: o rascunho corrente vivia só no localStorage. Trocou de peça, a anterior
// sumia da tela e não havia onde reabri-la; também não dava pra ver o que estava parado em quê.
//
// A etapa NÃO é calculada aqui: vem pronta do servidor (console/app/Support/Esteira.php), que é
// o único lugar que sabe a regra. Esta tela só lista, filtra e abre.

import Link from "next/link";
import { useCallback, useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import { ArchiveRestore, ArrowRight, Check, Minus, RefreshCw, Sparkles, X } from "lucide-react";
import { sfetch } from "@/lib/api";
import { useToast } from "@/components/ui/Toast";
import { AgendarEmLote } from "@/components/publicar/AgendarEmLote";

// Mesma chave que o Studio/Editor/Resumo usam pro rascunho corrente.
const KEY = "reachyn_draft";

type Etapa = { id: string; rotulo: string; total: number };
type Item = {
  id: number;
  keyword: string;
  etapa: string;
  rotulo: string;
  tem: { pesquisa: boolean; texto: boolean; midia: boolean; estudio?: boolean };
  proximo: { acao: string; href: string };
  redes_com_texto: string[];
  resultado: { platform: string; ok: boolean; detail: string | null }[];
  capa: string | null;
  scheduled_at: string | null;
  updated_at: string | null;
};

// Cor por etapa: cinza enquanto é só ideia, âmbar em produção, verde no ar, vermelho no que
// pede ação. Etapa desconhecida (servidor mais novo que a tela) cai no cinza, sem quebrar.
const COR: Record<string, { bg: string; fg: string }> = {
  ideia: { bg: "rgba(138,143,152,.16)", fg: "#b3a89e" },
  pesquisado: { bg: "rgba(138,143,152,.16)", fg: "#d4c9bf" },
  producao: { bg: "rgba(234,179,8,.16)", fg: "#e8c766" },
  pronto: { bg: "rgba(88,166,255,.16)", fg: "#8fc1ff" },
  agendado: { bg: "rgba(88,166,255,.16)", fg: "#8fc1ff" },
  publicando: { bg: "rgba(234,179,8,.16)", fg: "#e8c766" },
  parcial: { bg: "rgba(226,74,49,.16)", fg: "#e8a48f" },
  falhou: { bg: "rgba(226,74,49,.2)", fg: "#ff9b8a" },
  publicado: { bg: "rgba(52,168,83,.16)", fg: "#7bd18a" },
};
const corDe = (etapa: string) => COR[etapa] ?? COR.ideia;

function quando(iso: string | null): string {
  if (!iso) return "";
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? "" : d.toLocaleString("pt-BR", { day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" });
}

function Tem({ ok, rotulo }: { ok: boolean; rotulo: string }) {
  return (
    <span style={{ display: "inline-flex", alignItems: "center", gap: 3, fontSize: ".74rem", color: ok ? "#7bd18a" : "var(--muted)", opacity: ok ? 1 : 0.6 }}>
      {ok ? <Check size={12} /> : <Minus size={12} />} {rotulo}
    </span>
  );
}

export function Esteira() {
  const router = useRouter();
  const [etapas, setEtapas] = useState<Etapa[]>([]);
  const [itens, setItens] = useState<Item[]>([]);
  const [total, setTotal] = useState(0);
  const [truncado, setTruncado] = useState(false);
  // Rascunhos só com o tema (sem pesquisa, texto, mídia nem estúdio) ficam fora por padrão:
  // são sobra de "+ Novo" e enchiam a lista. O servidor diz quantos são; aqui só se liga/desliga.
  const [vazias, setVazias] = useState(0);
  const [mostrarVazias, setMostrarVazias] = useState(false);
  const [filtro, setFiltro] = useState<string>("");
  const [busca, setBusca] = useState("");
  const [busy, setBusy] = useState(true);
  const [msg, setMsg] = useState("");
  const [corrente, setCorrente] = useState<string | null>(null);
  // 🧹 Limpar = ARQUIVAR (a mídia segue na Galeria). `verArquivadas` troca a lista pelas arquivadas.
  const toast = useToast();
  const [arquivadas, setArquivadas] = useState(0);
  const [verArquivadas, setVerArquivadas] = useState(false);
  const [confirmando, setConfirmando] = useState(false);

  const carregar = useCallback(async (comVazias = false, soArquivadas = false) => {
    setBusy(true); setMsg("");
    try {
      const q = new URLSearchParams();
      if (comVazias) q.set("vazias", "1");
      if (soArquivadas) q.set("arquivadas", "1");
      const r = await sfetch(`/api/studio/pipeline${q.size ? `?${q}` : ""}`);
      const j = await r.json().catch(() => ({}));
      if (!r.ok || !j?.ok) { setMsg(j?.error || "Não foi possível carregar a esteira agora."); return; }
      setEtapas(Array.isArray(j.etapas) ? j.etapas : []);
      setItens(Array.isArray(j.itens) ? j.itens : []);
      setTotal(Number(j.total) || 0);
      setTruncado(Boolean(j.truncado));
      setVazias(Number(j.vazias) || 0);
      setMostrarVazias(Boolean(j.mostrando_vazias));
      setArquivadas(Number(j.arquivadas) || 0);
      setVerArquivadas(Boolean(j.mostrando_arquivadas));
    } catch {
      setMsg("Falha de rede ao carregar a esteira.");
    } finally {
      setBusy(false);
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- carga inicial da lista (mesmo padrão das outras telas)
    carregar();
    setCorrente(localStorage.getItem(KEY));
    // 🗓️ O agendamento em lote avisa quando muda etapas; a lista recarrega sozinha.
    const recarregar = () => { carregar(); };
    window.addEventListener("reachyn:esteira-recarregar", recarregar);
    return () => window.removeEventListener("reachyn:esteira-recarregar", recarregar);
  }, [carregar]);

  const visiveis = useMemo(() => {
    const q = busca.trim().toLowerCase();
    return itens.filter((i) => (!filtro || i.etapa === filtro) && (!q || i.keyword.toLowerCase().includes(q)));
  }, [itens, filtro, busca]);

  async function arquivar(rota: "limpar" | "restaurar", ids?: number[]) {
    setBusy(true);
    try {
      const r = await sfetch(`/api/studio/pipeline/${rota}`, {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify(ids ? { ids } : {}),
      });
      const j = await r.json().catch(() => ({}));
      if (!r.ok || !j?.ok) { toast.err(j?.message || "Não foi possível agora."); return; }
      const n = Number(rota === "limpar" ? j.arquivadas : j.restauradas) || 0;
      if (rota === "limpar") toast.ok(n ? `${n} peça${n > 1 ? "s" : ""} fora da esteira. A mídia continua na Galeria.` : "Nada para tirar: agendadas e em publicação ficam.");
      else toast.ok(`${n} peça${n > 1 ? "s" : ""} de volta na esteira.`);
    } finally {
      setConfirmando(false);
      await carregar(mostrarVazias, verArquivadas);
    }
  }

  // Abrir = tornar este o rascunho corrente e ir pra aba do próximo passo.
  function abrir(i: Item, href?: string) {
    localStorage.setItem(KEY, String(i.id));
    router.push(href ?? i.proximo.href);
  }

  return (
    <div style={{ maxWidth: 1040 }}>
      <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 12, flexWrap: "wrap" }}>
        <div>
          <h1 style={{ fontSize: "1.35rem", margin: 0 }}>Esteira</h1>
          <p className="txt" style={{ color: "var(--muted)", margin: "4px 0 0", fontSize: ".9rem" }}>
            Cada peça na etapa em que está, da ideia ao ar. Clique no próximo passo para continuar de onde parou.
          </p>
        </div>
        <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
          {verArquivadas ? (
            <>
              {itens.length > 0 && (
                <button className="btn edit sm" onClick={() => arquivar("restaurar")} disabled={busy}>
                  <ArchiveRestore size={14} /> Trazer todas de volta
                </button>
              )}
              <button className="btn ok sm" onClick={() => carregar(mostrarVazias, false)} disabled={busy}>
                Voltar para a esteira
              </button>
            </>
          ) : (
            <button className="btn edit sm" onClick={() => setConfirmando(true)} disabled={busy || itens.length === 0}>
              <Sparkles size={14} /> Limpar esteira
            </button>
          )}
          <button className="btn edit sm" onClick={() => carregar(mostrarVazias, verArquivadas)} disabled={busy}>
            <RefreshCw size={14} /> {busy ? "Atualizando…" : "Atualizar"}
          </button>
        </div>
      </div>

      {!verArquivadas && <div style={{ marginTop: 12 }}><AgendarEmLote /></div>}

      {confirmando && (
        <div style={{ marginTop: 14, padding: 14, borderRadius: 12, border: "1px solid var(--line2)", background: "var(--panel)", display: "flex", gap: 12, alignItems: "center", flexWrap: "wrap" }}>
          <span className="txt" style={{ flex: 1, minWidth: 240, fontSize: ".88rem" }}>
            Tirar da esteira todas as peças, menos as agendadas e as que estão publicando? <b>Nada é apagado:</b> a mídia continua na Galeria e você traz de volta em &quot;Arquivadas&quot;.
          </span>
          <button className="btn sm" onClick={() => setConfirmando(false)} disabled={busy}>Cancelar</button>
          <button className="btn ok sm" onClick={() => arquivar("limpar")} disabled={busy}>Limpar esteira</button>
        </div>
      )}
      {verArquivadas && (
        <p className="txt" style={{ color: "var(--muted)", fontSize: ".85rem", margin: "12px 0 0" }}>
          Peças arquivadas: fora da esteira, com a mídia na Galeria.
        </p>
      )}

      {/* Etapas na ordem da esteira, com a contagem — clicar filtra. */}
      <div style={{ display: "flex", gap: 6, flexWrap: "wrap", margin: "16px 0 10px" }}>
        <button onClick={() => setFiltro("")} className="btn sm" style={{ background: !filtro ? "var(--panel2)" : "transparent", color: "var(--text)", border: "1px solid var(--line2)" }}>
          Todas <b>{itens.length}</b>
        </button>
        {etapas.map((e) => {
          const c = corDe(e.id); const on = filtro === e.id;
          return (
            <button key={e.id} onClick={() => setFiltro(on ? "" : e.id)} disabled={e.total === 0} className="btn sm"
              style={{ background: on ? c.bg : "transparent", color: e.total === 0 ? "var(--muted)" : c.fg, border: `1px solid ${on ? c.fg : "var(--line)"}`, opacity: e.total === 0 ? 0.45 : 1, cursor: e.total === 0 ? "default" : "pointer" }}>
              {e.rotulo} <b>{e.total}</b>
            </button>
          );
        })}
      </div>

      <input value={busca} onChange={(e) => setBusca(e.target.value)} placeholder="Buscar pelo tema…"
        style={{ background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 10, padding: "9px 12px", fontSize: ".9rem", width: "100%", maxWidth: 360, marginBottom: 12 }} />

      {msg && <p className="txt" style={{ color: "#ff9b8a" }}>{msg}</p>}
      {!busy && !msg && itens.length === 0 && verArquivadas && (
        <p className="txt" style={{ color: "var(--muted)" }}>Nenhuma peça arquivada.</p>
      )}
      {!busy && !msg && itens.length === 0 && !verArquivadas && arquivadas > 0 && (
        <p className="txt" style={{ color: "var(--muted)" }}>Esteira limpa. Comece uma peça nova em <Link href="/" style={{ color: "var(--peach)" }}>Pesquisar</Link>.</p>
      )}
      {!busy && !msg && itens.length === 0 && !verArquivadas && arquivadas === 0 && (
        <p className="txt" style={{ color: "var(--muted)" }}>
          Nenhuma peça ainda. Comece em <Link href="/" style={{ color: "var(--peach)" }}>Pesquisar</Link>.
        </p>
      )}
      {!busy && itens.length > 0 && visiveis.length === 0 && (
        <p className="txt" style={{ color: "var(--muted)" }}>Nada nesta etapa com esse filtro.</p>
      )}

      <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
        {visiveis.map((i) => {
          const c = corDe(i.etapa);
          const falhas = i.resultado.filter((r) => !r.ok);
          return (
            <div key={i.id} style={{ display: "flex", alignItems: "center", gap: 12, background: "var(--panel)", border: `1px solid ${String(i.id) === corrente ? "var(--line2)" : "var(--line)"}`, borderRadius: 12, padding: 10 }}>
              <div style={{ width: 54, height: 54, flex: "none", borderRadius: 8, background: "var(--bg2)", overflow: "hidden", display: "flex", alignItems: "center", justifyContent: "center", color: "var(--muted)", fontSize: ".7rem" }}>
                {/* eslint-disable-next-line @next/next/no-img-element -- miniatura do nosso storage, sem otimizador */}
                {i.capa ? <img src={i.capa} alt="" loading="lazy" onError={(e) => { e.currentTarget.style.display = "none"; }} style={{ width: "100%", height: "100%", objectFit: "cover" }} /> : "sem mídia"}
              </div>
              <div style={{ flex: 1, minWidth: 0 }}>
                <div style={{ display: "flex", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
                  <strong style={{ fontSize: ".95rem", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap", maxWidth: "100%" }}>{i.keyword || "(sem tema)"}</strong>
                  <span style={{ fontSize: ".68rem", fontWeight: 700, padding: "2px 8px", borderRadius: 999, background: c.bg, color: c.fg, whiteSpace: "nowrap" }}>{i.rotulo}</span>
                  {String(i.id) === corrente && <span style={{ fontSize: ".68rem", color: "var(--muted)" }}>aberta agora</span>}
                </div>
                <div style={{ display: "flex", gap: 12, flexWrap: "wrap", marginTop: 5, alignItems: "center" }}>
                  <Tem ok={i.tem.pesquisa} rotulo="pesquisa" />
                  <Tem ok={i.tem.texto} rotulo={i.redes_com_texto.length ? `texto (${i.redes_com_texto.join(", ")})` : "texto"} />
                  <Tem ok={i.tem.midia} rotulo="mídia" />
                  {i.tem.estudio && !i.tem.midia && <span style={{ fontSize: ".74rem", color: "#e8c766" }}>em andamento no estúdio</span>}
                  <span style={{ fontSize: ".72rem", color: "var(--muted)" }}>
                    {i.etapa === "agendado" && i.scheduled_at ? `vai ao ar em ${quando(i.scheduled_at)}` : `mexida em ${quando(i.updated_at)}`}
                  </span>
                </div>
                {falhas.length > 0 && (
                  <div style={{ fontSize: ".74rem", color: "#ff9b8a", marginTop: 4 }}>
                    {falhas.map((f) => `${f.platform}: ${f.detail || "falhou"}`).join(" · ")}
                  </div>
                )}
              </div>
              {verArquivadas ? (
                <button className="btn edit sm" title="Trazer de volta para a esteira" onClick={() => arquivar("restaurar", [i.id])} disabled={busy}
                 >
                  <ArchiveRestore size={14} /> Trazer de volta
                </button>
              ) : i.etapa !== "agendado" && i.etapa !== "publicando" && (
                <button className="btn sm icone" title="Tirar da esteira (a mídia continua na Galeria)" aria-label="Tirar da esteira" onClick={() => arquivar("limpar", [i.id])} disabled={busy}
                  style={{ background: "transparent", border: "1px solid var(--line)", color: "var(--muted)" }}>
                  <X size={14} />
                </button>
              )}
              <button className={i.etapa === "publicado" ? "btn edit sm" : "btn ok sm"} onClick={() => abrir(i)}
                style={{ maxWidth: 230, textAlign: "left" }}>
                {i.proximo.acao} <ArrowRight size={14} />
              </button>
            </div>
          );
        })}
      </div>

      {vazias > 0 && (
        <p className="txt" style={{ color: "var(--muted)", fontSize: ".8rem", marginTop: 12 }}>
          {mostrarVazias
            ? `Incluindo ${vazias} rascunho${vazias > 1 ? "s" : ""} só com o tema. `
            : `${vazias} rascunho${vazias > 1 ? "s" : ""} só com o tema (sem pesquisa, texto nem mídia) ${vazias > 1 ? "estão ocultos" : "está oculto"}. `}
          <button type="button" onClick={() => carregar(!mostrarVazias, verArquivadas)} disabled={busy}
            className="linkbtn">
            {mostrarVazias ? "Ocultar" : "Mostrar"}
          </button>
        </p>
      )}
      {!verArquivadas && arquivadas > 0 && (
        <p className="txt" style={{ color: "var(--muted)", fontSize: ".8rem", marginTop: 12 }}>
          {arquivadas} peça{arquivadas > 1 ? "s" : ""} arquivada{arquivadas > 1 ? "s" : ""}.{" "}
          <button type="button" onClick={() => carregar(mostrarVazias, true)} disabled={busy}
            className="linkbtn">
            Ver arquivadas
          </button>
        </p>
      )}
      {truncado && (
        <p className="txt" style={{ color: "var(--muted)", fontSize: ".8rem", marginTop: 12 }}>
          Mostrando as {itens.length} peças mexidas mais recentemente, de {total} no total.
        </p>
      )}
    </div>
  );
}
