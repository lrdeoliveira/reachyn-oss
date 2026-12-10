import { useEffect, useMemo, useState } from "react";
import { sfetch } from "@/lib/api";
import { familiaDe, montarGrupos, type EstiloGrupo } from "@/lib/estilos";

/**
 * Seletor único de Estilo da imagem e do vídeo: catálogo global (GET /api/estilos) + personas do
 * cliente (aba Prompts), com a categoria escolhida ao lado e a persona de Cor separada.
 */
export function useEstilosDeMidia() {
  // PERSONAS de imagem — a direção de estilo que entra no prompt (lente, luz, grade, textura).
  // Vêm da aba Prompts (kind=image), então o cliente edita as nossas e cria as dele. "custom" =
  // escrever a minha agora, sem salvar; "" = sem persona.
  const [personas, setPersonas] = useState<{ id: number; title: string }[]>([]);
  // SELETOR ÚNICO "Estilo" (imagem): um valor só, ver lib/estilos.ts — "" Automático | "none" Nenhum |
  // "custom" escrever o meu | "e:<id>" catálogo global | "p:<id>" persona do cliente | "t:<slug>" só a técnica.
  // A escolha define a TÉCNICA (`style`, que o engine já entende) + a DIREÇÃO (resolvida no servidor pelo id).
  const [estiloSel, setEstiloSel] = useState("");
  const [personaText, setPersonaText] = useState(""); // texto livre quando estiloSel === "custom"
  // A persona de COR (família "Cor" da aba Prompts) segue no seletor 🎨 Cor, separada do Estilo; o servidor
  // anexa a direção dela depois da do estilo (corPersonaId).
  const [corId, setCorId] = useState("");
  const personasCor = useMemo(() => personas.filter((p) => familiaDe(p.title) === "Cor"), [personas]);
  const [estilosImg, setEstilosImg] = useState<EstiloGrupo[]>([]);
  const [estilosVid, setEstilosVid] = useState<EstiloGrupo[]>([]);
  useEffect(() => {
    sfetch("/api/prompts?kind=image").then((r) => r.json()).then((j) => {
      setPersonas(Array.isArray(j) ? j : j?.data ?? []);
    }).catch(() => {});
    sfetch("/api/estilos?kind=image").then((r) => r.json()).then((j) => { if (j?.ok) setEstilosImg(j.grupos || []); }).catch(() => {});
    sfetch("/api/estilos?kind=video").then((r) => r.json()).then((j) => { if (j?.ok) setEstilosVid(j.grupos || []); }).catch(() => {});
  }, []);
  const gruposImg = useMemo(() => montarGrupos(estilosImg, personas, []), [estilosImg, personas]);
  // Escolher um item sincroniza a técnica usada pelos outros botões (GIF/logo leem `imgStyle`).
  // Técnica voltou a ser seletor próprio (2026-12-07): escolher estilo NÃO muda a técnica.
  const escolherEstiloImg = (v: string) => setEstiloSel(v);
  const [catImg, setCatImg] = useState("");
  const categoriaImg = gruposImg.some((g) => g.rotulo === catImg) ? catImg : (gruposImg[0]?.rotulo ?? "");
  const escolherCatImg = (c: string) => { setCatImg(c); setEstiloSel(""); };
  // O "Refinar prompt" (CLI que reescrevia o pedido antes de gerar) saiu da tela em 2026-12-07,
  // a pedido do Luciano. A rota /api/studio/refiners e o campo `refiner` seguem no servidor.
  // Personas de VÍDEO — lista separada (movimento de câmera e ritmo, não composição do frame).
  // Mesmo seletor único do vídeo: catálogo (com o grupo "Formato") + personas do cliente + só a técnica.
  const [vidPersonas, setVidPersonas] = useState<{ id: number; title: string }[]>([]);
  const [vidEstiloSel, setVidEstiloSel] = useState("");
  const [vidPersonaText, setVidPersonaText] = useState("");
  const gruposVid = useMemo(() => montarGrupos(estilosVid, vidPersonas, []), [estilosVid, vidPersonas]);
  const escolherEstiloVid = (v: string) => setVidEstiloSel(v);
  const [catVid, setCatVid] = useState("");
  const categoriaVid = gruposVid.some((g) => g.rotulo === catVid) ? catVid : (gruposVid[0]?.rotulo ?? "");
  const escolherCatVid = (c: string) => { setCatVid(c); setVidEstiloSel(""); };
  useEffect(() => {
    sfetch("/api/prompts?kind=video").then((r) => r.json()).then((j) => {
      setVidPersonas(Array.isArray(j) ? j : j?.data ?? []);
    }).catch(() => {});
  }, []);

  return {
    setPersonas, estiloSel, personaText, setPersonaText, corId, setCorId, personasCor, estilosImg, estilosVid,
    gruposImg, escolherEstiloImg, categoriaImg, escolherCatImg,
    vidEstiloSel, vidPersonaText, setVidPersonaText, gruposVid, escolherEstiloVid, categoriaVid, escolherCatVid,
  };
}

export type EstilosDeMidia = ReturnType<typeof useEstilosDeMidia>;
