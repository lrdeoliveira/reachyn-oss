import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, expect, it, vi } from "vitest";
import { JobCenterProvider, JobsBell, useJobs } from "@/lib/jobs";
import { ToastProvider } from "@/components/ui/Toast";
import { DialogoGlobal } from "@/components/ui/Dialogo";

function Disparar() {
  const { registerJob } = useJobs();
  return <button onClick={() => registerJob({ type: "draft-media", label: "🎬 Vídeo — raposa", href: "/video", draftId: 569, baseline: 0 })}>disparar</button>;
}
function Tela() {
  return <ToastProvider><JobCenterProvider><DialogoGlobal /><Disparar /><JobsBell /></JobCenterProvider></ToastProvider>;
}

beforeEach(() => { window.localStorage.clear(); vi.restoreAllMocks(); });

it("cancelar uma tarefa em andamento pede confirmação, avisa o servidor e marca como cancelada", async () => {
  const f = vi.spyOn(globalThis, "fetch").mockResolvedValue(new Response(JSON.stringify({ ok: true, cancelados: [569] }), { status: 200, headers: { "Content-Type": "application/json" } }));
  render(<Tela />);
  await userEvent.click(screen.getByText("disparar"));
  await userEvent.click(screen.getByRole("button", { name: "Central de tarefas" }));
  expect(screen.getByText(/gerando…/)).toBeInTheDocument();

  await userEvent.click(screen.getByRole("button", { name: "Cancelar" }));
  // Voltar não cancela nada
  await userEvent.click(await screen.findByRole("button", { name: "Voltar" }));
  expect(f.mock.calls.filter(([u]) => String(u).includes("/api/generation/cancel"))).toHaveLength(0);

  await userEvent.click(screen.getByRole("button", { name: "Cancelar a tarefa em andamento" }));
  await userEvent.click(await screen.findByRole("button", { name: "Cancelar tarefa" }));
  await waitFor(() => expect(screen.getByText("cancelada")).toBeInTheDocument());
  const chamada = f.mock.calls.find(([u]) => String(u).includes("/api/generation/cancel"));
  expect(JSON.parse(String((chamada?.[1] as RequestInit).body))).toEqual({ draftIds: [569] });
  expect(screen.queryByRole("button", { name: "Cancelar" })).not.toBeInTheDocument();
});

it("se o servidor recusar, a tarefa continua em andamento", async () => {
  vi.spyOn(globalThis, "fetch").mockResolvedValue(new Response("{}", { status: 500 }));
  render(<Tela />);
  await userEvent.click(screen.getByText("disparar"));
  await userEvent.click(screen.getByRole("button", { name: "Central de tarefas" }));
  await userEvent.click(screen.getByRole("button", { name: "Cancelar" }));
  await userEvent.click(await screen.findByRole("button", { name: "Cancelar tarefa" }));
  await waitFor(() => expect(screen.getByText(/Não foi possível cancelar/)).toBeInTheDocument());
  expect(screen.getByText(/gerando…/)).toBeInTheDocument();
});
