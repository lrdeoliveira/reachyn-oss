"use client";

// 📊 MODELOS — tabela de comparação de tudo que está disponível para gerar (2026-12-05).
// Lê o MESMO catálogo do seletor de Modelo (então só mostra o que o seu plano pode usar) e
// junta o "para que serve" e o tempo medido de lib/modelosInfo.

import { useEffect, useState } from "react";
import { catalogo, type KindModelo, type ModeloInfo } from "@/components/Modelo";
import { marcaMotor, nomeModelo } from "@/lib/motor";
import { INFO_MODELOS } from "@/lib/modelosInfo";

const TIPOS: { kind: KindModelo; titulo: string }[] = [
  { kind: "image", titulo: "🖼️ Imagem" },
  { kind: "video", titulo: "🎬 Vídeo" },
  { kind: "audio", titulo: "🎙️ Áudio" },
  { kind: "text", titulo: "✍️ Texto" },
];

const th: React.CSSProperties = { textAlign: "left", padding: "8px 10px", fontSize: ".75rem", color: "var(--muted)", fontWeight: 600, borderBottom: "1px solid var(--line)", whiteSpace: "nowrap" };
const td: React.CSSProperties = { padding: "9px 10px", fontSize: ".84rem", borderBottom: "1px solid var(--line)", verticalAlign: "top" };

function onde(m: ModeloInfo): string {
  if (m.runs_on === "estudio") return "🎛️ ComfyUI";
  if (m.runs_on === "mac") return "💻 Local";
  return "☁️ Nuvem";
}

export default function ModelosPage() {
  const [porTipo, setPorTipo] = useState<Partial<Record<KindModelo, ModeloInfo[]>>>({});

  useEffect(() => {
    TIPOS.forEach(({ kind }) => catalogo(kind).then((l) => setPorTipo((p) => ({ ...p, [kind]: l }))));
  }, []);

  return (
    <>
      <h1 className="h1">Modelos</h1>
      <p className="sub">
        O que cada modelo disponível faz, onde roda e quanto custa, para escolher no seletor de Modelo.
        ☁️ nuvem · 🏠 GPU pequena (em casa, grátis) · 💻 máquina local (em viagem, grátis).
      </p>

      {TIPOS.map(({ kind, titulo }) => {
        const lista = porTipo[kind];
        return (
          <div key={kind} className="card" style={{ marginBottom: 14 }}>
            <div className="body" style={{ gap: 8 }}>
              <strong>{titulo}</strong>
              {!lista && <span className="sub">Carregando…</span>}
              {lista && lista.length === 0 && <span className="sub">Nenhum modelo disponível agora.</span>}
              {lista && lista.length > 0 && (
                <div style={{ overflowX: "auto" }}>
                  <table style={{ width: "100%", borderCollapse: "collapse" }}>
                    <thead>
                      <tr>
                        <th style={th}>Modelo</th>
                        <th style={th}>Onde roda</th>
                        <th style={th}>Para que serve</th>
                        {(kind === "image" || kind === "video") && <th style={th}>Aceita referência</th>}
                        <th style={th}>Tempo medido</th>
                      </tr>
                    </thead>
                    <tbody>
                      {lista.map((m) => {
                        const info = INFO_MODELOS[m.slug];
                        return (
                          <tr key={m.slug}>
                            <td style={td}>
                              <div style={{ fontWeight: 600 }}>{m.is_unstable ? "⚠️ " : ""}{nomeModelo(m)}</div>
                              {marcaMotor(m) && <div style={{ color: "var(--muted)", fontSize: ".75rem" }}>{marcaMotor(m)}</div>}
                            </td>
                            <td style={{ ...td, whiteSpace: "nowrap" }}>{onde(m)}</td>
                            <td style={td}>
                              {info?.uso ?? "—"}
                              {info?.limite && <div style={{ color: "var(--muted)", fontSize: ".76rem", marginTop: 3 }}>{info.limite}</div>}
                              {m.is_unstable && <div style={{ color: "var(--amber, #b45309)", fontSize: ".76rem", marginTop: 3 }}>{m.unstable_reason || "Instável agora: pode falhar."}</div>}
                            </td>
                            {(kind === "image" || kind === "video") && (
                              <td style={{ ...td, whiteSpace: "nowrap" }}>{(m.refs_max ?? 0) >= 1 ? `Sim (até ${m.refs_max})` : "Não"}</td>
                            )}
                            <td style={{ ...td, color: info?.tempo ? "var(--text)" : "var(--muted)" }}>{info?.tempo ?? "—"}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          </div>
        );
      })}
    </>
  );
}
