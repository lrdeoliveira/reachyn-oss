"use client";

// 🧰 CENTRAL DE TAREFAS (JobCenter) — S1 do PLANO-UX-INTERFACE.
// O problema nº1 de UX do Reachyn: gerações levam MINUTOS e o acompanhamento morria com a página
// (polling local que "desiste" e usuário sem saber se o job terminou). Aqui o acompanhamento vira
// GLOBAL: qualquer tela registra um job (registerJob) e o JobCenter — que vive no layout — segue
// poll-ando mesmo se o usuário navegar; persiste em localStorage (sobrevive a F5); dispara toast
// "✅ pronto" com link quando conclui; o sino no topo lista rodando/prontos.
//
// Tipos de job e como cada um sabe que terminou:
//  - draft-media:  GET /api/studio/draft?id →  media.length > baseline (mídia nova chegou)
//  - character:    GET /api/characters/{id} →  status saiu de base|sheet|edit
//  - animation:    GET /api/animation/{id}  →  status done|error
//  - film:         GET /api/studio/draft?id →  o CAMPO do filme mudou de valor (keyframe/trecho/
//                  filme-rápido) ou nova mídia (montagem). Por-item (index) → suporta gerar N
//                  keyframes/trechos EM PARALELO sem um concluir no lugar do outro.
// Polling: 8s nos primeiros 10 min, depois 30s; nunca "desiste" sozinho — job só sai da lista
// quando conclui ou quando o usuário limpa.

import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from "react";
import { getActiveTenant, sfetch } from "@/lib/api";
import { useNoNavegador } from "@/lib/navegador";
import { useToast } from "@/components/ui/Toast";
import { confirmar } from "@/components/ui/Dialogo";

export type JobType = "draft-media" | "character" | "animation" | "film";
export type JobStatus = "running" | "done" | "failed" | "canceled";
/** Sub-tipo do job de Filme — decide qual campo do draft.film sinaliza a conclusão.
 *  plan/board/block entraram com a aba Movies (mesmo draft.film; sinais: status/board_url/blocks). */
export type FilmKind = "keyframe" | "clip" | "quick" | "assemble" | "plan" | "board" | "block";

/**
 * Teto de idade por tipo — BACKSTOP contra job zumbi no localStorage (backend caiu sem deixar
 * rastro → o card pollaria pra sempre). NÃO é estimativa de duração: o sinal real de conclusão
 * é o status que vem do backend (done/error), checado a cada tick.
 *
 * Por tipo porque as escalas diferem em ordem de grandeza: `animation` é o projeto AUTOMÁTICO
 * inteiro (elementos → keyframes → cenas → montagem), não uma geração só. Medido em prod
 * (2026-07-15): 1h55 de ponta a ponta com 6 cenas; cada cena leva 8–14min e só há 2 workers,
 * então um projeto de 20 cenas passa de 3h com folga. O teto único de 3h que existia aqui
 * marcava "falhou" um projeto SAUDÁVEL — a mentira inversa da que motivou este arquivo.
 */
const MAX_AGE_MS: Record<JobType, number> = {
  animation: 8 * 3600_000,
  "draft-media": 3 * 3600_000,
  character: 3 * 3600_000,
  // Filme: trecho/filme-rápido levam ~10min e o job retenta até 3× com backoff (~45min no pior
  // caso). 2h de folga antes do backstop marcar zumbi.
  film: 2 * 3600_000,
};

export type Job = {
  id: string;
  type: JobType;
  label: string;          // ex.: "🎬 Vídeo — Lançamento de junho"
  href: string;           // pra onde o "Ver" leva
  status: JobStatus;
  createdAt: number;
  doneAt?: number;
  error?: string;
  tenantId?: string;      // marca dona do job — poll/sino só na marca ativa (o backend escopa por X-Tenant-Id)
  // por tipo:
  draftId?: number;
  baseline?: number;      // draft-media / film(assemble): nº de mídias no momento do disparo
  charId?: number;
  projectId?: number;
  // film:
  filmKind?: FilmKind;    // qual campo sinaliza conclusão
  index?: number;         // keyframe/clip: índice do item (permite N em paralelo)
  filmBaseline?: string;  // valor ANTERIOR da URL do campo — conclui quando muda (re-gerar sobrescreve)
};

type RegisterInput = Omit<Job, "id" | "status" | "createdAt" | "doneAt" | "tenantId">;

type JobsApi = {
  jobs: Job[];
  running: number;
  registerJob: (j: RegisterInput) => string;
  clearFinished: () => void;
  dismiss: (id: string) => void;
  /** Cancela as tarefas em andamento (todas, ou só as dos ids dados). Devolve quantas parou. */
  cancelar: (ids?: string[]) => Promise<number>;
  /** Escuta cancelamentos da Central para parar intervalos locais da tela de origem. */
  onCancel: (cb: (ids: Set<string>) => void) => () => void;
};

const JobsCtx = createContext<JobsApi | null>(null);
const LS_KEY = "reachyn.jobs";
const MAX_AGE_DONE = 24 * 3600_000; // concluídos somem sozinhos depois de 24h

export function useJobs(): JobsApi {
  const ctx = useContext(JobsCtx);
  if (!ctx) throw new Error("useJobs fora do <JobCenterProvider>");
  return ctx;
}

export function useJobsOpcional(): JobsApi | null {
  return useContext(JobsCtx);
}

function load(): Job[] {
  if (typeof window === "undefined") return [];
  try {
    const raw = window.localStorage.getItem(LS_KEY);
    const arr = raw ? (JSON.parse(raw) as Job[]) : [];
    const now = Date.now();
    return arr.filter((j) => j && j.id && (j.status === "running" || now - (j.doneAt ?? j.createdAt) < MAX_AGE_DONE));
  } catch { return []; }
}

export function JobCenterProvider({ children }: { children: React.ReactNode }) {
  // Hidratação sem setState em efeito: no servidor e na hidratação a lista é vazia (evita mismatch
  // de SSR); no navegador vale o salvo, até a primeira mudança desta aba (`mudados`). Cada mudança
  // parte do salvo se ainda não houve nenhuma — o updater lê o storage, não um valor capturado.
  const noNavegador = useNoNavegador();
  const salvos = useMemo(() => (noNavegador ? load() : []), [noNavegador]);
  const [mudados, setMudados] = useState<Job[] | null>(null);
  const jobs = mudados ?? salvos;
  const setJobs = useCallback((f: (all: Job[]) => Job[]) => setMudados((cur) => f(cur ?? load())), []);
  const toast = useToast();
  const jobsRef = useRef<Job[]>(jobs);
  useEffect(() => { jobsRef.current = jobs; }, [jobs]);
  const cancelListeners = useRef<Set<(ids: Set<string>) => void>>(new Set());

  // persiste toda mudança (só as desta aba: antes da 1ª, o storage já é a verdade)
  useEffect(() => {
    if (mudados !== null) window.localStorage.setItem(LS_KEY, JSON.stringify(mudados));
  }, [mudados]);

  const registerJob = useCallback((j: RegisterInput): string => {
    const id = `${j.type}-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;
    const job: Job = { ...j, id, status: "running", createdAt: Date.now(), tenantId: getActiveTenant() || undefined };
    setJobs((all) => [...all, job].slice(-30));
    // S2: pede permissão de notificação do BROWSER só depois do 1º job longo disparado
    // (momento em que o aviso tem valor óbvio) — nunca no load da página.
    if (typeof Notification !== "undefined" && Notification.permission === "default") {
      try { void Notification.requestPermission(); } catch { /* browsers antigos */ }
    }
    return id;
  }, [setJobs]);

  const finish = useCallback((id: string, status: JobStatus, label: string, href?: string, errorMessage?: string) => {
    setJobs((all) => all.map((x) => (x.id === id ? { ...x, status, doneAt: Date.now(), ...(errorMessage ? { error: errorMessage } : {}) } : x)));
    if (status === "done") toast.ok(`${label} — pronto!`, href ? { label: "Ver", href } : undefined);
    else toast.err(errorMessage ? `${label} — ${errorMessage}` : `${label} — falhou. Abra a tela pra ver o detalhe.`, href ? { label: "Abrir", href } : undefined);
    // S2: aba em segundo plano → notificação do sistema (se o usuário permitiu).
    if (typeof document !== "undefined" && document.hidden
      && typeof Notification !== "undefined" && Notification.permission === "granted") {
      try {
        const n = new Notification(status === "done" ? "Reachyn — geração pronta 🎉" : "Reachyn — geração falhou", { body: errorMessage ? `${label} — ${errorMessage}` : label });
        n.onclick = () => { window.focus(); if (href) window.location.href = href; };
      } catch { /* sem suporte */ }
    }
  }, [toast, setJobs]);

  // ⏱ UM loop global de verificação (não um por tela): checa cada job rodando no seu ritmo.
  // inFlight evita ticks sobrepostos (requests lentas > intervalo → finish/toast duplicado).
  const inFlight = useRef(false);
  useEffect(() => {
    const iv = window.setInterval(async () => {
      if (inFlight.current) return;
      inFlight.current = true;
      try {
      const now = Date.now();
      const at = getActiveTenant();
      const running = jobsRef.current.filter((j) => j.status === "running"
        // job de OUTRA marca fica dormente (o backend escopa por X-Tenant-Id — pollar daria 404
        // eterno); volta a ser checado quando o usuário voltar pra marca dona.
        && (!j.tenantId || !at || j.tenantId === at));
      for (const j of running) {
        const age = now - j.createdAt;
        // ⛔ backstop: sem NENHUM sinal do backend dentro do teto do tipo, desiste (ver MAX_AGE_MS).
        if (age > (MAX_AGE_MS[j.type] ?? 3 * 3600_000)) { finish(j.id, "failed", j.label, j.href); continue; }
        const cadence = age > 10 * 60_000 ? 30_000 : 8_000;
        // desalinha as checagens pela idade (cada tick só checa quem "venceu" a cadência)
        if ((now - j.createdAt) % cadence > 8_000) continue;
        try {
          if (j.type === "draft-media" && j.draftId != null) {
            const d = await sfetch(`/api/studio/draft?id=${j.draftId}`).then((r) => r.json()).catch(() => null);
            const n = d?.draft?.media?.length ?? -1;
            const lastErr = d?.draft?.last_media_error;
            if (n >= 0 && n > (j.baseline ?? 0)) {
              finish(j.id, "done", j.label, j.href);
            } else if (lastErr && typeof lastErr.at === "number" && lastErr.at >= j.createdAt) {
              finish(j.id, "failed", j.label, j.href, lastErr.message || "A geração falhou.");
            }
          } else if (j.type === "character" && j.charId != null) {
            // ⚠️ GET /api/characters/{id} devolve o personagem DIRETO (sem envelope {ok, character}).
            // Exigir d.id evita "concluir" em cima de um corpo de erro ({message}) — ex.: personagem
            // de outra marca (X-Tenant-Id ativo diferente) responde 404 e o job só fica aguardando.
            const d = await sfetch(`/api/characters/${j.charId}`).then((r) => r.json()).catch(() => null);
            const st = String(d?.status ?? "");
            if (d?.id != null && !["base", "sheet", "edit"].includes(st)) finish(j.id, "done", j.label, j.href);
          } else if (j.type === "animation" && j.projectId != null) {
            const d = await sfetch(`/api/animation/${j.projectId}`).then((r) => r.json()).catch(() => null);
            const st = String(d?.project?.status ?? d?.status ?? "");
            if (st === "done") finish(j.id, "done", j.label, j.href);
            else if (st === "error") finish(j.id, "failed", j.label, j.href);
          } else if (j.type === "film" && j.draftId != null) {
            const d = await sfetch(`/api/studio/draft?id=${j.draftId}`).then((r) => r.json()).catch(() => null);
            const film = d?.draft?.film ?? null;
            if (film) {
              let done = false;
              let failed = false;
              if (j.filmKind === "keyframe") {
                const v = String((film.keyframes ?? [])[j.index ?? -1] ?? "");
                done = v !== "" && v !== (j.filmBaseline ?? "");
              } else if (j.filmKind === "clip") {
                const v = String((film.beats ?? [])[j.index ?? -1]?.clip_url ?? "");
                done = v !== "" && v !== (j.filmBaseline ?? "");
              } else if (j.filmKind === "quick") {
                const v = String(film.quick_clip_url ?? "");
                done = v !== "" && v !== (j.filmBaseline ?? "");
              } else if (j.filmKind === "assemble") {
                const n = d?.draft?.media?.length ?? -1;
                done = n >= 0 && n > (j.baseline ?? 0);
              } else if (j.filmKind === "plan") {
                // Plano de filmagem: o job do backend grava status ready/error no draft.film.
                const st = String(film.status ?? "");
                done = st === "ready";
                failed = st === "error";
              } else if (j.filmKind === "board") {
                const v = String(film.board_url ?? "");
                done = v !== "" && v !== (j.filmBaseline ?? "");
              } else if (j.filmKind === "block") {
                const v = String((film.blocks ?? [])[j.index ?? -1]?.url ?? "");
                done = v !== "" && v !== (j.filmBaseline ?? "");
              }
              if (failed) finish(j.id, "failed", j.label, j.href);
              else if (done) finish(j.id, "done", j.label, j.href);
            }
          }
        } catch { /* tenta no próximo tick */ }
      }
      } finally { inFlight.current = false; }
    }, 8_000);
    return () => window.clearInterval(iv);
  }, [finish]);

  const clearFinished = useCallback(() => setJobs((all) => all.filter((j) => j.status === "running")), [setJobs]);
  const dismiss = useCallback((id: string) => setJobs((all) => all.filter((j) => j.id !== id)), [setJobs]);

  const onCancel = useCallback((cb: (ids: Set<string>) => void) => {
    cancelListeners.current.add(cb);
    return () => { cancelListeners.current.delete(cb); };
  }, []);

  // ⛔ Cancelar: marca no servidor (o que está na fila nem começa; o que está gerando é descartado
  // e a cota volta) e tira a tarefa do acompanhamento. Personagem e projeto de animação ainda não
  // têm cancelamento no servidor: nesses, só o acompanhamento para.
  const cancelar = useCallback(async (ids?: string[]): Promise<number> => {
    const alvo = jobsRef.current.filter((j) => j.status === "running" && (!ids || ids.includes(j.id)));
    if (alvo.length === 0) return 0;
    const drafts = [...new Set(alvo.map((j) => j.draftId).filter((d): d is number => d != null))];
    if (drafts.length > 0) {
      const r = await sfetch("/api/generation/cancel", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ draftIds: drafts }) }).catch(() => null);
      if (!r?.ok) { toast.err("Não foi possível cancelar agora. Tente de novo."); return 0; }
    }
    const parados = new Set(alvo.map((j) => j.id));
    setJobs((all) => all.map((x) => (parados.has(x.id) ? { ...x, status: "canceled" as const, doneAt: Date.now() } : x)));
    cancelListeners.current.forEach((cb) => cb(parados));
    toast.ok(alvo.length === 1 ? "Tarefa cancelada." : `${alvo.length} tarefas canceladas.`);
    return alvo.length;
  }, [toast, setJobs]);

  const api = useMemo<JobsApi>(() => ({
    jobs,
    running: jobs.filter((j) => j.status === "running").length,
    registerJob,
    clearFinished,
    dismiss,
    cancelar,
    onCancel,
  }), [jobs, registerJob, clearFinished, dismiss, cancelar, onCancel]);

  return <JobsCtx.Provider value={api}>{children}</JobsCtx.Provider>;
}

/** Tempo decorrido humano ("há 3 min"). */
function ago(ts: number): string {
  const s = Math.max(1, Math.round((Date.now() - ts) / 1000));
  if (s < 60) return `há ${s}s`;
  const m = Math.round(s / 60);
  if (m < 60) return `há ${m} min`;
  return `há ${Math.round(m / 60)}h`;
}

/** 🔔 Sino da Central de Tarefas — vive na sidebar; badge com nº de jobs rodando. */
/** Peça do piloto automático na Central: quem gera é o servidor, o navegador só mostra. */
type PecaDoPiloto = { id: number; tema: string | null; estado: string; andamento: string };

/** Estados que a Central conta como "piloto trabalhando". A lista de espera vem do servidor
 *  (Estados::ESPERAM): antes ficava duplicada aqui e faltava "aguardando quadros" (revisão 2026-12-13). */
const PILOTO_TRABALHANDO = ["tema", "fontes", "roteiro", "producao", "vitrine", "estoque"];

type RespostaDaCentral = { ok?: boolean; rodadas?: PecaDoPiloto[] };

/** Peças do piloto que a Central mostra (trabalhando ou esperando você), pela rota resumida
 *  /api/piloto/central a cada 30 s. Aba escondida não consulta; ao voltar, lê na hora.
 *  Conta sem piloto (401/403) para de perguntar. */
function usePecasDoPiloto(): PecaDoPiloto[] {
  const [pecas, setPecas] = useState<PecaDoPiloto[]>([]);
  useEffect(() => {
    let vivo = true;
    let parado = false;
    let timer: ReturnType<typeof setInterval> | null = null;
    const ler = async () => {
      if (parado || (typeof document !== "undefined" && document.hidden)) return;
      const r = await sfetch("/api/piloto/central").catch(() => null);
      if (!vivo || !r) return;
      if (r.status === 403 || r.status === 401) { parado = true; if (timer) clearInterval(timer); return; }
      if (!r.ok) return;
      const d = (await r.json().catch(() => null)) as RespostaDaCentral | null;
      if (!vivo || !d?.ok) return;
      setPecas(d.rodadas ?? []);
    };
    const aoVoltar = () => { if (!document.hidden) void ler(); };
    void ler();
    timer = setInterval(() => void ler(), 30000);
    document.addEventListener("visibilitychange", aoVoltar);
    return () => { vivo = false; if (timer) clearInterval(timer); document.removeEventListener("visibilitychange", aoVoltar); };
  }, []);
  return pecas;
}

export function JobsBell() {
  const pecasDoPiloto = usePecasDoPiloto();
  const pilotoTrabalhando = pecasDoPiloto.filter((x) => PILOTO_TRABALHANDO.includes(x.estado)).length;
  const { jobs, running, clearFinished, dismiss, cancelar } = useJobs();
  const [open, setOpen] = useState(false);
  const [parando, setParando] = useState(false);
  const semServidor = (j: Job) => j.draftId == null;
  async function parar(ids?: string[]) {
    const quais = jobs.filter((j) => j.status === "running" && (!ids || ids.includes(j.id)));
    if (quais.length === 0 || parando) return;
    const aviso = quais.some(semServidor) ? "\n\nPersonagem e projeto de animação continuam no servidor: nesses, só o acompanhamento para." : "";
    const ok = await confirmar(
      quais.length === 1 ? `Cancelar "${quais[0].label}"?\n\nO que já estiver gerando é descartado e a cota volta.${aviso}` : `Cancelar as ${quais.length} tarefas em andamento?\n\nO que já estiver gerando é descartado e a cota volta.${aviso}`,
      { perigo: true, confirmar: "Cancelar tarefa" + (quais.length > 1 ? "s" : ""), cancelar: "Voltar" },
    );
    if (!ok) return;
    setParando(true);
    try { await cancelar(quais.map((j) => j.id)); } finally { setParando(false); }
  }
  if (jobs.length === 0 && pecasDoPiloto.length === 0) return null;
  const emAndamento = running + pilotoTrabalhando;

  return (
    <div className="jobs-bell">
      <button className="jobs-btn" onClick={() => setOpen((o) => !o)} aria-label="Central de tarefas">
        <span aria-hidden>⚙️</span> Tarefas
        {emAndamento > 0 && <span className="jobs-badge">{emAndamento}</span>}
        {emAndamento === 0 && jobs.some((j) => j.status === "done") && <span className="jobs-badge ok">✓</span>}
      </button>
      {open && (
        <div className="jobs-panel">
          <div className="jobs-head">
            <strong>Central de tarefas</strong>
            <button className="jobs-clear" onClick={clearFinished}>limpar concluídas</button>
          </div>
          {running > 0 && (
            <button type="button" className="btn perigo xs" style={{ width: "100%", marginBottom: 6 }} disabled={parando} onClick={() => void parar()}
              title="Para tudo o que está gerando agora">
              {parando ? "Cancelando…" : running === 1 ? "Cancelar a tarefa em andamento" : `Cancelar as ${running} tarefas em andamento`}
            </button>
          )}
          {pecasDoPiloto.map((x) => {
            const espera = !PILOTO_TRABALHANDO.includes(x.estado); // o servidor só manda trabalhando ou esperando você
            return (
              <div key={`piloto-${x.id}`} className={`jobs-item ${espera ? "done" : "running"}`}>
                <span className="jobs-dot" aria-hidden />
                <div style={{ minWidth: 0, flex: 1 }}>
                  <div className="jobs-label">Piloto: {x.tema || "escolhendo o tema"}</div>
                  <div className="jobs-meta">{x.andamento}</div>
                </div>
                <a className="jobs-go" href={espera ? "/piloto?aba=aprovar" : "/piloto"}>{espera ? "Decidir" : "Ver"}</a>
              </div>
            );
          })}
          {jobs.slice().reverse().map((j) => (
            <div key={j.id} className={`jobs-item ${j.status}`}>
              <span className="jobs-dot" aria-hidden />
              <div style={{ minWidth: 0, flex: 1 }}>
                <div className="jobs-label">{j.label}</div>
                <div className="jobs-meta">
                  {j.status === "running" ? `gerando… ${ago(j.createdAt)}` : j.status === "done" ? "pronto" : j.status === "canceled" ? "cancelada" : (j.error || "falhou")}
                </div>
              </div>
              {j.status === "running"
                ? <button type="button" className="linkbtn" style={{ flex: "none", fontSize: ".78rem", fontWeight: 700 }} disabled={parando} onClick={() => void parar([j.id])} title="Cancelar esta tarefa">Cancelar</button>
                : <a className="jobs-go" href={j.href}>Ver</a>}
              <button className="jobs-x" aria-label="Remover da lista" onClick={() => dismiss(j.id)}>×</button>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
