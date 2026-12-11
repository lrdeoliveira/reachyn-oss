"use client";

// ☁️ Colab na barra lateral: status do ComfyUI no Google Colab e, para o operador, os botões
// ⏻ (liga/desliga) e ⚡ Turbo (liga numa GPU maior). Só aparece quando o engine tem o controle
// configurado (COMFY_CONTROL_URL + COMFY_CONTROL_TOKEN); para quem não é operador, nem renderiza.
// O console recusa o comando de quem não é operador de qualquer forma. Guia: docs/COMFYUI-NO-COLAB.md.

import { Power, Zap } from "lucide-react";
import { colabEmTransicao, colabPronto, useMaquina, type StatusColab } from "@/lib/maquina";
import { useToast } from "@/components/ui/Toast";

/** Placa do botão Turbo. Precisa estar em COLAB_COMFY_GPUS do controle. */
const TURBO = process.env.NEXT_PUBLIC_COLAB_TURBO_GPU || "G4";

function estado(s: StatusColab | null): [string, string] {
  if (!s) return ["var(--line2)", "consultando…"];
  if (!s.reachable) return ["#d9534f", "controle sem conexão"];
  if (colabPronto(s)) return ["#3fbf5a", "pronto"];
  if (colabEmTransicao(s)) return ["#e0a300", s.service === "deactivating" ? "desligando…" : "ligando…"];
  if (s.service === "failed") return ["#d9534f", "caiu (ligue de novo)"];
  if (s.service === "external") return ["#e0a300", "aberta fora do Reachyn"];
  return ["var(--line2)", "desligado"];
}

export function ChaveColab({ operador }: { operador: boolean }) {
  const { colab, ligar, comando } = useMaquina();
  const toast = useToast();
  if (!operador || !colab?.configured) return null;

  const [cor, texto] = estado(colab);
  const ligado = ["active", "activating", "external", "failed"].includes(colab.service);
  const podeMandar = colab.reachable && !comando;
  const placa = colab.gpu && colab.service !== "inactive" ? ` · ${colab.gpu === TURBO ? `Turbo ${TURBO}` : colab.gpu}` : "";

  async function power(gpu?: string) {
    const acao = gpu || !ligado ? "start" : "stop";
    try {
      await ligar(acao, gpu);
      toast.ok(acao === "start"
        ? `Ligando o Colab${gpu ? ` no Turbo (${gpu})` : ""}… o ComfyUI abre em uns 3 minutos; os modelos levam mais.`
        : "Desligando o Colab: a sessão é encerrada e para de gastar unidades.");
    } catch (e) {
      toast.err(e instanceof Error ? e.message : "Falha no comando.");
    }
  }

  const saldo = typeof colab.units === "number"
    ? `${colab.units.toFixed(1)} unidades${colab.units_rate ? ` · ${colab.units_rate.toFixed(1)}/h agora` : ""}`
    : "";

  return (
    <div style={{ margin: "8px 0", padding: "8px 10px", border: "1px solid var(--line2)", borderRadius: 10, background: "var(--bg2)", fontSize: ".8rem" }}
      title="ComfyUI numa GPU do Google Colab. Gasta unidades enquanto ligado.">
      <div style={{ display: "flex", alignItems: "center", gap: 7 }}>
        <span>☁️ Colab</span>
        <span style={{ width: 8, height: 8, borderRadius: 999, background: cor, flex: "none" }} />
        <span style={{ color: "var(--muted)", fontSize: ".76rem", flex: 1, minWidth: 0, overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{texto}{placa}</span>
        <button className="mini" type="button" disabled={!podeMandar} onClick={() => power()}
          title={ligado ? "Desligar o Colab (encerra a sessão)" : "Ligar o ComfyUI no Colab"}
          aria-label={ligado ? "Desligar o Colab" : "Ligar o Colab"} style={{ padding: 0, color: cor.startsWith("#") ? cor : "var(--muted)" }}>
          <Power size={13} />
        </button>
      </div>
      {(saldo || !(ligado && colab.gpu === TURBO)) && (
        <div style={{ display: "flex", alignItems: "center", gap: 8, marginTop: 6 }}>
          <span style={{ color: "var(--muted)", fontSize: ".74rem", flex: 1 }}>{saldo}</span>
          {!(ligado && colab.gpu === TURBO) && colab.service !== "external" && (
            <button className="mini" type="button" disabled={!podeMandar} onClick={() => power(TURBO)}
              title={(ligado ? "Troca de placa: encerra a sessão atual e liga outra. " : "") + `Ligar numa GPU maior (${TURBO}) para vídeo e lotes pesados. Gasta bem mais unidades por hora.`}
              aria-label={`Ligar o Colab no Turbo (${TURBO})`} style={{ color: "#e0a300" }}>
              <Zap size={11} /> Turbo
            </button>
          )}
        </div>
      )}
    </div>
  );
}
