import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, expect, it, vi } from "vitest";
import { FilaAprovacao, type Approval } from "@/components/aprovacao/FilaAprovacao";
import { ToastProvider } from "@/components/ui/Toast";
import { DialogoGlobal } from "@/components/ui/Dialogo";

// A tela de aprovação unificada: a fila (antiga /aprovacoes) mora no fim de /aprovar e mantém
// as ações dela — aprovar (publica), rejeitar, visualizar e editar tema/texto.

vi.mock("@/components/Studio", () => ({ Studio: ({ step }: { step: string }) => <h1>Studio {step}</h1> }));

const peca = (id: number, extra: Partial<Approval> = {}): Approval => ({
  id, keyword: `Tema ${id}`, preview_text: `Texto ${id}`, image_url: "", video_url: "", status: "pendente", ...extra,
});
const json = (d: unknown, status = 200) => new Response(JSON.stringify(d), { status, headers: { "Content-Type": "application/json" } });

type Rota = (url: string, init?: RequestInit) => Response | undefined;
function servidor(lista: Approval[], extra: Rota = () => undefined) {
  return vi.spyOn(globalThis, "fetch").mockImplementation(async (u, init) => {
    const url = String(u);
    const r = extra(url, init as RequestInit);
    if (r) return r;
    if (url.endsWith("/api/approvals")) return json(lista);
    return json({ ok: true });
  });
}
const chamadas = (f: ReturnType<typeof servidor>, trecho: string, metodo?: string) =>
  f.mock.calls.filter(([u, i]) => String(u).includes(trecho) && (!metodo || (i as RequestInit | undefined)?.method === metodo));
const Tela = () => <ToastProvider><DialogoGlobal /><FilaAprovacao /></ToastProvider>;

beforeEach(() => { vi.restoreAllMocks(); });

it("mostra só as peças pendentes, com a contagem no título", async () => {
  servidor([peca(1), peca(2, { status: "aprovado" }), peca(3)]);
  render(<Tela />);
  expect(await screen.findByText("Tema 1")).toBeInTheDocument();
  expect(screen.getByText("Tema 3")).toBeInTheDocument();
  expect(screen.queryByText("Tema 2")).not.toBeInTheDocument();
  expect(screen.getByRole("heading", { name: "Fila de aprovação (2)" })).toBeInTheDocument();
});

it("fila vazia avisa em uma linha", async () => {
  servidor([]);
  render(<Tela />);
  expect(await screen.findByText("Nenhuma peça na fila agora.")).toBeInTheDocument();
});

it("aprovar pede confirmação, publica e tira a peça da fila", async () => {
  const f = servidor([peca(7)]);
  render(<Tela />);
  await userEvent.click(await screen.findByRole("button", { name: "Aprovar" }));
  expect(chamadas(f, "/approve")).toHaveLength(0); // só depois de confirmar
  await userEvent.click(await screen.findByRole("button", { name: "Aprovar e publicar" }));
  await waitFor(() => expect(screen.queryByText("Tema 7")).not.toBeInTheDocument());
  expect(chamadas(f, "/api/approvals/7/approve", "POST")).toHaveLength(1);
  expect(screen.getByText("Peça aprovada.")).toBeInTheDocument();
});

it("se o servidor recusar a aprovação, a peça continua na fila", async () => {
  servidor([peca(8)], (u) => (u.includes("/approve") ? json({}, 500) : undefined));
  render(<Tela />);
  await userEvent.click(await screen.findByRole("button", { name: "Aprovar" }));
  await userEvent.click(await screen.findByRole("button", { name: "Aprovar e publicar" }));
  expect(await screen.findByText(/Não foi possível aprovar/)).toBeInTheDocument();
  expect(screen.getByText("Tema 8")).toBeInTheDocument();
});

it("rejeitar pede confirmação e manda para o servidor", async () => {
  const f = servidor([peca(9)]);
  render(<Tela />);
  await userEvent.click(await screen.findByRole("button", { name: "Rejeitar" }));
  const dialogo = await screen.findByRole("dialog");
  await userEvent.click(within(dialogo).getByRole("button", { name: "Rejeitar" }));
  await waitFor(() => expect(screen.queryByText("Tema 9")).not.toBeInTheDocument());
  expect(chamadas(f, "/api/approvals/9/reject", "POST")).toHaveLength(1);
});

it("rejeitar com motivo manda o motivo junto", async () => {
  const f = servidor([peca(7)]);
  render(<Tela />);
  await userEvent.click(await screen.findByRole("button", { name: "Rejeitar" }));
  const dialogo = await screen.findByRole("dialog");
  await userEvent.type(within(dialogo).getByRole("textbox"), "Tom muito formal");
  await userEvent.click(within(dialogo).getByRole("button", { name: "Rejeitar" }));
  await waitFor(() => expect(screen.queryByText("Tema 7")).not.toBeInTheDocument());
  const [, init] = chamadas(f, "/api/approvals/7/reject", "POST")[0];
  expect(JSON.parse(String(init?.body))).toEqual({ motivo: "Tom muito formal" });
});

it("visualizar/editar salva tema e texto pelo PATCH e atualiza o card", async () => {
  const f = servidor([peca(4)], (u, i) => (i?.method === "PATCH"
    ? json({ ok: true, approval: { ...peca(4), ...JSON.parse(String(i.body)) } })
    : undefined));
  render(<Tela />);
  await userEvent.click(await screen.findByRole("button", { name: /Visualizar \/ editar/ }));
  const salvar = screen.getByRole("button", { name: /Salvar/ });
  expect(salvar).toBeDisabled(); // nada mudou ainda
  const tema = screen.getByLabelText("Tema");
  await userEvent.clear(tema);
  await userEvent.type(tema, "Tema novo");
  await userEvent.click(salvar);
  expect(await screen.findByText("✅ Alterações salvas.")).toBeInTheDocument();
  const patch = chamadas(f, "/api/approvals/4", "PATCH");
  expect(patch).toHaveLength(1);
  expect(JSON.parse(String((patch[0][1] as RequestInit).body))).toEqual({ keyword: "Tema novo", preview_text: "Texto 4" });
  await userEvent.click(screen.getByRole("button", { name: "Fechar" }));
  expect(screen.getByText("Tema novo")).toBeInTheDocument();
});

it("/aprovar junta a revisão do rascunho e a fila na mesma tela", async () => {
  servidor([peca(5)]);
  const { default: Pagina } = await import("@/app/(dash)/aprovar/page");
  render(<ToastProvider><DialogoGlobal /><Pagina /></ToastProvider>);
  expect(screen.getByRole("heading", { name: "Studio approve" })).toBeInTheDocument();
  expect(await screen.findByText("Tema 5")).toBeInTheDocument();
  expect(document.getElementById("fila")).not.toBeNull();
});
