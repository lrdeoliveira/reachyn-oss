import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

const estado = vi.hoisted(() => ({ ligadas: [] as string[], chave: "", modelos: [] as unknown[] }));
vi.mock("@/lib/api", () => ({ sfetch: vi.fn(async () => ({ json: async () => ({ data: estado.modelos }) })) }));
vi.mock("@/lib/maquina", async (orig) => ({
  ...(await orig<typeof import("@/lib/maquina")>()),
  useMaquina: () => ({ ligadas: estado.ligadas, ligadasChave: estado.chave }),
}));

import { Modelo, modeloEscolhido } from "@/components/Modelo";
import { sfetch } from "@/lib/api";

const VIDEO = [
  { slug: "vid-grok", display_name: "Grok vídeo", cost_credits: 0, refs_max: 1 },
  { slug: "vid-api-instavel", display_name: "A instável", cost_credits: 9, is_unstable: true, unstable_reason: "fora do ar" },
  { slug: "vid-api-b", display_name: "B pago", cost_credits: 4 },
];

let n = 0;
beforeEach(() => { estado.ligadas = []; estado.chave = `t${++n}`; estado.modelos = VIDEO; });
const opcoes = () => screen.getAllByRole("option").map((o) => (o as HTMLOptionElement).value);

describe("Modelo (seletor único)", () => {
  it("busca o catálogo do tipo, separa por onde roda", async () => {
    render(<Modelo kind="video" />);
    await waitFor(() => expect(opcoes()).toEqual(["vid-grok", "vid-api-instavel", "vid-api-b"]));
    expect(sfetch).toHaveBeenCalledWith("/api/gen-models?kind=video");
    expect(screen.getAllByRole("group").map((g) => g.getAttribute("label"))).toEqual(["Assinatura", "API (crédito avulso)"]);
    expect(screen.getByRole("option", { name: /B pago/ })).toHaveTextContent("B pago · 4 créd");
  });

  it("o padrão nunca é um modelo instável, e a escolha fica lembrada por tipo", async () => {
    estado.modelos = [VIDEO[1], VIDEO[2]];
    render(<Modelo kind="video" />);
    await waitFor(() => expect(screen.getByRole("combobox")).toHaveValue("vid-api-b"));
    await waitFor(() => expect(modeloEscolhido("video")).toBe("vid-api-b"));
    await userEvent.selectOptions(screen.getByRole("combobox"), "vid-api-instavel");
    expect(modeloEscolhido("video")).toBe("vid-api-instavel");
    expect(screen.getByRole("combobox").title).toMatch(/fora do ar/);
  });

  it("escolha lembrada que saiu da lista volta para o padrão (o seletor não mente)", async () => {
    localStorage.setItem("reachyn.modelo.video", "vid-que-sumiu");
    const onChange = vi.fn();
    render(<Modelo kind="video" value="" onChange={onChange} />);
    await waitFor(() => expect(onChange).toHaveBeenCalledWith("vid-grok"));
  });

  it("comRef mostra só quem aceita imagem de referência e guarda a escolha em chave própria", async () => {
    render(<Modelo kind="video" comRef />);
    await waitFor(() => expect(opcoes()).toEqual(["vid-grok"]));
    // A escolha é gravada num efeito DEPOIS de a lista aparecer: ler na mesma volta falhava de
    // vez em quando com a suíte inteira rodando em paralelo.
    await waitFor(() => expect(modeloEscolhido("video", true)).toBe("vid-grok"));
    expect(modeloEscolhido("video")).toBe("");
  });

  it("com um modelo só fica travado, mas mostra qual vai rodar", async () => {
    estado.modelos = [VIDEO[0]];
    render(<Modelo kind="video" label="Modelo do vídeo" />);
    await waitFor(() => expect(screen.getByRole("combobox")).toHaveValue("vid-grok"));
    expect(screen.getByRole("combobox")).toBeDisabled();
    expect(screen.getByText("Modelo do vídeo")).toBeInTheDocument();
  });

  it("catálogo vazio mostra 'Nenhum modelo disponível' em vez de ficar em 'Carregando modelos…'", async () => {
    estado.modelos = [];
    render(<Modelo kind="video" />);
    await waitFor(() => expect(screen.getByRole("option")).toHaveTextContent("Nenhum modelo disponível"));
    expect(screen.queryByRole("button", { name: "Tentar de novo" })).not.toBeInTheDocument();
  });

  it("catálogo que falha mostra erro com botão 'Tentar de novo' e recupera ao clicar", async () => {
    vi.mocked(sfetch).mockRejectedValueOnce(new Error("rede"));
    render(<Modelo kind="video" />);
    await waitFor(() => expect(screen.getByRole("option")).toHaveTextContent("Erro ao carregar modelos"));
    const tentar = screen.getByRole("button", { name: "Tentar de novo" });
    await userEvent.click(tentar);
    await waitFor(() => expect(opcoes()).toContain("vid-grok"));
    expect(screen.queryByRole("button", { name: "Tentar de novo" })).not.toBeInTheDocument();
  });

  it("em vídeo, modelos premium (vid-premium e vid-google-omni) não viram padrão automático", async () => {
    estado.modelos = [
      { slug: "vid-google-omni", display_name: "Gemini Omni", cost_credits: 120, premium: true },
      { slug: "vid-premium", display_name: "Veo 3.1", cost_credits: 120, premium: true },
      VIDEO[0],
    ];
    render(<Modelo kind="video" />);
    await waitFor(() => expect(screen.getByRole("combobox")).toHaveValue("vid-grok"));
  });
});
