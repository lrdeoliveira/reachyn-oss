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

const PORT = Number(process.env.PORT || 3985);
const SERVICE_TOKEN = process.env.MOTION_RENDERER_TOKEN || process.env.FFMPEG_SERVICE_TOKEN || "";
const FFMPEG_URL = (process.env.MEDIA_FFMPEG_URL || "http://ffmpeg-service:7788").replace(/\/$/, "");
const FFMPEG_TOKEN = process.env.FFMPEG_SERVICE_TOKEN || SERVICE_TOKEN;
const MAX_CONCURRENT = Math.max(1, Number(process.env.MOTION_MAX_CONCURRENT || 2));

let activeJobs = 0;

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

async function renderToMp4(spec) {
  const html = buildCardHtml(spec);
  const { width, height } = resolveDimensions(spec.aspect);
  const durationSec = Math.max(1.5, Math.min(20, Number(spec.duration_sec || 4.5)));
  const fps = Math.max(15, Math.min(60, Number(spec.fps || 30)));
  const totalFrames = Math.round(durationSec * fps);

  const tmpDir = fs.mkdtempSync("/tmp/motion-card-");
  const outMp4 = path.join(tmpDir, "card.mp4");

  const { default: puppeteer } = await import("puppeteer");
  const browser = await puppeteer.launch({
    headless: true,
    executablePath: process.env.MIRA_CHROME || undefined,
    args: ["--no-sandbox", "--disable-setuid-sandbox", "--disable-dev-shm-usage"],
  });

  try {
    const page = await browser.newPage();
    await page.setViewport({ width, height, deviceScaleFactor: 1 });
    // Bloqueia 100% de requisições de rede (anti-SSRF / offline estrito)
    await page.setRequestInterception(true);
    page.on("request", (req) => {
      const u = req.url();
      if (u.startsWith("data:") || u.startsWith("about:")) req.continue();
      else req.abort("blockedbyclient");
    });

    await page.setContent(html, { waitUntil: "load", timeout: 10000 });
    await page.evaluate(() => window.__MIRA_START__ && window.__MIRA_START__());

    const stepMs = Math.round(1000 / fps);
    for (let i = 0; i < totalFrames; i++) {
      const framePath = path.join(tmpDir, `f_${String(i).padStart(5, "0")}.png`);
      await page.screenshot({ path: framePath, type: "png" });
      await new Promise((r) => setTimeout(r, stepMs));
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
      let err = "";
      ff.stderr.on("data", (d) => (err += d.toString()));
      ff.on("close", (code) => (code === 0 ? resolve() : reject(new Error(err.slice(-200)))));
    });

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
        data_b64: bytes.toString("base64"),
      }),
    });
    const data = await resp.json();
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
    try {
      const spec = await readJson(req);
      const url = await renderToMp4(spec);
      return respond(res, 200, { url });
    } catch (e) {
      return respond(res, 422, { error: String(e?.message || e).slice(0, 200) });
    } finally {
      activeJobs--;
    }
  }
  return respond(res, 404, { error: "not found" });
});

server.listen(PORT, "0.0.0.0", () => {
  console.log(`motion-renderer listening on 0.0.0.0:${PORT}`);
});
