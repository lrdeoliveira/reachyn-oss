import { useState } from "react";
import type { RefRole } from "./tipos";

/**
 * Imagem de partida da geração (i2i na imagem, i2v no vídeo) e as referências extras com papel.
 * O mesmo estado serve o card de Imagem e o de Vídeo.
 */
export function useReferencias() {
  // Imagem usada como INPUT do vídeo (i2v / vídeo sincronizado). Vazio = geração por texto (padrão).
  const [inputImageUrl, setInputImageUrl] = useState("");
  const [inputImageSource, setInputImageSource] = useState<"" | "upload" | "galeria">("");
  // PAPEL da referência principal + até 2 refs EXTRAS (o backend aceita 3). Uma referência sem
  // papel é ambígua: o modelo não sabe se copia o assunto, o enquadramento ou só a paleta, e
  // acaba copiando tudo. `inputImageUrl` segue sendo a ref #1 porque o painel de vídeo (i2v) usa
  // ela como primeiro quadro — lá é sempre UMA imagem.
  const [refRole, setRefRole] = useState<RefRole>("identidade");
  const [refsExtra, setRefsExtra] = useState<{ url: string; role: RefRole }[]>([]);
  const [pickerAlvo, setPickerAlvo] = useState<"principal" | "extra">("principal");
  const [pickerOpen, setPickerOpen] = useState(false);

  /** Ref extra (papel default = direção de arte: quem manda 2ª imagem quase sempre quer o LOOK
   *  dela, não outro assunto). Teto 3 = cap do backend. */
  function adicionarRefExtra(url: string) {
    setRefsExtra((cur) => (cur.length >= 2 || cur.some((r) => r.url === url) ? cur : [...cur, { url, role: "estilo" }]));
  }
  function escolherDaGaleria(url: string) {
    if (pickerAlvo === "extra") { adicionarRefExtra(url); setPickerOpen(false); return; }
    setInputImageUrl(url); setInputImageSource("galeria"); setPickerOpen(false);
  }
  /** A imagem acabou de subir do computador: vira a base ou uma referência extra, conforme o alvo. */
  function usarEnviada(url: string) {
    if (pickerAlvo === "extra") adicionarRefExtra(url);
    else { setInputImageUrl(url); setInputImageSource("upload"); }
  }
  function limparInput() { setInputImageUrl(""); setInputImageSource(""); setRefsExtra([]); setRefRole("identidade"); }

  return {
    inputImageUrl, inputImageSource, refRole, setRefRole, refsExtra, setRefsExtra,
    pickerAlvo, setPickerAlvo, pickerOpen, setPickerOpen,
    adicionarRefExtra, escolherDaGaleria, usarEnviada, limparInput,
  };
}

export type Referencias = ReturnType<typeof useReferencias>;
