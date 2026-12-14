import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, expect, it, vi } from "vitest";
import { PilotoAutomatico } from "@/components/piloto/PilotoAutomatico";
import { ToastProvider } from "@/components/ui/Toast";
import { DialogoGlobal } from "@/components/ui/Dialogo";
import { avisoDoRodizio, comVariacaoNova, indiceDaSemana, rodizioDaTela, segundaDaSemana, semVariacao } from "@/components/piloto/variacoes";
import type { Piloto, Semana } from "@/components/piloto/tipos";

// Variações da semana do piloto: abas, até 4, duplicar, remover, aviso de semana atual e próxima, e
// o piloto novo sem nenhum dia marcado.

const json = (d: unknown, status = 200) => new Response(JSON.stringify(d), { status, headers: { "Content-Type": "application/json" } });
const PERFIS = [{ id: 1, name: "Canal", is_default: true }];
const dia = (estilo = "formato-vox") => ({ estilo, legendas: true, musica: false, narracao: true, idioma: "pt-BR" as const });

function piloto(extra: Partial<Piloto["config"]> = {}): Piloto {
  return {
    id: 7, nome: "Canal", assunto: "tecnologia", ativo: false, estilos_faltando: [], videos_por_semana: 2, formatos: ["9:16"], profile_ids: [1],
    teto_semanal: 0, gasto_semana: 0, config: { ...extra }, aviso: null, estoque_dias: 0, estoque_baixo: false, estoque_minimo_dias: 3, esperando: 0, rodadas: [],
  } as Piloto;
}

let salvo: Record<string, unknown> | null = null;
function servidor(pilotos: Piloto[]) {
  salvo = null;
  vi.spyOn(globalThis, "fetch").mockImplementation(async (u, init) => {
    const url = String(u);
    if (url.endsWith("/api/piloto") && init?.method === "POST") {
      salvo = JSON.parse(String(init.body)) as Record<string, unknown>;
      return json({ ok: true, afetadas: [], versao: "v", piloto: piloto() });
    }
    if (url.endsWith("/api/piloto")) return json({ ok: true, ligado_no_servidor: true, pilotos, perfis: PERFIS });
    return json({ ok: true, itens: [], estilos: [], grupos: [], models: [] });
  });
}
const Tela = () => <ToastProvider><DialogoGlobal /><PilotoAutomatico /></ToastProvider>;
const lista = () => within(screen.getByRole("tablist", { name: "Variações da semana" }));
const abas = () => lista().getAllByRole("tab").map((a) => a.textContent);
const chipsDeDia = () => ["Segunda", "Terça", "Quarta", "Quinta", "Sexta", "Sábado", "Domingo"].map((n) => screen.getByRole("button", { name: n }));

beforeEach(() => { vi.restoreAllMocks(); });

it("piloto novo nasce com nenhum dia marcado e bloqueia salvar", async () => {
  servidor([]);
  render(<Tela />);
  await screen.findByText(/Padrão da semana/);
  const chips = chipsDeDia();
  expect(chips.map((c) => c.getAttribute("aria-pressed"))).toEqual(Array(7).fill("false"));
  expect(screen.getAllByText("Marque ao menos um dia.").length).toBeGreaterThan(0);
  expect(abas()).toEqual(["Semana A"]);
  await userEvent.click(screen.getByRole("button", { name: /Criar o piloto/ }));
  expect(await screen.findAllByText("Marque ao menos um dia.")).not.toHaveLength(0);
  expect(salvo).toBeNull(); // nada foi enviado ao servidor
});

it("+ Variação cria semanas vazias até a quarta e o botão some", async () => {
  servidor([]);
  render(<Tela />);
  await screen.findByText(/Padrão da semana/);
  const mais = () => screen.queryByRole("button", { name: /\+?\s*Variação/ });
  for (const esperado of [["Semana A", "Semana B"], ["Semana A", "Semana B", "Semana C"], ["Semana A", "Semana B", "Semana C", "Semana D"]]) {
    await userEvent.click(mais()!);
    expect(abas()).toEqual(esperado);
    // A variação nova nasce aberta e vazia.
    expect(lista().getByRole("tab", { selected: true }).textContent).toBe(esperado[esperado.length - 1]);
    expect(chipsDeDia().every((c) => c.getAttribute("aria-pressed") === "false")).toBe(true);
  }
  expect(mais()).not.toBeInTheDocument();
  expect(screen.queryByRole("button", { name: /Duplicar esta/ })).not.toBeInTheDocument();
});

it("duplicar copia os dias da semana aberta; remover pede confirmação e não deixa tirar a última", async () => {
  servidor([]);
  render(<Tela />);
  await screen.findByText(/Padrão da semana/);
  await userEvent.click(screen.getByRole("button", { name: "Segunda" }));
  await userEvent.click(screen.getByRole("button", { name: "Quarta" }));
  await userEvent.click(screen.getByRole("button", { name: /Duplicar esta/ }));
  expect(abas()).toEqual(["Semana A", "Semana B"]);
  expect(lista().getByRole("tab", { selected: true }).textContent).toBe("Semana B");
  expect(chipsDeDia().map((c) => c.getAttribute("aria-pressed"))).toEqual(["true", "false", "true", "false", "false", "false", "false"]);
  // Mexer na cópia não mexe na original.
  await userEvent.click(screen.getByRole("button", { name: "Segunda" }));
  await userEvent.click(lista().getByRole("tab", { name: "Semana A" }));
  expect(chipsDeDia()[0].getAttribute("aria-pressed")).toBe("true");

  // Remover: cancelar mantém; confirmar tira a aba aberta.
  await userEvent.click(screen.getByRole("button", { name: /Remover/ }));
  const dialogo = await screen.findByRole("dialog");
  expect(dialogo).toHaveTextContent(/Remover a Semana A\?/);
  await userEvent.click(within(dialogo).getByRole("button", { name: /Cancelar/ }));
  expect(abas()).toEqual(["Semana A", "Semana B"]);
  await userEvent.click(screen.getByRole("button", { name: /Remover/ }));
  await userEvent.click(within(await screen.findByRole("dialog")).getByRole("button", { name: "Remover" }));
  await waitFor(() => expect(abas()).toEqual(["Semana A"]));
  expect(screen.getByRole("button", { name: /Remover/ })).toBeDisabled(); // a última não sai
});

it("mostra qual semana vale agora e qual vale na próxima, com o rodízio salvo", async () => {
  // Piloto salvo com duas semanas e âncora 5 semanas atrás: o índice vem de contar semanas desde a âncora.
  const agora = new Date();
  const inicio = new Date(`${segundaDaSemana(agora)}T00:00:00Z`);
  inicio.setUTCDate(inicio.getUTCDate() - 35);
  const duas: Semana[] = [{ 1: dia() }, { 3: dia() }];
  servidor([piloto({ semanas: duas, semana: duas[0], semanas_inicio: inicio.toISOString().slice(0, 10) })]);
  render(<Tela />);
  expect(await screen.findByText(/Esta semana usa a Semana B · a próxima usa a Semana A/)).toBeInTheDocument(); // 5 semanas, módulo 2 = B
  expect(screen.getByText(/revezam na ordem das abas, de segunda a domingo/)).toBeInTheDocument();
  // Adicionar uma variação reinicia o rodízio (como o servidor ao salvar com outra quantidade).
  await userEvent.click(screen.getByRole("button", { name: /\+?\s*Variação/ }));
  expect(screen.getByText(/Esta semana usa a Semana A · a próxima usa a Semana B/)).toBeInTheDocument();
});

it("salva a lista de variações em config.semanas e exige dias em todas", async () => {
  const duas: Semana[] = [{ 1: dia() }, { 3: dia() }];
  servidor([piloto({ semanas: duas, semana: duas[0], semanas_inicio: "2026-12-14" })]);
  render(<Tela />);
  await screen.findByText(/Esta semana usa a/);
  await userEvent.click(screen.getByRole("button", { name: /\+?\s*Variação/ })); // Semana C vazia
  await userEvent.click(screen.getByRole("button", { name: /Salvar alterações/ }));
  expect(await screen.findAllByText("Marque ao menos um dia na Semana C.")).not.toHaveLength(0);
  expect(salvo).toBeNull();
  // Tira a C vazia e duplica a B no lugar: agora todas têm dia.
  await userEvent.click(screen.getByRole("button", { name: /Remover/ }));
  await userEvent.click(within(await screen.findByRole("dialog")).getByRole("button", { name: "Remover" }));
  await waitFor(() => expect(abas()).toEqual(["Semana A", "Semana B"]));
  await userEvent.click(screen.getByRole("button", { name: /Duplicar esta/ }));
  await userEvent.click(screen.getByRole("button", { name: /Salvar alterações/ }));
  await waitFor(() => expect(salvo).not.toBeNull());
  const cfg = (salvo as { config: { semanas: Record<string, unknown>[]; semana?: unknown }; videos_por_semana: number }).config;
  expect(cfg.semanas.map((s) => Object.keys(s))).toEqual([["1"], ["3"], ["3"]]);
  expect(cfg.semana).toBeUndefined();
});

it("rodízio: índice por semana do calendário em São Paulo", () => {
  const sp = (q: string) => new Date(`${q}-03:00`);
  expect(indiceDaSemana("2026-12-14", 1, sp("2027-05-01T10:00:00"))).toBe(0);
  expect([0, 7, 14, 21, 28].map((d) => indiceDaSemana("2026-12-14", 2, new Date(sp("2026-12-14T09:00:00").getTime() + d * 86400000)))).toEqual([0, 1, 0, 1, 0]);
  expect(indiceDaSemana("2026-12-14", 2, sp("2026-12-20T23:59:00"))).toBe(0); // domingo ainda é a mesma semana
  expect(indiceDaSemana("2026-12-14", 2, sp("2026-12-21T00:00:00"))).toBe(1); // segunda troca
  expect(indiceDaSemana("2026-12-14", 2, new Date("2026-12-21T02:59:00Z"))).toBe(0); // 23:59 de domingo em São Paulo
  expect(indiceDaSemana("2026-12-14", 2, new Date("2026-12-21T03:00:00Z"))).toBe(1);
  expect([0, 1, 2, 3, 4, 5, 6].map((k) => indiceDaSemana("2026-12-14", 4, new Date(sp("2026-12-14T12:00:00").getTime() + k * 7 * 86400000)))).toEqual([0, 1, 2, 3, 0, 1, 2]);
  expect(indiceDaSemana("2026-12-14", 2, sp("2026-12-13T12:00:00"))).toBe(1); // antes da âncora
  expect(segundaDaSemana(sp("2026-12-20T23:59:00"))).toBe("2026-12-14");
  expect(rodizioDaTela("2026-12-14", 2, 2, sp("2026-12-21T12:00:00"))).toEqual({ atual: 1, proxima: 0 });
  expect(rodizioDaTela("2026-12-14", 2, 3, sp("2026-12-21T12:00:00"))).toEqual({ atual: 0, proxima: 1 }); // quantidade mudou: recomeça na A
  expect(avisoDoRodizio(0, 1)).toBe("Esta semana usa a Semana A · a próxima usa a Semana B");
});

it("lista de variações: limite de 4, cópia independente e a última nunca sai", () => {
  let l: Semana[] = [{ 1: dia() }];
  l = comVariacaoNova(l, 0);
  l[1][1].estilo = "outro";
  expect(l[0][1].estilo).toBe("formato-vox");
  l = comVariacaoNova(comVariacaoNova(l));
  expect(l).toHaveLength(4);
  expect(comVariacaoNova(l)).toBe(l); // no limite não muda
  expect(semVariacao(l, 1)).toHaveLength(3);
  expect(semVariacao([{}], 0)).toHaveLength(1);
});
