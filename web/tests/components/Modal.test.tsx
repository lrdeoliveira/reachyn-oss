import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { useState } from "react";
import { expect, it, vi } from "vitest";
import { Modal } from "@/components/ui/Modal";

it("o modal não rouba o foco de quem digita quando a tela de trás atualiza, e Esc fecha", async () => {
  const fechar = vi.fn();
  function Tela() {
    const [n, setN] = useState(0);
    return (
      <>
        <button onClick={() => setN(n + 1)}>atualizar {n}</button>
        {/* onClose novo a cada render, como as telas passam */}
        <Modal onClose={() => fechar()} label="Editar peça">
          <button>primeiro</button>
          <input aria-label="tema" />
        </Modal>
      </>
    );
  }
  render(<Tela />);
  const campo = screen.getByLabelText("tema");
  await userEvent.click(campo);
  await userEvent.type(campo, "ab");
  // a tela de trás re-renderiza (ex.: recarga a cada 15 s)
  screen.getByText(/atualizar/).click();
  await new Promise((r) => setTimeout(r, 20));
  expect(campo).toHaveFocus();
  await userEvent.type(campo, "c");
  expect(campo).toHaveValue("abc");
  await userEvent.keyboard("{Escape}");
  expect(fechar).toHaveBeenCalledTimes(1);
});
