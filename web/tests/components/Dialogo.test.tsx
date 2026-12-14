import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";
import { Dialogo, useDialogo } from "@/components/ui/Dialogo";

describe("Dialogo (confirmar e pedir texto)", () => {
  it("confirmar devolve lista vazia; cancelar, Esc e clique no fundo devolvem null", async () => {
    const onFechar = vi.fn();
    const { rerender } = render(<Dialogo pedido={{ titulo: "Remover?", mensagem: "Linha 1\nLinha 2", confirmar: "Remover", perigo: true }} onFechar={onFechar} />);
    expect(screen.getByRole("dialog", { name: "Remover?" })).toBeInTheDocument();
    expect(screen.getByText("Linha 2")).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "Remover" }));
    expect(onFechar).toHaveBeenLastCalledWith([]);
    await userEvent.click(screen.getByRole("button", { name: "Cancelar" }));
    expect(onFechar).toHaveBeenLastCalledWith(null);
    await userEvent.keyboard("{Escape}");
    expect(onFechar).toHaveBeenCalledTimes(3);
    rerender(<Dialogo pedido={{ titulo: "Remover?" }} onFechar={onFechar} />);
    await userEvent.click(screen.getByRole("dialog").parentElement!);
    expect(onFechar).toHaveBeenCalledTimes(4);
    expect(onFechar).toHaveBeenLastCalledWith(null);
  });

  it("caixa de marcar: o resultado leva 1 ou 0 depois dos campos", async () => {
    const onFechar = vi.fn();
    render(<Dialogo pedido={{ titulo: "Limpar?", confirmar: "Limpar", caixas: [{ label: "Também cancelar as 2 em andamento" }] }} onFechar={onFechar} />);
    await userEvent.click(screen.getByRole("button", { name: "Limpar" }));
    expect(onFechar).toHaveBeenLastCalledWith(["0"]);
    await userEvent.click(screen.getByRole("checkbox", { name: "Também cancelar as 2 em andamento" }));
    await userEvent.click(screen.getByRole("button", { name: "Limpar" }));
    expect(onFechar).toHaveBeenLastCalledWith(["1"]);
  });

  it("ação destrutiva não tem o mesmo visual da ação de seguir adiante", () => {
    const { rerender } = render(<Dialogo pedido={{ titulo: "x", confirmar: "Apagar", perigo: true }} onFechar={() => {}} />);
    expect(screen.getByRole("button", { name: "Apagar" })).toHaveClass("btn", "perigo");
    rerender(<Dialogo pedido={{ titulo: "x", confirmar: "Seguir" }} onFechar={() => {}} />);
    expect(screen.getByRole("button", { name: "Seguir" })).toHaveClass("btn", "ok");
  });

  it("campo obrigatório trava o confirmar; o texto volta aparado e Enter confirma", async () => {
    const onFechar = vi.fn();
    render(<Dialogo pedido={{ titulo: "Nome", campos: [{ label: "Nome do cenário" }] }} onFechar={onFechar} />);
    const confirmar = screen.getByRole("button", { name: "Confirmar" });
    expect(confirmar).toBeDisabled();
    const campo = screen.getByRole("textbox");
    expect(campo).toHaveFocus();
    await userEvent.type(campo, "  Praia  {Enter}");
    expect(onFechar).toHaveBeenCalledWith(["Praia"]);
  });

  it("useDialogo: perguntar() resolve com a resposta e tira o diálogo da tela", async () => {
    const respostas: unknown[] = [];
    function Tela() {
      const { perguntar, dialogo } = useDialogo();
      return <><button onClick={async () => respostas.push(await perguntar({ titulo: "Gastar crédito?" }))}>abrir</button>{dialogo}</>;
    }
    render(<Tela />);
    await userEvent.click(screen.getByText("abrir"));
    await userEvent.click(screen.getByRole("button", { name: "Cancelar" }));
    expect(screen.queryByRole("dialog")).toBeNull();
    await userEvent.click(screen.getByText("abrir"));
    await userEvent.click(screen.getByRole("button", { name: "Confirmar" }));
    expect(respostas).toEqual([null, []]);
  });
});
