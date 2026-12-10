"use client";

// 🎥 Os quatro seletores de câmera e lente (lib/cameraLente.ts), no padrão Campo/GRADE das Etapas.
import { Aperture, Camera, Focus, ScanEye } from "lucide-react";
import { Campo, GRADE, SEL } from "@/components/ui/Etapas";
import { ABERTURAS, CAMERAS, FOCAIS, LENTES, type CameraLente } from "@/lib/cameraLente";

export function CameraLenteCampos({ valor, onChange }: { valor: CameraLente; onChange: (c: CameraLente) => void }) {
  const campo = (k: keyof CameraLente, rotulo: string, icone: typeof Camera, lista: { v: string; rotulo: string }[], dica: string) => (
    <Campo icone={icone} rotulo={rotulo}>
      <select value={valor[k]} onChange={(e) => onChange({ ...valor, [k]: e.target.value })} style={SEL} title={dica}>
        <option value="">Livre</option>
        {lista.map((o) => <option key={o.v} value={o.v}>{o.rotulo}</option>)}
      </select>
    </Campo>
  );
  return (
    <div style={GRADE}>
      {campo("camera", "Câmera", Camera, CAMERAS, "O corpo da câmera muda grão, cor e textura da imagem")}
      {campo("lente", "Lente", ScanEye, LENTES, "O tipo de lente muda reflexos, desfoque e o caráter da imagem")}
      {campo("focal", "Distância focal", Focus, FOCAIS, "Angular mostra mais do lugar; tele aproxima o fundo e valoriza rosto")}
      {campo("abertura", "Abertura", Aperture, ABERTURAS, "Aberto (f/1.4) desfoca o fundo; fechado (f/11) deixa tudo em foco")}
    </div>
  );
}
