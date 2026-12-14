/**
 * Parser e serializer bidirecional do roteiro Markdown para o Estúdio de Teleprompter Invisível.
 *
 * Formato por bloco:
 *   ## Slide 1 | camera | Título do slide | linha: A, B, C
 *   Texto da fala que aparece no teleprompter.
 */

export type Enquadramento = "camera" | "thirds" | "full";

export type TeleprompterSlide = {
  id: string;
  label: string;
  layout: Enquadramento;
  title: string;
  directive: string;
  speech: string;
};

export const ROTEIRO_INICIAL = `## Slide 1 | camera | Abertura forte
Bem-vindo! Este texto aparece no teleprompter perto da câmera, mas não entra no vídeo gravado.

## Slide 2 | thirds | Como o fluxo funciona | linha: Roteiro, Gravação, Publicação
No modo dois terços, sua câmera fica à direita enquanto a animação acompanha o que você explica à esquerda.

## Slide 3 | full | Resultado na prática | metricas: 0 OBS, 1080p, 1 Clique
E no modo tela cheia, o visual ocupa o quadro inteiro enquanto você narra em off lendo o teleprompter.`;

function normalizeLayout(raw: string): Enquadramento {
  const v = raw.trim().toLowerCase();
  if (v === "camera" || v === "thirds" || v === "full") return v;
  return "thirds";
}

/**
 * Separa o preâmbulo (texto antes do primeiro `## `) do restante do roteiro.
 * O preâmbulo não é slide, mas é preservado no roundtrip de serialização.
 */
export function extrairPreambuloRoteiro(markdown: string): string {
  const raw = String(markdown || "").replace(/\r\n/g, "\n").trim();
  if (!raw || /^##\s+/.test(raw)) return "";
  const m = raw.search(/^##\s+/m);
  return (m === -1 ? raw : raw.slice(0, m)).trim();
}

export function parseRoteiroTeleprompter(markdown: string): TeleprompterSlide[] {
  const raw = String(markdown || "").replace(/\r\n/g, "\n").trim();
  if (!raw) return [];

  // Preâmbulo (antes do primeiro `## `) não é slide.
  const first = raw.search(/^##\s+/m);
  const body = first === -1 ? "" : raw.slice(first);
  const blocks = body.split(/^##\s+/m).filter((b) => b.trim() !== "");
  const slides: TeleprompterSlide[] = [];

  blocks.forEach((block, idx) => {
    const lines = block.split("\n");
    const header = (lines[0] || "").trim();
    const speech = lines.slice(1).join("\n").trim();
    const parts = header.split("|").map((p) => p.trim());

    const label = parts[0] || `Slide ${idx + 1}`;
    const layout = normalizeLayout(parts[1] || "thirds");
    const title = parts[2] || label;
    const directive = parts.slice(3).join(" | ").trim();

    slides.push({
      id: `slide-${idx + 1}`,
      label,
      layout,
      title,
      directive,
      speech,
    });
  });

  return slides;
}

export function serializeRoteiroTeleprompter(slides: TeleprompterSlide[], preambulo = ""): string {
  const corpo = slides
    .map((s, idx) => {
      const label = s.label.trim() || `Slide ${idx + 1}`;
      const headerParts = [label, s.layout, s.title.trim() || label];
      if (s.directive.trim()) headerParts.push(s.directive.trim());
      return `## ${headerParts.join(" | ")}\n${s.speech.trim()}`;
    })
    .join("\n\n");
  const pre = preambulo.trim();
  return pre ? (corpo ? `${pre}\n\n${corpo}` : pre) : corpo;
}

export function parseDirectiveItems(directive: string): { kind: string; items: string[] } {
  const raw = directive.trim();
  const idx = raw.indexOf(":");
  if (idx <= 0) return { kind: "", items: [] };
  const kind = raw.slice(0, idx).trim().toLowerCase();
  const body = raw.slice(idx + 1).trim();
  const sep = kind === "compara" || kind === "comparacao" ? "|" : ",";
  const items = body.split(sep).map((s) => s.trim()).filter(Boolean).slice(0, 6);
  return { kind, items };
}
