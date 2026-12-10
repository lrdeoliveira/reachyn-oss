import { readdirSync, readFileSync, statSync } from "node:fs";
import { join, relative } from "node:path";
import { describe, expect, it } from "vitest";

// 🧱 Guarda do padrão de interface. Lê o código das telas e reprova o que foge do padrão único de
// botões, chips e diálogos (app/globals.css). Não testa comportamento: impede que o app volte a
// ter 34 tamanhos de botão, dois "ligados" de cores diferentes e confirm() do navegador.

const RAIZ = join(__dirname, "..");
function arquivos(dir: string): string[] {
  return readdirSync(dir).flatMap((n) => {
    const p = join(dir, n);
    return statSync(p).isDirectory() ? arquivos(p) : /\.tsx?$/.test(n) ? [p] : [];
  });
}
const FONTES = [...arquivos(join(RAIZ, "app")), ...arquivos(join(RAIZ, "components")), ...arquivos(join(RAIZ, "lib"))]
  .map((p) => ({ nome: relative(RAIZ, p), texto: readFileSync(p, "utf8") }));
const linhas = (f: { nome: string; texto: string }, rx: RegExp) =>
  f.texto.split("\n").flatMap((l, i) => (rx.test(l) && !/^\s*(\/\/|\*|\/\*)/.test(l) ? [`${f.nome}:${i + 1}`] : []));

/** Abertura de cada <button …> (pode ocupar várias linhas), com o arquivo e a linha. */
function botoes() {
  const out: { onde: string; tag: string }[] = [];
  for (const f of FONTES) {
    const rx = /<button\b/g;
    let m: RegExpExecArray | null;
    while ((m = rx.exec(f.texto))) {
      let i = m.index, chaves = 0;
      for (; i < f.texto.length; i++) {
        const c = f.texto[i];
        if (c === "{") chaves++;
        else if (c === "}") chaves--;
        else if (c === ">" && chaves === 0 && f.texto[i - 1] !== "=") break;
      }
      out.push({ onde: `${f.nome}:${f.texto.slice(0, m.index).split("\n").length}`, tag: f.texto.slice(m.index, i + 1) });
    }
  }
  return out;
}

describe("padrão de interface", () => {
  it("nenhuma tela usa alert/confirm/prompt do navegador (use confirmar/pedirTexto e os avisos do app)", () => {
    const achados = FONTES.filter((f) => f.nome !== "components/ui/Dialogo.tsx")
      .flatMap((f) => linhas(f, /(^|[^\w.])(window\.)?(alert|confirm|prompt)\(/));
    expect(achados).toEqual([]);
  });

  it("botão com classe .btn não redefine tamanho no style (use .sm, .xs ou .auto)", () => {
    const achados = botoes().filter((b) => /className=("|\{`|\{[^}]*")btn\b/.test(b.tag) && /style=\{\{[^}]*\b(padding|fontSize|height|minHeight)\s*:/.test(b.tag)).map((b) => b.onde);
    expect(achados).toEqual([]);
  });

  it("botão com classe .btn usa só as variações que existem no CSS", () => {
    const validas = new Set(["btn", "ok", "edit", "no", "perigo", "auto", "sm", "xs", "icone", "ocupado", "nodrag", "nopan"]);
    const achados = botoes().flatMap((b) => {
      const m = b.tag.match(/className="(btn[^"]*)"/);
      return m && m[1].split(/\s+/).some((c) => !validas.has(c)) ? [`${b.onde} → ${m[1]}`] : [];
    });
    expect(achados).toEqual([]);
  });

  it("todo <button> tem classe do padrão; os casos especiais ficam numa lista curta e explícita", () => {
    // Classes do padrão + as de peças que têm desenho próprio no CSS (barra lateral, avisos, canvas).
    const classe = /className=(\{[^}]*)?["`](btn|chip|seg-item|linkbtn|menu-btn|logout|navgroup|toast-act|toast-x|jobs-btn|jobs-clear|jobs-x|board-cell|sobre-midia|aba|miniatura|cor)\b/;
    const semPadrao = botoes().filter((b) => !classe.test(b.tag)).map((b) => b.onde.replace(/:\d+$/, ""));
    const porArquivo = Object.fromEntries([...new Set(semPadrao)].sort().map((a) => [a, semPadrao.filter((x) => x === a).length]));
    // Teto por arquivo: só pode DIMINUIR. Botão novo nasce com classe do padrão.
    expect(porArquivo).toEqual(TETO);
  });

  it("toda variação de botão e chip usada nas telas existe no CSS", () => {
    const css = readFileSync(join(RAIZ, "app/globals.css"), "utf8");
    for (const sel of [".btn.sm", ".btn.xs", ".btn.auto", ".btn.icone", ".btn.ok", ".btn.edit", ".btn.no", ".btn.perigo", ".btn:disabled", ".chip.on", ".chip.sm", ".seg-item.on", ".linkbtn", ".campo"]) {
      expect(css, `falta ${sel} no globals.css`).toContain(sel);
    }
  });
});

// Botões de desenho próprio que ainda NÃO têm classe (medido em 2026-12-10: 54 em 26 arquivos).
// São controles sobre mídia (fechar, ampliar, setas), miniaturas clicáveis, abas e o player.
// Ao padronizar um arquivo, baixe o número dele aqui; aumentar é reprovação.
const TETO: Record<string, number> = {
   "app/(dash)/3d/page.tsx": 1,
   "app/(dash)/galeria/page.tsx": 2,
   "app/(dash)/paleta-de-cores/page.tsx": 1,
   "app/(dash)/sprite/MotorLocal.tsx": 3,
   "app/(dash)/sprite/page.tsx": 4,
   "app/global-error.tsx": 1,
   "components/AbasCriar.tsx": 1,
   "components/Editor.tsx": 2,
   "components/EscolherImagem.tsx": 1,
   "components/GalleryPicker.tsx": 1,
   "components/HistoricoDeVersoes.tsx": 1,
   "components/InpaintModal.tsx": 1,
   "components/NetworkPreview.tsx": 3,
   "components/OnboardingChecklist.tsx": 1,
   "components/Personagens.tsx": 1,
   "components/PromptPicker.tsx": 1,
   "components/RichTextArea.tsx": 1,
   "components/Selecao.tsx": 1,
   "components/StoryboardPlayer.tsx": 5,
   "components/Studio.tsx": 4,
   "components/biblioteca/Cenarios.tsx": 1,
   "components/biblioteca/Elementos.tsx": 1,
   "components/escaleta/EscaletaPanel.tsx": 1,
   "components/roteiro/RoteiroCanvas.tsx": 2,
   "components/roteiro/SceneNode.tsx": 10,
};
