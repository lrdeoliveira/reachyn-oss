"use client";

// 🎚️ VOLUME DA TRILHA — um controle só para toda montagem com música (Vox, montador de clipes,
// vídeo do Estúdio, filme do roteiro). 0 a 100, com 50 = o nível padrão da mixagem. O valor fica
// salvo no navegador: ajusta uma vez e vale em todas as telas. Cada tela manda `musicVolume` no
// pedido (volumeDaTrilhaSalvo); o serviço de montagem sobe ou desce a trilha em relação à voz
// (até 12 dB para cada lado) e mantém o volume final da peça no padrão das plataformas.

import { useArmazenado } from "@/lib/navegador";
import { Volume2 } from "lucide-react";

const CHAVE = "reachyn.trilha.volume";
export const VOLUME_PADRAO = 50;

const limpar = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? Math.max(0, Math.min(100, Math.round(n))) : VOLUME_PADRAO;
};

/** O volume salvo neste navegador (50 se nunca foi ajustado). Para o corpo dos pedidos. */
export function volumeDaTrilhaSalvo(): number {
  try {
    const raw = localStorage.getItem(CHAVE);
    return raw === null ? VOLUME_PADRAO : limpar(raw);
  } catch {
    return VOLUME_PADRAO;
  }
}

export function rotuloDoVolume(v: number): string {
  if (v <= 15) return "bem baixa";
  if (v <= 40) return "baixa";
  if (v < 60) return "padrão";
  if (v < 85) return "alta";
  return "bem alta";
}

/**
 * Controle deslizante. Sem `valor`/`onMudar` ele cuida do valor salvo no navegador; com os dois,
 * vira um campo controlado (o piloto guarda o volume na configuração dele, no servidor).
 */
export function VolumeDaTrilha({ valor, onMudar, desligado }: { valor?: number; onMudar?: (v: number) => void; desligado?: boolean }) {
  const [salvo, gravar] = useArmazenado(CHAVE);
  const v = valor ?? (salvo === null ? VOLUME_PADRAO : limpar(salvo));
  const mudar = (n: number) => {
    const limpo = limpar(n);
    if (onMudar) { onMudar(limpo); return; }
    gravar(String(limpo));
  };
  return (
    <label style={{ display: "inline-flex", alignItems: "center", gap: 8, flexWrap: "wrap", opacity: desligado ? 0.5 : 1 }} title="Volume da trilha de fundo em relação à narração. O volume final do vídeo não muda.">
      <Volume2 size={14} style={{ color: "var(--muted)" }} />
      <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem" }}>Volume da trilha</span>
      <input type="range" min={0} max={100} step={5} value={v} disabled={desligado} aria-label="Volume da trilha"
        onChange={(e) => mudar(Number(e.target.value))} style={{ width: 140, accentColor: "var(--peach)" }} />
      <span className="txt" style={{ fontSize: ".78rem", minWidth: 96 }}>{v}% · {rotuloDoVolume(v)}</span>
    </label>
  );
}
