// 🥁 Trilha do Acabamento, casada com o vídeo e no ritmo dos cortes.
//
// Mesma regra da montagem do servidor (media/ffmpeg-service/mixagem.py e ritmo.py), para o vídeo
// juntado no navegador soar como o montado lá:
// - faixa mais longa que o vídeo: casada pelo FIM (o começo é cortado), entrada curta e leve
//   subida nos últimos segundos;
// - faixa mais curta: repete e sai com fade no fim do vídeo;
// - na faixa mais longa e com 3 trechos ou mais, o corte do começo recua até 1 s para os ataques
//   da música (bumbo, caixa, entrada de acorde) caírem nas trocas de trecho. Só troca se render
//   15% a mais que o corte padrão.
// Tudo aqui é número puro (testável); quem toca o áudio é o motor.

export const TAXA_RITMO = 8000;
export const QUADRO_RITMO = 256; // 32 ms a 8 kHz
const JANELA_S = 1.0;
const PASSO_S = 0.01;
const GANHO_MINIMO = 1.15;

export const TRILHA = { fadeIn: 0.8, subidaDb: 2, subidaSeg: 3, fadeOut: 2 } as const;

/** Força de ataque de cada quadro, de 0 a 1 (subida de energia em escala log, sem a média do entorno). */
export function envelopeDeAtaques(amostras: Float32Array, quadro = QUADRO_RITMO): number[] {
  const n = Math.floor(amostras.length / quadro);
  if (n < 3) return [];
  const energia: number[] = [];
  for (let i = 0; i < n; i++) {
    let s = 0;
    for (let k = i * quadro; k < (i + 1) * quadro; k++) s += amostras[k] * amostras[k];
    energia.push(Math.log10(s / quadro + 1e-9));
  }
  const env = [0];
  for (let i = 1; i < n; i++) env.push(Math.max(0, energia[i] - energia[i - 1]));
  const raio = 8;
  const saida: number[] = [];
  for (let i = 0; i < n; i++) {
    const a = Math.max(0, i - raio), b = Math.min(n, i + raio + 1);
    let soma = 0;
    for (let j = a; j < b; j++) soma += env[j];
    saida.push(Math.max(0, env[i] - soma / (b - a)));
  }
  const pico = Math.max(...saida) || 1;
  return saida.map((v) => v / pico);
}

function forca(env: number[], t: number, hop: number): number {
  const i = Math.round(t / hop);
  return i > 0 && i < env.length - 1 ? Math.max(env[i - 1], env[i], env[i + 1]) : 0;
}

/** Quanto cortar do começo da faixa para os ataques caírem nos `cortes` (s, no vídeo). */
export function melhorInicio(env: number[], hop: number, cortes: number[], padrao: number,
  janela = JANELA_S, passo = PASSO_S, ganho = GANHO_MINIMO): number {
  if (!env.length || cortes.length < 2 || padrao <= 0) return padrao;
  const nota = (o: number) => cortes.reduce((s, c) => s + forca(env, o + c, hop), 0);
  const atual = nota(padrao);
  let melhor = padrao, melhorNota = atual;
  const passos = Math.floor(Math.min(janela, padrao) / passo + 1e-9);
  for (let k = 1; k <= passos; k++) {
    const o = padrao - k * passo;
    const v = nota(o);
    if (v > melhorNota) { melhor = o; melhorNota = v; }
  }
  if (melhorNota < Math.max(atual * ganho, 0.5)) return padrao;
  return Math.round(melhor * 1000) / 1000;
}

/** Trocas de trecho no vídeo final (sem o 0 e sem o fim). */
export function trocasDeTrecho(duracoes: number[]): number[] {
  const t: number[] = [];
  let acc = 0;
  for (let i = 0; i < duracoes.length - 1; i++) { acc += duracoes[i]; t.push(acc); }
  return t;
}

/** Reduz para mono a 8 kHz por média (bastante para medir ataques). `taxa` múltiplo de 8000 é exato. */
export function paraOitoKhz(mono: Float32Array, taxa: number): Float32Array {
  const passo = taxa / TAXA_RITMO;
  const n = Math.floor(mono.length / passo);
  const out = new Float32Array(n);
  for (let i = 0; i < n; i++) {
    const a = Math.floor(i * passo), b = Math.max(a + 1, Math.floor((i + 1) * passo));
    let s = 0;
    for (let k = a; k < b; k++) s += mono[k];
    out[i] = s / (b - a);
  }
  return out;
}

export type PlanoDaTrilha = { modo: "cortar_inicio" | "repetir"; inicio: number; noRitmo: boolean };

/** Como casar a faixa com o vídeo. `ataques` = envelope a 8 kHz (vazio = sem ritmo). */
export function planoDaTrilha(durMusica: number, duracoes: number[], ataques: number[] = []): PlanoDaTrilha {
  const durVideo = duracoes.reduce((s, d) => s + d, 0);
  if (durMusica < durVideo + 0.05) return { modo: "repetir", inicio: 0, noRitmo: false };
  const padrao = durMusica - durVideo;
  if (duracoes.length < 3 || !ataques.length) return { modo: "cortar_inicio", inicio: padrao, noRitmo: false };
  const o = melhorInicio(ataques, QUADRO_RITMO / TAXA_RITMO, trocasDeTrecho(duracoes), padrao);
  return { modo: "cortar_inicio", inicio: o, noRitmo: o !== padrao };
}

/** Volume relativo da trilha no instante `t` do vídeo (0..1+): entrada, subida final ou saída. */
export function envelopeDaTrilha(t: number, durVideo: number, plano: PlanoDaTrilha): number {
  const fi = Math.min(TRILHA.fadeIn, durVideo / 4);
  let g = fi > 0 && t < fi ? t / fi : 1;
  if (plano.modo === "cortar_inicio") {
    const a = Math.max(0, durVideo - TRILHA.subidaSeg);
    if (t >= a) g *= 10 ** ((TRILHA.subidaDb * Math.min(1, (t - a) / Math.max(0.1, TRILHA.subidaSeg))) / 20);
  } else {
    const fo = Math.min(TRILHA.fadeOut, durVideo / 3);
    if (t > durVideo - fo) g *= Math.max(0, (durVideo - t) / fo);
  }
  return g;
}

/** Onde, na faixa, começa o trecho que entra no instante `t` do vídeo. */
export function posicaoNaFaixa(t: number, durMusica: number, plano: PlanoDaTrilha): number {
  return plano.modo === "cortar_inicio" ? plano.inicio + t : t % durMusica;
}
