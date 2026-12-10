// 🎨 SELETOR ÚNICO DE ESTILO (Estúdio: imagem e vídeo) — docs/PROPOSTA-CATALOGO-ESTILOS.md.
//
// Um item do seletor carrega a TÉCNICA base (o slug que o engine já entende) + a DIREÇÃO (texto).
// O catálogo é GLOBAL (igual para todas as marcas) e vem do servidor (GET /api/estilos); a direção
// nunca passa pelo cliente: o front manda só o `estiloId` e o servidor resolve texto e técnica.
// As personas do próprio cliente (aba Prompts) ficam ao lado, pelo `personaId`.
//
// Valor do <select> (string única):
//   ""            Automático (direção de fotografia em fotos)
//   "none"        Nenhum (pedido como escrevi)
//   "custom"      ✏️ Escrever o meu…
//   "e:<id>"      item do catálogo global
//   "p:<id>"      persona do próprio cliente (inclui o Diretor de Fotografia)
//   "t:<slug>"    só a técnica, sem direção extra

export type EstiloItem = { id: string; titulo: string; tecnica: string };
export type EstiloGrupo = { familia: string; itens: EstiloItem[] };
export type PersonaLite = { id: number; title: string };

// Família do título de uma persona: "🎨 Cor: Teal" → "Cor"; "3D: Meu" → "3D"; "Foto e cinema: X" →
// "Foto e cinema". Aceita dígitos, espaços e "/" no nome da família (antes: uma palavra só, só letras,
// então "3D" e "Foto e cinema" caíam em "Outros").
export const FAMILIA_RX = /^[^\p{L}\p{N}]*([\p{L}\p{N}][\p{L}\p{N} /]*?):\s*/u;
export const familiaDe = (t: string) => (t || "").match(FAMILIA_RX)?.[1]?.trim() ?? "Outros";
export const tituloLimpo = (t: string) => (t || "").replace(FAMILIA_RX, "").trim() || t;

/** O backend procura o Diretor de Fotografia por título (Prompt::DIRETOR_FOTO_*): imagem e vídeo. */
export const ehDiretorDeFotografia = (t: string) => /^\W*Diretor de Fotografia/u.test((t || "").replace(/^[^\p{L}]*/u, ""));

export const FAMILIA_FOTO = "Foto e cinema";
export const MEUS_ESTILOS = "Meus estilos";
export const SO_A_TECNICA = "Só a técnica";

/** Ordem do seletor: famílias do catálogo (a ordem já vem do servidor), depois as do cliente. */
export type GrupoSeletor = { rotulo: string; itens: { value: string; label: string }[] };

/**
 * Monta os grupos do <select> de Estilo: catálogo global + personas do cliente + técnicas puras.
 * - Personas de Cor ficam de fora (moram no seletor 🎨 Cor).
 * - O Diretor de Fotografia vira o 1º item de "Foto e cinema".
 * - Persona do cliente cuja família coincide com a do catálogo entra nela; as outras vão para "Meus estilos".
 */
export function montarGrupos(
  catalogo: EstiloGrupo[],
  personas: PersonaLite[],
  tecnicas: [string, string][],
): GrupoSeletor[] {
  const grupos: GrupoSeletor[] = catalogo.map((g) => ({
    rotulo: g.familia,
    itens: g.itens.map((i) => ({ value: `e:${i.id}`, label: i.titulo })),
  }));
  const meus: GrupoSeletor = { rotulo: MEUS_ESTILOS, itens: [] };
  for (const p of personas) {
    const fam = familiaDe(p.title);
    if (fam === "Cor") continue;
    const item = { value: `p:${p.id}`, label: tituloLimpo(p.title) };
    if (ehDiretorDeFotografia(p.title)) {
      let foto = grupos.find((g) => g.rotulo === FAMILIA_FOTO);
      if (!foto) { foto = { rotulo: FAMILIA_FOTO, itens: [] }; grupos.unshift(foto); }
      foto.itens.unshift({ ...item, label: "🎬 Diretor de Fotografia" });
      continue;
    }
    const alvo = grupos.find((g) => g.rotulo === fam);
    if (alvo) alvo.itens.push(item); else meus.itens.push(item);
  }
  if (meus.itens.length) grupos.push(meus);
  grupos.push({ rotulo: SO_A_TECNICA, itens: tecnicas.map(([v, label]) => ({ value: `t:${v}`, label })) });
  return grupos;
}

export type EstiloEscolhido = {
  /** slug de técnica (`style` do pedido) */
  style: string;
  estiloId?: string;
  personaId?: string;
  semPersona?: boolean;
  /** "custom": o texto digitado entra em `persona` */
  custom?: boolean;
};

/**
 * Traduz o valor do <select> no que o pedido envia. `padrao` = técnica quando o item não define uma
 * (imagem: "realista"; vídeo: "cinematografico"). O servidor reconfirma a técnica pelo `estiloId`.
 */
export function resolverEstilo(sel: string, grupos: EstiloGrupo[], padrao: string): EstiloEscolhido {
  if (sel.startsWith("e:")) {
    const id = sel.slice(2);
    const item = grupos.flatMap((g) => g.itens).find((i) => i.id === id);
    return { style: item?.tecnica || padrao, estiloId: id };
  }
  if (sel.startsWith("p:")) return { style: padrao, personaId: sel.slice(2) };
  if (sel.startsWith("t:")) return { style: sel.slice(2), semPersona: true };
  if (sel === "none") return { style: padrao, semPersona: true };
  if (sel === "custom") return { style: padrao, custom: true };
  return { style: padrao }; // "" = Automático
}

/** Item do catálogo que liga o PRESET Vox na aba Vídeo (família "Formato"). Mesmo id do servidor
 *  (console/app/Support/estilos-catalogo.php). */
export const ESTILO_VOX_ID = "formato-vox";
export const ESTILO_VOX_SEL = `e:${ESTILO_VOX_ID}`;

/** Técnicas de VÍDEO que o engine reconhece em videoStyleDirective (mesma lista do painel Clipe rápido). */
export const TECNICAS_VIDEO: [string, string][] = [
  ["cinematografico", "🎬 Cinematográfico"], ["dinamico", "⚡ Dinâmico"], ["documental", "📹 Documental"],
  ["timelapse", "⏱️ Timelapse"], ["anime", "🎌 Anime"], ["3d", "🧸 3D animado"],
  ["noir", "🎞️ Noir"], ["vintage", "📺 Vintage"], ["aereo", "🚁 Aéreo"],
  ["slowmotion", "🐢 Slow-motion"], ["cyberpunk", "🌃 Cyberpunk"], ["vlog", "🎙️ Vlog"],
];
