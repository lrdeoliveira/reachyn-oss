import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { expect, it, vi } from "vitest";
import { RecuperarDestinos, linkDeConexoes, type PedidoDeConfirmacao } from "@/components/piloto/RecuperarDestinos";

const pedido: PedidoDeConfirmacao = {
  error: "O perfil «Canal B» não existe mais.",
  perfis: [{ id: 1, name: "Canal A" }, { id: 3, name: "Canal C" }],
  destinos_confirmar: [
    { ref: "dA", platform: "instagram", profile_id: 7, profile: "Canal B", motivo: "perfil_removido" },
    { ref: "dB", platform: "youtube", profile_id: null, profile: null, motivo: "sem_perfil" },
  ],
};

// Duas redes do MESMO perfil (7): só o Instagram precisa de outra conta, o YouTube continua no 7.
const mesmoPerfil: PedidoDeConfirmacao = {
  perfis: [{ id: 7, name: "Canal 7" }, { id: 8, name: "Canal 8" }, { id: 9, name: "Canal 9" }],
  destinos_confirmar: [{ ref: "ig7", platform: "instagram", profile_id: 7, profile: "Canal 7", motivo: "desconectada" }],
  destinos: [
    { ref: "ig7", platform: "instagram", profile_id: 7, profile: "Canal 7", motivo: "desconectada", pendente: true, final_id: 7, final: "Canal 7" },
    { ref: "yt7", platform: "youtube", profile_id: 7, profile: "Canal 7", motivo: null, pendente: false, final_id: 7, final: "Canal 7" },
  ],
};

it("mostra rede, conta anterior e a lista de contas válidas por destino", () => {
  render(<RecuperarDestinos pedido={pedido} formato="Vertical" onCancelar={() => {}} onConfirmar={() => {}} />);
  const ig = screen.getByRole("group", { name: /instagram/i });
  expect(within(ig).getByText(/Conta anterior: Canal B/)).toBeInTheDocument();
  const yt = screen.getByRole("group", { name: /youtube/i });
  expect(within(yt).getByText(/Conta anterior: não registrada/)).toBeInTheDocument();
  expect(within(ig).getByRole("option", { name: "Canal C" })).toBeInTheDocument();
  expect(within(ig).getByRole("link", { name: "Reconectar" })).toHaveAttribute("href", expect.stringContaining("/conexoes"));
});

it("só confirma com todos os destinos escolhidos e manda exatamente os pares do diálogo", async () => {
  const confirmar = vi.fn();
  render(<RecuperarDestinos pedido={pedido} formato="Vertical" onCancelar={() => {}} onConfirmar={confirmar} />);
  const botao = screen.getByRole("button", { name: "Confirmar e enviar" });
  expect(botao).toBeDisabled();
  await userEvent.selectOptions(screen.getByLabelText(/Conta para Instagram/i), "3");
  expect(botao).toBeDisabled();
  await userEvent.selectOptions(screen.getByLabelText(/Conta para YouTube/i), "1");
  expect(screen.getByText(/vai para «Canal C»/)).toBeInTheDocument();
  await userEvent.click(botao);
  expect(confirmar).toHaveBeenCalledExactlyOnceWith({ dA: 3, dB: 1 });
});

it("cancelar não envia nada", async () => {
  const cancelar = vi.fn();
  const confirmar = vi.fn();
  render(<RecuperarDestinos pedido={pedido} formato="Vertical" onCancelar={cancelar} onConfirmar={confirmar} />);
  await userEvent.click(screen.getByRole("button", { name: "Cancelar" }));
  expect(cancelar).toHaveBeenCalledTimes(1);
  expect(confirmar).not.toHaveBeenCalled();
});

it("o link de Conexões leva a marca ativa na query", () => {
  expect(linkDeConexoes("42")).toBe("/conexoes?__tenant=42");
  expect(linkDeConexoes("")).toBe("/conexoes");
});

it("duas redes do mesmo perfil: trocar o Instagram para o 8 deixa o YouTube no 7", async () => {
  const confirmar = vi.fn();
  render(<RecuperarDestinos pedido={mesmoPerfil} formato="Vertical" onCancelar={() => {}} onConfirmar={confirmar} />);
  const lista = screen.getByRole("region", { name: /pares que serão enviados/i });
  expect(within(lista).getByText(/Instagram vai para «escolha uma conta»/)).toBeInTheDocument();
  expect(within(lista).getByText(/YouTube vai para «Canal 7»/)).toBeInTheDocument();
  await userEvent.selectOptions(screen.getByLabelText(/Conta para Instagram/i), "8");
  expect(within(lista).getByText(/Instagram vai para «Canal 8»/)).toBeInTheDocument();
  expect(within(lista).getByText(/YouTube vai para «Canal 7»/)).toBeInTheDocument();
  await userEvent.click(screen.getByRole("button", { name: "Confirmar e enviar" }));
  expect(confirmar).toHaveBeenCalledExactlyOnceWith({ ig7: 8 });
});

it("Instagram para o 8 e YouTube para o 9: cada rede leva a sua escolha", async () => {
  const confirmar = vi.fn();
  render(<RecuperarDestinos pedido={mesmoPerfil} formato="Vertical" onCancelar={() => {}} onConfirmar={confirmar} />);
  await userEvent.selectOptions(screen.getByLabelText(/Conta para Instagram/i), "8");
  await userEvent.selectOptions(screen.getByLabelText(/Conta para YouTube/i), "9");
  const lista = screen.getByRole("region", { name: /pares que serão enviados/i });
  expect(within(lista).getByText(/Instagram vai para «Canal 8»/)).toBeInTheDocument();
  expect(within(lista).getByText(/YouTube vai para «Canal 9»/)).toBeInTheDocument();
  await userEvent.click(screen.getByRole("button", { name: "Confirmar e enviar" }));
  expect(confirmar).toHaveBeenCalledExactlyOnceWith({ ig7: 8, yt7: 9 });
});

it("o destino que não pedia decisão pode voltar a manter a conta atual", async () => {
  render(<RecuperarDestinos pedido={mesmoPerfil} formato="Vertical" onCancelar={() => {}} onConfirmar={() => {}} />);
  const yt = screen.getByLabelText(/Conta para YouTube/i);
  await userEvent.selectOptions(yt, "9");
  await userEvent.selectOptions(yt, "");
  expect(screen.getByText(/YouTube vai para «Canal 7»/)).toBeInTheDocument();
});
