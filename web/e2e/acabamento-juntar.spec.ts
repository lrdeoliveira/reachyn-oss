// ACABAMENTO → Juntar com música de fundo, de ponta a ponta no navegador (WebCodecs + Web Audio
// de verdade): três clipes mudos + uma faixa de cliques → o vídeo sai com som, a música termina
// junto com ele e o começo dela é ajustado para as batidas caírem nas trocas de trecho.
import { execFileSync } from "node:child_process";
import { writeFileSync } from "node:fs";
import path from "node:path";
import { test, expect } from "./support/fixtures";

const CLIPE = path.join(__dirname, "fixtures", "clipe.mp4");

/** WAV mono 16 bits, 48 kHz, 10 s, com um clique a cada 0,5 s desde 0,13 s. */
function faixaDeCliques(): Buffer {
  const taxa = 48000, n = taxa * 10;
  const b = Buffer.alloc(44 + n * 2);
  b.write("RIFF", 0); b.writeUInt32LE(36 + n * 2, 4); b.write("WAVE", 8);
  b.write("fmt ", 12); b.writeUInt32LE(16, 16); b.writeUInt16LE(1, 20); b.writeUInt16LE(1, 22);
  b.writeUInt32LE(taxa, 24); b.writeUInt32LE(taxa * 2, 28); b.writeUInt16LE(2, 32); b.writeUInt16LE(16, 34);
  b.write("data", 36); b.writeUInt32LE(n * 2, 40);
  for (let k = 0; k < 20; k++) {
    const ini = Math.trunc((0.13 + k * 0.5) * taxa);
    for (let i = 0; i < 2400 && ini + i < n; i++) b.writeInt16LE(Math.round(0.8 * Math.exp(-i / 480) * Math.sin(i * 0.15) * 32767), 44 + (ini + i) * 2);
  }
  return b;
}

test("juntar com música: o vídeo sai com som e a música entra no ritmo das trocas", async ({ page, sim }, info) => {
  void sim;
  // Guarda cada blob que a página transforma em link: o resultado é lido daqui (o download de blob
  // é cancelado no Edge de teste e a CSP do app não deixa dar fetch em blob:).
  await page.addInitScript(() => {
    const w = window as unknown as { __blobs: Record<string, Blob> };
    w.__blobs = {};
    const criar = URL.createObjectURL.bind(URL);
    URL.createObjectURL = (o: Blob | MediaSource) => { const u = criar(o); if (o instanceof Blob) w.__blobs[u] = o; return u; };
  });
  await page.goto("/acabamento");
  await page.getByRole("tab", { name: /Juntar clipes/ }).click();

  await page.locator('input[type=file][multiple][accept^="video/"]').setInputFiles([CLIPE, CLIPE, CLIPE]);
  await expect(page.getByText("clipe.mp4")).toHaveCount(3);

  await page.getByRole("button", { name: "Escolher música" }).click();
  await page.locator('input[type=file][accept^="audio/"]').setInputFiles({ name: "cliques.wav", mimeType: "audio/wav", buffer: faixaDeCliques() });
  await expect(page.getByText("cliques.wav")).toBeVisible();
  // Clipes mudos: o volume escolhido sozinho é o alto.
  await expect(page.getByRole("button", { name: "Alta (clipes sem fala)" })).toHaveClass(/on/);

  await page.getByRole("button", { name: /Juntar 3 trechos/ }).click();
  await expect(page.getByText(/as batidas caírem nas trocas de trecho/)).toBeVisible({ timeout: 60_000 });
  await expect(page.getByText(/Vídeo pronto/)).not.toContainText("sem som");

  const href = await page.getByRole("link", { name: "Baixar" }).getAttribute("href");
  const b64 = await page.evaluate(async (u) => {
    const blob = (window as unknown as { __blobs: Record<string, Blob> }).__blobs[u!];
    const bytes = new Uint8Array(await blob.arrayBuffer());
    let s = "";
    for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
    return btoa(s);
  }, href);
  const arquivo = info.outputPath("juntado.mp4");
  writeFileSync(arquivo, Buffer.from(b64, "base64"));
  const tipos = execFileSync("ffprobe", ["-v", "error", "-show_entries", "stream=codec_type", "-of", "csv=p=0", arquivo]).toString();
  expect(tipos).toContain("audio");
  // Onde os cliques caem no vídeo: sem o ajuste, o corte padrão (7 s da faixa) poria cada um
  // 0,13 s depois de cada troca; no ritmo, eles caem em cima das trocas (1 s e 2 s).
  const pcm = execFileSync("ffmpeg", ["-v", "error", "-i", arquivo, "-ac", "1", "-ar", "8000", "-f", "f32le", "-"], { maxBuffer: 64 << 20 });
  const a = new Float32Array(pcm.buffer, pcm.byteOffset, Math.floor(pcm.length / 4));
  const ataques: number[] = [];
  for (let i = 0; i + 160 <= a.length; i += 160) {
    let m = 0;
    for (let k = i; k < i + 160; k++) m = Math.max(m, Math.abs(a[k]));
    if (m > 0.2 && (!ataques.length || i / 8000 - ataques[ataques.length - 1] > 0.2)) ataques.push(i / 8000);
  }
  for (const troca of [1, 2]) expect(ataques.some((t) => Math.abs(t - troca) <= 0.04), `clique na troca de ${troca} s (ataques: ${ataques.join(", ")})`).toBe(true);
});
