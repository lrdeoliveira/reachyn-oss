"use client";

// 🕺 ANIMAÇÃO (2026-12-05) — personagem 3D do Reachyn ganha movimento no Motiva Studio.
//
// O Motiva roda na VPS junto do Reachyn; é 100% estático: não tem API nem carrega modelo por link
// (só pelo botão de upload dele), e bloqueia iframe. Por isso o caminho é em 3 passos de arquivo:
// baixar o .glb daqui → animar no Motiva (abre em nova aba) → subir o .glb animado de volta. O
// upload usa o mesmo /api/mesh-upload da aba 3D, que guarda o arquivo como veio (esqueleto e
// clipes intactos) e publica na Galeria; a malha anterior continua na Galeria.

import { useCallback, useEffect, useRef, useState } from "react";
import { sfetch } from "@/lib/api";
import { lerListaOk } from "@/lib/leituraJson";
import { useRetomadaComRecuo } from "@/lib/hooks/useRetomadaComRecuo";
import { emSeguida, useArmazenado } from "@/lib/navegador";
import { useToast } from "@/components/ui/Toast";

type Item = { tipo: "character" | "element"; id: number; nome: string; thumb: string | null; mesh: string };
type Row = { id: number; name: string; mesh_url?: string | null; base_url?: string | null; image_url?: string | null };

const CHAVE_URL = "reachyn.motiva.endereco";
const URL_PADRAO = "https://motiva.example.com/studio/#upload";

export default function AnimacaoPage() {
  const toast = useToast();
  const [itens, setItens] = useState<Item[] | null>(null);
  const [sel, setSel] = useState<Item | null>(null);
  const [motivaSalva, gravarMotiva] = useArmazenado(CHAVE_URL);
  const motiva = motivaSalva || URL_PADRAO;
  const [subindo, setSubindo] = useState(false);
  const [baixando, setBaixando] = useState(false);


  // Cada fonte (personagens, elementos) é lida e validada SOZINHA (A6, revisão 7): 503 ou falta de
  // rede numa delas não vira "lista vazia" — a parte que falhou mantém o que já estava na tela
  // (a seleção também), a tela avisa e a leitura é retomada com recuo. "Vazio" só depois que as
  // duas leituras foram válidas.
  const ultimo = useRef<Record<Item["tipo"], Item[]>>({ character: [], element: [] });
  const [lido, setLido] = useState<Record<Item["tipo"], boolean>>({ character: false, element: false });
  const [indisponiveis, setIndisponiveis] = useState<Item["tipo"][]>([]);
  const [falhas, setFalhas] = useState(0);

  const carregar = useCallback(async () => {
    const [rc, re] = await Promise.all([
      lerListaOk<Row>(() => sfetch("/api/characters")),
      lerListaOk<Row>(() => sfetch("/api/elements")),
    ]);
    const falhou: Item["tipo"][] = [];
    if (rc.ok) ultimo.current.character = rc.dados.filter((c) => c.mesh_url).map((c) => ({ tipo: "character" as const, id: c.id, nome: c.name, thumb: c.base_url ?? null, mesh: c.mesh_url as string }));
    else falhou.push("character");
    if (re.ok) ultimo.current.element = re.dados.filter((e) => e.mesh_url).map((e) => ({ tipo: "element" as const, id: e.id, nome: e.name, thumb: e.image_url ?? null, mesh: e.mesh_url as string }));
    else falhou.push("element");
    const out: Item[] = [...ultimo.current.character, ...ultimo.current.element];
    setItens(out);
    setLido((l) => ({ character: l.character || rc.ok, element: l.element || re.ok }));
    setIndisponiveis(falhou);
    setFalhas((n) => (falhou.length ? n + 1 : 0));
    // ?item=character:12 — vem do botão "Animar" da aba 3D: já abre com esse item escolhido.
    const pedido = new URLSearchParams(window.location.search).get("item");
    setSel((s) => (s ? out.find((x) => x.tipo === s.tipo && x.id === s.id) ?? null
      : out.find((x) => `${x.tipo}:${x.id}` === pedido) ?? out[0] ?? null));
  }, []);
  useEffect(() => { void emSeguida(carregar); }, [carregar]);
  useRetomadaComRecuo(falhas, carregar);

  function salvarUrl(u: string) {
    gravarMotiva(u);
  }

  async function subir(f: File) {
    if (!sel) return;
    if (!f.name.toLowerCase().endsWith(".glb")) return toast.err("Envie o arquivo .glb que o Motiva baixou.");
    setSubindo(true);
    try {
      const fd = new FormData();
      fd.append("tipo", sel.tipo);
      fd.append("id", String(sel.id));
      fd.append("file", f);
      const r = await sfetch("/api/mesh-upload", { method: "POST", body: fd });
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d?.ok) return toast.err(d?.error || d?.message || "Não foi possível enviar o arquivo.");
      toast.ok(`${sel.nome} animado — está na Galeria e na aba 3D.`);
      await carregar();
    } finally {
      setSubindo(false);
    }
  }

  // Baixa pelo proxy autenticado do console (/api/mesh/{tipo}/{id}): o link direto do storage é de
  // outro domínio, onde o atributo `download` é ignorado — e a extensão guardada pode não ser .glb.
  async function baixar() {
    if (!sel) return;
    setBaixando(true);
    try {
      const r = await sfetch(`/api/mesh/${sel.tipo}/${sel.id}`);
      if (!r.ok) return toast.err("Não foi possível baixar o modelo agora. Tente de novo.");
      const url = URL.createObjectURL(new Blob([await r.arrayBuffer()], { type: "model/gltf-binary" }));
      const a = document.createElement("a");
      a.href = url;
      a.download = `${sel.nome.replace(/[^\p{L}\p{N}_-]+/gu, "-") || "modelo"}.glb`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 10000);
    } catch {
      toast.err("Não foi possível baixar o modelo agora. Tente de novo.");
    } finally {
      setBaixando(false);
    }
  }

  const passo = (n: number, titulo: string, filho: React.ReactNode) => (
    <div className="card" style={{ marginBottom: 12 }}>
      <div className="body" style={{ gap: 10 }}>
        <strong>{n}. {titulo}</strong>
        {filho}
      </div>
    </div>
  );

  return (
    <>
      <h1 className="h1">Animação</h1>
      <div style={{ display: "flex", gap: 12, alignItems: "center", flexWrap: "wrap", marginBottom: 12 }}>
        <p className="sub" style={{ margin: 0 }}>Dê movimento a um personagem 3D no Motiva Studio e traga o resultado de volta.</p>
        <a className="btn sm" href={motiva} target="_blank" rel="noopener noreferrer"
          title="Abre o Motiva Studio numa nova aba"
          style={{ marginLeft: "auto" }}>🕺 Abrir o Motiva ↗</a>
      </div>

      {indisponiveis.length > 0 && (
        <p className="txt" role="status" style={{ color: "var(--muted)", fontSize: ".82rem", margin: "0 0 12px" }}>
          ⚠️ {indisponiveis.map((t) => (t === "character" ? "Seus personagens" : "Seus elementos")).join(" e ")} estão indisponíveis agora.
          {itens && itens.length > 0 ? " Mostrando o que já estava na tela; " : " "}Tentando de novo automaticamente.
        </p>
      )}
      {itens === null && indisponiveis.length === 0 && <p className="sub">Carregando…</p>}
      {itens && itens.length === 0 && lido.character && lido.element && (
        <div className="empty">Nenhum personagem com modelo 3D ainda. Crie um na aba <a href="/3d">3D</a>.</div>
      )}

      {itens && itens.length > 0 && (
        <>
          {passo(1, "Escolha o personagem e baixe o modelo", (
            <div style={{ display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
              <select value={sel ? `${sel.tipo}:${sel.id}` : ""}
                onChange={(e) => setSel(itens.find((x) => `${x.tipo}:${x.id}` === e.target.value) ?? null)}
                style={{ background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 8, padding: "9px 12px", fontSize: ".86rem" }}>
                {itens.map((x) => <option key={`${x.tipo}:${x.id}`} value={`${x.tipo}:${x.id}`}>{x.nome}{x.tipo === "element" ? " (elemento)" : ""}</option>)}
              </select>
              {sel && <button type="button" className="btn ok auto" onClick={baixar} disabled={baixando}>{baixando ? "Baixando…" : "⬇️ Baixar .glb"}</button>}
            </div>
          ))}

          {passo(2, "Anime no Motiva Studio", (
            <>
              <p className="txt" style={{ color: "var(--muted)", fontSize: ".82rem", margin: 0 }}>
                No Motiva, clique em <b>Enviar personagem</b>, escolha o .glb baixado, escolha as animações e clique em <b>Baixar</b> (formato GLB).
              </p>
              <div style={{ display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
                <a className="btn ok auto" href={motiva} target="_blank" rel="noopener noreferrer">🕺 Abrir o Motiva</a>
                <details>
                  <summary className="txt" style={{ cursor: "pointer", fontSize: ".78rem", color: "var(--muted)" }}>Endereço do Motiva</summary>
                  <input value={motiva} onChange={(e) => salvarUrl(e.target.value)}
                    style={{ marginTop: 6, width: 320, background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 8, padding: "7px 10px", fontSize: ".8rem" }} />
                </details>
              </div>
            </>
          ))}

          {passo(3, "Envie o modelo animado", (
            <label className="btn ok auto" style={{ alignSelf: "flex-start", cursor: subindo ? "wait" : "pointer" }}>
              {subindo ? "Enviando…" : "⬆️ Enviar .glb animado"}
              <input type="file" accept=".glb,model/gltf-binary" hidden disabled={subindo || !sel}
                onChange={(e) => { const f = e.target.files?.[0]; e.target.value = ""; if (f) void subir(f); }} />
            </label>
          ))}
        </>
      )}
    </>
  );
}
