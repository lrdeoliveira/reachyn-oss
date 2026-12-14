import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, expect, it, vi } from "vitest";
import { DialogoGlobal } from "@/components/ui/Dialogo";
import { enviarComConfirmacaoDeConta, textoDaTroca, type TrocaDeConta } from "@/lib/contaTrocada";

// C5 (revisão 9): troca de conta no Histórico. O diálogo mostra a conta anterior e a nova; a
// confirmação manda o id exato da conta nova; se a conta virou outra, o diálogo reabre com a nova.

const json = (d: unknown, status = 200) => new Response(JSON.stringify(d), { status, headers: { "Content-Type": "application/json" } });
const troca = (nova: string, nome = ""): TrocaDeConta => ({ platform: "instagram", profile_id: 1, profile: "Canal 1", conta_anterior: "conta-A", conta_nova: nova, conta_nova_nome: nome });
const pedido = (...contas: TrocaDeConta[]) => json({ ok: false, precisa_confirmar_conta: true, contas }, 422);

beforeEach(() => { vi.restoreAllMocks(); });

it("o texto mostra a conta anterior e a nova com o nome resolvido", () => {
  const t = textoDaTroca([troca("conta-B", "Loja B")]);
  expect(t).toContain("Instagram · Canal 1");
  expect(t).toContain("Antes: conta-A");
  expect(t).toContain("Agora: Loja B (conta-B)");
});

it("troca A→B: pergunta, e a confirmação manda o id exato da conta nova", async () => {
  const chamar = vi.fn()
    .mockResolvedValueOnce(pedido(troca("conta-B", "Loja B")))
    .mockResolvedValueOnce(json({ ok: true, reposted_ok: 1 }));
  const pedir = vi.fn().mockResolvedValue(true);
  const res = await enviarComConfirmacaoDeConta(chamar, pedir);
  expect(pedir).toHaveBeenCalledTimes(1);
  expect(chamar).toHaveBeenNthCalledWith(1, {});
  expect(chamar).toHaveBeenNthCalledWith(2, { confirmar_conta: "conta-B" });
  expect(res.d.ok).toBe(true);
});

it("a conta virou C com o diálogo aberto: pergunta de novo, agora com C", async () => {
  const chamar = vi.fn()
    .mockResolvedValueOnce(pedido(troca("conta-B")))
    .mockResolvedValueOnce(pedido(troca("conta-C")))
    .mockResolvedValueOnce(json({ ok: true }));
  const pedir = vi.fn().mockResolvedValue(true);
  await enviarComConfirmacaoDeConta(chamar, pedir);
  expect(pedir).toHaveBeenCalledTimes(2);
  expect(pedir.mock.calls[1][0][0].conta_nova).toBe("conta-C");
  expect(chamar).toHaveBeenLastCalledWith({ confirmar_conta: "conta-C" });
});

it("recusar o diálogo não envia nada", async () => {
  const chamar = vi.fn().mockResolvedValueOnce(pedido(troca("conta-B")));
  const res = await enviarComConfirmacaoDeConta(chamar, vi.fn().mockResolvedValue(false));
  expect(res.cancelado).toBe(true);
  expect(chamar).toHaveBeenCalledTimes(1);
});

it("consulta de contas inconclusiva (503) volta sem diálogo e com a mensagem clara", async () => {
  const chamar = vi.fn().mockResolvedValueOnce(json({ ok: false, conta_inconclusiva: true, error: "Não deu para conferir a conta agora; tente de novo. Nada foi enviado." }, 503));
  const pedir = vi.fn();
  const res = await enviarComConfirmacaoDeConta(chamar, pedir);
  expect(pedir).not.toHaveBeenCalled();
  expect(res.r.status).toBe(503);
  expect(res.d.error).toMatch(/Não deu para conferir a conta agora/);
});

it("vários destinos trocados: manda a lista de ids", async () => {
  const chamar = vi.fn()
    .mockResolvedValueOnce(pedido(troca("conta-B"), { ...troca("conta-Z"), platform: "youtube" }))
    .mockResolvedValueOnce(json({ ok: true }));
  await enviarComConfirmacaoDeConta(chamar, vi.fn().mockResolvedValue(true));
  expect(chamar).toHaveBeenLastCalledWith({ confirmar_conta: ["conta-B", "conta-Z"] });
});

it("o diálogo de verdade (DialogoGlobal) mostra antes/agora e o botão confirma", async () => {
  const chamar = vi.fn()
    .mockResolvedValueOnce(pedido(troca("conta-B", "Loja B")))
    .mockResolvedValueOnce(json({ ok: true }));
  render(<DialogoGlobal />);
  const p = enviarComConfirmacaoDeConta(chamar);
  const dialogo = await screen.findByRole("dialog");
  expect(dialogo).toHaveTextContent("Antes: conta-A");
  expect(dialogo).toHaveTextContent("Agora: Loja B (conta-B)");
  await userEvent.click(screen.getByRole("button", { name: "Publicar na conta nova" }));
  const res = await p;
  await waitFor(() => expect(chamar).toHaveBeenCalledTimes(2));
  expect(res.cancelado).toBe(false);
});
