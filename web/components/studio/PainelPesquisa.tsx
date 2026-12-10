"use client";

// 🔎 Passo Pesquisar do Estúdio: fontes, tema, pesquisa (normal ou profunda) ou criar sem pesquisa.

import { Modelo } from "@/components/Modelo";
import { INP } from "@/components/ui/Etapas";
import { CARD as card, type Research } from "./tipos";

export function PainelPesquisa({ keyword, setKeyword, sources, setSources, research, busy, anyBusy, pesquisar, pesquisaProfunda, criarSemPesquisa, go }: {
  keyword: string;
  setKeyword: (v: string) => void;
  sources: string[];
  setSources: React.Dispatch<React.SetStateAction<string[]>>;
  research: Research | null;
  busy: string | null;
  anyBusy: boolean;
  pesquisar: () => void;
  pesquisaProfunda: () => void;
  criarSemPesquisa: () => void;
  go: (path: string) => void;
}) {
  const inp = INP;
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 18, marginTop: 14 }}>
      <div style={{ display: "flex", flexDirection: "column", gap: 12 }}>
        <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", marginRight: 2 }}>Pesquisar em:</span>
          {([["web", "🌐 Web"], ["instagram", "📸 Instagram"], ["twitter", "𝕏 Twitter"], ["youtube", "▶️ YouTube"]] as const).map(([k, label]) => (
            <button key={k} type="button" onClick={() => setSources((a) => (a.includes(k) ? a.filter((x) => x !== k) : [...a, k]))}
              className={sources.includes(k) ? "chip on" : "chip"}>{label}</button>
          ))}
        </div>
        <input style={inp} placeholder="tema (ex: tendências de IA em 2026)" value={keyword} onChange={(e) => setKeyword(e.target.value)} />
        <div style={{ display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
          {/* O seletor voltou em 2026-12-09 (pedido do Luciano: toda geração de texto tem escolha
              de modelo). Tinha saído em 2026-12-07, quando só existia um modelo de texto. */}
          <Modelo kind="text" title="Modelo de IA que escreve o resumo da pesquisa" />
          <button className="btn ok" disabled={anyBusy || !keyword.trim() || sources.length === 0} onClick={pesquisar}>{busy === "research" ? "Pesquisando..." : "Pesquisar →"}</button>
          <button className="btn edit" disabled={anyBusy || !keyword.trim()} onClick={pesquisaProfunda}
            title="Pesquisa aprofundada com IA: raciocina, lê várias fontes e já entrega o resumo sintetizado. Mais lenta (1-2 min). Plano Studio.">
            {busy === "deep" ? "Pesquisando a fundo…" : "🔬 Pesquisa profunda · Studio"}</button>
          <button className="btn edit" disabled={anyBusy} onClick={criarSemPesquisa}
            title="Pula a pesquisa e abre o editor direto (o tema é opcional).">
            {busy === "blank" ? "Criando…" : "✍️ Criar sem pesquisa →"}</button>
        </div>
        <p className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", margin: 0 }}>Sem tempo pra pesquisar? <strong>Criar sem pesquisa</strong> abre o editor na hora (com ou sem tema).</p>
      </div>
      <div style={card}>
        {research ? (<>
          <strong>Resumo (IA)</strong>
          <p className="txt" style={{ whiteSpace: "pre-wrap" }}>{research.summary || research.answer}</p>
          <strong>Fontes</strong>
          <ul style={{ margin: "6px 0", paddingLeft: 18 }}>{research.results.map((r, i) => <li key={i}>{r.source && r.source !== "web" && <span style={{ fontSize: ".7rem", textTransform: "uppercase", color: "var(--muted)", marginRight: 6 }}>[{r.source}]</span>}<a href={r.url} target="_blank" rel="noopener" style={{ color: "var(--peach)" }}>{r.title}</a></li>)}</ul>
          <button className="btn ok" style={{ maxWidth: 150 }} onClick={() => go("/editar")}>Ir pra Conteúdo →</button>
        </>) : <span className="txt">O resumo da IA + fontes aparecem aqui.</span>}
      </div>
    </div>
  );
}
