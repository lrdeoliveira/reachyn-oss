"use client";

import { useState } from "react";
import { Lightbulb } from "lucide-react";
import { sfetch } from "@/lib/api";
import { useToast } from "@/components/ui/Toast";
import { INP } from "@/components/ui/Etapas";

type Props = {
  valorAtual: string;
  onEscolher: (tema: string) => void;
};

export function SugerirTemasYoutube({ valorAtual, onEscolher }: Props) {
  const toast = useToast();
  const [seed, setSeed] = useState("");
  const [busy, setBusy] = useState(false);
  const [topics, setTopics] = useState<string[]>([]);
  const [excluidos, setExcluidos] = useState(0);

  async function sugerir() {
    const base = (seed.trim() || valorAtual.trim()).slice(0, 120);
    if (!base) {
      toast.err("Digite uma palavra-chave (ex.: inteligência artificial, finanças, saúde).");
      return;
    }
    setBusy(true);
    try {
      const res = await sfetch("/api/studio/sugerir-temas", {
        method: "POST",
        body: JSON.stringify({ seed: base, lang: "pt", limit: 15 }),
      });
      const data = await res.json();
      if (!res.ok || !data?.ok) {
        toast.err(data?.error || "Não foi possível sugerir temas.");
        return;
      }
      const list = Array.isArray(data.topics) ? data.topics.filter((t: unknown): t is string => typeof t === "string") : [];
      setTopics(list);
      setExcluidos(Number(data.excluded_from_backlog || 0));
      if (list.length === 0) {
        toast.err("Nenhuma sugestão nova encontrada para esse termo.");
      }
    } catch (e) {
      toast.err(e instanceof Error ? e.message : "Erro ao consultar sugestões do YouTube.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 8, padding: "10px 12px", border: "1px dashed var(--line)", borderRadius: 10 }}>
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
        <input
          aria-label="Tema-semente para sugestões do YouTube"
          type="text"
          value={seed}
          onChange={(e) => setSeed(e.target.value)}
          onKeyDown={(e) => { if (e.key === "Enter") void sugerir(); }}
          placeholder="Sem ideia? Digite 1 palavra (ex.: inteligência artificial) para puxar buscas reais do YouTube"
          disabled={busy}
          style={{ ...INP, flex: "1 1 240px", fontSize: ".82rem" }}
        />
        <button type="button" className="btn edit sm" disabled={busy} onClick={sugerir}>
          <Lightbulb size={14} /> {busy ? "Buscando ideias…" : "Sugerir temas (YouTube)"}
        </button>
      </div>
      {topics.length > 0 && (
        <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
          <span className="txt" style={{ fontSize: ".74rem", color: "var(--muted)" }}>
            Clique em um tema para preencher o roteiro{excluidos > 0 ? ` (${excluidos} do backlog já filtrados)` : ""}:
          </span>
          <div style={{ display: "flex", flexWrap: "wrap", gap: 6 }}>
            {topics.map((t) => (
              <button
                key={t}
                type="button"
                className="chip"
                onClick={() => {
                  onEscolher(t);
                  toast.ok(`Tema aplicado: "${t}"`);
                }}
              >
                {t}
              </button>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
