import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { expect, it, vi } from "vitest";
import { AplicarNasAprovadas, type Afetada } from "@/components/piloto/AplicarNasAprovadas";

const peca: Afetada = {
  id: 5, tema: "Tema da segunda", dia: "Segunda", dia_saiu: true, mudou: ["dia", "formatos"],
  dias_disponiveis: [{ dia: 3, nome: "Quarta", perfis: [{ id: 1, nome: "Canal 1" }] }],
  formatos_novos: [{ formato: "16:9", redes: ["youtube"], custo_adicional: 40 }],
  antes: { dia: "Segunda", perfis: [{ id: 2, nome: "Canal 2" }], redes: [{ formato: "9:16", redes: ["instagram"] }] },
  depois: { dia: null, perfis: [{ id: 1, nome: "Canal 1" }], redes: [{ formato: "9:16", redes: ["instagram"] }, { formato: "16:9", redes: ["youtube"] }] },
};

it("mostra antes e depois por peça, o formato novo e o custo adicional", () => {
  render(<AplicarNasAprovadas afetadas={[peca]} versao="v1" onConfirmar={() => {}} onFechar={() => {}} />);
  expect(screen.getByText("Aprovado")).toBeInTheDocument();
  expect(screen.getByText("Passaria a ser")).toBeInTheDocument();
  expect(screen.getByText(/Custo adicional previsto: 40 créditos/)).toBeInTheDocument();
  expect(screen.getByRole("button", { name: "Aplicar" })).toBeDisabled();
});

it("dia que saiu da semana exige novo dia ou manter a data; a confirmação leva a versão", async () => {
  const confirmar = vi.fn();
  render(<AplicarNasAprovadas afetadas={[peca]} versao="v1" onConfirmar={confirmar} onFechar={() => {}} />);
  const aplicar = screen.getByRole("button", { name: "Aplicar" });
  await userEvent.click(screen.getByLabelText(/Liberar a distribuição/));
  expect(aplicar).toBeDisabled();
  await userEvent.selectOptions(screen.getByLabelText(/Novo dia de/), "3");
  expect(aplicar).toBeEnabled();
  await userEvent.click(aplicar);
  expect(confirmar).toHaveBeenCalledExactlyOnceWith({ confirmar: true, produzir_formatos: false, versao: "v1", rodadas: [5], dias: { "5": 3 } });
});

it("manter a data é uma escolha explícita e o formato novo é uma confirmação separada", async () => {
  const confirmar = vi.fn();
  render(<AplicarNasAprovadas afetadas={[peca]} versao="v2" onConfirmar={confirmar} onFechar={() => {}} />);
  await userEvent.click(screen.getByLabelText(/Produzir o formato novo/));
  await userEvent.click(screen.getByRole("button", { name: "Aplicar" }));
  expect(confirmar).toHaveBeenLastCalledWith({ confirmar: false, produzir_formatos: true, versao: "v2", rodadas: [5], dias: {} });
  await userEvent.click(screen.getByLabelText(/Liberar a distribuição/));
  await userEvent.click(screen.getByLabelText(/Manter a data de Segunda/));
  await userEvent.click(screen.getByRole("button", { name: "Aplicar" }));
  expect(confirmar).toHaveBeenLastCalledWith({ confirmar: true, produzir_formatos: true, versao: "v2", rodadas: [5], dias: { "5": "manter" } });
});

it("confirmação desatualizada: o aviso aparece e as peças restantes continuam visíveis", () => {
  render(<AplicarNasAprovadas afetadas={[peca]} versao="v3" aviso="A configuração mudou desde que você abriu esta lista." onConfirmar={() => {}} onFechar={() => {}} />);
  expect(screen.getByRole("alert")).toHaveTextContent(/A configuração mudou/);
  expect(screen.getByRole("group", { name: /Tema da segunda/ })).toBeInTheDocument();
});
