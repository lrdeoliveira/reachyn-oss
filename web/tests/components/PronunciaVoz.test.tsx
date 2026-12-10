import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { ToastProvider } from "@/components/ui/Toast";
import { PronunciaVoz } from "@/components/PronunciaVoz";
import { AvisosVoz } from "@/components/AvisosVoz";
import type { DadosVoz } from "@/lib/pronuncia";

// 🗣️ Tela Pronúncia e voz: dicionário por escopo (marca/perfil), velocidade por formato e o teste
// do texto falado. O servidor é simulado; o que se trava aqui é o que a tela manda e mostra.
const { Voz } = vi.hoisted(() => ({
  Voz: { listar: vi.fn(), criar: vi.fn(), editar: vi.fn(), apagar: vi.fn(), previa: vi.fn(), velocidade: vi.fn() },
}));
vi.mock("@/lib/pronuncia", async (orig) => ({ ...(await orig<typeof import("@/lib/pronuncia")>()), Voz }));

const DADOS: DadosVoz = {
  pronuncias: [
    { id: 1, profile_id: null, palavra: "Acme", fala: "Ácmi" },
    { id: 2, profile_id: 7, palavra: "IA", fala: "i a" },
  ],
  perfis: [{ id: 7, name: "Canal", is_default: true, curto: 1.15, longo: 1, curtoProprio: false, longoProprio: false }],
  velocidadePadrao: { curto: 1.15, longo: 1 },
  limites: { min: 0.7, max: 1.2 },
};

const tela = () => render(<ToastProvider><PronunciaVoz /></ToastProvider>);

describe("PronunciaVoz", () => {
  beforeEach(() => {
    Voz.listar.mockResolvedValue(DADOS);
  });

  it("mostra só o dicionário do escopo escolhido e adiciona no escopo certo", async () => {
    Voz.criar.mockResolvedValue({ pronuncia: { id: 3, profile_id: null, palavra: "IBGE", fala: "i bê gê é" } });
    tela();
    const lista = await screen.findByRole("list", { name: "Pronúncias" });
    expect(within(lista).getByText("Acme")).toBeInTheDocument();
    expect(within(lista).queryByText("IA")).toBeNull();

    await userEvent.type(screen.getByLabelText("Palavra escrita"), "IBGE");
    await userEvent.type(screen.getByLabelText("Como falar"), "i bê gê é");
    await userEvent.click(screen.getByRole("button", { name: /Adicionar/ }));
    expect(Voz.criar).toHaveBeenCalledWith("IBGE", "i bê gê é", null);
    expect(Voz.listar).toHaveBeenCalledTimes(2); // recarrega depois de salvar

    await userEvent.selectOptions(screen.getByLabelText("Escopo"), "7");
    expect(within(screen.getByRole("list", { name: "Pronúncias" })).getByText("IA")).toBeInTheDocument();
  });

  it("velocidade só aparece com um perfil escolhido e salva os dois formatos", async () => {
    Voz.velocidade.mockResolvedValue({ curto: 1.2, longo: 1 });
    tela();
    expect(await screen.findByText(/Padrão da marca: vertical 1.15× · horizontal 1×/)).toBeInTheDocument();
    expect(screen.queryByLabelText("Velocidade do vertical")).toBeNull();

    await userEvent.selectOptions(screen.getByLabelText("Escopo"), "7");
    const curto = screen.getByLabelText("Velocidade do vertical");
    expect(curto).toHaveValue(1.15);
    await userEvent.clear(curto);
    await userEvent.type(curto, "1.2");
    await userEvent.click(screen.getByRole("button", { name: "Salvar velocidade" }));
    expect(Voz.velocidade).toHaveBeenCalledWith(7, { curto: 1.2, longo: 1 });
  });

  it("conferir mostra como a voz vai ler e os avisos antes de gerar", async () => {
    Voz.previa.mockResolvedValue({
      falado: "Custa cinquenta reais segundo o IBGE.",
      avisos: [{ tipo: "sigla", trecho: "IBGE", mensagem: "Sigla \"IBGE\" sem pronúncia no dicionário." }],
    });
    tela();
    await screen.findByRole("list", { name: "Pronúncias" });
    await userEvent.type(screen.getByLabelText("Texto de teste"), "Custa R$ 50 segundo o IBGE.");
    await userEvent.click(screen.getByRole("button", { name: /Conferir/ }));
    expect(Voz.previa).toHaveBeenCalledWith("Custa R$ 50 segundo o IBGE.", null);
    expect(await screen.findByText("Custa cinquenta reais segundo o IBGE.", { exact: false })).toBeInTheDocument();
    expect(screen.getByText(/Sigla "IBGE" sem pronúncia/)).toBeInTheDocument();
  });
});

describe("AvisosVoz", () => {
  it("não mostra nada quando o texto não muda e não há aviso", () => {
    const { container } = render(<AvisosVoz avisos={[]} falado="O mar é salgado." original="O mar é salgado." />);
    expect(container).toBeEmptyDOMElement();
  });

  it("mostra o texto falado e lembra que a legenda fica com o original", () => {
    render(<AvisosVoz avisos={[{ tipo: "curta", trecho: "Oi.", mensagem: "Frase curta demais." }]} falado="Oi." original="Oi." />);
    expect(screen.getByText("Frase curta:")).toBeInTheDocument();
    expect(screen.queryByText(/A voz vai ler/)).toBeNull();
  });
});
