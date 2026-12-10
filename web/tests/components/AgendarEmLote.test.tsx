import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, expect, it, vi } from "vitest";
import { AgendarEmLote } from "@/components/publicar/AgendarEmLote";
import { CanalDoPerfil } from "@/components/CanalDoPerfil";

const resposta = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

beforeEach(() => { vi.restoreAllMocks(); });

it("lote lista só as peças prontas, agenda as marcadas e mostra o que ficou de fora", async () => {
  const f = vi.spyOn(globalThis, "fetch").mockImplementation(async (u) => String(u).includes("/pipeline")
    ? resposta({ ok: true, itens: [
      { id: 1, keyword: "Mar salgado", etapa: "pronto", redes_com_texto: ["youtube"] },
      { id: 2, keyword: "Nuvens", etapa: "pronto", redes_com_texto: ["instagram"] },
      { id: 3, keyword: "Rascunho cru", etapa: "producao", redes_com_texto: [] },
    ] })
    : resposta({ ok: true, agendados: [{ draftId: 1, keyword: "Mar salgado", scheduled_at: "2026-12-11T15:00:00Z", platforms: ["youtube"] }], pulados: [] }));
  const ouvinte = vi.fn();
  window.addEventListener("reachyn:esteira-recarregar", ouvinte);

  render(<AgendarEmLote />);
  await userEvent.click(screen.getByRole("button", { name: "🗓️ Agendar em lote" }));
  expect(await screen.findByText("Mar salgado")).toBeInTheDocument();
  expect(screen.queryByText("Rascunho cru")).not.toBeInTheDocument();

  await userEvent.click(screen.getByRole("checkbox", { name: /Nuvens/ })); // desmarca
  await userEvent.type(screen.getByPlaceholderText("12:00, 19:00"), "19:00, 12:00");
  await userEvent.click(screen.getByRole("button", { name: "Agendar 1 peça" }));

  await waitFor(() => expect(screen.getByText(/1 agendada/)).toBeInTheDocument());
  const post = f.mock.calls.find(([u]) => String(u).includes("/schedule-batch"));
  expect(JSON.parse(String((post?.[1] as RequestInit).body))).toMatchObject({ draftIds: [1], horarios: ["12:00", "19:00"] });
  expect(ouvinte).toHaveBeenCalled();
  window.removeEventListener("reachyn:esteira-recarregar", ouvinte);
});

it("canal do perfil carrega, marca o tema já produzido e recusa horário inválido sem chamar o servidor", async () => {
  const canal = { link_padrao: "", horarios: ["12:00", "19:00"], tempo_max_fonte: 12, estatico_max: 4, silencio_max: 2, mesmo_tipo_max: 6, backlog: ["Mar salgado", "Céu azul"] };
  const pauta = { itens: [{ tema: "Mar salgado", produzido: true, parecido_com: { id: 9, tema: "Por que o mar é salgado", semelhanca: 0.7 } }, { tema: "Céu azul", produzido: false, parecido_com: null }], proximo: "Céu azul" };
  const f = vi.spyOn(globalThis, "fetch").mockImplementation(async (_u, init) => resposta(init?.method === "PUT" ? { ok: true, canal: { ...canal, link_padrao: "https://x.exemplo" }, pauta } : { ok: true, canal, pauta }));

  render(<CanalDoPerfil profileId="5" />);
  await userEvent.click(screen.getByRole("button", { name: "📺 Arquivo do canal" }));
  expect(await screen.findByText(/já produzido/)).toBeInTheDocument();
  expect(screen.getByText("Céu azul", { selector: "strong" })).toBeInTheDocument();

  const horarios = screen.getByPlaceholderText("12:00, 19:00");
  await userEvent.clear(horarios);
  await userEvent.type(horarios, "meio-dia");
  await userEvent.click(screen.getByRole("button", { name: "Salvar canal" }));
  expect(screen.getByRole("status")).toHaveTextContent("Informe ao menos um horário");
  expect(f.mock.calls.some(([, i]) => (i as RequestInit | undefined)?.method === "PUT")).toBe(false);

  await userEvent.clear(horarios);
  await userEvent.type(horarios, "12:00");
  await userEvent.type(screen.getByPlaceholderText("https://seusite.com.br"), "https://x.exemplo");
  await userEvent.click(screen.getByRole("button", { name: "Salvar canal" }));
  await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Canal salvo"));
  const put = f.mock.calls.find(([, i]) => (i as RequestInit | undefined)?.method === "PUT");
  expect(String(put?.[0])).toContain("/api/profiles/5/canal");
  expect(JSON.parse(String((put?.[1] as RequestInit).body))).toMatchObject({ horarios: ["12:00"], link_padrao: "https://x.exemplo", backlog: ["Mar salgado", "Céu azul"] });
});
