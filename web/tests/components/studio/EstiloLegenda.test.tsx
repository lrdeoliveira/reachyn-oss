import { act, fireEvent, render, renderHook, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";
import { EstiloLegenda, LEGENDA_DEFAULT, legendaPayload, useEstiloLegenda } from "@/components/EstiloLegenda";

// Painel ÚNICO de legenda: o Estúdio (card de Vídeo), o Vídeo e o Montador usam a mesma peça.

describe("EstiloLegenda (painel de legenda)", () => {
  it("posição: o botão ligado é o do estado e clicar em outro avisa só a posição", async () => {
    const onChange = vi.fn();
    render(<EstiloLegenda estilo={LEGENDA_DEFAULT} onChange={onChange} aspect="9:16" />);
    expect(screen.getByRole("button", { name: /Embaixo/ })).toHaveClass("seg-item", "on");
    expect(screen.getByRole("button", { name: /Em cima/ })).not.toHaveClass("on");
    await userEvent.click(screen.getByRole("button", { name: /Em cima/ }));
    expect(onChange).toHaveBeenCalledWith({ pos: "top" });
  });

  it("fonte e tamanho viram patch com o tipo certo (número no tamanho)", async () => {
    const onChange = vi.fn();
    render(<EstiloLegenda estilo={LEGENDA_DEFAULT} onChange={onChange} aspect="9:16" />);
    await userEvent.selectOptions(screen.getByRole("combobox"), "mono");
    expect(onChange).toHaveBeenCalledWith({ font: "mono" });
    const [tamanho] = screen.getAllByRole("slider");
    fireEvent.change(tamanho, { target: { value: "21" } });
    expect(onChange).toHaveBeenCalledWith({ size: 21 });
  });

  it("os campos da caixa só aparecem com o fundo ligado", async () => {
    const onChange = vi.fn();
    const { rerender } = render(<EstiloLegenda estilo={LEGENDA_DEFAULT} onChange={onChange} aspect="9:16" />);
    expect(screen.queryByText("Cor fundo")).toBeNull();
    await userEvent.click(screen.getByRole("checkbox"));
    expect(onChange).toHaveBeenCalledWith({ bg: true });
    rerender(<EstiloLegenda estilo={{ ...LEGENDA_DEFAULT, bg: true }} onChange={onChange} aspect="9:16" />);
    expect(screen.getByText("Cor fundo")).toBeInTheDocument();
    expect(screen.getByText("60%")).toBeInTheDocument();
  });

  it("os controles extras da tela (children) entram entre a posição e a grade de fonte", () => {
    render(
      <EstiloLegenda estilo={LEGENDA_DEFAULT} onChange={() => {}} aspect="9:16">
        <span data-testid="extra">Animação</span>
      </EstiloLegenda>,
    );
    const extra = screen.getByTestId("extra");
    const posicao = screen.getByRole("button", { name: /Embaixo/ });
    const fonte = screen.getByText("Fonte");
    expect(posicao.compareDocumentPosition(extra) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(extra.compareDocumentPosition(fonte) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it("desligado: todos os controles ficam travados", () => {
    render(<EstiloLegenda estilo={LEGENDA_DEFAULT} onChange={() => {}} aspect="9:16" disabled />);
    for (const b of screen.getAllByRole("button")) expect(b).toBeDisabled();
    expect(screen.getByRole("combobox")).toBeDisabled();
    expect(screen.getByRole("checkbox")).toBeDisabled();
  });

  it("legendaPayload usa os nomes de campo que o engine lê, na ordem de sempre", () => {
    const p = legendaPayload({ ...LEGENDA_DEFAULT, pos: "top", bg: true });
    expect(Object.keys(p)).toEqual([
      "subtitlePos", "subtitleSize", "subtitleColor", "subtitleBorder", "subtitleBorderColor",
      "subtitleFont", "subtitleOpacity", "subtitleBg", "subtitleBgColor", "subtitleBgOpacity",
    ]);
    expect(p).toMatchObject({ subtitlePos: "top", subtitleSize: 20, subtitleBg: true, subtitleBgOpacity: 60 });
  });

  it("useEstiloLegenda lembra o estilo no navegador e completa campo que faltar com o padrão", () => {
    localStorage.setItem("foxassets.legenda.estilo", JSON.stringify({ pos: "middle" }));
    const { result } = renderHook(() => useEstiloLegenda());
    expect(result.current[0]).toEqual({ ...LEGENDA_DEFAULT, pos: "middle" });
    act(() => result.current[1]({ size: 30 }));
    expect(JSON.parse(localStorage.getItem("foxassets.legenda.estilo") || "{}")).toMatchObject({ pos: "middle", size: 30 });
  });
});
