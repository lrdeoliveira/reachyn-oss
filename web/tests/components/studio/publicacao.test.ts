import { describe, expect, it, vi } from "vitest";
import { consultarEnvioIncerto, estadoCompleto, outraTentativa, esperaDaConsulta, destinosDaSelecao, foiEntregue, lerAlvoReddit, lerEntregas, perfisPadrao, planoDeEnvio, resumoPublicacao } from "@/components/studio/publicacao";

const ok = (corpo: object) => ({ status: 200, corpo: { ok: true, ...corpo } });
const perfil = (id: string, is_default = false) => ({ id, name: id, is_default, accounts: [] });

describe("regras da publicação do Estúdio", () => {
  it("perfis por padrão: só os principais; sem principal, o primeiro; sem perfis, nenhum", () => {
    expect(perfisPadrao([perfil("a"), perfil("b", true), perfil("c", true)])).toEqual(["b", "c"]);
    expect(perfisPadrao([perfil("a"), perfil("b")])).toEqual(["a"]);
    expect(perfisPadrao([])).toEqual([]);
  });

  it("só diz Publicado quando todas as redes foram", () => {
    expect(resumoPublicacao([{ platform: "x", ok: true }, { platform: "linkedin", ok: true, skipped: true, profile: "Loja" }]))
      .toBe("🚀 Publicado: x ✅  Loja · linkedin ✅ (já estava no ar)");
    expect(resumoPublicacao([{ platform: "x", ok: true }, { platform: "reddit", ok: false, detail: "banido" }]))
      .toBe("⚠️ Publicado em parte: x ✅  reddit ❌ (banido) — publique de novo para tentar só as que falharam.");
    expect(resumoPublicacao([{ platform: "x", ok: false }])).toBe("❌ Não publicou: x ❌");
    expect(resumoPublicacao([])).toBe("❌ Não publicou: nenhuma rede elegível");
  });

  it("alvo do Reddit lembrado: separa r/ e u/; valor antigo sem prefixo fica sem alvo (a tela mantém r/)", () => {
    expect(lerAlvoReddit("u/RedFox")).toEqual({ alvo: "u", nome: "RedFox" });
    expect(lerAlvoReddit(" R/brasil ")).toEqual({ alvo: "r", nome: "brasil" });
    expect(lerAlvoReddit("brasil")).toEqual({ alvo: null, nome: "brasil" });
  });
});

describe("destinos: perfil + rede", () => {
  const conta = (platform: string) => ({ platform, name: platform });
  const A = { id: "1", name: "Perfil A", is_default: true, accounts: [conta("instagram"), conta("linkedin")] };
  const B = { id: "2", name: "Perfil B", is_default: false, accounts: [conta("instagram")] };

  it("destinos = perfis marcados × redes marcadas que o perfil tem conectadas", () => {
    expect(destinosDaSelecao([A, B], ["1", "2"], ["instagram", "linkedin"]).map((d) => `${d.profile}:${d.platform}`))
      .toEqual(["Perfil A:instagram", "Perfil A:linkedin", "Perfil B:instagram"]);
    expect(destinosDaSelecao([A, B], ["2"], ["linkedin"])).toEqual([]);
  });

  it("Instagram entregue no perfil A NÃO bloqueia o primeiro envio ao perfil B", () => {
    const entregas = [{ profile_id: 1, profile: "Perfil A", platform: "instagram" }];
    const destinos = destinosDaSelecao([A, B], ["1", "2"], ["instagram"]);
    const plano = planoDeEnvio(destinos, entregas, false);
    expect(plano.pendentes.map((d) => d.profile)).toEqual(["Perfil B"]);
    expect(plano.atendidos.map((d) => d.profile)).toEqual(["Perfil A"]);
    expect(plano.enviar.map((d) => d.profile)).toEqual(["Perfil B"]); // o botão fica habilitado, só com o B
    expect(plano.republishDestinos).toEqual([]);
  });

  it("marcar 'publicar de novo' autoriza SÓ os destinos já atendidos — nunca o pendente", () => {
    const entregas = [{ profile_id: 1, platform: "instagram" }];
    const destinos = destinosDaSelecao([A, B], ["1", "2"], ["instagram"]);
    const plano = planoDeEnvio(destinos, entregas, true);
    expect(plano.republishDestinos).toEqual([{ profile_id: 1, platform: "instagram" }]);
    expect(plano.enviar.map((d) => d.profile)).toEqual(["Perfil B", "Perfil A"]);
  });

  it("selecionando só o perfil já atendido, nada a enviar sem a autorização", () => {
    const destinos = destinosDaSelecao([A, B], ["1"], ["instagram"]);
    expect(planoDeEnvio(destinos, [{ profile_id: 1, platform: "instagram" }], false).enviar).toEqual([]);
  });

  it("renomear o perfil não perde a entrega (vale o id); registro antigo sem id vale pelo nome", () => {
    const renomeado = { ...A, name: "Outro nome" };
    const d = destinosDaSelecao([renomeado], ["1"], ["instagram"])[0];
    expect(foiEntregue(d, [{ profile_id: 1, profile: "Perfil A", platform: "instagram" }])).toBe(true);
    expect(foiEntregue(d, [{ profile_id: null, profile: "Outro nome", platform: "instagram" }])).toBe(true);
    expect(foiEntregue(d, [{ profile_id: null, profile: "Perfil A", platform: "instagram" }])).toBe(false);
    expect(foiEntregue(d, [{ profile_id: 2, platform: "instagram" }])).toBe(false); // entrega de outro perfil
  });

  it("lerEntregas ignora lixo", () => {
    expect(lerEntregas(null)).toEqual([]);
    expect(lerEntregas([{ platform: "x", profile_id: 1 }, 3, { nada: 1 }])).toEqual([{ platform: "x", profile_id: 1 }]);
  });
});

describe("envio com resposta perdida", () => {
  const sem = () => Promise.resolve();
  const agora = Date.parse("2026-12-13T12:00:00Z");

  it("servidor ainda publicando: acompanha, não oferece nova tentativa", async () => {
    const r = await consultarEnvioIncerto(async () => ok({ publish: { state: "running" } }), sem, agora);
    expect(r.desfecho).toBe("andamento");
  });

  it("já terminou desta tentativa: devolve o desfecho", async () => {
    const r = await consultarEnvioIncerto(async () => ok({ publish: { state: "done", finished_at: "2026-12-13T12:00:05Z" } }), sem, agora);
    expect(r.desfecho).toBe("concluida");
  });

  it("resultado velho de rodada anterior não conta como desta tentativa", async () => {
    const r = await consultarEnvioIncerto(async () => ok({ publish: { state: "done", finished_at: "2026-12-13T09:00:00Z" } }), sem, agora);
    expect(r.desfecho).toBe("nao-saiu");
  });

  it("servidor nunca recebeu: nao-saiu", async () => {
    expect((await consultarEnvioIncerto(async () => ok({ publish: null }), sem, agora)).desfecho).toBe("nao-saiu");
  });

  it("não consegue nem consultar: tenta de novo e, no fim, não afirma nada", async () => {
    const consultar = vi.fn().mockRejectedValue(new Error("offline"));
    const r = await consultarEnvioIncerto(consultar, sem, agora, undefined, 3, 1);
    expect(r.desfecho).toBe("sem-resposta");
    expect(consultar).toHaveBeenCalledTimes(3);
  });

  it("429 e 503 na consulta não viram 'nada foi publicado': sem confirmação, não afirma nada", async () => {
    for (const status of [429, 503]) {
      const consultar = vi.fn().mockResolvedValue({ status, corpo: { ok: false, publish: null } });
      const r = await consultarEnvioIncerto(consultar, sem, agora, "t-0001-abcd", 3, 1);
      expect(r.desfecho).toBe("sem-resposta");
      expect(consultar).toHaveBeenCalledTimes(3);
    }
  });

  it("depois de um 503, a consulta que volta 200 decide", async () => {
    const consultar = vi.fn()
      .mockResolvedValueOnce({ status: 503, corpo: null })
      .mockResolvedValueOnce(ok({ publish: { state: "done", attempt_id: "t-0001-abcd", finished_at: "2026-12-13T09:00:00Z" } }));
    // id desta tentativa manda, mesmo com relógio estranho
    expect((await consultarEnvioIncerto(consultar, sem, agora, "t-0001-abcd", 3, 1)).desfecho).toBe("concluida");
  });

  it("desfecho de OUTRA tentativa não é desta: nao-saiu", async () => {
    const r = await consultarEnvioIncerto(async () => ok({ publish: { state: "done", attempt_id: "t-9999-zzzz", finished_at: "2026-12-13T12:00:05Z" } }), sem, agora, "t-0001-abcd");
    expect(r.desfecho).toBe("nao-saiu");
  });

  it("espera cresce a cada consulta e dobra no 429, com teto", () => {
    expect(esperaDaConsulta(0, 503)).toBe(2000);
    expect(esperaDaConsulta(1, 503)).toBe(4000);
    expect(esperaDaConsulta(1, 429)).toBe(8000);
    expect(esperaDaConsulta(9, 429)).toBe(30000);
  });

  it("200 com corpo incompleto não vira 'nada foi publicado' (revisão 6, achado 05)", async () => {
    for (const corpo of [{}, { ok: true }, { publish: null }, { ok: true, publish: "x" }]) {
      const consultar = vi.fn().mockResolvedValue({ status: 200, corpo });
      const r = await consultarEnvioIncerto(consultar, sem, agora, "t-0001-abcd", 2, 1);
      expect(r.desfecho).toBe("sem-resposta");
    }
    expect(estadoCompleto({ ok: true, publish: null })).toBe(true);
  });

  it("publicação em andamento de OUTRA tentativa não é acompanhada como esta (achado 06)", async () => {
    const r = await consultarEnvioIncerto(async () => ok({ publish: { state: "running", attempt_id: "t-9999-zzzz" } }), sem, agora, "t-0001-abcd");
    expect(r.desfecho).toBe("outra");
    expect(outraTentativa({ attempt_id: "t-0001-abcd" }, "t-0001-abcd")).toBe(false);
    expect(outraTentativa({ attempt_id: null }, "t-0001-abcd")).toBe(false); // registro antigo/agendamento
    expect(outraTentativa({ attempt_id: "t-9999-zzzz", state: "done" }, "t-0001-abcd")).toBe(true);
  });

  it("a consulta volta na 2ª tentativa", async () => {
    const consultar = vi.fn().mockRejectedValueOnce(new Error("offline")).mockResolvedValueOnce(ok({ publish: { state: "running" } }));
    expect((await consultarEnvioIncerto(consultar, sem, agora, undefined, 3, 1)).desfecho).toBe("andamento");
  });
});
