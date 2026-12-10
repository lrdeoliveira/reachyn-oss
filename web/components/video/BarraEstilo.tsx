"use client";

// 🎨 ESTILO E DIREÇÃO — a barra do TOPO da aba Vídeo (Técnica | Categoria | Estilo). Fica antes de
// qualquer botão de gerar porque o estilo decide o resto: o Vox liga o preset inteiro (motor
// próprio, 2 artes, tipografia) e esconde os controles que ele ignora; os demais estilos seguem o
// caminho genérico. O catálogo é o ÚNICO (GET /api/estilos?kind=video, o mesmo do Clipe rápido):
// Vox é um item dele, na família "Formato".
import { useMemo } from "react";
import { montarGrupos, TECNICAS_VIDEO, ESTILO_VOX_SEL, type EstiloGrupo, type GrupoSeletor, type PersonaLite } from "@/lib/estilos";
import { emOrdem } from "@/lib/ordem";
import { Brush, Shapes, Sparkles } from "lucide-react";
import { Campo, GRADE, SEL } from "@/components/ui/Etapas";


/** Grupos do seletor: catálogo (Vox incluso) + as personas de vídeo do próprio cliente. */
export function useGruposEstilo(catalogo: EstiloGrupo[], personas: PersonaLite[]): GrupoSeletor[] {
  return useMemo(() => montarGrupos(catalogo, personas, []), [catalogo, personas]);
}

/** Categoria que contém o estilo escolhido (ou a 1ª da lista) — a categoria acompanha a escolha. */
export function categoriaDe(grupos: GrupoSeletor[], estiloSel: string, escolhida: string): string {
  const dona = grupos.find((g) => g.itens.some((i) => i.value === estiloSel));
  if (dona) return dona.rotulo;
  return grupos.some((g) => g.rotulo === escolhida) ? escolhida : (grupos[0]?.rotulo ?? "");
}

export function BarraEstilo({
  grupos, tecnica, onTecnica, categoria, onCategoria, estiloSel, onEstilo, travado,
}: {
  grupos: GrupoSeletor[]; tecnica: string; onTecnica: (v: string) => void;
  categoria: string; onCategoria: (v: string) => void;
  estiloSel: string; onEstilo: (v: string) => void; travado?: boolean;
}) {
  const ehVox = estiloSel === ESTILO_VOX_SEL;
  const itens = grupos.find((g) => g.rotulo === categoria)?.itens ?? [];
  return (
    <div style={GRADE}>
      <Campo icone={Brush} rotulo="Técnica">
        <select value={ehVox ? "" : tecnica} onChange={(e) => onTecnica(e.target.value)} style={SEL} disabled={travado || ehVox}
          title={ehVox ? "No Vox a técnica é a do formato (colagem de papel em stop-motion)." : "Como o vídeo é filmado: cinematográfico, dinâmico, anime, 3D…"}>
          {ehVox && <option value="">Colagem de papel (Vox)</option>}
          {TECNICAS_VIDEO.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
        </select>
      </Campo>
      {grupos.length > 0 && (
        <Campo icone={Shapes} rotulo="Categoria">
          <select value={categoria} onChange={(e) => onCategoria(e.target.value)} style={SEL} disabled={travado}
            title="Escolha a categoria: o seletor Estilo, ao lado, mostra só os estilos dela. 'Formato' define a estrutura da peça (Vox, gancho, produto 360°…).">
            {emOrdem(grupos, (g) => g.rotulo).map((g) => <option key={g.rotulo} value={g.rotulo}>{g.rotulo}</option>)}
          </select>
        </Campo>
      )}
      <Campo icone={Sparkles} rotulo="Estilo" largo>
        <select value={estiloSel} onChange={(e) => onEstilo(e.target.value)} style={SEL} disabled={travado}
          title="A direção do estilo vale para a peça inteira (quadro e movimento). 'Vox' liga o formato editorial completo, com motor e linguagem próprios.">
          <option value="">Automático (pela técnica)</option>
          {emOrdem(itens, (i) => i.label).map((i) => <option key={i.value} value={i.value}>{i.label}</option>)}
        </select>
      </Campo>
    </div>
  );
}
