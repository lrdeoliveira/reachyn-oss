// ✂️ Motor do Acabamento — monta um MP4 NO NAVEGADOR, sem servidor e sem gastar crédito.
//
// Uma função só (`montar`) atende as quatro abas: recebe uma fila de TRECHOS (clipe do usuário ou
// cartela de texto), um tamanho de saída e, opcionalmente, uma CAMADA desenhada por cima de cada
// quadro (legenda, texto animado). Redimensionar = 1 clipe em outro tamanho; Juntar = N trechos;
// Legendar e Texto animado = 1 clipe + camada.
//
// Como funciona: cada quadro do clipe é decodificado, desenhado num canvas do tamanho de saída,
// recebe a camada e é codificado em H.264. O áudio de cada trecho é reamostrado para 48 kHz
// estéreo e emendado na mesma ordem; cartela e clipe mudo entram como silêncio do MESMO tamanho
// do vídeo, e é isso que mantém som e imagem alinhados de ponta a ponta.
//
// A biblioteca (mediabunny) só é carregada quando alguém manda montar: ela não pesa no resto do
// painel e nunca roda no servidor.

export type Encaixe = "preencher" | "caber";

/** Desenha sobre o quadro já pronto. `t` = segundos desde o início do VÍDEO FINAL. */
export type Camada = (ctx: Ctx2D, t: number, largura: number, altura: number) => void;

export type Ctx2D = CanvasRenderingContext2D | OffscreenCanvasRenderingContext2D;

export type TrechoClipe = { tipo: "clipe"; arquivo: Blob; inicio?: number; fim?: number };
export type TrechoCartela = { tipo: "cartela"; texto: string; duracao: number; fundo?: string; cor?: string };
export type Trecho = TrechoClipe | TrechoCartela;

export type OpcoesMontagem = {
  largura: number;
  altura: number;
  encaixe?: Encaixe;
  /** Só vale em "caber": o que preenche as sobras. "desfocado" usa o próprio vídeo borrado. */
  fundo?: "desfocado" | string;
  camada?: Camada;
  aoProgresso?: (fracao: number) => void;
  sinal?: AbortSignal;
};

export type Resultado = { arquivo: Blob; duracao: number; largura: number; altura: number; comAudio: boolean };

export const FORMATOS = [
  { id: "9:16", rotulo: "Vertical 9:16", dica: "Reels, Shorts, TikTok", largura: 1080, altura: 1920 },
  { id: "1:1", rotulo: "Quadrado 1:1", dica: "Feed", largura: 1080, altura: 1080 },
  { id: "4:5", rotulo: "Retrato 4:5", dica: "Feed do Instagram", largura: 1080, altura: 1350 },
  { id: "16:9", rotulo: "Horizontal 16:9", dica: "YouTube, LinkedIn", largura: 1920, altura: 1080 },
] as const;

export type FormatoId = (typeof FORMATOS)[number]["id"];

const TAXA_AUDIO = 48000;
const QUADROS_CARTELA = 30;
/** Limite de segurança: o áudio de cada trecho fica inteiro na memória enquanto é reamostrado. */
export const DURACAO_MAXIMA = 10 * 60;

/** Erro com texto já pronto para a tela. O que não for `Aviso` vem da biblioteca, em inglês. */
export class Aviso extends Error {}

/** Texto para mostrar ao usuário: o nosso aviso como está; erro da biblioteca vira frase genérica. */
export function mensagem(e: unknown, generica: string): string {
  if (e instanceof Aviso) return e.message;
  console.error("[acabamento]", e);
  return generica;
}

export class MontagemCancelada extends Error {
  constructor() { super("Montagem cancelada."); }
}

/** 8 Mbps em 1080p, proporcional à área e com piso para tamanhos pequenos. */
export function taxaDeVideo(largura: number, altura: number): number {
  return Math.max(2_000_000, Math.round((8_000_000 * largura * altura) / (1920 * 1080)));
}

/** Onde desenhar a origem (ow×oh) dentro do destino (dw×dh). */
export function retanguloDeEncaixe(ow: number, oh: number, dw: number, dh: number, encaixe: Encaixe) {
  const escala = encaixe === "preencher" ? Math.max(dw / ow, dh / oh) : Math.min(dw / ow, dh / oh);
  const w = ow * escala;
  const h = oh * escala;
  return { x: (dw - w) / 2, y: (dh - h) / 2, w, h };
}

/** Quebra o texto em linhas que cabem em `maximo` pixels. */
export function quebrarLinhas(ctx: Ctx2D, texto: string, maximo: number): string[] {
  const linhas: string[] = [];
  for (const paragrafo of texto.split("\n")) {
    let atual = "";
    for (const palavra of paragrafo.split(/\s+/).filter(Boolean)) {
      const tentativa = atual ? `${atual} ${palavra}` : palavra;
      if (atual && ctx.measureText(tentativa).width > maximo) { linhas.push(atual); atual = palavra; }
      else atual = tentativa;
    }
    linhas.push(atual);
  }
  return linhas;
}

export const FONTE = 'Inter, system-ui, -apple-system, "Segoe UI", sans-serif';

export function desenharCartela(ctx: Ctx2D, largura: number, altura: number, c: { texto: string; fundo?: string; cor?: string }) {
  ctx.save();
  ctx.fillStyle = c.fundo || "#0f0d0c";
  ctx.fillRect(0, 0, largura, altura);
  const tamanho = Math.round(Math.min(largura, altura) * 0.075);
  ctx.font = `800 ${tamanho}px ${FONTE}`;
  ctx.fillStyle = c.cor || "#ffffff";
  ctx.textAlign = "center";
  ctx.textBaseline = "middle";
  const linhas = quebrarLinhas(ctx, c.texto.trim(), largura * 0.82);
  const passo = tamanho * 1.25;
  const topo = altura / 2 - ((linhas.length - 1) * passo) / 2;
  linhas.forEach((l, i) => ctx.fillText(l, largura / 2, topo + i * passo));
  ctx.restore();
}

function novoCanvas(largura: number, altura: number): HTMLCanvasElement | OffscreenCanvas {
  if (typeof OffscreenCanvas !== "undefined") return new OffscreenCanvas(largura, altura);
  const c = document.createElement("canvas");
  c.width = largura; c.height = altura;
  return c;
}

const par = (n: number) => Math.max(2, Math.round(n / 2) * 2);

/** Duração e tamanho de um vídeo, para a tela mostrar antes de montar. */
export async function lerClipe(arquivo: Blob): Promise<{ duracao: number; largura: number; altura: number; temAudio: boolean }> {
  const mb = await import("mediabunny");
  const entrada = new mb.Input({ source: new mb.BlobSource(arquivo), formats: mb.ALL_FORMATS });
  try {
    const video = await entrada.getPrimaryVideoTrack();
    if (!video) throw new Aviso("Este arquivo não tem imagem de vídeo.");
    const audio = await entrada.getPrimaryAudioTrack();
    return { duracao: await video.computeDuration(), largura: video.displayWidth, altura: video.displayHeight, temAudio: !!audio };
  } finally {
    entrada.dispose();
  }
}

export async function montar(trechos: Trecho[], op: OpcoesMontagem): Promise<Resultado> {
  if (trechos.length === 0) throw new Aviso("Nada para montar.");
  const mb = await import("mediabunny");
  const largura = par(op.largura);
  const altura = par(op.altura);
  const encaixe = op.encaixe ?? "preencher";
  const parar = () => { if (op.sinal?.aborted) throw new MontagemCancelada(); };

  const taxa = taxaDeVideo(largura, altura);
  if (!(await mb.canEncodeVideo("avc", { width: largura, height: altura, bitrate: taxa }))) {
    throw new Aviso("Este navegador não grava vídeo neste tamanho. Use o Edge ou o Chrome atualizados no computador.");
  }

  // 1) Abre os clipes e mede tudo antes de gravar: o progresso e a trilha de áudio dependem do total.
  type Aberto =
    | { tipo: "cartela"; t: TrechoCartela; duracao: number }
    | { tipo: "clipe"; entrada: InstanceType<typeof mb.Input>; video: NonNullable<Awaited<ReturnType<InstanceType<typeof mb.Input>["getPrimaryVideoTrack"]>>>;
        audio: Awaited<ReturnType<InstanceType<typeof mb.Input>["getPrimaryAudioTrack"]>>; inicio: number; fim: number; duracao: number };
  const abertos: Aberto[] = [];
  const fechar = () => abertos.forEach((a) => { if (a.tipo === "clipe") a.entrada.dispose(); });

  try {
    for (const t of trechos) {
      parar();
      if (t.tipo === "cartela") {
        abertos.push({ tipo: "cartela", t, duracao: Math.max(0.5, Math.min(15, t.duracao)) });
        continue;
      }
      const entrada = new mb.Input({ source: new mb.BlobSource(t.arquivo), formats: mb.ALL_FORMATS });
      const video = await entrada.getPrimaryVideoTrack();
      if (!video) { entrada.dispose(); throw new Aviso("Um dos arquivos não tem imagem de vídeo."); }
      if (!(await video.canDecode())) { entrada.dispose(); throw new Aviso("Este navegador não consegue ler um dos vídeos (formato não suportado)."); }
      let audio = await entrada.getPrimaryAudioTrack();
      if (audio && !(await audio.canDecode())) audio = null;
      const primeiro = await video.getFirstTimestamp();
      const ultimo = await video.computeDuration();
      const inicio = Math.max(primeiro, t.inicio ?? primeiro);
      const fim = Math.min(ultimo, t.fim ?? ultimo);
      if (fim - inicio < 0.05) { entrada.dispose(); throw new Aviso("Um dos trechos ficou sem duração."); }
      abertos.push({ tipo: "clipe", entrada, video, audio, inicio, fim, duracao: fim - inicio });
    }

    const total = abertos.reduce((s, a) => s + a.duracao, 0);
    if (total > DURACAO_MAXIMA) throw new Aviso(`O vídeo final passaria de ${DURACAO_MAXIMA / 60} minutos. Monte em partes menores.`);
    const comAudio = abertos.some((a) => a.tipo === "clipe" && a.audio);

    // 2) Saída: H.264 + AAC em MP4, que é o que todas as redes aceitam.
    const tela = novoCanvas(largura, altura);
    const ctx = tela.getContext("2d", { alpha: false }) as Ctx2D | null;
    if (!ctx) throw new Aviso("Não foi possível preparar a área de desenho.");
    const apoio = op.fundo === "desfocado" && encaixe === "caber" ? novoCanvas(par(largura / 20), par(altura / 20)) : null;
    const ctxApoio = apoio ? (apoio.getContext("2d", { alpha: false }) as Ctx2D | null) : null;

    const saida = new mb.Output({ format: new mb.Mp4OutputFormat({ fastStart: "in-memory" }), target: new mb.BufferTarget() });
    const fonteVideo = new mb.CanvasSource(tela, { codec: "avc", bitrate: taxa, keyFrameInterval: 2 });
    saida.addVideoTrack(fonteVideo);

    let fonteAudio: InstanceType<typeof mb.AudioBufferSource> | null = null;
    if (comAudio) {
      if (!(await mb.canEncodeAudio("aac", { numberOfChannels: 2, sampleRate: TAXA_AUDIO }))) {
        const { registerAacEncoder } = await import("@mediabunny/aac-encoder");
        registerAacEncoder();
      }
      fonteAudio = new mb.AudioBufferSource({ codec: "aac", bitrate: 192_000 });
      saida.addAudioTrack(fonteAudio);
    }
    await saida.start();

    try {
      let base = 0; // onde o trecho atual começa no vídeo final
      const avisar = (feito: number) => op.aoProgresso?.(Math.min(0.99, feito / total));

      for (const a of abertos) {
        parar();
        if (a.tipo === "cartela") {
          const n = Math.max(1, Math.round(a.duracao * QUADROS_CARTELA));
          for (let i = 0; i < n; i++) {
            parar();
            const t = (i * a.duracao) / n;
            desenharCartela(ctx, largura, altura, a.t);
            op.camada?.(ctx, base + t, largura, altura);
            await fonteVideo.add(base + t, a.duracao / n);
            avisar(base + t);
          }
          if (fonteAudio) await fonteAudio.add(silencio(a.duracao));
        } else {
          const coletor = new mb.CanvasSink(a.video, { poolSize: 2 });
          let ultimoFim = 0;
          for await (const q of coletor.canvases(a.inicio, a.fim)) {
            parar();
            // O quadro que já estava na tela em `inicio` vem com tempo anterior: prende em 0.
            const t = Math.max(0, q.timestamp - a.inicio);
            const dur = Math.min(Math.max(q.duration, 1 / 120), a.duracao - t);
            if (dur <= 0) continue;
            const origem = q.canvas;
            if (encaixe === "caber") {
              if (apoio && ctxApoio) {
                // Fundo: o mesmo quadro, ampliado para cobrir e borrado pela redução de tamanho
                // (funciona em todo navegador, ao contrário do filtro de desfoque do canvas).
                const c = retanguloDeEncaixe(origem.width, origem.height, apoio.width, apoio.height, "preencher");
                ctxApoio.drawImage(origem, c.x, c.y, c.w, c.h);
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = "high";
                ctx.drawImage(apoio, 0, 0, largura, altura);
                ctx.fillStyle = "rgba(0,0,0,.35)";
                ctx.fillRect(0, 0, largura, altura);
              } else {
                ctx.fillStyle = op.fundo && op.fundo !== "desfocado" ? op.fundo : "#000000";
                ctx.fillRect(0, 0, largura, altura);
              }
            }
            const r = retanguloDeEncaixe(origem.width, origem.height, largura, altura, encaixe);
            ctx.drawImage(origem, r.x, r.y, r.w, r.h);
            op.camada?.(ctx, base + t, largura, altura);
            await fonteVideo.add(base + t, dur);
            ultimoFim = t + dur;
            avisar(base + t);
          }
          // Vídeo que termina antes do previsto: segura o último quadro, senão o som passa da imagem.
          if (a.duracao - ultimoFim > 1 / 120) await fonteVideo.add(base + ultimoFim, a.duracao - ultimoFim);

          if (fonteAudio) {
            await fonteAudio.add(a.audio ? await audioDoTrecho(mb, a.audio, a.inicio, a.fim, parar) : silencio(a.duracao));
          }
        }
        base += a.duracao;
      }

      await saida.finalize();
      op.aoProgresso?.(1);
      const bytes = saida.target.buffer;
      if (!bytes) throw new Aviso("A gravação terminou sem arquivo.");
      return { arquivo: new Blob([bytes], { type: "video/mp4" }), duracao: total, largura, altura, comAudio };
    } catch (e) {
      await saida.cancel().catch(() => {});
      throw e;
    }
  } finally {
    fechar();
  }
}

function silencio(duracao: number): AudioBuffer {
  return new AudioBuffer({ numberOfChannels: 2, sampleRate: TAXA_AUDIO, length: Math.max(1, Math.round(duracao * TAXA_AUDIO)) });
}

/**
 * Áudio de [inicio, fim] como UM bloco de 48 kHz estéreo com exatamente a duração do trecho.
 * Cada pedaço decodificado é agendado no seu tempo; buracos e pontas viram silêncio.
 */
async function audioDoTrecho(
  mb: typeof import("mediabunny"),
  trilha: NonNullable<Awaited<ReturnType<InstanceType<typeof import("mediabunny").Input>["getPrimaryAudioTrack"]>>>,
  inicio: number,
  fim: number,
  parar: () => void,
): Promise<AudioBuffer> {
  const duracao = fim - inicio;
  const mesa = new OfflineAudioContext(2, Math.max(1, Math.round(duracao * TAXA_AUDIO)), TAXA_AUDIO);
  const coletor = new mb.AudioBufferSink(trilha);
  for await (const p of coletor.buffers(inicio, fim)) {
    parar();
    const no = mesa.createBufferSource();
    no.buffer = p.buffer;
    no.connect(mesa.destination);
    const quando = p.timestamp - inicio;
    if (quando >= 0) no.start(quando);
    else no.start(0, -quando); // pedaço que começa antes do corte: pula o que ficou de fora
  }
  return mesa.startRendering();
}

/** "1:07" para a tela. */
export function tempo(segundos: number): string {
  const s = Math.max(0, Math.round(segundos));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`;
}
