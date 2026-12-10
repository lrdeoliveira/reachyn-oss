import { describe, expect, it, vi } from "vitest";
import { fireEvent, render } from "@testing-library/react";
import { useFecharComEsc } from "@/components/ui/Modal";

function Janela({ onClose, aberto }: { onClose: () => void; aberto?: boolean }) {
  useFecharComEsc(onClose, aberto);
  return <div>janela</div>;
}

describe("useFecharComEsc", () => {
  it("Esc fecha a janela aberta", () => {
    const fechar = vi.fn();
    render(<Janela onClose={fechar} />);
    fireEvent.keyDown(window, { key: "Escape" });
    expect(fechar).toHaveBeenCalledTimes(1);
  });

  it("outras teclas não fecham", () => {
    const fechar = vi.fn();
    render(<Janela onClose={fechar} />);
    fireEvent.keyDown(window, { key: "Enter" });
    expect(fechar).not.toHaveBeenCalled();
  });

  it("janela fechada não escuta, e para de escutar ao sair da tela", () => {
    const fechar = vi.fn();
    const { rerender, unmount } = render(<Janela onClose={fechar} aberto={false} />);
    fireEvent.keyDown(window, { key: "Escape" });
    expect(fechar).not.toHaveBeenCalled();
    rerender(<Janela onClose={fechar} aberto />);
    unmount();
    fireEvent.keyDown(window, { key: "Escape" });
    expect(fechar).not.toHaveBeenCalled();
  });

  it("usa sempre o onClose mais recente", () => {
    const velho = vi.fn(), novo = vi.fn();
    const { rerender } = render(<Janela onClose={velho} />);
    rerender(<Janela onClose={novo} />);
    fireEvent.keyDown(window, { key: "Escape" });
    expect(velho).not.toHaveBeenCalled();
    expect(novo).toHaveBeenCalledTimes(1);
  });
});
