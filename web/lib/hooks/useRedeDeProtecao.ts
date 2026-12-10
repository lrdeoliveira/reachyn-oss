"use client";

// Rede de proteção das telas de criação. Várias ações fazem `setBusy(x)` → fetch → `setBusy(null)`
// sem try/finally: com 502, rede caída ou sessão expirada o `await` estourava, a trava nunca era
// solta e TODOS os botões ficavam desligados até o F5. Aqui a falha não tratada de uma ação
// chega à tela: solta a trava e mostra o motivo em português, em vez de "Unexpected token <".
import { useEffect, useRef } from "react";

/** Traduz o erro técnico no que a pessoa precisa saber. */
export function mensagemDeFalha(e: unknown): string {
  const m = e instanceof Error ? e.message : String(e ?? "");
  if (e instanceof SyntaxError || /Unexpected token|JSON/i.test(m)) {
    return "O servidor respondeu fora do padrão (instabilidade ou sessão expirada). Tente de novo; se repetir, recarregue a página.";
  }
  if (e instanceof TypeError || /Failed to fetch|NetworkError|Load failed/i.test(m)) {
    return "Sem conexão com o servidor. Confira a internet e tente de novo.";
  }
  return m || "Algo deu errado. Tente de novo.";
}

export function useRedeDeProtecao(aoFalhar: (mensagem: string) => void): void {
  const ref = useRef(aoFalhar);
  ref.current = aoFalhar;
  useEffect(() => {
    const ouvir = (ev: PromiseRejectionEvent) => {
      ev.preventDefault();
      ref.current(mensagemDeFalha(ev.reason));
    };
    window.addEventListener("unhandledrejection", ouvir);
    return () => window.removeEventListener("unhandledrejection", ouvir);
  }, []);
}
