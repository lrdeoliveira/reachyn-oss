"use client";

// 🧩 MODELO — o seletor ÚNICO de modelo do Reachyn (2026-12-05). Mesmo visual e mesma regra em
// toda tela que cria: nome, onde roda (☁️ nuvem · 🏠 GPU pequena · 💻 máquina local) e custo. Antes havia cinco
// seletores diferentes e mais da metade dos pontos de criação não deixava escolher nada.
//
// Aparece SEMPRE, mesmo com um modelo só (aí fica travado, mas mostra qual vai rodar). A escolha
// fica lembrada por tipo (localStorage), então a mesma escolha vale na tela seguinte. Sem
// `value`/`onChange` ele se controla sozinho, e quem dispara a geração lê `modeloEscolhido(kind)`.

import { useEffect, useMemo, useState } from "react";
import { sfetch } from "@/lib/api";
import { gravarArmazenado, useArmazenado } from "@/lib/navegador";
import { daMaquina, useMaquina } from "@/lib/maquina";
import { nomeModelo, rotuloModelo } from "@/lib/motor";
import { gruposDeModelo } from "@/lib/gruposModelo";
import { emOrdem } from "@/lib/ordem";
import { padraoVideoCatalogo } from "@/lib/premium";
import { SEL, SEL_SM } from "@/components/ui/Etapas";

export type KindModelo = "text" | "image" | "video" | "audio";

export type ModeloInfo = {
  slug: string; display_name: string; cost_credits: number | null; real_name?: string;
  is_unstable?: boolean; unstable_reason?: string; refs_max?: number; premium?: boolean;
  origem?: string; runs_on?: "nuvem" | "estudio" | "mac"; maquina?: string; subtype?: string | null;
};

const cache: Partial<Record<KindModelo, Promise<ModeloInfo[]>>> = {};
const cacheLigadas: Partial<Record<KindModelo, string>> = {};

/** Limpa o cache do catálogo (para tentar de novo após falha ou em testes). */
export function limparCacheCatalogo(kind?: KindModelo) {
  if (kind) { delete cache[kind]; delete cacheLigadas[kind]; }
  else {
    (Object.keys(cache) as KindModelo[]).forEach((k) => { delete cache[k]; });
    (Object.keys(cacheLigadas) as KindModelo[]).forEach((k) => { delete cacheLigadas[k]; });
  }
}

/** Catálogo do tipo (uma busca por sessão, compartilhada entre as telas). */
export function catalogo(kind: KindModelo, ligadas = ""): Promise<ModeloInfo[]> {
  // A lista muda quando uma máquina do estúdio liga ou desliga: o cache é por estado.
  if (cacheLigadas[kind] !== ligadas) { delete cache[kind]; cacheLigadas[kind] = ligadas; }
  cache[kind] ??= sfetch(`/api/gen-models?kind=${kind}`)
    .then((r) => {
      if (r.ok === false) throw new Error(`HTTP ${r.status}`);
      return r.json();
    })
    .then((j) => (Array.isArray(j) ? j : j?.data ?? []) as ModeloInfo[])
    .catch((err) => { delete cache[kind]; throw err; });
  return cache[kind]!;
}

const chave = (kind: KindModelo, comRef?: boolean) => `reachyn.modelo.${kind}${comRef ? ".ref" : ""}`;

/** O modelo escolhido para o tipo ("" = deixa o servidor decidir). Para usar no corpo do pedido. */
export function modeloEscolhido(kind: KindModelo, comRef?: boolean): string {
  try { return window.localStorage.getItem(chave(kind, comRef)) ?? ""; } catch { return ""; }
}

/** Evento de troca de modelo: quem depende da escolha (ex.: a lista de narradores segue o modelo
 *  de voz) escuta isto em vez de ler o storage só na montagem. */
export const EVENTO_MODELO = "reachyn:modelo";

function guardar(kind: KindModelo, comRef: boolean | undefined, slug: string) {
  gravarArmazenado(chave(kind, comRef), slug); // avisa também quem lê a chave por useArmazenado
  try { window.dispatchEvent(new CustomEvent(EVENTO_MODELO, { detail: { kind, comRef: !!comRef, slug } })); } catch { /* sem window */ }
}

/** Padrão quando nada foi escolhido: nunca um modelo instável (o servidor só degrada sozinho
 *  quando o cliente NÃO escolhe; pré-selecionar um instável anularia isso). Em vídeo, também não
 *  promove modelos premium a padrão automático — ficam só por escolha explícita. */
function padrao(kind: KindModelo, lista: ModeloInfo[]): ModeloInfo | undefined {
  if (kind === "video") return padraoVideoCatalogo(lista);
  const estaveis = lista.filter((m) => !m.is_unstable);
  if (kind === "text") return estaveis.find((m) => m.slug === "txt-equilibrado") ?? estaveis[0];
  return estaveis[0] ?? lista[0];
}

export function Modelo({ kind, value, onChange, comRef, label, title, style, filtro, disabled, cheio = false, compacto = false }: {
  kind: KindModelo;
  value?: string;
  onChange?: (slug: string) => void;
  /** só modelos que aceitam imagem de referência (editar, animar foto, ancorar personagem) */
  comRef?: boolean;
  /** com rótulo → coluna (padrão dos formulários); sem → compacto em linha */
  label?: string;
  /** Ocupa a largura toda com a altura dos campos de formulário (usado ao lado de outros campos). */
  cheio?: boolean;
  /** Altura e largura dos selects compactos dos cards (30px, sem o prefixo "Modelo"). */
  compacto?: boolean;
  title?: string;
  style?: React.CSSProperties;
  filtro?: (m: ModeloInfo) => boolean;
  disabled?: boolean;
}) {
  const { ligadas, ligadasChave } = useMaquina();
  const [tentativa, setTentativa] = useState(0);
  // Resposta do catálogo marcada com o pedido que a gerou: pedido novo (outro tipo, máquinas ou
  // nova tentativa) = "carregando" até chegar a resposta dele, sem setState dentro do efeito.
  const pedido = `${kind}|${ligadasChave}|${tentativa}`;
  const [resposta, setResposta] = useState<{ pedido: string; todos: ModeloInfo[]; erro: boolean } | null>(null);
  const todos = useMemo(() => resposta?.todos ?? [], [resposta]);
  const status: "carregando" | "pronto" | "erro" = resposta?.pedido !== pedido ? "carregando" : resposta.erro ? "erro" : "pronto";
  // Sem dono (não controlado), a escolha mora no navegador: a mesma chave que modeloEscolhido lê.
  const [salvo] = useArmazenado(chave(kind, comRef));
  const controlado = onChange !== undefined;
  const atual = controlado ? value ?? "" : salvo ?? "";

  useEffect(() => {
    let vivo = true;
    catalogo(kind, ligadasChave)
      .then((l) => { if (vivo) setResposta({ pedido, todos: l, erro: false }); })
      .catch(() => { if (vivo) setResposta({ pedido, todos: [], erro: true }); });
    return () => { vivo = false; };
  }, [kind, ligadasChave, pedido]);

  function tentarDeNovo() {
    limparCacheCatalogo(kind);
    setTentativa((t) => t + 1);
  }

  const lista = useMemo(() => {
    let l = kind === "image" || kind === "video" ? daMaquina(todos, ligadas) : todos;
    if (comRef) l = l.filter((m) => (m.refs_max ?? 0) >= 1);
    if (filtro) l = l.filter(filtro);
    return l;
  }, [todos, ligadas, kind, comRef, filtro]);

  // Mantém a escolha válida: a lembrada, se ainda existe aqui; senão o padrão. Troca de máquina
  // ou de filtro pode tirar o modelo escolhido da lista, e aí o seletor não pode mentir.
  useEffect(() => {
    if (lista.length === 0) return;
    const lembrado = atual || modeloEscolhido(kind, comRef);
    const escolha = lista.some((m) => m.slug === lembrado) ? lembrado : padrao(kind, lista)?.slug ?? "";
    if (escolha === atual) return;
    if (controlado) onChange!(escolha);
    else guardar(kind, comRef, escolha);
  }, [lista, atual, controlado, onChange, kind, comRef]);

  function trocar(slug: string) {
    guardar(kind, comRef, slug);
    if (controlado) onChange!(slug);
  }

  const escolhido = lista.find((m) => m.slug === atual);
  const tipBase = title || "Modelo que vai gerar. ☁️ nuvem · 🏠 GPU pequena · 💻 máquina local.";
  const tip = escolhido?.is_unstable ? `${tipBase}\n\n⚠️ ${escolhido.unstable_reason || "Instável agora: pode falhar."}` : tipBase;

  const textoVazio = status === "carregando"
    ? "Carregando modelos…"
    : status === "erro"
      ? "Erro ao carregar modelos"
      : todos.length
        ? "Nenhum modelo para esta máquina"
        : "Nenhum modelo disponível";

  const select = (
    <select value={atual} onChange={(e) => trocar(e.target.value)} title={tip} disabled={disabled || lista.length < 2}
      style={compacto ? SEL_SM : cheio || label ? SEL : { ...SEL_SM, width: "auto", maxWidth: "100%" }}>
      {lista.length === 0 && <option value="">{textoVazio}</option>}
      {kind === "image" || kind === "video"
        // Imagem e vídeo separados por onde rodam, como no Personagem (lib/gruposModelo.ts).
        ? gruposDeModelo(lista, nomeModelo).map(([grupo, itens]) => (
          <optgroup key={grupo} label={grupo}>
            {itens.map((m) => (
              <option key={m.slug} value={m.slug}>
                {m.is_unstable ? "⚠️ " : ""}{rotuloModelo(m)}{m.cost_credits != null ? ` · ${m.cost_credits} créd` : ""}
              </option>
            ))}
          </optgroup>
        ))
        : emOrdem(lista, (m) => m.display_name).map((m) => (
          <option key={m.slug} value={m.slug}>
            {m.is_unstable ? "⚠️ " : ""}{rotuloModelo(m)}{m.cost_credits != null ? ` · ${m.cost_credits} créd` : ""}
          </option>
        ))}
    </select>
  );

  const tentarBtn = status === "erro" ? (
    <button type="button" className="linkbtn" style={{ fontSize: ".76rem", whiteSpace: "nowrap" }} onClick={tentarDeNovo}>
      Tentar de novo
    </button>
  ) : null;

  if (compacto) {
    return tentarBtn ? <span style={{ display: "inline-flex", alignItems: "center", gap: 6 }}>{select}{tentarBtn}</span> : select;
  }
  if (label) {
    return (
      <div style={{ display: "flex", flexDirection: "column", gap: 5, ...style }}>
        <label className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>{label}</label>
        <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
          {select}
          {tentarBtn}
        </div>
      </div>
    );
  }
  return (
    <label style={{ display: "inline-flex", alignItems: "center", gap: 6, fontSize: ".78rem", color: "var(--muted)", ...style }} title={tip}>
      Modelo {select} {tentarBtn}
    </label>
  );
}
