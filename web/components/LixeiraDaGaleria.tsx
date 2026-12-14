"use client";

// 🗑️ LIXEIRA DA GALERIA: o que foi apagado fica aqui por 30 dias, com o arquivo intacto. Dá para
// restaurar (volta para o rascunho de onde saiu) ou apagar de vez.

import { useCallback, useEffect, useState } from "react";
import { RotateCcw, Trash2 } from "lucide-react";
import { confirmar } from "@/components/ui/Dialogo";
import { useToast } from "@/components/ui/Toast";
import { sfetch } from "@/lib/api";

type Apagado = { id: number; kind: string; url: string; scene?: number | null; keyword?: string | null; apagado_em?: string | null; some_em?: string | null };

const NOME: Record<string, string> = { image: "Imagem", video: "Vídeo", audio: "Áudio", model3d: "Modelo 3D" };

function diasQueFaltam(iso?: string | null): string {
  if (!iso) return "";
  const d = Math.ceil((new Date(iso).getTime() - Date.now()) / 86_400_000);
  return d <= 0 ? "some hoje" : d === 1 ? "some amanhã" : `some em ${d} dias`;
}

export function LixeiraDaGaleria({ onMudou, onQuantos }: { onMudou: () => void; onQuantos?: (n: number) => void }) {
  const toast = useToast();
  const [itens, setItens] = useState<Apagado[] | null>(null);
  const [dias, setDias] = useState(30);
  const [agindo, setAgindo] = useState<number | "todos" | null>(null);

  const carregar = useCallback(() => {
    sfetch("/api/media/lixeira").then((r) => r.json()).then((d) => {
      if (!d?.ok) return;
      setItens(d.items ?? []); setDias(d.dias ?? 30); onQuantos?.((d.items ?? []).length);
    }).catch(() => setItens([]));
  }, [onQuantos]);
  useEffect(() => { carregar(); }, [carregar]);

  async function restaurar(x: Apagado) {
    setAgindo(x.id);
    try {
      const r = await sfetch("/api/media/lixeira/restaurar", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ id: x.id }) });
      const d = await r.json().catch(() => null);
      if (!r.ok || !d?.ok) throw new Error();
      toast.ok("Restaurado. Já está de volta na Galeria.");
      carregar(); onMudou();
    } catch { toast.err("Não deu para restaurar agora. Tente de novo."); }
    setAgindo(null);
  }

  async function apagar(x: Apagado | null) {
    const pergunta = x ? "Apagar de vez este item? O arquivo é removido e não dá para voltar atrás." : `Esvaziar a lixeira? Os ${itens?.length ?? 0} itens são removidos de vez e não dá para voltar atrás.`;
    if (!(await confirmar(pergunta, { perigo: true, confirmar: x ? "Apagar de vez" : "Esvaziar" }))) return;
    setAgindo(x ? x.id : "todos");
    try {
      const r = await sfetch("/api/media/lixeira", { method: "DELETE", headers: { "Content-Type": "application/json" }, body: JSON.stringify(x ? { id: x.id } : { todos: true }) });
      const d = await r.json().catch(() => null);
      if (!r.ok || !d?.ok) throw new Error();
      toast.ok(x ? "Apagado de vez." : "Lixeira esvaziada.");
      carregar();
    } catch { toast.err("Não deu para apagar agora. Tente de novo."); }
    setAgindo(null);
  }

  return (
    <section className="card" style={{ marginTop: 16 }}>
      <div className="body" style={{ gap: 12 }}>
        <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
          <strong style={{ fontSize: "1rem" }}>Lixeira</strong>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".8rem" }}>O que você apaga fica aqui por {dias} dias e depois some de vez.</span>
          {!!itens?.length && (
            <button type="button" className="btn perigo sm" style={{ marginLeft: "auto" }} disabled={agindo !== null} onClick={() => apagar(null)}>
              <Trash2 size={14} /> {agindo === "todos" ? "Esvaziando…" : "Esvaziar a lixeira"}
            </button>
          )}
        </div>
        {itens === null ? <span className="txt" style={{ color: "var(--muted)" }}>Carregando…</span>
          : itens.length === 0 ? <span className="txt" style={{ color: "var(--muted)" }}>A lixeira está vazia.</span>
          : (
            <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(220px, 1fr))", gap: 12 }}>
              {itens.map((x) => (
                <article key={x.id} style={{ border: "1px solid var(--line2)", borderRadius: 12, overflow: "hidden", background: "var(--bg2)", display: "flex", flexDirection: "column" }}>
                  <div style={{ height: 140, background: "#000", display: "flex", alignItems: "center", justifyContent: "center" }}>
                    {x.kind === "image" ? <img src={x.url} alt="" loading="lazy" style={{ width: "100%", height: "100%", objectFit: "contain" }} />
                      : x.kind === "video" ? <video src={x.url} controls preload="metadata" style={{ width: "100%", height: "100%", objectFit: "contain" }} />
                      : x.kind === "audio" ? <audio src={x.url} controls preload="none" style={{ width: "92%" }} />
                      : <span className="txt" style={{ color: "var(--muted)" }}>{NOME[x.kind] ?? "Arquivo"}</span>}
                  </div>
                  <div style={{ padding: "10px 12px", display: "grid", gap: 6 }}>
                    <span className="txt" style={{ fontSize: ".84rem", fontWeight: 600 }}>{NOME[x.kind] ?? "Arquivo"}{x.scene != null ? ` · cena ${x.scene}` : ""}</span>
                    <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }} title={x.keyword ?? ""}>{x.keyword || "sem nome"}</span>
                    <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem" }}>{diasQueFaltam(x.some_em)}</span>
                    <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                      <button type="button" className="btn ok sm" disabled={agindo !== null} onClick={() => restaurar(x)}><RotateCcw size={14} /> {agindo === x.id ? "…" : "Restaurar"}</button>
                      <button type="button" className="btn no sm" disabled={agindo !== null} onClick={() => apagar(x)}>Apagar de vez</button>
                    </div>
                  </div>
                </article>
              ))}
            </div>
          )}
      </div>
    </section>
  );
}
