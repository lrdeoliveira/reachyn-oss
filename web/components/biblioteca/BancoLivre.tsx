"use client";

import { useState } from "react";
import { Copy, ExternalLink, Film, Image as ImageIcon, Search } from "lucide-react";
import { sfetch } from "@/lib/api";
import { useToast } from "@/components/ui/Toast";
import { INP, SEL } from "@/components/ui/Etapas";

type StockItem = {
  id: string;
  kind: "video" | "image";
  provider?: "pixabay" | "adobe";
  previewUrl: string;
  mediaUrl: string;
  width: number;
  height: number;
  duration?: number;
  tags: string;
  detailsUrl?: string;
  watermarked?: boolean;
};

type Fonte = "pixabay" | "adobe";

// Pinterest e Behance não têm API pública de busca: abrimos a busca deles numa aba nova, com o termo.
const BUSCA_EXTERNA = [
  { nome: "Pinterest", url: (q: string) => `https://www.pinterest.com/search/pins/?q=${encodeURIComponent(q)}` },
  { nome: "Behance", url: (q: string) => `https://www.behance.net/search/projects?search=${encodeURIComponent(q)}` },
];

export function BancoLivre() {
  const toast = useToast();
  const [query, setQuery] = useState("");
  const [fonte, setFonte] = useState<Fonte>("pixabay");
  const [kind, setKind] = useState<"video" | "image">("video");
  const [orientation, setOrientation] = useState<"" | "horizontal" | "vertical">("");
  const [busy, setBusy] = useState(false);
  const [items, setItems] = useState<StockItem[]>([]);
  const [buscou, setBuscou] = useState(false);

  async function buscar() {
    const q = query.trim();
    if (!q) {
      toast.err("Digite um termo para buscar (ex.: technology, office, nature).");
      return;
    }
    setBusy(true);
    try {
      const res = await sfetch("/api/studio/stock-search", {
        method: "POST",
        body: JSON.stringify({
          provider: fonte,
          query: q,
          kind,
          orientation: kind === "image" && orientation ? orientation : undefined,
          perPage: 12,
        }),
      });
      const data = await res.json();
      if (!res.ok || !data?.ok) {
        toast.err(data?.error || "Não foi possível buscar no banco livre.");
        return;
      }
      setItems(Array.isArray(data.items) ? data.items : []);
      setBuscou(true);
    } catch (e) {
      toast.err(e instanceof Error ? e.message : "Erro ao buscar no banco de mídia.");
    } finally {
      setBusy(false);
    }
  }

  async function copiar(url: string) {
    try {
      await navigator.clipboard.writeText(url);
      toast.ok("URL copiada — cole em Montar clipes, Extrator de Estilo ou como referência.");
    } catch {
      toast.err("Não foi possível copiar a URL.");
    }
  }

  return (
    <div className="card" style={{ marginTop: 12 }}>
      <div className="body" style={{ gap: 16 }}>
        <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
          <strong style={{ fontSize: "1rem" }}>Banco de mídia</strong>
          <span className="txt" style={{ fontSize: ".82rem", color: "var(--muted)" }}>
            Pixabay: vídeos e fotos gratuitos, com licença comercial. Adobe Stock: prévia com marca d&apos;água para escolher; o uso final exige licenciar o arquivo na Adobe. Pinterest e Behance abrem a busca deles numa aba nova.
          </span>
        </div>

        <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
          <select
            aria-label="Fonte"
            value={fonte}
            onChange={(e) => { setFonte(e.target.value === "adobe" ? "adobe" : "pixabay"); setItems([]); setBuscou(false); }}
            disabled={busy}
            style={{ ...SEL, width: "auto" }}
          >
            <option value="pixabay">Pixabay (grátis)</option>
            <option value="adobe">Adobe Stock (prévia)</option>
          </select>
          <input
            aria-label="Termo de busca"
            type="text"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => { if (e.key === "Enter") void buscar(); }}
            placeholder="Ex.: technology, office, city night, coffee..."
            disabled={busy}
            style={{ ...INP, flex: "1 1 240px" }}
          />
          <select
            aria-label="Tipo de mídia"
            value={kind}
            onChange={(e) => setKind(e.target.value === "image" ? "image" : "video")}
            disabled={busy}
            style={{ ...SEL, width: "auto" }}
          >
            <option value="video">Vídeos (B-roll)</option>
            <option value="image">Fotos</option>
          </select>
          {kind === "image" && (
            <select
              aria-label="Orientação"
              value={orientation}
              onChange={(e) => setOrientation(e.target.value as "" | "horizontal" | "vertical")}
              disabled={busy}
              style={{ ...SEL, width: "auto" }}
            >
              <option value="">Qualquer formato</option>
              <option value="horizontal">Horizontal (16:9)</option>
              <option value="vertical">Vertical (9:16)</option>
            </select>
          )}
          <button type="button" className="btn ok sm" disabled={busy || !query.trim()} onClick={buscar}>
            <Search size={14} /> {busy ? "Buscando…" : "Buscar"}
          </button>
          {BUSCA_EXTERNA.map((b) => (
            <a
              key={b.nome}
              className={query.trim() ? "btn sm" : "btn sm disabled"}
              aria-disabled={!query.trim()}
              href={query.trim() ? b.url(query.trim()) : undefined}
              target="_blank"
              rel="noreferrer"
              title={`Abre a busca do ${b.nome} numa aba nova`}
              onClick={(e) => { if (!query.trim()) e.preventDefault(); }}
            >
              <ExternalLink size={13} /> {b.nome}
            </a>
          ))}
        </div>

        {buscou && items.length === 0 && (
          <p className="txt" style={{ margin: 0, fontSize: ".84rem", color: "var(--muted)" }}>
            Nenhum resultado encontrado. Dica: termos em inglês costumam trazer mais resultados.
          </p>
        )}

        {items.length > 0 && (
          <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(240px, 1fr))", gap: 12 }}>
            {items.map((it) => (
              <div
                key={`${it.provider ?? "pixabay"}-${it.kind}-${it.id}`}
                style={{
                  border: "1px solid var(--line)",
                  borderRadius: 12,
                  overflow: "hidden",
                  display: "flex",
                  flexDirection: "column",
                  background: "rgba(255,255,255,.02)",
                }}
              >
                {it.kind === "video" ? (
                  <video
                    controls
                    muted
                    preload="none"
                    poster={it.previewUrl || undefined}
                    src={it.mediaUrl}
                    style={{ width: "100%", height: 150, objectFit: "cover", background: "#000" }}
                  />
                ) : (
                  <img
                    src={it.previewUrl || it.mediaUrl}
                    alt={it.tags || "Imagem do banco de mídia"}
                    loading="lazy"
                    style={{ width: "100%", height: 150, objectFit: "cover", background: "#000" }}
                  />
                )}
                <div style={{ padding: 10, display: "flex", flexDirection: "column", gap: 8, flex: 1 }}>
                  <div style={{ display: "flex", alignItems: "center", gap: 6, fontSize: ".75rem", color: "var(--muted)" }}>
                    {it.kind === "video" ? <Film size={13} /> : <ImageIcon size={13} />}
                    <span>{it.width}×{it.height}</span>
                    {it.duration ? <span>· {it.duration}s</span> : null}
                    {it.watermarked ? <span style={{ color: "#fbbf24" }}>· marca d&apos;água</span> : null}
                  </div>
                  {it.tags && (
                    <div className="txt" style={{ fontSize: ".76rem", color: "var(--muted)", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }} title={it.tags}>
                      {it.tags}
                    </div>
                  )}
                  <div style={{ display: "flex", gap: 6, marginTop: "auto" }}>
                    <button type="button" className="btn ok xs" onClick={() => copiar(it.mediaUrl)}>
                      <Copy size={12} /> Copiar URL
                    </button>
                    <a className="btn xs" href={it.mediaUrl} target="_blank" rel="noreferrer">
                      <ExternalLink size={12} /> Abrir
                    </a>
                    {it.detailsUrl && (
                      <a className="btn edit xs" href={it.detailsUrl} target="_blank" rel="noreferrer" title="Página do arquivo para licenciar">
                        Licenciar
                      </a>
                    )}
                  </div>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
