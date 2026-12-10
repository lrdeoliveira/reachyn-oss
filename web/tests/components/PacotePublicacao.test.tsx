import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, expect, it, vi } from "vitest";
import { PacotePublicacao } from "@/components/publicar/PacotePublicacao";

const resposta = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

const PACOTE = {
  ok: true,
  editado: false,
  pacote: {
    titulos: ["Por que o mar é salgado? 3 motivos", "Mar salgado: o que ninguém conta"],
    titulo_escolhido: "Por que o mar é salgado? 3 motivos",
    descricao: "Fala um.\n\nhttps://canal.exemplo",
    capitulos: [{ tempo: "0:00", segundos: 0, titulo: "Início" }, { tempo: "0:20", segundos: 20, titulo: "Meio" }, { tempo: "0:40", segundos: 40, titulo: "Fim" }],
    capitulos_motivo: "",
    creditos: [],
    tags: ["mar salgado", "oceano"],
    hashtags: ["#MarSalgado"],
    longo_horizontal: true,
  },
  avisos: [{ regra: "fonte", cenas: [1, 3], mensagem: "Cenas 1, 3: a mesma imagem fica 14 s na tela (máximo 12 s por fonte).", sugestao: "Troque a imagem de parte da fala." }],
  plano: { origem: "story", cenas: 3, duracao: 60, medida: true, musica: true, formato: { horizontal: true, duracao: 60, video_url: "" } },
};

beforeEach(() => { vi.restoreAllMocks(); });

it("mostra títulos, capítulos e avisos do rascunho corrente", async () => {
  localStorage.setItem("reachyn_draft", "42");
  const f = vi.spyOn(globalThis, "fetch").mockResolvedValue(resposta(PACOTE));
  render(<PacotePublicacao />);
  expect(await screen.findByDisplayValue("Por que o mar é salgado? 3 motivos")).toBeInTheDocument();
  expect(screen.getByText(/3 capítulos calculados/)).toBeInTheDocument();
  expect(screen.getByText("Imagem repetida")).toBeInTheDocument();
  expect(String(f.mock.calls[0][0])).toContain("/api/studio/pacote?draftId=42");
});

it("sem rascunho corrente não mostra nada nem chama o servidor", () => {
  const f = vi.spyOn(globalThis, "fetch");
  const { container } = render(<PacotePublicacao />);
  expect(container).toBeEmptyDOMElement();
  expect(f).not.toHaveBeenCalled();
});

it("trocar o título escolhido e salvar manda a edição e as listas limpas", async () => {
  const f = vi.spyOn(globalThis, "fetch").mockImplementation(async (_u, init) => resposta(init?.method === "PATCH" ? { ok: true } : PACOTE));
  render(<PacotePublicacao draftId="7" />);
  await userEvent.click(await screen.findByLabelText("Usar o título 2"));
  const tags = screen.getByLabelText("Tags (separadas por vírgula)");
  await userEvent.clear(tags);
  await userEvent.type(tags, "mar, mar, ciência");
  await userEvent.click(screen.getByRole("button", { name: "Salvar pacote" }));
  await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Pacote salvo"));
  const patch = f.mock.calls.find(([, i]) => (i as RequestInit | undefined)?.method === "PATCH");
  const corpo = JSON.parse(String((patch?.[1] as RequestInit).body));
  expect(corpo).toMatchObject({ draftId: "7", titulo_escolhido: "Mar salgado: o que ninguém conta", tags: ["mar", "ciência"], hashtags: ["MarSalgado"], aplicar_youtube: false });
});

it("erro do servidor ao aplicar no YouTube aparece na tela", async () => {
  vi.spyOn(globalThis, "fetch").mockImplementation(async (_u, init) => init?.method === "PATCH"
    ? resposta({ ok: false, error: "O YouTube não é rede deste post." }, 422)
    : resposta({ ...PACOTE, avisos: [] }));
  render(<PacotePublicacao draftId="7" />);
  expect(await screen.findByText(/Nenhum trecho parado/)).toBeInTheDocument();
  await userEvent.click(screen.getByRole("button", { name: "Salvar e usar no texto do YouTube" }));
  expect(await screen.findByText(/O YouTube não é rede deste post/)).toBeInTheDocument();
});
