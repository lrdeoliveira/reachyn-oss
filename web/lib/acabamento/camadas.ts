// Camadas do Acabamento: o que é desenhado POR CIMA de cada quadro (legenda, texto animado).
// Cada função devolve uma `Camada` — recebe o tempo do vídeo final e desenha no canvas. Nada aqui
// conhece vídeo: é só desenho em função do tempo, por isso a mesma camada serve na prévia e na
// gravação.

import { FONTE, quebrarLinhas, type Camada, type Ctx2D } from "./motor";

export type Palavra = { texto: string; inicio: number; fim: number };
export type Posicao = "cima" | "meio" | "baixo";

export type EstiloLegenda = {
  /** destaque = palavra falada muda de cor · caixa = faixa escura atrás · simples = só contorno */
  modelo: "destaque" | "caixa" | "simples";
  posicao: Posicao;
  cor: string;
  corDestaque: string;
  /** 1 = tamanho padrão (5,2% do menor lado). */
  tamanho: number;
  maiusculas: boolean;
};

export const LEGENDA_PADRAO: EstiloLegenda = {
  modelo: "destaque", posicao: "baixo", cor: "#ffffff", corDestaque: "#ffd23f", tamanho: 1, maiusculas: true,
};

const Y: Record<Posicao, number> = { cima: 0.16, meio: 0.5, baixo: 0.8 };

/**
 * Agrupa as palavras em blocos curtos (o que aparece junto na tela). Fecha o bloco ao chegar em
 * `maxPalavras`, em pausa longa na fala ou em fim de frase — legenda que atravessa a pausa fica
 * na tela dizendo o que ainda não foi falado.
 */
// Palavra que não pode ficar sozinha no fim do bloco: símbolo de moeda ("R$" separado de "1.500")
// e artigo/preposição curta ("COM" pendurado antes da quebra). Ela puxa a palavra seguinte.
const PRESA_A_SEGUINTE = /^(?:[A-Z]{0,3}\$|€|£|a|o|e|as|os|um|uma|de|do|da|dos|das|em|no|na|nos|nas|com|por|pra|para|que|the|of|to|in|on|and|an)$/i;

export function agrupar(palavras: Palavra[], maxPalavras = 4, pausa = 0.6): Palavra[][] {
  const blocos: Palavra[][] = [];
  let atual: Palavra[] = [];
  for (const p of palavras) {
    const anterior = atual[atual.length - 1];
    const cheio = atual.length >= maxPalavras;
    // Bloco cheio terminando em palavra presa: aceita UMA a mais em vez de quebrar ali (sem pausa no meio).
    const seguraMaisUma = cheio && atual.length === maxPalavras && PRESA_A_SEGUINTE.test(anterior?.texto ?? "") && p.inicio - anterior.fim <= pausa;
    if (anterior && ((cheio && !seguraMaisUma) || p.inicio - anterior.fim > pausa || /[.!?…]$/.test(anterior.texto))) {
      blocos.push(atual);
      atual = [];
    }
    atual.push(p);
  }
  if (atual.length) blocos.push(atual);
  return blocos;
}

/** Texto digitado → palavras espalhadas por igual entre `inicio` e `fim` (legenda sem transcrição). */
export function distribuir(texto: string, inicio: number, fim: number): Palavra[] {
  const partes = texto.split(/\s+/).filter(Boolean);
  if (partes.length === 0 || fim <= inicio) return [];
  // Palavra comprida leva mais tempo para falar: o tempo é repartido pelo número de letras.
  const pesos = partes.map((p) => p.length + 2);
  const soma = pesos.reduce((a, b) => a + b, 0);
  let t = inicio;
  return partes.map((texto, i) => {
    const dur = ((fim - inicio) * pesos[i]) / soma;
    const p = { texto, inicio: t, fim: t + dur };
    t += dur;
    return p;
  });
}

function contorno(ctx: Ctx2D, texto: string, x: number, y: number, tamanho: number) {
  ctx.lineJoin = "round";
  ctx.lineWidth = Math.max(2, tamanho * 0.16);
  ctx.strokeStyle = "rgba(0,0,0,.9)";
  ctx.strokeText(texto, x, y);
}

export function legenda(palavras: Palavra[], estilo: EstiloLegenda = LEGENDA_PADRAO, deslocamento = 0): Camada {
  const blocos = agrupar(palavras);
  return (ctx, tReal, largura, altura) => {
    const t = tReal - deslocamento;
    // O bloco fica até o próximo começar (ou 0,35 s depois da última palavra), sem piscar entre palavras.
    const i = blocos.findIndex((b, n) => {
      const fim = blocos[n + 1] ? Math.min(blocos[n + 1][0].inicio, b[b.length - 1].fim + 0.35) : b[b.length - 1].fim + 0.35;
      return t >= b[0].inicio && t < fim;
    });
    if (i < 0) return;
    const bloco = blocos[i];
    const tamanho = Math.round(Math.min(largura, altura) * 0.052 * estilo.tamanho);
    const txt = (s: string) => (estilo.maiusculas ? s.toUpperCase() : s);

    ctx.save();
    ctx.font = `800 ${tamanho}px ${FONTE}`;
    ctx.textBaseline = "middle";
    ctx.textAlign = "left";
    const espaco = ctx.measureText(" ").width;
    const larguras = bloco.map((p) => ctx.measureText(txt(p.texto)).width);

    // Quebra em linhas pelo que cabe em 86% da largura.
    const linhas: number[][] = [[]];
    let ocupado = 0;
    larguras.forEach((w, n) => {
      const linha = linhas[linhas.length - 1];
      if (linha.length && ocupado + espaco + w > largura * 0.86) { linhas.push([n]); ocupado = w; }
      else { linha.push(n); ocupado += (linha.length > 1 ? espaco : 0) + w; }
    });
    const passo = tamanho * 1.28;
    const topo = altura * Y[estilo.posicao] - ((linhas.length - 1) * passo) / 2;

    linhas.forEach((linha, li) => {
      const total = linha.reduce((s, n) => s + larguras[n], 0) + espaco * (linha.length - 1);
      let x = (largura - total) / 2;
      const y = topo + li * passo;
      if (estilo.modelo === "caixa") {
        const folga = tamanho * 0.35;
        ctx.fillStyle = "rgba(0,0,0,.72)";
        ctx.beginPath();
        ctx.roundRect(x - folga, y - passo / 2, total + folga * 2, passo, tamanho * 0.25);
        ctx.fill();
      }
      for (const n of linha) {
        const p = bloco[n];
        const falando = t >= p.inicio && t < p.fim;
        const palavra = txt(p.texto);
        if (estilo.modelo !== "caixa") contorno(ctx, palavra, x, y, tamanho);
        ctx.fillStyle = estilo.modelo === "destaque" && falando ? estilo.corDestaque : estilo.cor;
        ctx.fillText(palavra, x, y);
        x += larguras[n] + espaco;
      }
    });
    ctx.restore();
  };
}

export type Animacao = "surgir" | "subir" | "pop" | "digitar";

export type TextoAnimado = {
  texto: string;
  inicio: number;
  duracao: number;
  animacao: Animacao;
  posicao: Posicao;
  cor: string;
  /** 1 = tamanho padrão (8% do menor lado). */
  tamanho: number;
  faixa: boolean;
};

export const TEXTO_PADRAO: TextoAnimado = {
  texto: "", inicio: 0, duracao: 3, animacao: "subir", posicao: "meio", cor: "#ffffff", tamanho: 1, faixa: false,
};

const suave = (x: number) => 1 - Math.pow(1 - Math.min(1, Math.max(0, x)), 3);
// Passa do alvo e volta: o "pulo" do pop.
const elastico = (x: number) => {
  const c = 1.70158;
  const v = Math.min(1, Math.max(0, x)) - 1;
  return 1 + (c + 1) * v * v * v + c * v * v;
};

/** Entrada em 0,45 s, saída em 0,3 s. Fora de [inicio, inicio+duracao] não desenha nada. */
export function textoAnimado(itens: TextoAnimado[]): Camada {
  return (ctx, t, largura, altura) => {
    for (const it of itens) {
      const local = t - it.inicio;
      if (!it.texto.trim() || local < 0 || local >= it.duracao) continue;
      const entrada = local / 0.45;
      const saida = (it.duracao - local) / 0.3;
      const tamanho = Math.round(Math.min(largura, altura) * 0.08 * it.tamanho);

      ctx.save();
      ctx.font = `800 ${tamanho}px ${FONTE}`;
      ctx.textAlign = "center";
      ctx.textBaseline = "middle";
      let texto = it.texto.trim();
      if (it.animacao === "digitar") {
        // Digita o texto inteiro em até 60% do tempo, no mínimo 18 letras por segundo.
        const porSegundo = Math.max(18, texto.length / (it.duracao * 0.6));
        texto = texto.slice(0, Math.ceil(local * porSegundo));
      }
      const linhas = quebrarLinhas(ctx, texto, largura * 0.84);
      const passo = tamanho * 1.22;
      const cx = largura / 2;
      const cy = altura * Y[it.posicao];

      let alfa = Math.min(1, Math.max(0, saida));
      let dy = 0;
      let escala = 1;
      if (it.animacao === "surgir") alfa *= suave(entrada);
      if (it.animacao === "subir") { alfa *= suave(entrada); dy = (1 - suave(entrada)) * tamanho * 1.2; }
      if (it.animacao === "pop") { alfa *= Math.min(1, entrada * 3); escala = 0.6 + 0.4 * elastico(entrada); }

      ctx.globalAlpha = alfa;
      ctx.translate(cx, cy + dy);
      ctx.scale(escala, escala);
      const topo = -((linhas.length - 1) * passo) / 2;
      if (it.faixa) {
        const maior = Math.max(...linhas.map((l) => ctx.measureText(l).width), 0);
        const folga = tamanho * 0.45;
        ctx.fillStyle = "rgba(0,0,0,.7)";
        ctx.beginPath();
        ctx.roundRect(-maior / 2 - folga, topo - passo / 2 - folga * 0.3, maior + folga * 2, linhas.length * passo + folga * 0.6, tamanho * 0.25);
        ctx.fill();
      }
      linhas.forEach((l, i) => {
        if (!it.faixa) contorno(ctx, l, 0, topo + i * passo, tamanho);
        ctx.fillStyle = it.cor;
        ctx.fillText(l, 0, topo + i * passo);
      });
      ctx.restore();
    }
  };
}

/** Junta camadas na ordem dada (a última fica por cima). */
export function empilhar(...camadas: (Camada | null | undefined)[]): Camada {
  const vivas = camadas.filter(Boolean) as Camada[];
  return (ctx, t, w, h) => vivas.forEach((c) => c(ctx, t, w, h));
}
