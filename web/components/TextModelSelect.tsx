"use client";

// Seletor de MODELO DE TEXTO. Desde 2026-12-05 é só um atalho para o seletor único
// (components/Modelo.tsx): mesmo visual, mesma regra de padrão (nunca um instável) e a escolha
// fica lembrada entre as telas.
import { Modelo } from "@/components/Modelo";

export function TextModelSelect({ value, onChange, style, label, title, cheio, compacto }: {
  value: string;
  onChange: (slug: string) => void;
  style?: React.CSSProperties;
  label?: string;
  cheio?: boolean;
  compacto?: boolean;
  title?: string;
}) {
  return <Modelo kind="text" value={value} onChange={onChange} style={style} label={label} cheio={cheio} compacto={compacto}
    title={title || "Modelo do texto (resumo, roteiro, legenda). Os melhores custam mais créditos."} />;
}
