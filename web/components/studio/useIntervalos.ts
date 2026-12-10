import { useCallback, useEffect, useRef } from "react";
import { useJobsOpcional } from "@/lib/jobs";

export type OpcoesIntervalo = {
  /** Id da tarefa na Central de tarefas: quando cancelada lá, o intervalo para e chama `onCancel`. */
  jobId?: string;
  onCancel?: () => void;
};

export type IntervaloFn = (fn: () => void, ms: number, opts?: OpcoesIntervalo) => number;

/**
 * Acompanhamentos por intervalo de uma tela: todos param ao sair dela e também quando a tarefa
 * correspondente é cancelada pela Central de tarefas. Antes cada um guardava o id numa variável
 * local e seguia consultando o servidor (e mantendo o botão travado) depois do cancelamento.
 */
export function useIntervalos(): IntervaloFn {
  const intervalos = useRef<Map<number, OpcoesIntervalo>>(new Map());
  const jobs = useJobsOpcional();

  const intervalo = useCallback<IntervaloFn>((fn, ms, opts = {}) => {
    const id = window.setInterval(fn, ms);
    intervalos.current.set(id, opts);
    return id;
  }, []);

  useEffect(() => {
    if (!jobs) return;
    return jobs.onCancel((cancelados) => {
      for (const [id, opts] of intervalos.current.entries()) {
        if (opts.jobId && cancelados.has(opts.jobId)) {
          window.clearInterval(id);
          intervalos.current.delete(id);
          opts.onCancel?.();
        }
      }
    });
  }, [jobs]);

  useEffect(() => {
    const ids = intervalos.current;
    return () => {
      ids.forEach((_, id) => window.clearInterval(id));
      ids.clear();
    };
  }, []);

  return intervalo;
}
