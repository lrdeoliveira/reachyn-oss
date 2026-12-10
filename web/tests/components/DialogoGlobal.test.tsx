import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";
import { DialogoGlobal, confirmar, partirPergunta, pedirTexto } from "@/components/ui/Dialogo";

describe("diálogo global (no lugar do confirm/prompt do navegador)", () => {
  it("separa a pergunta da explicação", () => {
    expect(partirPergunta("Excluir esta cena?")).toEqual({ titulo: "Excluir esta cena?" });
    expect(partirPergunta("Remover do Reachyn?\n\nOs posts continuam no ar.")).toEqual({ titulo: "Remover do Reachyn?", mensagem: "Os posts continuam no ar." });
    const longa = partirPergunta("Limpar esta criação e começar do zero? O storyboard e os clipes desta tela serão descartados, sem volta.");
    expect(longa.titulo).toBe("Limpar esta criação e começar do zero?");
    expect(longa.mensagem).toMatch(/^O storyboard/);
  });

  it("confirmar() abre no visual do app, pinta o perigo e resolve com a escolha", async () => {
    const nativo = vi.spyOn(window, "confirm");
    render(<DialogoGlobal />);
    const p = confirmar("Excluir esta mídia?", { perigo: true, confirmar: "Excluir" });
    const botao = await screen.findByRole("button", { name: "Excluir" });
    expect(botao).toHaveClass("perigo");
    await userEvent.click(botao);
    await expect(p).resolves.toBe(true);
    expect(screen.queryByRole("dialog")).toBeNull();

    const q = confirmar("Desconectar esta rede?");
    await userEvent.click(await screen.findByRole("button", { name: "Cancelar" }));
    await expect(q).resolves.toBe(false);
    expect(nativo).not.toHaveBeenCalled();
  });

  it("dois pedidos seguidos entram em fila: nenhum fica sem resposta", async () => {
    render(<DialogoGlobal />);
    const a = confirmar("Primeira?");
    const b = confirmar("Segunda?");
    await userEvent.click(await screen.findByRole("button", { name: "Confirmar" }));
    expect(await screen.findByRole("dialog", { name: "Segunda?" })).toBeInTheDocument();
    await userEvent.keyboard("{Escape}");
    await expect(a).resolves.toBe(true);
    await expect(b).resolves.toBe(false);
  });

  it("pedirTexto() traz o valor inicial, devolve o texto aparado e null ao cancelar", async () => {
    render(<DialogoGlobal />);
    const p = pedirTexto("Nome do cenário", { valor: "Praia" });
    const campo = await screen.findByRole("textbox");
    expect(campo).toHaveValue("Praia");
    await userEvent.type(campo, " do Forte ");
    await userEvent.click(screen.getByRole("button", { name: "Salvar" }));
    await expect(p).resolves.toBe("Praia do Forte");
    const q = pedirTexto("Nome do elemento");
    await userEvent.click(await screen.findByRole("button", { name: "Cancelar" }));
    await expect(q).resolves.toBeNull();
  });

  it("sem o diálogo montado cai no nativo em vez de travar a ação", async () => {
    vi.spyOn(window, "confirm").mockReturnValue(true);
    await expect(confirmar("Excluir?")).resolves.toBe(true);
  });
});
