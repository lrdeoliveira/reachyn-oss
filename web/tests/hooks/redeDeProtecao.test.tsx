import { act, render, screen } from "@testing-library/react";
import { useState } from "react";
import { describe, expect, it } from "vitest";
import { mensagemDeFalha, useRedeDeProtecao } from "@/lib/hooks/useRedeDeProtecao";

describe("rede de proteção das telas de criação", () => {
  it("traduz o erro técnico: resposta fora do padrão, rede caída e erro com texto próprio", () => {
    expect(mensagemDeFalha(new SyntaxError("Unexpected token '<', \"<!DOCTYPE\" is not valid JSON"))).toMatch(/fora do padrão/);
    expect(mensagemDeFalha(new TypeError("Failed to fetch"))).toMatch(/Sem conexão/);
    expect(mensagemDeFalha(new Error("Saldo insuficiente"))).toBe("Saldo insuficiente");
    expect(mensagemDeFalha(undefined)).toMatch(/Algo deu errado/);
  });

  it("falha não tratada de uma ação solta a trava da tela e mostra o motivo", () => {
    function Tela() {
      const [busy, setBusy] = useState<string | null>("video");
      const [msg, setMsg] = useState("");
      useRedeDeProtecao((m) => { setBusy(null); setMsg(m); });
      return <><button disabled={busy !== null}>Gerar vídeo</button><p>{msg}</p></>;
    }
    const { unmount } = render(<Tela />);
    expect(screen.getByRole("button")).toBeDisabled();
    const ev = Object.assign(new Event("unhandledrejection", { cancelable: true }), { reason: new TypeError("Failed to fetch") });
    act(() => { window.dispatchEvent(ev); });
    expect(screen.getByRole("button")).toBeEnabled();
    expect(screen.getByText(/Sem conexão com o servidor/)).toBeInTheDocument();
    expect(ev.defaultPrevented).toBe(true);
    unmount();
    expect(() => window.dispatchEvent(new Event("unhandledrejection"))).not.toThrow();
  });
});
