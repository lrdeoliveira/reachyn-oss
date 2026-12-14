import test from "node:test";
import assert from "node:assert/strict";
import { barrasDoGrafico, numeroDaBarra, textoDoValor, buildCena3dHtml, MODELOS_3D, normalizarCidade, rotasDoGlobo } from "./cenas3d.mjs";

const tema = { bg: "#0a192f", primary: "#1e293b", accent: "#f97316", text: "#ffffff" };

test("os três modelos 3D montam a página com a cena, o tempo controlado e as cores do canal", () => {
  const specs = {
    card_vidro_3d: { title: "Crescimento real", subtitle: "Sem gastar com anúncio" },
    card_globo_3d: { title: "Onde estamos", items: ["São Paulo > Lisboa", "Lisboa > Tóquio"] },
    card_grafico_3d: { title: "Vendas", items: ["Jan 12", "Fev 30", "Mar 45"] },
  };
  for (const tpl of MODELOS_3D) {
    const html = buildCena3dHtml({ template: tpl, aspect: "9:16", theme: tema, ...specs[tpl] });
    assert.match(html, /import \* as THREE from "\/three\.module\.js"/);
    assert.match(html, /window\.__MIRA_FRAME__/);
    assert.match(html, /window\.__MIRA_START__/);
    assert.match(html, /#0A192F/);
    assert.match(html, /width: 1080px; height: 1920px/);
  }
});

test("texto nunca vira HTML nem fecha o JSON da página", () => {
  const html = buildCena3dHtml({ template: "card_vidro_3d", title: "<script>alert(1)</script>", subtitle: "</script><img src=x>", aspect: "16:9", theme: tema });
  assert.doesNotMatch(html, /<script>alert\(1\)<\/script>/);
  assert.doesNotMatch(html, /<img src=x>/);
  const g = buildCena3dHtml({ template: "card_grafico_3d", title: "x", items: ["</script><b>1", "B 2"], aspect: "1:1", theme: tema });
  const json = g.match(/<script type="application\/json" id="dados">([^]*?)<\/script>/)[1];
  assert.doesNotMatch(json, /</);
  assert.equal(JSON.parse(json).barras[0].rotulo, "</script><b>");
});

test("globo: cidades por nome, apelido e sem acento; rota em sequência; cidade desconhecida é recusada", () => {
  assert.equal(normalizarCidade("São  Paulo"), "sao paulo");
  assert.equal(normalizarCidade("New York"), "nova york");
  const r = rotasDoGlobo(["SP > Lisbon", "Lisboa>Tóquio"]);
  assert.deepEqual(r.map(([a, b]) => [a.nome, b.nome]), [["SP", "Lisbon"], ["Lisboa", "Tóquio"]]);
  assert.equal(r[0][0].lat, -23.55);
  assert.deepEqual(rotasDoGlobo(["Rio", "Paris", "Dubai"]).map(([a, b]) => [a.nome, b.nome]), [["Rio", "Paris"], ["Paris", "Dubai"]]);
  assert.throws(() => rotasDoGlobo(["Atlântida > Lisboa"]), /fora da lista do globo: "Atlântida"/);
  assert.throws(() => rotasDoGlobo(["Lisboa"]), /de 1 a 4 rotas/);
  assert.throws(() => rotasDoGlobo(["Rio>Paris", "Paris>Roma", "Roma>Cairo", "Cairo>Dubai", "Dubai>Seul"]), /de 1 a 4 rotas/);
});

test("gráfico: número em qualquer lugar do item, vírgula decimal, porcentagem; limites", () => {
  assert.deepEqual(barrasDoGrafico(["Jan 12", "+120% Alcance", "3,5x Vendas"]), [
    { rotulo: "Jan", valor: 12, texto: "12" },
    { rotulo: "Alcance", valor: 120, texto: "+120%" },
    { rotulo: "Vendas", valor: 3.5, texto: "3,5x" },
  ]);
  // Ano + valor: o valor é o último número (defeito visto no 1º card de produção, 2026-12-13).
  assert.deepEqual(barrasDoGrafico(["2021 182", "2024 204"]).map((b) => [b.rotulo, b.valor]), [["2021", 182], ["2024", 204]]);
  assert.deepEqual(barrasDoGrafico(["Loja 1.200", "Site 2.500"]).map((b) => b.valor), [1200, 2500]);
  // Formatos da revisão de 2026-12-13: 1.234,56 virava NaN e 1k virava 1 na escala.
  assert.equal(numeroDaBarra("1.234,56"), 1234.56);
  assert.equal(numeroDaBarra("1,234.56"), 1234.56);
  assert.equal(numeroDaBarra("1.200"), 1200);
  assert.equal(numeroDaBarra("3,5x"), 3.5);
  assert.equal(numeroDaBarra("1k"), 1000);
  assert.equal(numeroDaBarra("2,5 mil"), 2500);
  assert.equal(numeroDaBarra("1,5 bi"), 1.5e9);
  assert.equal(numeroDaBarra("+120%"), 120);
  assert.deepEqual(barrasDoGrafico(["Loja 1k", "Site 2,5k", "App 1.234,56"]).map((b) => [b.valor, b.texto]), [[1000, "1k"], [2500, "2,5k"], [1234.56, "1.234,56"]]);
  assert.ok(Number.isNaN(numeroDaBarra("1.2.3,4,5")));
  // Valor longo não é cortado no meio: vira a forma compacta do próprio valor.
  assert.equal(textoDoValor("1.234.567,89", 1234567.89), "1.234.567,89"); // 12 caracteres: cabe inteiro
  assert.equal(textoDoValor("12.345.678,90", 12345678.9), "12,35 mi");
  assert.equal(textoDoValor("2.500.000.000", 2.5e9), "2,5 bi");
  assert.equal(textoDoValor("12.345.678,9%", 12345678.9), "12,35 mi%");
  assert.equal(textoDoValor("1.234,56", 1234.56), "1.234,56");
  assert.deepEqual(barrasDoGrafico(["Faturamento consolidado do grupo 12.345.678,90", "B 2"])[0], { rotulo: "Faturamento consolidado…", valor: 12345678.9, texto: "12,35 mi" });
  assert.throws(() => barrasDoGrafico(["A 1.2.3,4,5", "B 2"]), /número inválido/);
  assert.throws(() => barrasDoGrafico(["Só texto", "Mais texto"]), /barra sem número/);
  assert.throws(() => barrasDoGrafico(["A 1"]), /de 2 a 6 barras/);
  assert.throws(() => barrasDoGrafico(["A 0", "B 0"]), /diferente de zero/);
  // Negativo fica negativo (antes virava 0 com o rótulo dizendo -200).
  assert.deepEqual(barrasDoGrafico(["Lucro 300", "Prejuízo -200", "Queda -5"]).map((b) => b.valor), [300, -200, -5]);
  assert.deepEqual(barrasDoGrafico(["Jan -2", "Fev -8"]).map((b) => b.valor), [-2, -8]);
});

test("template desconhecido é recusado", () => {
  assert.throws(() => buildCena3dHtml({ template: "card_qualquer" }), /não suportado/);
});
