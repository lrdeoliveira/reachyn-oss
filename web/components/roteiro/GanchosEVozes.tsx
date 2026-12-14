"use client";
// 🎣 Três ganchos e 🔊 amostras de voz — duas janelas da barra do Roteiro.
//
// As duas existem pelo mesmo motivo: decidir a parte barata ANTES de gastar na cara. A abertura
// do filme e a voz do narrador são o que mais muda o resultado, e testar as duas custa uma
// geração de texto e uma narração — contra um filme inteiro para descobrir depois.
//
// Nada aqui muda o roteiro sozinho: as janelas mostram opções e quem aplica é o operador.

import { Modelo, modeloEscolhido } from "@/components/Modelo";
import { useMemo, useState } from "react";
import { Console, type Voice } from "@/lib/api";
import { FALA_CPS } from "@/lib/roteiro";
import { useFecharComEsc } from "@/components/ui/Modal";

export const MAX_VOZES_AMOSTRA = 6;

const ROTULO_GANCHO: Record<string, { nome: string; dica: string }> = {
  pergunta: { nome: "Pergunta", dica: "abre uma dúvida que o resto do roteiro responde" },
  choque: { nome: "Choque", dica: "afirmação contraintuitiva ou o dado mais forte do roteiro" },
  cena: { nome: "Cena", dica: "começa no meio de um momento concreto" },
};

const fundo: React.CSSProperties = {
  position: "fixed", inset: 0, zIndex: 1200, background: "rgba(0,0,0,.86)",
  display: "flex", alignItems: "center", justifyContent: "center", padding: 20,
};
const caixa: React.CSSProperties = {
  background: "var(--panel)", border: "1px solid var(--line2)", borderRadius: 14,
  width: "min(640px, 100%)", maxHeight: "88vh", overflowY: "auto", padding: 20,
  display: "flex", flexDirection: "column", gap: 14,
};
const cartao: React.CSSProperties = {
  background: "var(--bg2)", border: "1px solid var(--line2)", borderRadius: 10, padding: "12px 14px",
  display: "flex", flexDirection: "column", gap: 8,
};

/** O canvas escuta teclado no documento; sem isto cada tecla na janela vira evento do grafo. */
const semTeclado = {
  onKeyDown: (e: React.KeyboardEvent) => e.stopPropagation(),
  onKeyUp: (e: React.KeyboardEvent) => e.stopPropagation(),
};

function mensagem(e: unknown, padrao: string): string {
  return e instanceof Error && e.message ? e.message.slice(0, 160) : padrao;
}

// ── 🎣 Três ganchos ───────────────────────────────────────────────────────────────────────────

export function PainelGanchos({ aberto, onFechar, ideia, abertura, resto, duracao, onAplicar }: {
  aberto: boolean;
  onFechar: () => void;
  ideia: string;      // nome ou ideia do filme
  abertura: string;   // narração atual da 1ª cena
  resto: string;      // narração das demais cenas, em ordem
  duracao: string;    // duração do clipe da 1ª cena ("5" | "10")
  onAplicar: (texto: string) => void;
}) {
  useFecharComEsc(onFechar, aberto);
  const [ganchos, setGanchos] = useState<{ kind: string; text: string }[]>([]);
  const [carregando, setCarregando] = useState(false);
  const [erro, setErro] = useState("");
  // Teto da fala pela duração do clipe: a mesma régua que avisa quando a narração não cabe.
  const maxChars = Math.round((Number(duracao) || 5) * FALA_CPS);

  const gerar = async () => {
    setCarregando(true);
    setErro("");
    try {
      const r = await Console.hooks({ brief: ideia, opening: abertura, script: resto, maxChars, textModel: modeloEscolhido("text") || undefined });
      const lista = (r.hooks ?? []).filter((h) => h?.text);
      if (!lista.length) throw new Error("Não saiu nenhuma abertura utilizável. Tente de novo.");
      setGanchos(lista);
    } catch (e) {
      setErro(mensagem(e, "Não foi possível gerar os ganchos agora."));
    } finally {
      setCarregando(false);
    }
  };

  // Fechou a janela: as opções antigas não valem para o roteiro que pode ter mudado.
  // (Ajuste na renderização: só age quando `aberto` muda para falso.)
  const [abertoVisto, setAbertoVisto] = useState(aberto);
  if (abertoVisto !== aberto) {
    setAbertoVisto(aberto);
    if (!aberto) { setGanchos([]); setErro(""); }
  }

  if (!aberto) return null;
  return (
    <div onClick={() => !carregando && onFechar()} style={fundo}>
      <div className="nodrag nowheel" onClick={(e) => e.stopPropagation()} {...semTeclado} style={caixa}>
        <div>
          <h2 style={{ margin: 0, fontSize: "1.05rem" }}>🎣 Três ganchos para a abertura</h2>
          <p className="txt" style={{ color: "var(--muted)", fontSize: ".85rem", margin: "6px 0 0" }}>
            Três jeitos de começar o mesmo roteiro. Só a fala da primeira cena muda; o resto fica como está.
            Custa uma geração de texto.
          </p>
        </div>

        <div style={cartao}>
          <span style={{ color: "var(--muted)", fontSize: ".75rem" }}>Abertura atual</span>
          <span style={{ fontSize: ".92rem", lineHeight: 1.5 }}>{abertura || "(a primeira cena ainda não tem narração)"}</span>
        </div>

        {ganchos.map((g) => {
          const rot = ROTULO_GANCHO[g.kind] ?? { nome: g.kind, dica: "" };
          const passou = g.text.length > maxChars;
          return (
            <div key={g.kind} style={cartao}>
              <span style={{ color: "var(--muted)", fontSize: ".75rem" }}>
                <strong style={{ color: "var(--text)" }}>{rot.nome}</strong>{rot.dica ? ` — ${rot.dica}` : ""}
              </span>
              <span style={{ fontSize: ".95rem", lineHeight: 1.5 }}>{g.text}</span>
              <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
                <button className="btn ok sm" onClick={() => { onAplicar(g.text); onFechar(); }}>Usar esta abertura</button>
                {passou && (
                  <span style={{ color: "#f2c78a", fontSize: ".78rem" }}>
                    Um pouco longa para um clipe de {duracao}s — a tela avisa na cena se precisar ajustar.
                  </span>
                )}
              </div>
            </div>
          );
        })}

        {erro && <span style={{ color: "#f2a3a3", fontSize: ".85rem" }}>{erro}</span>}

        <div style={{ display: "flex", gap: 10, justifyContent: "flex-end" }}>
          <button className="btn no sm" onClick={onFechar} disabled={carregando}>Fechar</button>
          <Modelo kind="text" title="Modelo de IA que escreve os ganchos" />
          <button className="btn ok sm" onClick={gerar} disabled={carregando}>
            {carregando ? "Gerando…" : ganchos.length ? "Gerar outros três" : "Gerar três ganchos"}
          </button>
        </div>
      </div>
    </div>
  );
}

// ── 🔊 Amostras de voz ────────────────────────────────────────────────────────────────────────

export function PainelVozes({ aberto, onFechar, vozes, texto, voiceId, audioModel, onEscolher }: {
  aberto: boolean;
  onFechar: () => void;
  vozes: Voice[];
  texto: string;        // narração da 1ª cena — a amostra usa a primeira frase dela
  voiceId: string;      // voz atual do filme ("" = padrão)
  audioModel?: string;  // modelo de narração escolhido na barra
  onEscolher: (id: string) => void;
}) {
  useFecharComEsc(onFechar, aberto);
  const [marcadas, setMarcadas] = useState<string[]>([]);
  const [amostras, setAmostras] = useState<{ voice_id: string; url: string }[]>([]);
  const [falharam, setFalharam] = useState<string[]>([]);
  const [frase, setFrase] = useState("");
  const [carregando, setCarregando] = useState(false);
  const [erro, setErro] = useState("");
  const nomes = useMemo(() => new Map(vozes.map((v) => [v.id, v.name])), [vozes]);

  // Ao abrir: a voz atual já vem marcada, para comparar as outras com ela.
  const [aberturaVista, setAberturaVista] = useState<{ aberto: boolean; voiceId: string | undefined; vozes: typeof vozes } | null>(null);
  if (aberturaVista === null || aberturaVista.aberto !== aberto || aberturaVista.voiceId !== voiceId || aberturaVista.vozes !== vozes) {
    setAberturaVista({ aberto, voiceId, vozes });
    if (aberto) {
      setMarcadas(voiceId && vozes.some((v) => v.id === voiceId) ? [voiceId] : []);
      setAmostras([]); setFalharam([]); setErro(""); setFrase("");
    }
  }

  const alternar = (id: string) => setMarcadas((m) =>
    m.includes(id) ? m.filter((x) => x !== id) : m.length >= MAX_VOZES_AMOSTRA ? m : [...m, id]);

  const gerar = async () => {
    setCarregando(true);
    setErro("");
    try {
      const r = await Console.voiceSamples(texto, marcadas, audioModel);
      if (!r.ok || !r.samples?.length) throw new Error(r.error || "Não foi possível gerar as amostras agora.");
      setAmostras(r.samples);
      setFalharam(r.failed ?? []);
      setFrase(r.text ?? "");
    } catch (e) {
      setErro(mensagem(e, "Não foi possível gerar as amostras agora."));
    } finally {
      setCarregando(false);
    }
  };

  if (!aberto) return null;
  const semTexto = !texto.trim();
  return (
    <div onClick={() => !carregando && onFechar()} style={fundo}>
      <div className="nodrag nowheel" onClick={(e) => e.stopPropagation()} {...semTeclado} style={caixa}>
        <div>
          <h2 style={{ margin: 0, fontSize: "1.05rem" }}>🔊 Ouvir as vozes com o seu texto</h2>
          <p className="txt" style={{ color: "var(--muted)", fontSize: ".85rem", margin: "6px 0 0" }}>
            Marque até {MAX_VOZES_AMOSTRA} vozes. Cada uma lê a primeira frase do roteiro.
            A rodada inteira custa uma narração.
          </p>
        </div>

        {semTexto ? (
          <span style={{ color: "#f2c78a", fontSize: ".88rem" }}>
            Escreva a narração da primeira cena para ouvir as vozes com ela.
          </span>
        ) : (
          <div style={{ display: "flex", flexWrap: "wrap", gap: 8 }}>
            {vozes.map((v) => {
              const on = marcadas.includes(v.id);
              const cheio = !on && marcadas.length >= MAX_VOZES_AMOSTRA;
              return (
                <button key={v.id} onClick={() => alternar(v.id)} disabled={carregando || cheio}
                  title={cheio ? `No máximo ${MAX_VOZES_AMOSTRA} por rodada` : undefined}
                  className={on ? "chip sm on" : "chip sm"}>
                  {on ? "✓ " : ""}{v.name}{v.id === voiceId ? " (atual)" : ""}
                </button>
              );
            })}
          </div>
        )}

        {frase && (
          <div style={cartao}>
            <span style={{ color: "var(--muted)", fontSize: ".75rem" }}>Frase lida</span>
            <span style={{ fontSize: ".9rem", lineHeight: 1.5 }}>{frase}</span>
          </div>
        )}

        {amostras.map((a) => (
          <div key={a.voice_id} style={cartao}>
            <strong style={{ fontSize: ".9rem" }}>{nomes.get(a.voice_id) ?? a.voice_id}</strong>
            <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
              <audio controls preload="none" src={a.url} style={{ height: 34, flex: "1 1 260px" }} />
              <button className="btn ok sm" onClick={() => { onEscolher(a.voice_id); onFechar(); }}>Usar esta voz</button>
            </div>
          </div>
        ))}

        {falharam.length > 0 && (
          <span style={{ color: "#f2c78a", fontSize: ".82rem" }}>
            Não saiu: {falharam.map((id) => nomes.get(id) ?? id).join(", ")}.
          </span>
        )}
        {erro && <span style={{ color: "#f2a3a3", fontSize: ".85rem" }}>{erro}</span>}

        <div style={{ display: "flex", gap: 10, justifyContent: "flex-end" }}>
          <button className="btn no sm" onClick={onFechar} disabled={carregando}>Fechar</button>
          <button className="btn ok sm"
            onClick={gerar} disabled={carregando || semTexto || !marcadas.length}>
            {carregando ? "Gerando amostras…" : `Gerar ${marcadas.length || ""} amostra${marcadas.length === 1 ? "" : "s"}`.replace("  ", " ")}
          </button>
        </div>
      </div>
    </div>
  );
}
