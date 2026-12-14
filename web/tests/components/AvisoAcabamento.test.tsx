import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";
const { sfetch } = vi.hoisted(() => ({ sfetch: vi.fn() }));
vi.mock("@/lib/api", () => ({ sfetch }));
import { AvisoAcabamento, textoAcabamento } from "@/components/AvisoAcabamento";

describe("AvisoAcabamento", () => {
  it("sem pendente nem aviso não mostra nada", () => {
    expect(textoAcabamento({})).toBeNull();
    expect(textoAcabamento({ pendente: [], aviso: null })).toBeNull();
    const { container } = render(<AvisoAcabamento item={{ pendente: null }} />);
    expect(container).toBeEmptyDOMElement();
  });

  it("com pendente mostra o selo, a etapa e o texto do aviso", () => {
    render(<AvisoAcabamento item={{ pendente: ["audio", "acabamento"], aviso: "A música não terminou; a mídia original foi mantida." }} />);
    const s = screen.getByRole("status");
    expect(s).toHaveTextContent("Acabamento pendente — o arquivo original está salvo.");
    expect(s).toHaveTextContent("corte da música e acabamento");
    expect(s).toHaveTextContent("A música não terminou");
  });
});

describe("AvisoAcabamento: refazer só o acabamento", () => {
  const item = { id: "m1", kind: "video", url: "https://s3.exemplo.test/orig.mp4", draft_id: 7, pendente: ["acabamento"], aviso: "O acabamento não terminou." };
  const resposta = (status: number, corpo: unknown = {}) => ({ ok: status >= 200 && status < 300, status, json: async () => corpo }) as Response;

  beforeEach(() => { sfetch.mockReset(); });

  it("mostra a prévia do original só ao abrir e usa o player certo", async () => {
    render(<AvisoAcabamento item={item} />);
    expect(document.querySelector("video")).toBeNull();
    await userEvent.click(screen.getByRole("button", { name: "Ver o original" }));
    expect(document.querySelector("video")).toHaveAttribute("src", item.url);
  });

  it("clicar envia só draft_id e id, entra em andamento e avisa a lista", async () => {
    sfetch.mockResolvedValue(resposta(202, { ok: true }));
    const aoAtualizar = vi.fn();
    render(<AvisoAcabamento item={item} aoAtualizar={aoAtualizar} />);
    await userEvent.click(screen.getByRole("button", { name: "Refazer só o acabamento" }));
    expect(sfetch).toHaveBeenCalledWith("/api/media/refazer-acabamento", expect.objectContaining({ method: "POST", body: JSON.stringify({ draft_id: 7, id: "m1" }) }));
    expect(await screen.findByRole("button", { name: "Refazendo o acabamento…" })).toBeDisabled();
    expect(aoAtualizar).toHaveBeenCalled();
  });

  it("409 (já em andamento) só acompanha, sem erro", async () => {
    sfetch.mockResolvedValue(resposta(409, { andamento: true }));
    render(<AvisoAcabamento item={item} aoAtualizar={() => {}} />);
    await userEvent.click(screen.getByRole("button", { name: "Refazer só o acabamento" }));
    expect(await screen.findByRole("button", { name: "Refazendo o acabamento…" })).toBeDisabled();
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("erro 5xx e falha de rede mostram mensagem e liberam o botão", async () => {
    sfetch.mockResolvedValueOnce(resposta(503));
    render(<AvisoAcabamento item={item} />);
    await userEvent.click(screen.getByRole("button", { name: "Refazer só o acabamento" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("O servidor não respondeu agora");
    expect(screen.getByRole("button", { name: "Refazer só o acabamento" })).toBeEnabled();

    sfetch.mockRejectedValueOnce(new TypeError("Failed to fetch"));
    await userEvent.click(screen.getByRole("button", { name: "Refazer só o acabamento" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Sem conexão");
  });

  it("item vindo da lista como refazendo já abre em andamento", () => {
    render(<AvisoAcabamento item={{ ...item, refazendo: true }} />);
    expect(screen.getByRole("button", { name: "Refazendo o acabamento…" })).toBeDisabled();
  });

  it("sem id ou rascunho não oferece o botão", () => {
    render(<AvisoAcabamento item={{ ...item, draft_id: null }} />);
    expect(screen.queryByRole("button", { name: "Refazer só o acabamento" })).toBeNull();
  });
});
