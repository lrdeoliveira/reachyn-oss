import { render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/lib/api", () => ({ sfetch: vi.fn() }));
vi.mock("@/lib/maquina", () => ({ useMaquina: () => ({ colab: null }) }));

import { ProviderCredit } from "@/components/ProviderCredit";
import { sfetch } from "@/lib/api";

beforeEach(() => { vi.clearAllMocks(); });

describe("ProviderCredit", () => {
  it("não chama /api/provider-credit nem renderiza nada para clientes (operador=false)", () => {
    const { container } = render(<ProviderCredit operador={false} />);
    expect(container).toBeEmptyDOMElement();
    expect(sfetch).not.toHaveBeenCalled();
  });

  it("consulta /api/provider-credit e mostra saldo quando o usuário é operador", async () => {
    vi.mocked(sfetch).mockResolvedValue({
      ok: true,
      json: async () => ({
        ok: true,
        provedores: [
          { id: "kie", label: "KIE", ok: true, tipo: "creditos", saldo: 2500 },
          { id: "heygen", label: "HeyGen", ok: true, tipo: "moeda", saldo: 49.73, unidade: "USD" },
        ],
      }),
    } as Response);
    render(<ProviderCredit operador />);
    await waitFor(() => expect(screen.getByText("2.500")).toBeInTheDocument());
    expect(screen.getByText("US$ 49,73")).toBeInTheDocument();
    expect(sfetch).toHaveBeenCalledWith("/api/provider-credit");
  });
});
