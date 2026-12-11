/**
 * Templates fixos versionados (Lote 1 — 6 core) para o sidecar reachyn-motion-renderer.
 *
 * Regra de segurança (Baseline RedFox):
 * - Zero HTML/JS arbitrário vindo de LLM: todos os textos passam por escapeHtml().
 * - Zero dependência externa/CDN: CSS/SVG 100% inline para rodar com rede bloqueada.
 * - Disparo limpo em t=0: a classe `.play` só é ligada quando `window.__MIRA_START__()`
 *   é chamada após o gravador headless iniciar.
 */

export const SUPPORTED_TEMPLATES = new Set([
  "card_capa",
  "card_metricas",
  "card_comparacao",
  "card_escada",
  "card_fluxo",
  "card_orbital",
  "card_whiteboard",
  "card_minimal",
  "card_boneco_3d",
]);

export function escapeHtml(str) {
  return String(str ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");
}

export function sanitizeHex(hex, fallback) {
  const s = String(hex ?? "").trim();
  return /^#[0-9A-Fa-f]{6}$/.test(s) ? s.toUpperCase() : fallback;
}

export function resolveDimensions(aspect) {
  if (aspect === "16:9") return { width: 1920, height: 1080 };
  if (aspect === "1:1") return { width: 1080, height: 1080 };
  return { width: 1080, height: 1920 };
}

export const SUPPORTED_SIGNATURES = new Set([
  "nenhuma",
  "faixa_diagonal",
  "barra_topo",
  "moldura_editorial",
]);

export function sanitizeSignature(sig) {
  const s = String(sig ?? "").trim().toLowerCase();
  return SUPPORTED_SIGNATURES.has(s) ? s : "nenhuma";
}

export function buildCardHtml(spec) {
  const tpl = String(spec?.template || "");
  if (!SUPPORTED_TEMPLATES.has(tpl)) {
    throw new Error(`template não suportado: ${tpl}`);
  }

  const { width, height } = resolveDimensions(spec.aspect);
  const theme = {
    bg: sanitizeHex(spec?.theme?.bg, "#0B0F19"),
    primary: sanitizeHex(spec?.theme?.primary, "#1E293B"),
    accent: sanitizeHex(spec?.theme?.accent, "#F97316"),
    text: sanitizeHex(spec?.theme?.text, "#F8FAFC"),
  };
  const title = escapeHtml(spec?.title || "");
  const subtitle = escapeHtml(spec?.subtitle || "");
  const core = escapeHtml(spec?.core || "NÚCLEO");
  const items = Array.isArray(spec?.items) ? spec.items.map((x) => escapeHtml(x)).slice(0, 6) : [];
  const signature = sanitizeSignature(spec?.signature ?? spec?.assinatura_visual);

  let signatureHtml = "";
  if (signature === "faixa_diagonal") {
    signatureHtml = `<div class="brand-sig sig-diagonal" aria-hidden="true"></div>`;
  } else if (signature === "barra_topo") {
    signatureHtml = `<div class="brand-sig sig-top" aria-hidden="true"></div>`;
  } else if (signature === "moldura_editorial") {
    signatureHtml = `<div class="brand-sig sig-frame" aria-hidden="true"></div>`;
  }

  let bodyHtml = "";
  if (tpl === "card_capa") {
    bodyHtml = `
      <div class="center-stack">
        <div class="badge anim" style="--d:0.05s">DESTAQUE</div>
        <h1 class="hero anim" style="--d:0.18s">${title}</h1>
        ${subtitle ? `<p class="sub anim" style="--d:0.35s">${subtitle}</p>` : ""}
        <div class="bar anim" style="--d:0.5s"></div>
      </div>`;
  } else if (tpl === "card_metricas") {
    const cards = items
      .map((it, idx) => {
        const parts = it.split(/\s+/);
        const val = parts[0] || it;
        const lbl = parts.slice(1).join(" ") || "Indicador";
        return `
          <div class="glass metric anim" style="--d:${(0.15 + idx * 0.14).toFixed(2)}s">
            <div class="metric-val">${val}</div>
            <div class="metric-lbl">${lbl}</div>
          </div>`;
      })
      .join("");
    bodyHtml = `
      <div class="col-wrap">
        ${title ? `<h2 class="heading anim" style="--d:0.05s">${title}</h2>` : ""}
        <div class="metrics-grid">${cards}</div>
      </div>`;
  } else if (tpl === "card_comparacao") {
    const [left = "Antes", right = "Depois"] = items;
    bodyHtml = `
      <div class="col-wrap">
        ${title ? `<h2 class="heading anim" style="--d:0.05s">${title}</h2>` : ""}
        <div class="compare-grid">
          <div class="glass side anim" style="--d:0.18s">
            <div class="side-tag">ANTES</div>
            <div class="side-txt">${left}</div>
          </div>
          <div class="vs anim" style="--d:0.32s">VS</div>
          <div class="glass side side-accent anim" style="--d:0.42s">
            <div class="side-tag accent">DEPOIS</div>
            <div class="side-txt">${right}</div>
          </div>
        </div>
      </div>`;
  } else if (tpl === "card_escada") {
    const steps = items
      .map(
        (it, idx) => `
        <div class="stair anim" style="--d:${(0.15 + idx * 0.16).toFixed(2)}s; --shift:${idx * 36}px">
          <span class="stair-num">${idx + 1}</span>
          <span class="stair-txt">${it}</span>
        </div>`
      )
      .join("");
    bodyHtml = `
      <div class="col-wrap">
        ${title ? `<h2 class="heading anim" style="--d:0.05s">${title}</h2>` : ""}
        <div class="stairs">${steps}</div>
      </div>`;
  } else if (tpl === "card_fluxo") {
    const nodes = items
      .map(
        (it, idx) => `
        <div class="flow-node anim" style="--d:${(0.14 + idx * 0.18).toFixed(2)}s">
          <div class="dot"></div>
          <div class="glass flow-card">${it}</div>
        </div>`
      )
      .join('<div class="flow-arrow anim" style="--d:0.25s">→</div>');
    bodyHtml = `
      <div class="col-wrap">
        ${title ? `<h2 class="heading anim" style="--d:0.05s">${title}</h2>` : ""}
        <div class="flow-row">${nodes}</div>
      </div>`;
  } else if (tpl === "card_orbital") {
    const n = Math.max(1, items.length);
    const radius = Math.min(width, height) * 0.28;
    const sats = items
      .map((it, idx) => {
        const angle = (idx / n) * Math.PI * 2 - Math.PI / 2;
        const x = Math.round(Math.cos(angle) * radius);
        const y = Math.round(Math.sin(angle) * radius);
        return `<div class="sat glass anim" style="--d:${(0.2 + idx * 0.12).toFixed(2)}s; --x:${x}px; --y:${y}px">${it}</div>`;
      })
      .join("");
    bodyHtml = `
      <div class="col-wrap">
        ${title ? `<h2 class="heading anim" style="--d:0.05s">${title}</h2>` : ""}
        <div class="orbit-stage">
          <div class="orbit-ring"></div>
          <div class="orbit-core anim" style="--d:0.10s">${core}</div>
          ${sats}
        </div>
      </div>`;
  } else if (tpl === "card_whiteboard") {
    const bullets = items
      .map(
        (it, idx) => `
        <div class="wb-item anim" style="--d:${(0.18 + idx * 0.16).toFixed(2)}s">
          <svg class="wb-check" viewBox="0 0 36 36" width="36" height="36" aria-hidden="true">
            <path class="wb-stroke" d="M6 19 L15 27 L30 9" fill="none" stroke="currentColor" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
          <span>${it}</span>
        </div>`
      )
      .join("");
    bodyHtml = `
      <div class="wb-sheet">
        ${title ? `<h2 class="wb-title anim" style="--d:0.05s">${title}</h2>` : ""}
        <svg class="wb-rule" viewBox="0 0 400 12" width="400" height="12" aria-hidden="true">
          <path class="wb-stroke" d="M4 7 Q 200 2 396 7" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" />
        </svg>
        <div class="wb-list">${bullets}</div>
      </div>`;
  } else if (tpl === "card_minimal") {
    bodyHtml = `
      <div class="min-wrap">
        <div class="min-line anim" style="--d:0.05s"></div>
        <h1 class="min-title anim" style="--d:0.16s">${title}</h1>
        ${subtitle ? `<p class="min-sub anim" style="--d:0.34s">${subtitle}</p>` : ""}
      </div>`;
  } else if (tpl === "card_boneco_3d") {
    bodyHtml = `
      <div class="b3d-scene">
        <div class="b3d-floor"></div>
        <div class="b3d-glow"></div>
        <div class="b3d-actor anim" style="--d:0.12s">
          <svg viewBox="0 0 220 300" width="240" height="320" aria-hidden="true">
            <ellipse cx="110" cy="278" rx="64" ry="14" fill="rgba(0,0,0,0.45)" />
            <circle cx="110" cy="64" r="36" fill="#ffffff" stroke="#111111" stroke-width="10" />
            <circle cx="98" cy="60" r="4.5" fill="#111111" />
            <circle cx="122" cy="60" r="4.5" fill="#111111" />
            <path d="M98 76 Q110 86 122 76" fill="none" stroke="#111111" stroke-width="5" stroke-linecap="round" />
            <line x1="110" y1="100" x2="110" y2="195" stroke="#111111" stroke-width="11" stroke-linecap="round" />
            <line x1="110" y1="126" x2="62" y2="162" stroke="#111111" stroke-width="10" stroke-linecap="round" />
            <line x1="110" y1="126" x2="162" y2="104" stroke="#111111" stroke-width="10" stroke-linecap="round" />
            <line x1="110" y1="195" x2="76" y2="270" stroke="#111111" stroke-width="11" stroke-linecap="round" />
            <line x1="110" y1="195" x2="146" y2="270" stroke="#111111" stroke-width="11" stroke-linecap="round" />
          </svg>
        </div>
        <div class="b3d-copy">
          <h1 class="b3d-title anim" style="--d:0.22s">${title}</h1>
          ${subtitle ? `<p class="b3d-sub anim" style="--d:0.38s">${subtitle}</p>` : ""}
        </div>
      </div>`;
  }

  return `<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8" />
<style>
  :root {
    --bg: ${theme.bg};
    --primary: ${theme.primary};
    --accent: ${theme.accent};
    --text: ${theme.text};
  }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html, body {
    width: ${width}px; height: ${height}px; overflow: hidden;
    background: radial-gradient(circle at 20% 20%, var(--primary), var(--bg) 72%);
    color: var(--text);
    font-family: "Liberation Sans", "DejaVu Sans", system-ui, sans-serif;
    display: flex; align-items: center; justify-content: center;
  }
  .col-wrap { width: 86%; display: flex; flex-direction: column; align-items: center; gap: 42px; }
  .center-stack { width: 82%; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 28px; }
  .badge { padding: 10px 26px; border-radius: 999px; background: color-mix(in srgb, var(--accent) 22%, transparent); border: 2px solid var(--accent); font-size: 26px; font-weight: 800; letter-spacing: .16em; }
  .hero { font-size: ${height > width ? 82 : 76}px; line-height: 1.08; font-weight: 900; }
  .sub { font-size: 36px; opacity: .82; max-width: 85%; }
  .bar { width: 180px; height: 8px; border-radius: 999px; background: var(--accent); }
  .heading { font-size: 56px; font-weight: 800; text-align: center; }
  .glass { background: rgba(255,255,255,.07); border: 2px solid rgba(255,255,255,.16); border-radius: 24px; backdrop-filter: blur(12px); }
  .metrics-grid { width: 100%; display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 28px; }
  .metric { padding: 40px 28px; text-align: center; }
  .metric-val { font-size: 72px; font-weight: 900; color: var(--accent); }
  .metric-lbl { font-size: 30px; opacity: .88; margin-top: 10px; }
  .compare-grid { width: 100%; display: flex; flex-direction: ${height > width ? "column" : "row"}; align-items: center; gap: 26px; }
  .side { flex: 1; width: 100%; padding: 44px 34px; text-align: center; }
  .side-accent { border-color: var(--accent); }
  .side-tag { font-size: 24px; letter-spacing: .14em; opacity: .7; font-weight: 800; margin-bottom: 14px; }
  .side-tag.accent { color: var(--accent); opacity: 1; }
  .side-txt { font-size: 40px; font-weight: 700; }
  .vs { font-size: 36px; font-weight: 900; color: var(--accent); }
  .stairs { width: 100%; display: flex; flex-direction: column; gap: 22px; }
  .stair { display: flex; align-items: center; gap: 22px; padding: 26px 32px; background: rgba(255,255,255,.07); border-left: 8px solid var(--accent); border-radius: 18px; margin-left: var(--shift); }
  .stair-num { width: 52px; height: 52px; border-radius: 50%; background: var(--accent); color: var(--bg); font-weight: 900; font-size: 28px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
  .stair-txt { font-size: 36px; font-weight: 700; }
  .flow-row { width: 100%; display: flex; flex-direction: ${height > width ? "column" : "row"}; align-items: center; justify-content: center; gap: 18px; }
  .flow-node { display: flex; flex-direction: column; align-items: center; gap: 14px; }
  .dot { width: 22px; height: 22px; border-radius: 50%; background: var(--accent); box-shadow: 0 0 24px var(--accent); }
  .flow-card { padding: 26px 34px; font-size: 34px; font-weight: 700; text-align: center; }
  .flow-arrow { font-size: 42px; color: var(--accent); font-weight: 900; transform: ${height > width ? "rotate(90deg)" : "none"}; }
  .orbit-stage { position: relative; width: ${Math.min(width, height) * 0.72}px; height: ${Math.min(width, height) * 0.72}px; display: flex; align-items: center; justify-content: center; }
  .orbit-ring { position: absolute; inset: 12%; border-radius: 50%; border: 3px dashed color-mix(in srgb, var(--accent) 55%, transparent); }
  .orbit-core { padding: 30px 42px; border-radius: 999px; background: var(--accent); color: var(--bg); font-size: 36px; font-weight: 900; z-index: 2; }
  .sat { position: absolute; padding: 18px 28px; font-size: 28px; font-weight: 700; transform: translate(var(--x), var(--y)); }
  .wb-sheet { width: 88%; min-height: 76%; padding: 56px; border-radius: 28px; background: #F8F6F1; color: #141414; box-shadow: 0 24px 60px rgba(0,0,0,.35); display: flex; flex-direction: column; gap: 24px; justify-content: center; }
  .wb-title { font-size: 58px; font-weight: 900; color: #141414; }
  .wb-rule { color: var(--accent); max-width: 100%; }
  .wb-list { display: flex; flex-direction: column; gap: 22px; margin-top: 8px; }
  .wb-item { display: flex; align-items: center; gap: 18px; font-size: 38px; font-weight: 700; color: #1F2937; }
  .wb-check { color: var(--accent); flex-shrink: 0; }
  .wb-stroke { stroke-dasharray: 420; stroke-dashoffset: 420; }
  body.play .wb-stroke { animation: drawStroke .8s ease-out .12s forwards; }
  .min-wrap { width: 82%; display: flex; flex-direction: column; gap: 26px; align-items: flex-start; }
  .min-line { width: 120px; height: 6px; background: var(--accent); }
  .min-title { font-size: ${height > width ? 78 : 72}px; line-height: 1.1; font-weight: 800; letter-spacing: -.02em; }
  .min-sub { font-size: 34px; opacity: .78; max-width: 90%; }
  .b3d-scene { position: relative; width: 100%; height: 100%; perspective: 900px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 28px; overflow: hidden; }
  .b3d-floor { position: absolute; left: -30%; right: -30%; bottom: -18%; height: 62%; transform: rotateX(68deg); background: linear-gradient(transparent 94%, color-mix(in srgb, var(--accent) 42%, transparent) 95%), linear-gradient(90deg, transparent 94%, color-mix(in srgb, var(--accent) 32%, transparent) 95%), linear-gradient(180deg, var(--primary), var(--bg)); background-size: 64px 64px, 64px 64px, 100% 100%; }
  body.play .b3d-floor { animation: camPush 5s ease-out forwards; }
  .b3d-glow { position: absolute; width: 620px; height: 620px; border-radius: 50%; background: radial-gradient(circle, color-mix(in srgb, var(--accent) 35%, transparent), transparent 70%); top: 18%; pointer-events: none; }
  .b3d-actor { position: relative; z-index: 2; filter: drop-shadow(0 18px 26px rgba(0,0,0,.45)); }
  .b3d-copy { position: relative; z-index: 2; width: 84%; text-align: center; display: flex; flex-direction: column; align-items: center; gap: 14px; }
  .b3d-title { font-size: ${height > width ? 64 : 58}px; font-weight: 900; line-height: 1.1; text-shadow: 0 6px 24px rgba(0,0,0,.6); }
  .b3d-sub { font-size: 32px; opacity: .88; max-width: 85%; }
  @keyframes camPush { from { transform: rotateX(68deg) scale(1); } to { transform: rotateX(68deg) scale(1.16); } }
  @keyframes drawStroke { to { stroke-dashoffset: 0; } }
  .anim { opacity: 0; transform: translateY(28px) scale(.96); }
  .brand-sig { position: fixed; inset: 0; pointer-events: none; z-index: 20; }
  .sig-diagonal::before {
    content: "";
    position: absolute;
    top: -12%;
    left: -18%;
    width: 145%;
    height: ${height > width ? 56 : 44}px;
    background: linear-gradient(90deg, var(--accent), color-mix(in srgb, var(--accent) 78%, var(--text)));
    opacity: .92;
    transform: rotate(-18deg);
    transform-origin: left center;
    box-shadow: 0 10px 32px rgba(0,0,0,.35);
  }
  .sig-top::before {
    content: "";
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 16px;
    background: var(--accent);
    box-shadow: 0 4px 20px color-mix(in srgb, var(--accent) 60%, transparent);
  }
  .sig-frame::before {
    content: "";
    position: absolute;
    inset: 22px;
    border: 4px solid color-mix(in srgb, var(--accent) 85%, transparent);
    border-radius: 20px;
  }
  body.play .anim { animation: enter .65s cubic-bezier(.2,.8,.2,1) var(--d, 0s) forwards; }
  body.play .sat.anim { animation: enterSat .65s cubic-bezier(.2,.8,.2,1) var(--d, 0s) forwards; }
  @keyframes enter { to { opacity: 1; transform: translateY(0) scale(1); } }
  @keyframes enterSat { from { opacity: 0; transform: translate(var(--x), calc(var(--y) + 20px)) scale(.9); } to { opacity: 1; transform: translate(var(--x), var(--y)) scale(1); } }
</style>
</head>
<body>
  ${signatureHtml}
  ${bodyHtml}
  <script>
    window.__MIRA_START__ = function () { document.body.classList.add("play"); };
  </script>
</body>
</html>`;
}
