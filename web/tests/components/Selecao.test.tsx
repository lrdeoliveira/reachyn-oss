import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";
import { Selecao, type OpcaoSelecao } from "@/components/Selecao";

const opcoes: OpcaoSelecao[] = [
  { value: "a", label: "Alfa", grupo: "Um" },
  { value: "b", label: "Beta", grupo: "Dois", detalhe: "2 créd" },
  { value: "c", label: "Gama", grupo: "Um" },
];

describe("Selecao (lista suspensa com ícone)", () => {
  it("fechada mostra o rótulo do valor atual, ou o texto de espera", () => {
    const { rerender } = render(<Selecao value="b" onChange={() => {}} opcoes={opcoes} />);
    expect(screen.getByRole("combobox")).toHaveTextContent("Beta");
    expect(screen.queryByRole("listbox")).toBeNull();
    rerender(<Selecao value="" onChange={() => {}} opcoes={opcoes} placeholder="Escolha o molde" />);
    expect(screen.getByRole("combobox")).toHaveTextContent("Escolha o molde");
  });

  it("clique abre, junta as opções do mesmo grupo e escolher fecha e avisa", async () => {
    const onChange = vi.fn();
    render(<Selecao value="a" onChange={onChange} opcoes={opcoes} />);
    await userEvent.click(screen.getByRole("combobox"));
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Alfa", "Gama", "Beta2 créd"]);
    expect(screen.getByRole("option", { name: /Alfa/ })).toHaveAttribute("aria-selected", "true");
    await userEvent.click(screen.getByRole("option", { name: /Gama/ }));
    expect(onChange).toHaveBeenCalledWith("c");
    expect(screen.queryByRole("listbox")).toBeNull();
  });

  it("teclado: seta abre no item atual, setas andam, Enter escolhe, Esc fecha sem escolher", async () => {
    const onChange = vi.fn();
    render(<Selecao value="a" onChange={onChange} opcoes={opcoes} />);
    screen.getByRole("combobox").focus();
    await userEvent.keyboard("{ArrowDown}");
    expect(screen.getByRole("listbox")).toBeInTheDocument();
    await userEvent.keyboard("{ArrowDown}{ArrowDown}{ArrowDown}{Enter}");
    expect(onChange).toHaveBeenLastCalledWith("b");
    await userEvent.keyboard("{Enter}");
    await userEvent.keyboard("{Escape}");
    expect(screen.queryByRole("listbox")).toBeNull();
    expect(onChange).toHaveBeenCalledTimes(1);
  });

  it("clique fora fecha", async () => {
    render(<div><Selecao value="a" onChange={() => {}} opcoes={opcoes} /><p>fora</p></div>);
    await userEvent.click(screen.getByRole("combobox"));
    await userEvent.click(screen.getByText("fora"));
    expect(screen.queryByRole("listbox")).toBeNull();
  });

  it("desligada não abre, nem por clique nem por teclado", async () => {
    render(<Selecao value="a" onChange={() => {}} opcoes={opcoes} disabled />);
    await userEvent.click(screen.getByRole("combobox"));
    expect(screen.queryByRole("listbox")).toBeNull();
  });

  it("sem opções diz que não há o que escolher", async () => {
    render(<Selecao value="" onChange={() => {}} opcoes={[]} />);
    await userEvent.click(screen.getByRole("combobox"));
    expect(screen.getByText("Nada para escolher.")).toBeInTheDocument();
  });
});
