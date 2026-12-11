import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const ligar = vi.fn();
let colab: Record<string, unknown> | null = null;

vi.mock("@/lib/maquina", async (orig) => ({
  ...(await orig<typeof import("@/lib/maquina")>()),
  useMaquina: () => ({ colab, ligar, comando: "" }),
}));
vi.mock("@/components/ui/Toast", () => ({ useToast: () => ({ ok: vi.fn(), err: vi.fn() }) }));

import { ChaveColab } from "@/components/ChaveColab";

beforeEach(() => { vi.clearAllMocks(); colab = null; ligar.mockResolvedValue(undefined); });

describe("ChaveColab", () => {
  it("não aparece para quem não é operador nem sem o controle configurado", () => {
    colab = { configured: true, reachable: true, service: "inactive", ready: false };
    expect(render(<ChaveColab operador={false} />).container).toBeEmptyDOMElement();
    colab = { configured: false, reachable: false, service: "unknown", ready: false };
    expect(render(<ChaveColab operador />).container).toBeEmptyDOMElement();
  });

  it("desligado: ⏻ liga e Turbo liga na placa maior", async () => {
    colab = { configured: true, reachable: true, service: "inactive", ready: false, units: 42.5 };
    render(<ChaveColab operador />);
    expect(screen.getByText("desligado")).toBeInTheDocument();
    expect(screen.getByText("42.5 unidades")).toBeInTheDocument();
    fireEvent.click(screen.getByLabelText("Ligar o Colab"));
    await waitFor(() => expect(ligar).toHaveBeenCalledWith("start", undefined));
    fireEvent.click(screen.getByLabelText("Ligar o Colab no Turbo (G4)"));
    await waitFor(() => expect(ligar).toHaveBeenCalledWith("start", "G4"));
  });

  it("pronto: mostra a placa e ⏻ desliga", async () => {
    colab = { configured: true, reachable: true, service: "active", ready: true, gpu: "L4" };
    render(<ChaveColab operador />);
    expect(screen.getByText("pronto · L4")).toBeInTheDocument();
    fireEvent.click(screen.getByLabelText("Desligar o Colab"));
    await waitFor(() => expect(ligar).toHaveBeenCalledWith("stop", undefined));
  });

  it("controle fora do ar: botões travados", () => {
    colab = { configured: true, reachable: false, service: "unknown", ready: false };
    render(<ChaveColab operador />);
    expect(screen.getByText("controle sem conexão")).toBeInTheDocument();
    expect(screen.getByLabelText("Ligar o Colab")).toBeDisabled();
  });
});
