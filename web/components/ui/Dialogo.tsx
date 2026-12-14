"use client";

import { useEffect, useRef, useState } from "react";
import { INP } from "@/components/ui/Etapas";

/**
 * Diálogo do app — confirmar uma ação ou pedir um texto, no visual do site.
 *
 * Substitui `window.confirm`/`window.prompt`, que destoavam de tudo (fonte do sistema, botões do
 * navegador, sem as cores da marca) e, pior, tratam qualquer decisão como igual: o mesmo "OK"
 * cinza para "remover elemento" e para "refazer tudo, consumindo créditos".
 *
 * `perigo` pinta a ação destrutiva de vermelho — para o clique de gastar/apagar não ter o mesmo
 * peso visual do clique de seguir adiante.
 *
 * Mesma casca do GalleryPicker (overlay + var(--panel) + var(--line)) para o app ter UM modal, e
 * não um por tela.
 */
export type DialogoPedido = {
  titulo: string;
  /** Texto explicativo. Quebra de linha vira parágrafo. */
  mensagem?: string;
  confirmar?: string;
  cancelar?: string;
  perigo?: boolean;
  /** Quando presente, o diálogo pede TEXTO e devolve o que foi digitado. */
  campos?: { label: string; placeholder?: string; multilinha?: boolean; obrigatorio?: boolean; valor?: string }[];
  /** Caixas de marcar. O resultado leva, depois dos campos, "1" (marcada) ou "0" de cada uma. */
  caixas?: { label: string; marcada?: boolean }[];
};

export function Dialogo({ pedido, onFechar }: { pedido: DialogoPedido; onFechar: (r: string[] | null) => void }) {
  const [vals, setVals] = useState<string[]>(() => (pedido.campos ?? []).map((c) => c.valor ?? ""));
  const [marcas, setMarcas] = useState<boolean[]>(() => (pedido.caixas ?? []).map((c) => !!c.marcada));
  const primeiro = useRef<HTMLInputElement | HTMLTextAreaElement | null>(null);

  // Foco no primeiro campo (ou no confirmar) e ESC fecha — o que o diálogo nativo dava de graça
  // e um modal caseiro costuma esquecer.
  useEffect(() => {
    primeiro.current?.focus();
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") onFechar(null); };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [onFechar]);

  const faltaObrigatorio = (pedido.campos ?? []).some((c, i) => c.obrigatorio !== false && !vals[i]?.trim());
  const confirmar = () => { if (!faltaObrigatorio) onFechar([...(pedido.campos ? vals.map((v) => v.trim()) : []), ...marcas.map((m) => (m ? "1" : "0"))]); };

  const inp: React.CSSProperties = INP;

  return (
    <div onClick={() => onFechar(null)} style={{ position: "fixed", inset: 0, zIndex: 2000, background: "rgba(0,0,0,.7)", display: "flex", alignItems: "center", justifyContent: "center", padding: 20 }}>
      <div onClick={(e) => e.stopPropagation()} role="dialog" aria-modal="true" aria-label={pedido.titulo}
        style={{ background: "var(--panel)", border: "1px solid var(--line)", borderRadius: 14, padding: 20, width: "min(520px,95vw)", maxHeight: "85vh", overflow: "auto" }}>
        <strong style={{ fontSize: "1rem", color: "var(--peach)", display: "block", marginBottom: 10 }}>{pedido.titulo}</strong>

        {pedido.mensagem && pedido.mensagem.split("\n").filter(Boolean).map((p, i) => (
          <p key={i} className="txt" style={{ color: "var(--muted)", fontSize: ".86rem", lineHeight: 1.5, margin: "0 0 10px" }}>{p}</p>
        ))}

        {(pedido.campos ?? []).map((c, i) => (
          <div key={c.label} style={{ display: "flex", flexDirection: "column", gap: 5, marginBottom: 12 }}>
            <label className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>{c.label}</label>
            {c.multilinha ? (
              <textarea ref={i === 0 ? (el) => { primeiro.current = el; } : undefined} rows={4} placeholder={c.placeholder}
                value={vals[i] ?? ""} onChange={(e) => setVals((v) => v.map((x, k) => (k === i ? e.target.value : x)))}
                style={{ ...inp, resize: "vertical", fontFamily: "inherit" }} />
            ) : (
              <input ref={i === 0 ? (el) => { primeiro.current = el; } : undefined} placeholder={c.placeholder}
                value={vals[i] ?? ""} onChange={(e) => setVals((v) => v.map((x, k) => (k === i ? e.target.value : x)))}
                onKeyDown={(e) => { if (e.key === "Enter" && !c.multilinha) confirmar(); }}
                style={inp} />
            )}
          </div>
        ))}

        {(pedido.caixas ?? []).map((c, i) => (
          <label key={c.label} className="txt" style={{ display: "flex", gap: 8, alignItems: "flex-start", fontSize: ".86rem", margin: "0 0 12px", cursor: "pointer" }}>
            <input type="checkbox" checked={marcas[i] ?? false} onChange={(e) => setMarcas((m) => m.map((x, k) => (k === i ? e.target.checked : x)))} style={{ marginTop: 3 }} />
            <span>{c.label}</span>
          </label>
        ))}

        <div style={{ display: "flex", gap: 8, justifyContent: "flex-end", marginTop: 6 }}>
          <button type="button" className="btn edit auto" onClick={() => onFechar(null)}>{pedido.cancelar ?? "Cancelar"}</button>
          <button type="button" className={pedido.perigo ? "btn perigo auto" : "btn ok auto"}
            disabled={faltaObrigatorio} onClick={confirmar}>{pedido.confirmar ?? "Confirmar"}</button>
        </div>
      </div>
    </div>
  );
}

/**
 * Hook que dá o `perguntar()` — devolve uma Promise, para o chamador continuar lendo como o
 * `confirm`/`prompt` nativo lia, sem espalhar máquina de estado por cada botão.
 *
 *   const { perguntar, dialogo } = useDialogo();
 *   if (await perguntar({ titulo: "Remover?", perigo: true })) { … }
 *   // e {dialogo} no JSX
 */
export function useDialogo() {
  const [pedido, setPedido] = useState<DialogoPedido | null>(null);
  const resolver = useRef<((r: string[] | null) => void) | null>(null);

  const perguntar = (p: DialogoPedido): Promise<string[] | null> => {
    setPedido(p);
    return new Promise((res) => { resolver.current = res; });
  };

  const dialogo = pedido
    ? <Dialogo pedido={pedido} onFechar={(r) => { setPedido(null); resolver.current?.(r); resolver.current = null; }} />
    : null;

  return { perguntar, dialogo };
}


// ─── Diálogo global ──────────────────────────────────────────────────────────────────────────
// `confirmar()` e `pedirTexto()` para qualquer tela, sem montar `useDialogo` em cada uma: o
// <DialogoGlobal /> mora no layout e atende a fila. Substituem `confirm()`/`prompt()` do navegador.

type Pendente = { pedido: DialogoPedido; resolver: (r: string[] | null) => void };
let abrir: ((p: Pendente) => void) | null = null;

function perguntarGlobal(pedido: DialogoPedido): Promise<string[] | null> {
  return new Promise((resolver) => {
    if (abrir) { abrir({ pedido, resolver }); return; }
    // Sem o <DialogoGlobal /> montado (tela fora do layout, teste): cai no nativo em vez de travar.
    if (typeof window === "undefined") { resolver(null); return; }
    if (pedido.campos?.length) {
      const r = window.prompt(pedido.titulo, pedido.campos[0].valor ?? "");
      resolver(r === null ? null : [r.trim()]);
    } else resolver(window.confirm([pedido.titulo, pedido.mensagem].filter(Boolean).join("\n\n")) ? [] : null);
  });
}

/** Separa a pergunta (título) da explicação. "Pergunta?\n\nDetalhe" ou "Frase. Detalhe longo". */
export function partirPergunta(texto: string): { titulo: string; mensagem?: string } {
  const t = texto.trim();
  const quebra = t.indexOf("\n\n");
  if (quebra > 0) return { titulo: t.slice(0, quebra).trim(), mensagem: t.slice(quebra).trim() };
  if (t.length <= 90) return { titulo: t };
  const fim = t.search(/[?.:!](\s|$)/);
  if (fim > 0 && fim < 110 && fim < t.length - 1) return { titulo: t.slice(0, fim + 1), mensagem: t.slice(fim + 1).trim() };
  return { titulo: "Confirmar", mensagem: t };
}

/** Confirmação no visual do app. `perigo` pinta de vermelho a ação que apaga ou gasta. */
export async function confirmar(texto: string, op: { confirmar?: string; cancelar?: string; perigo?: boolean } = {}): Promise<boolean> {
  return (await perguntarGlobal({ ...partirPergunta(texto), ...op })) !== null;
}

/** Confirmação com uma caixa de marcar (ex.: "também cancelar as em andamento"). */
export async function confirmarComCaixa(texto: string, caixa: string, op: { confirmar?: string; cancelar?: string; perigo?: boolean } = {}): Promise<{ ok: boolean; marcada: boolean }> {
  const r = await perguntarGlobal({ ...partirPergunta(texto), ...op, caixas: [{ label: caixa }] });
  return { ok: r !== null, marcada: r?.[0] === "1" };
}

/** Pede um texto curto. Devolve null se a pessoa cancelar. */
export async function pedirTexto(rotulo: string, op: { valor?: string; placeholder?: string; titulo?: string; confirmar?: string; obrigatorio?: boolean } = {}): Promise<string | null> {
  const r = await perguntarGlobal({ titulo: op.titulo ?? rotulo, confirmar: op.confirmar ?? "Salvar", campos: [{ label: rotulo, valor: op.valor, placeholder: op.placeholder, obrigatorio: op.obrigatorio }] });
  return r ? r[0] : null;
}

export function DialogoGlobal() {
  const [fila, setFila] = useState<Pendente[]>([]);
  useEffect(() => {
    abrir = (p) => setFila((f) => [...f, p]);
    return () => { abrir = null; };
  }, []);
  const atual = fila[0];
  if (!atual) return null;
  return <Dialogo key={fila.length + atual.pedido.titulo} pedido={atual.pedido} onFechar={(r) => { atual.resolver(r); setFila((f) => f.slice(1)); }} />;
}
