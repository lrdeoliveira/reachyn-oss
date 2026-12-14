// 🎙️ WAV a partir de amostras: a gravação do navegador sai em WebM/Opus (ou MP4 no Safari), que os
// provedores de clonagem de voz não aceitam todos. Convertida para WAV mono 16 bits, serve em qualquer um.

/** Junta os canais em um só (média). Sem canais = vazio. */
export function misturarEmMono(canais: Float32Array[]): Float32Array {
  if (canais.length === 0) return new Float32Array(0);
  if (canais.length === 1) return canais[0];
  const n = Math.min(...canais.map((c) => c.length));
  const mono = new Float32Array(n);
  for (const c of canais) for (let i = 0; i < n; i++) mono[i] += c[i] / canais.length;
  return mono;
}

/** WAV PCM mono de 16 bits. Amostras fora de -1..1 são cortadas no limite. */
export function codificarWav(amostras: Float32Array, taxa: number): ArrayBuffer {
  const bytes = amostras.length * 2;
  const buf = new ArrayBuffer(44 + bytes);
  const v = new DataView(buf);
  const texto = (pos: number, s: string) => { for (let i = 0; i < s.length; i++) v.setUint8(pos + i, s.charCodeAt(i)); };
  texto(0, "RIFF"); v.setUint32(4, 36 + bytes, true); texto(8, "WAVE");
  texto(12, "fmt "); v.setUint32(16, 16, true); v.setUint16(20, 1, true); v.setUint16(22, 1, true);
  v.setUint32(24, taxa, true); v.setUint32(28, taxa * 2, true); v.setUint16(32, 2, true); v.setUint16(34, 16, true);
  texto(36, "data"); v.setUint32(40, bytes, true);
  for (let i = 0; i < amostras.length; i++) {
    const a = Math.max(-1, Math.min(1, amostras[i]));
    v.setInt16(44 + i * 2, Math.round(a < 0 ? a * 0x8000 : a * 0x7fff), true);
  }
  return buf;
}

// 🧽 LIMPEZA DA VOZ (2026-12-13): a clonagem copia o que ouve, inclusive ronco, silêncio e volume
// baixo. Antes de virar WAV a gravação passa por: passa-alta de 80 Hz (tira ronco e DC), corte do
// silêncio das pontas, pausas longas encurtadas e pico normalizado. Também mede o ruído de fundo
// para avisar quando o lugar está barulhento (isso a limpeza não resolve: tem de gravar de novo).

export type Limpeza = {
  amostras: Float32Array;
  /** Duração antes e depois, em segundos. */
  antes: number;
  depois: number;
  /** Ruído de fundo (dBFS, antes do ganho) e distância entre a fala e ele (dB). */
  ruidoDb: number;
  folgaDb: number;
  /** Ganho aplicado para levar o pico a −1 dBFS. */
  ganhoDb: number;
  /** Sem fala detectada: devolveu o áudio como veio. */
  semFala: boolean;
};

const QUADRO_S = 0.02;
const MARGEM_INICIO_S = 0.2;
const MARGEM_FIM_S = 0.3;
const PAUSA_LONGA_S = 0.8;
const PAUSA_MANTIDA_S = 0.5;
const EMENDA_S = 0.01;
/** Abaixo disso não dá para separar fala de fundo (fala contínua ou lugar barulhento): não corta. */
const FOLGA_PARA_CORTAR_DB = 12;
const PICO_ALVO = 10 ** (-1 / 20);
const GANHO_MAX_DB = 20;
/** Abaixo disso o fundo atrapalha a clonagem. */
export const FOLGA_MINIMA_DB = 20;

const db = (x: number) => 20 * Math.log10(Math.max(x, 1e-9));

/** Passa-alta Butterworth de 2ª ordem (biquad RBJ). Devolve cópia. */
export function passaAlta(x: Float32Array, taxa: number, corte = 80): Float32Array {
  const w = (2 * Math.PI * corte) / taxa;
  const alfa = Math.sin(w) / (2 * Math.SQRT1_2);
  const c = Math.cos(w);
  const a0 = 1 + alfa;
  const b0 = (1 + c) / 2 / a0, b1 = -(1 + c) / a0, b2 = b0, a1 = (-2 * c) / a0, a2 = (1 - alfa) / a0;
  const y = new Float32Array(x.length);
  let x1 = 0, x2 = 0, y1 = 0, y2 = 0;
  for (let i = 0; i < x.length; i++) {
    const v = b0 * x[i] + b1 * x1 + b2 * x2 - a1 * y1 - a2 * y2;
    x2 = x1; x1 = x[i]; y2 = y1; y1 = v; y[i] = v;
  }
  return y;
}

function percentil(ordenado: number[], p: number): number {
  return ordenado[Math.min(ordenado.length - 1, Math.max(0, Math.floor(p * (ordenado.length - 1))))];
}

export function limparVoz(original: Float32Array, taxa: number): Limpeza {
  const antes = original.length / taxa;
  const filtrado = passaAlta(original, taxa);
  const q = Math.max(1, Math.round(QUADRO_S * taxa));
  const nq = Math.floor(filtrado.length / q);
  const nivel: number[] = [];
  for (let k = 0; k < nq; k++) {
    let soma = 0;
    for (let i = k * q; i < (k + 1) * q; i++) soma += filtrado[i] * filtrado[i];
    nivel.push(db(Math.sqrt(soma / q)));
  }
  const ord = [...nivel].sort((a, b) => a - b);
  const ruidoDb = nq ? percentil(ord, 0.1) : -120;
  const falaDb = nq ? percentil(ord, 0.9) : -120;
  const folgaDb = falaDb - ruidoDb;
  if (!nq || falaDb < -60) {
    return { amostras: original, antes, depois: antes, ruidoDb, folgaDb, ganhoDb: 0, semFala: true };
  }
  const corta = folgaDb >= FOLGA_PARA_CORTAR_DB;
  const limiar = Math.max(ruidoDb + 6, falaDb - 35);
  const voz = corta ? nivel.map((n) => n > limiar) : nivel.map(() => true);
  const primeiro = voz.indexOf(true);
  const ultimo = voz.lastIndexOf(true);

  // Trechos a manter, em amostras: da 1ª à última fala (com margem), e cada pausa longa vira uma
  // pausa curta (metade de cada lado, para não comer o fim nem o começo das palavras).
  const trechos: [number, number][] = [];
  let ini = corta ? Math.max(0, primeiro * q - Math.round(MARGEM_INICIO_S * taxa)) : 0;
  const fimTotal = corta ? Math.min(filtrado.length, (ultimo + 1) * q + Math.round(MARGEM_FIM_S * taxa)) : filtrado.length;
  const longa = Math.round(PAUSA_LONGA_S / QUADRO_S);
  const meia = Math.round((PAUSA_MANTIDA_S / 2) * taxa);
  for (let k = primeiro; k <= ultimo; ) {
    if (voz[k]) { k++; continue; }
    let f = k;
    while (f <= ultimo && !voz[f]) f++;
    if (f - k >= longa) {
      trechos.push([ini, k * q + meia]);
      ini = f * q - meia;
    }
    k = f;
  }
  trechos.push([ini, fimTotal]);

  // Junta os trechos com uma emenda curta (sem clique).
  const emenda = Math.round(EMENDA_S * taxa);
  const total = trechos.reduce((t, [a, b]) => t + (b - a), 0) - emenda * (trechos.length - 1);
  const saida = new Float32Array(Math.max(0, total));
  let pos = 0;
  trechos.forEach(([a, b], idx) => {
    for (let i = a; i < b; i++) {
      const j = i - a;
      if (idx > 0 && j < emenda) {
        const t = j / emenda;
        saida[pos - emenda + j] = saida[pos - emenda + j] * (1 - t) + filtrado[i] * t;
      } else {
        saida[pos - (idx > 0 ? emenda : 0) + j] = filtrado[i];
      }
    }
    pos += (b - a) - (idx > 0 ? emenda : 0);
  });

  let pico = 0;
  for (let i = 0; i < saida.length; i++) pico = Math.max(pico, Math.abs(saida[i]));
  const ganhoDb = pico > 0 ? Math.min(GANHO_MAX_DB, db(PICO_ALVO / pico)) : 0;
  const g = 10 ** (ganhoDb / 20);
  for (let i = 0; i < saida.length; i++) saida[i] *= g;
  return { amostras: saida, antes, depois: saida.length / taxa, ruidoDb, folgaDb, ganhoDb, semFala: false };
}

/** Converte um áudio qualquer que o navegador saiba ler em arquivo WAV mono, cortado em `maxSegundos`
 *  e já limpo (limparVoz). `segundos` é a duração depois da limpeza. */
export async function paraWav(audio: Blob, nome = "minha-voz.wav", maxSegundos = 150): Promise<{ arquivo: File; segundos: number; limpeza: Omit<Limpeza, "amostras"> }> {
  const ctx = new AudioContext();
  try {
    const dec = await ctx.decodeAudioData(await audio.arrayBuffer());
    const canais = Array.from({ length: dec.numberOfChannels }, (_, c) => dec.getChannelData(c));
    const mono = misturarEmMono(canais).subarray(0, Math.floor(maxSegundos * dec.sampleRate));
    const { amostras, ...limpeza } = limparVoz(mono, dec.sampleRate);
    return { arquivo: new File([codificarWav(amostras, dec.sampleRate)], nome, { type: "audio/wav" }), segundos: limpeza.depois, limpeza };
  } finally {
    ctx.close().catch(() => {});
  }
}
