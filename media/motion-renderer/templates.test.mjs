import test from "node:test";
import assert from "node:assert/strict";
import { buildCardHtml, SUPPORTED_TEMPLATES } from "./templates.mjs";

test("renderiza todos os 6 templates core sem erro e com disparo __MIRA_START__", () => {
  for (const tpl of SUPPORTED_TEMPLATES) {
    const html = buildCardHtml({
      template: tpl,
      title: "Título Teste",
      subtitle: "Subtítulo",
      core: "REACHYN",
      items: ["Item A", "Item B", "Item C"],
      aspect: "9:16",
      theme: { bg: "#0a192f", primary: "#1e293b", accent: "#f97316", text: "#ffffff" },
    });
    assert.match(html, /window\.__MIRA_START__/);
    assert.match(html, /width: 1080px; height: 1920px/);
    assert.match(html, /#0A192F/);
  }
});

test("escapa HTML/script para impedir XSS e rejeita template desconhecido", () => {
  const html = buildCardHtml({
    template: "card_capa",
    title: "<script>alert(1)</script>",
    aspect: "16:9",
  });
  assert.doesNotMatch(html, /<script>alert\(1\)<\/script>/);
  assert.match(html, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
  assert.match(html, /width: 1920px; height: 1080px/);

  assert.throws(() => buildCardHtml({ template: "invalido" }), /não suportado/);
});

test("renderiza assinatura visual de marca quando informada e ignora inválida", () => {
  const diag = buildCardHtml({
    template: "card_capa",
    title: "Marca",
    aspect: "9:16",
    assinatura_visual: "faixa_diagonal",
  });
  assert.match(diag, /class="brand-sig sig-diagonal"/);

  const topo = buildCardHtml({
    template: "card_minimal",
    title: "Topo",
    aspect: "16:9",
    signature: "barra_topo",
  });
  assert.match(topo, /class="brand-sig sig-top"/);

  const mold = buildCardHtml({
    template: "card_boneco_3d",
    title: "Moldura",
    aspect: "9:16",
    signature: "moldura_editorial",
  });
  assert.match(mold, /class="brand-sig sig-frame"/);

  const nenhuma = buildCardHtml({
    template: "card_capa",
    title: "Sem",
    aspect: "9:16",
    signature: "invalida",
  });
  assert.doesNotMatch(nenhuma, /brand-sig sig-/);
});
