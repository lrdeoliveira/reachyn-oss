import { act, render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { FilaDoPiloto } from "@/components/piloto/FilaDoPiloto";
import { ToastProvider } from "@/components/ui/Toast";
import { DialogoGlobal } from "@/components/ui/Dialogo";
import type { Rodada } from "@/components/piloto/tipos";

// C8 e C4 (revisão 9): a fila de aprovação do piloto separa carregando / vazia confirmada / sem
// permissão / indisponível, mantém a última lista válida e liga a edição à versão do pacote.

const json = (d: unknown, status = 200) => new Response(JSON.stringify(d), { status, headers: { "Content-Type": "application/json" } });
const video = (extra: Partial<Rodada> = {}, filme = "https://cdn.test/filme-1.mp4"): Rodada => ({
  id: 5, estado: "aguardando_pacote", tema: "Tema do vídeo", versao_pacote: "v1",
  material_pacote: { filmes: { "9:16": filme }, perfis: [{ id: 1, nome: "Canal A" }], redes: { "9:16": ["youtube"] } },
  pecas: [{ formato: "9:16", draft_id: 1, fase: "pronta", filme_url: filme, agendada_para: null, avisos: [], pacote: { titulos: ["Título do servidor"], titulo_escolhido: "Título do servidor", descricao: "Descrição do servidor" } }],
  ...extra,
} as unknown as Rodada);

type Resposta = Response | Error;
/** Cada chamada a /api/piloto/aprovar consome a próxima resposta; a última se repete. */
function servidor(respostas: Resposta[]) {
  let i = 0;
  const f = vi.spyOn(globalThis, "fetch").mockImplementation(async (u) => {
    if (String(u).includes("/api/piloto/aprovar")) {
      const r = respostas[Math.min(i++, respostas.length - 1)];
      if (r instanceof Error) throw r;
      return r.clone();
    }
    return json({ ok: true });
  });
  return f;
}
const Tela = () => <ToastProvider><DialogoGlobal /><FilaDoPiloto naAba /></ToastProvider>;
const lista = (...itens: Rodada[]) => json({ itens });

beforeEach(() => { vi.restoreAllMocks(); });
afterEach(() => { vi.useRealTimers(); });

it("carregando não é fila vazia", async () => {
  servidor([lista()]);
  render(<Tela />);
  expect(screen.getByText(/Carregando o que espera o seu sim/)).toBeInTheDocument();
  expect(screen.queryByText(/Nada esperando/)).not.toBeInTheDocument();
  expect(await screen.findByText(/Nada esperando o seu sim agora/)).toBeInTheDocument();
});

it("503 na abertura mostra indisponível, nunca 'nada esperando'; recupera ao consultar de novo", async () => {
  servidor([json({}, 503), lista(video())]);
  render(<Tela />);
  expect(await screen.findByRole("alert")).toHaveTextContent("Não consegui consultar o que espera o seu sim");
  expect(screen.queryByText(/Nada esperando/)).not.toBeInTheDocument();
  await userEvent.click(screen.getByRole("button", { name: "Tentar agora" }));
  expect(await screen.findByText("Tema do vídeo")).toBeInTheDocument();
  expect(screen.queryByText(/Não consegui consultar/)).not.toBeInTheDocument();
});

it("falha de rede na abertura também é indisponível", async () => {
  servidor([new TypeError("Failed to fetch")]);
  render(<Tela />);
  expect(await screen.findByRole("alert")).toHaveTextContent("Não consegui consultar");
  expect(screen.queryByText(/Nada esperando/)).not.toBeInTheDocument();
});

it("corpo sem lista não vira fila vazia", async () => {
  servidor([json({ ok: true })]);
  render(<Tela />);
  expect(await screen.findByRole("alert")).toHaveTextContent("Não consegui consultar");
  expect(screen.queryByText(/Nada esperando/)).not.toBeInTheDocument();
});

it("403 = sem permissão, com texto próprio", async () => {
  servidor([json({}, 403)]);
  render(<Tela />);
  expect(await screen.findByText(/Você não tem permissão para aprovar/)).toBeInTheDocument();
  expect(screen.queryByText(/Nada esperando/)).not.toBeInTheDocument();
});

it("perda de conexão com a edição aberta (fluxo completo)", async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  servidor([lista(video()), new TypeError("Failed to fetch"), lista(video())]);
  render(<Tela />);
  const titulo = await screen.findByLabelText("Título 9:16");
  await userEvent.clear(titulo);
  await userEvent.type(titulo, "Meu título");
  await act(async () => { await vi.advanceTimersByTimeAsync(30000); }); // a leitura de 30 s falha
  const aviso = await screen.findByText(/Lista desatualizada/);
  expect(aviso).toHaveTextContent(/leitura das \d{2}:\d{2}/);
  expect(screen.getByLabelText("Título 9:16")).toHaveValue("Meu título");
  expect(screen.getByText("Tema do vídeo")).toBeInTheDocument();
  await act(async () => { await vi.advanceTimersByTimeAsync(2500); }); // recuo: tenta de novo
  await waitFor(() => expect(screen.queryByText(/Lista desatualizada/)).not.toBeInTheDocument());
  expect(screen.getByLabelText("Título 9:16")).toHaveValue("Meu título");
});

it("nova consulta sem itens: vazia confirmada, sem aviso de desatualizada", async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  servidor([lista(video()), json({}, 503), lista()]);
  render(<Tela />);
  expect(await screen.findByText("Tema do vídeo")).toBeInTheDocument();
  await act(async () => { await vi.advanceTimersByTimeAsync(30000); });
  expect(await screen.findByText(/Lista desatualizada/)).toBeInTheDocument();
  await act(async () => { await vi.advanceTimersByTimeAsync(2500); });
  expect(await screen.findByText(/Nada esperando o seu sim agora/)).toBeInTheDocument();
  expect(screen.queryByText(/Lista desatualizada/)).not.toBeInTheDocument();
});

// ───────────── C4: a edição presa à versão ─────────────

it("versão nova com filme trocado: mostra o que mudou, mantém o texto digitado e só aprova depois do 'revisei'", async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  const nova = video({ versao_pacote: "v2" }, "https://cdn.test/filme-2.mp4");
  const f = servidor([lista(video()), lista(nova)]);
  render(<Tela />);
  const titulo = await screen.findByLabelText("Título 9:16");
  await userEvent.clear(titulo);
  await userEvent.type(titulo, "Meu título");
  await act(async () => { await vi.advanceTimersByTimeAsync(30000); });

  const aviso = await screen.findByText(/O material mudou desde que você abriu/);
  const caixa = aviso.closest("[role=alert]") as HTMLElement;
  expect(within(caixa).getByText(/Filme Vertical: o arquivo foi trocado/)).toBeInTheDocument();
  expect(screen.getByLabelText("Título 9:16")).toHaveValue("Meu título");
  const aprovar = screen.getByRole("button", { name: "Aprovar e agendar" });
  expect(aprovar).toBeDisabled();

  await userEvent.click(within(caixa).getByRole("button", { name: /Revisei/ }));
  expect(screen.queryByText(/O material mudou/)).not.toBeInTheDocument();
  expect(screen.getByLabelText("Título 9:16")).toHaveValue("Meu título");
  await userEvent.click(screen.getByRole("button", { name: "Aprovar e agendar" }));
  await waitFor(() => expect(f.mock.calls.some(([u]) => String(u).includes("/aprovar-pacote"))).toBe(true));
  const [, init] = f.mock.calls.find(([u]) => String(u).includes("/aprovar-pacote"))!;
  const corpo = JSON.parse(String((init as RequestInit).body));
  expect(corpo.versao).toBe("v2");
  expect(corpo.pacotes["9:16"].titulo_escolhido).toBe("Meu título");
});

it("destinos trocados na versão nova aparecem nas diferenças", async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  const nova = video({ versao_pacote: "v2", material_pacote: { filmes: { "9:16": "https://cdn.test/filme-1.mp4" }, perfis: [{ id: 2, nome: "Canal B" }], redes: { "9:16": ["tiktok", "youtube"] } } });
  servidor([lista(video()), lista(nova)]);
  render(<Tela />);
  await screen.findByLabelText("Título 9:16");
  await act(async () => { await vi.advanceTimersByTimeAsync(30000); });
  const aviso = (await screen.findByText(/O material mudou desde que você abriu/)).closest("[role=alert]") as HTMLElement;
  expect(within(aviso).getByText(/Perfis de publicação: antes Canal A; agora Canal B/)).toBeInTheDocument();
  expect(within(aviso).getByText(/Redes do Vertical: antes youtube; agora tiktok, youtube/)).toBeInTheDocument();
});
