// O Acabamento grava o vídeo na máquina do cliente. Isso depende de o navegador saber codificar
// H.264 (WebCodecs). Esta checagem roda ao abrir a tela, para avisar ANTES de a pessoa escolher
// arquivo e esperar — não há caminho pelo servidor: sem suporte, a saída é trocar de navegador.

export type Suporte = { ok: true } | { ok: false; motivo: string };

let memo: Promise<Suporte> | null = null;

export function verificarSuporte(): Promise<Suporte> {
  memo ??= (async (): Promise<Suporte> => {
    if (typeof window === "undefined") return { ok: false, motivo: "Só funciona no navegador." };
    if (typeof VideoEncoder === "undefined" || typeof VideoDecoder === "undefined") {
      return { ok: false, motivo: "Este navegador não tem o recurso de gravar vídeo. Use o Edge ou o Chrome atualizados no computador." };
    }
    try {
      const { canEncodeVideo } = await import("mediabunny");
      if (!(await canEncodeVideo("avc", { width: 1080, height: 1920 }))) {
        return { ok: false, motivo: "Este navegador não grava vídeo no formato que as redes aceitam (H.264). Use o Edge ou o Chrome atualizados no computador." };
      }
      return { ok: true };
    } catch {
      return { ok: false, motivo: "Não foi possível carregar o motor de vídeo. Recarregue a página." };
    }
  })();
  return memo;
}
