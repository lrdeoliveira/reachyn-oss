/**
 * Sidecar HTTP isolado `reachyn-motion-renderer`.
 *
 * Renderiza templates fixos (templates.mjs) em MP4 H.264 SDR BT.709 via Chromium headless + FFmpeg
 * sem acesso à rede externa/interna, com semáforo de concorrência e timeout rígido.
 */

import http from "node:http";
import crypto from "node:crypto";
import fs from "node:fs";
import path from "node:path";
import { spawn } from "node:child_process";
import { buildCardHtml, resolveDimensions } from "./templates.mjs";
import { MODELOS_3D, buildCena3dHtml, conferirTextoNaPagina } from "./cenas3d.mjs";

const PORT = Number(process.env.PORT || 3985);
const SERVICE_TOKEN = process.env.MOTION_RENDERER_TOKEN || process.env.FFMPEG_SERVICE_TOKEN || "";
const FFMPEG_URL = (process.env.MEDIA_FFMPEG_URL || "http://ffmpeg-service:7788").replace(/\/$/, "");
const FFMPEG_TOKEN = process.env.FFMPEG_SERVICE_TOKEN || SERVICE_TOKEN;
const MAX_CONCURRENT = Math.max(1, Number(process.env.MOTION_MAX_CONCURRENT || 2));

let activeJobs = 0;

// Modelos 3D: a página abre num endereço interno que nunca sai para a rede; o interceptador
// responde a página e os dois arquivos do Three.js da própria imagem. Todo o resto é bloqueado.
const ORIGEM_3D = "https://card.local";
const THREE_DIR = path.join(path.dirname(new URL(import.meta.url).pathname), "node_modules", "three", "build");
let arquivosThree = null;
function three() {
  arquivosThree ||= {
    "/three.module.js": fs.readFileSync(path.join(THREE_DIR, "three.module.js")),
    "/three.core.js": fs.readFileSync(path.join(THREE_DIR, "three.core.js")),
  };
  return arquivosThree;
}
// WebGL sem GPU: SwiftShader (CPU). O Chromium só liga esse caminho com a flag "unsafe".
const FLAGS_GL = ["--use-gl=angle", "--use-angle=swiftshader", "--enable-unsafe-swiftshader"];
// Conferência do texto no último quadro: menor letra = 2,6% do lado menor (28 px em 1080), área
// segura de 4% em cada borda. Nos modelos 3D reprova o render; nos antigos vira aviso.
const LETRA_MINIMA = 0.026;
const MARGEM_SEGURA = 0.04;

function checkToken(req) {
  if (!SERVICE_TOKEN) return false;
  const got = String(req.headers["x-service-token"] || "");
  if (got.length !== SERVICE_TOKEN.length) return false;
  return crypto.timingSafeEqual(Buffer.from(got), Buffer.from(SERVICE_TOKEN));
}

function respond(res, status, data) {
  const buf = Buffer.from(JSON.stringify(data));
  res.writeHead(status, { "Content-Type": "application/json", "Content-Length": buf.length });
  res.end(buf);
}

function readJson(req, maxBytes = 256 * 1024) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    let total = 0;
    req.on("data", (c) => {
      total += c.length;
      if (total > maxBytes) {
        reject(new Error("payload excede limite"));
        req.destroy();
        return;
      }
      chunks.push(c);
    });
    req.on("end", () => {
      try {
        resolve(JSON.parse(Buffer.concat(chunks).toString("utf8") || "{}"));
      } catch {
        reject(new Error("JSON inválido"));
      }
    });
    req.on("error", reject);
  });
}

export async function renderToMp4(spec, ctx = { aborted: false }) {
  const e3d = MODELOS_3D.has(String(spec?.template || ""));
  const html = e3d ? buildCena3dHtml(spec) : buildCardHtml(spec);
  const { width, height } = resolveDimensions(spec.aspect);
  const durationSec = Math.max(1.5, Math.min(20, Number(spec.duration_sec || 4.5)));
  // Teto de 30 fps: pior caso = 20 s × 30 fps = 600 quadros (o engine espera até 180 s).
  const fps = Math.max(15, Math.min(30, Number(spec.fps || 30)));
  const totalFrames = Math.round(durationSec * fps);

  const tmpDir = fs.mkdtempSync("/tmp/motion-card-");
  const outMp4 = path.join(tmpDir, "card.mp4");

  const { default: puppeteer } = await import("puppeteer");
  const browser = await puppeteer.launch({
    headless: true,
    executablePath: process.env.MIRA_CHROME || undefined,
    args: ["--no-sandbox", "--disable-setuid-sandbox", "--disable-dev-shm-usage", ...(e3d ? FLAGS_GL : [])],
  });

  ctx.browser = browser;
  try {
    const page = await browser.newPage();
    await page.setViewport({ width, height, deviceScaleFactor: 1 });
    // Bloqueia 100% de requisições de rede (anti-SSRF / offline estrito)
    await page.setRequestInterception(true);
    page.on("request", (req) => {
      const u = req.url();
      if (u.startsWith("data:") || u.startsWith("about:")) return req.continue();
      if (e3d && u.startsWith(ORIGEM_3D + "/")) {
        const caminho = new URL(u).pathname;
        if (caminho === "/") return req.respond({ status: 200, contentType: "text/html; charset=utf-8", body: html });
        const js = three()[caminho];
        if (js) return req.respond({ status: 200, contentType: "text/javascript; charset=utf-8", body: js });
      }
      return req.abort("blockedbyclient");
    });
    const errosDaPagina = [];
    page.on("pageerror", (e) => errosDaPagina.push(String(e?.message || e).slice(0, 160)));

    if (e3d) {
      await page.goto(ORIGEM_3D + "/", { waitUntil: "load", timeout: 15000 });
      await page.waitForFunction("window.__MIRA_PRONTO__ === true", { timeout: 15000 }).catch(() => {
        throw new Error("cena 3D não carregou" + (errosDaPagina.length ? `: ${errosDaPagina[0]}` : ""));
      });
    } else {
      await page.setContent(html, { waitUntil: "load", timeout: 10000 });
    }
    await page.evaluate(() => window.__MIRA_START__ && window.__MIRA_START__());

    // Render determinístico: pausa TODAS as animações CSS e fixa o tempo de cada quadro
    // (currentTime inclui o delay), sem depender do relógio real. Os templates só usam
    // animações CSS (sem requestAnimationFrame/setTimeout), então isso cobre tudo.
    await page.evaluate(() => document.getAnimations().forEach((a) => a.pause()));
    const irPara = (t) => page.evaluate((ms) => {
      document.getAnimations().forEach((a) => {
        a.pause();
        a.currentTime = ms;
      });
      if (window.__MIRA_FRAME__) window.__MIRA_FRAME__(ms);
    }, t);

    // Confere o texto no quadro final ANTES de gravar: reprovado não gasta o render inteiro.
    await irPara(durationSec * 1000);
    if (ctx.quadroFinal) await page.screenshot({ path: ctx.quadroFinal, type: "png" });
    const avisos = await page.evaluate(conferirTextoNaPagina, Math.round(Math.min(width, height) * LETRA_MINIMA), MARGEM_SEGURA);
    if (errosDaPagina.length) throw new Error(`erro na página: ${errosDaPagina[0]}`);
    if (e3d && avisos.length) throw new Error(`layout: ${avisos.slice(0, 3).join("; ")}`);
    ctx.avisos = avisos.slice(0, 5);

    for (let i = 0; i < totalFrames; i++) {
      if (ctx.aborted) throw new Error("render cancelado (cliente desconectou)");
      const tMs = (i * 1000) / fps;
      await irPara(tMs);
      const framePath = path.join(tmpDir, `f_${String(i).padStart(5, "0")}.png`);
      await page.screenshot({ path: framePath, type: "png" });
    }

    await new Promise((resolve, reject) => {
      const ff = spawn("ffmpeg", [
        "-y", "-framerate", String(fps),
        "-i", path.join(tmpDir, "f_%05d.png"),
        "-c:v", "libx264", "-preset", "veryfast", "-crf", "20",
        "-pix_fmt", "yuv420p",
        "-colorspace", "bt709", "-color_primaries", "bt709", "-color_trc", "bt709",
        "-movflags", "+faststart",
        outMp4,
      ]);
      ctx.ff = ff;
      let err = "";
      ff.stderr.on("data", (d) => (err += d.toString()));
      ff.on("close", (code) => (code === 0 ? resolve() : reject(new Error(err.slice(-200)))));
    });

    // Teste local (scripts de conferência): grava o MP4 no caminho pedido e não persiste.
    if (ctx.soArquivo) {
      fs.copyFileSync(outMp4, ctx.soArquivo);
      return ctx.soArquivo;
    }
    // Persiste o MP4 no storage durável via ffmpeg-service (/persist-bytes)
    const bytes = fs.readFileSync(outMp4);
    const resp = await fetch(`${FFMPEG_URL}/persist-bytes`, {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        "X-Service-Token": FFMPEG_TOKEN,
      },
      body: JSON.stringify({
        kind: "short",
        ext: "mp4",
        b64: bytes.toString("base64"),
      }),
    });
    const data = await resp.json().catch(() => ({}));
    if (!resp.ok || !data?.url) {
      throw new Error(data?.error || "falha ao persistir motion_card");
    }
    return data.url;
  } finally {
    await browser.close().catch(() => {});
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }
}

const server = http.createServer(async (req, res) => {
  if (req.method === "GET" && req.url === "/health") {
    return respond(res, 200, { ok: true, active: activeJobs, max: MAX_CONCURRENT });
  }
  if (!checkToken(req)) {
    return respond(res, 401, { error: "unauthorized" });
  }
  if (req.method === "POST" && req.url === "/render/motion-card") {
    if (activeJobs >= MAX_CONCURRENT) {
      return respond(res, 429, { error: "renderer ocupado, tente novamente em instantes" });
    }
    activeJobs++;
    const ctx = { aborted: false, browser: null, ff: null };
    // Cliente fechou a conexão antes da resposta: aborta o render e libera Chromium/ffmpeg.
    res.on("close", () => {
      if (res.writableFinished) return;
      ctx.aborted = true;
      try { ctx.ff?.kill("SIGKILL"); } catch {}
      ctx.browser?.close().catch(() => {});
    });
    try {
      const spec = await readJson(req);
      const url = await renderToMp4(spec, ctx);
      return respond(res, 200, ctx.avisos?.length ? { url, avisos: ctx.avisos } : { url });
    } catch (e) {
      return respond(res, 422, { error: String(e?.message || e).slice(0, 200) });
    } finally {
      activeJobs = Math.max(0, activeJobs - 1);
    }
  }
  return respond(res, 404, { error: "not found" });
});

// MOTION_NAO_ESCUTAR=1: só importar (scripts de conferência que chamam renderToMp4 direto).
if (process.env.MOTION_NAO_ESCUTAR !== "1") {
  server.listen(PORT, "0.0.0.0", () => {
    console.log(`motion-renderer listening on 0.0.0.0:${PORT}`);
  });
}
