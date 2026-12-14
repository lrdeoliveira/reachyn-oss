import fs from "node:fs";
/**
 * Modelos 3D fixos (Three.js) do motion-renderer: cartão de vidro, globo com rotas e gráfico de
 * barras. Mesmas regras dos modelos de CSS (templates.mjs):
 * - nada de HTML/JS vindo de fora: o texto vai para a página como JSON e entra no DOM por
 *   textContent; o código da cena é fixo e versionado aqui;
 * - rede bloqueada: o Three.js vem da própria imagem (node_modules/three, versão fixa) e é
 *   servido à página pelo interceptador do server.mjs;
 * - tempo controlado: a página expõe window.__MIRA_FRAME__(ms), que monta e desenha o quadro
 *   daquele instante. Sem relógio, sem requestAnimationFrame: o mesmo pedido dá o mesmo vídeo.
 * O texto fica em HTML por cima do canvas (nítido em qualquer tamanho); a cena 3D fica por baixo.
 */

import { escapeHtml, resolveDimensions, sanitizeHex } from "./templates.mjs";

export const MODELOS_3D = new Set(["card_vidro_3d", "card_globo_3d", "card_grafico_3d"]);

// Cidades que o globo conhece (lat, lon). Fora desta lista o pedido é recusado com o nome da
// cidade, em vez de pôr um ponto no lugar errado.
// Lista do globo: arquivo próprio, porque o motor leva uma cópia igual para recusar cidade
// desconhecida já no roteiro (engine/internal/content/cidades_globo.json; um teste confere).
const { cidades: CIDADES, apelidos: APELIDOS } = JSON.parse(
  fs.readFileSync(new URL("./cidades.json", import.meta.url), "utf8"),
);

export function normalizarCidade(nome) {
  const s = String(nome ?? "").normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase().replace(/\s+/g, " ").trim();
  return APELIDOS[s] ?? s;
}

/** "São Paulo > Lisboa" ou só cidades em sequência → lista de rotas [[a, b], ...] com coordenadas. */
export function rotasDoGlobo(itens) {
  const lista = (itens || []).map((x) => String(x).trim()).filter(Boolean);
  const pares = [];
  if (lista.some((x) => x.includes(">"))) {
    for (const x of lista) {
      const [a, b] = x.split(">").map((s) => s.trim());
      if (!a || !b) throw new Error(`rota sem as duas pontas: "${x.slice(0, 60)}"`);
      pares.push([a, b]);
    }
  } else {
    for (let i = 0; i + 1 < lista.length; i++) pares.push([lista[i], lista[i + 1]]);
  }
  if (pares.length < 1 || pares.length > 4) throw new Error("globo exige de 1 a 4 rotas");
  const ponto = (nome) => {
    const k = normalizarCidade(nome);
    if (!CIDADES[k]) throw new Error(`cidade fora da lista do globo: "${String(nome).slice(0, 40)}"`);
    return { nome: String(nome).slice(0, 28), lat: CIDADES[k][0], lon: CIDADES[k][1] };
  };
  return pares.map(([a, b]) => [ponto(a), ponto(b)]);
}

/** "Jan 12", "Mar 45%", "-200 Prejuízo" → { rotulo, valor, texto }. 2 a 6 barras; valor negativo desce do eixo zero. */
/**
 * Número de uma barra como escrito no roteiro: "1.234,56" e "1,234.56" (milhar e decimal nos dois
 * padrões), "1.200" (milhar), "3,5" (decimal), e os sufixos k/mil (×1.000), mi (×1 milhão) e
 * bi (×1 bilhão), para a altura bater com o rótulo. % e x não mudam o valor. Inválido = NaN.
 */
export function numeroDaBarra(txt) {
  const t = String(txt).trim().toLowerCase();
  const sufixo = (t.match(/(k|mil|mi|bi)$/) || [])[1];
  let n = t.replace(/\s*(%|x|k|mil|mi|bi)$/, "").replace(/^\+/, "");
  const ponto = n.lastIndexOf("."), virgula = n.lastIndexOf(",");
  if (ponto >= 0 && virgula >= 0) {
    // os dois aparecem: o último é o decimal, o outro é milhar
    n = ponto > virgula ? n.replace(/,/g, "") : n.replace(/\./g, "").replace(",", ".");
  } else if (virgula >= 0) {
    n = /^-?\d{1,3}(,\d{3}){2,}$/.test(n) ? n.replace(/,/g, "") : n.replace(",", ".");
  } else if (ponto >= 0 && /^-?\d{1,3}(\.\d{3})+$/.test(n)) {
    n = n.replace(/\./g, "");
  }
  if (!/^-?\d+(\.\d+)?$/.test(n)) return NaN;
  const mult = { k: 1e3, mil: 1e3, mi: 1e6, bi: 1e9 }[sufixo] || 1;
  return Number(n) * mult;
}

/** Corta com reticências: o leitor vê que o texto continua, em vez de um rótulo pela metade. */
function encurtar(t, max) {
  return t.length <= max ? t : t.slice(0, max - 1).trimEnd() + "…";
}

/**
 * O que aparece em cima da barra: o número como foi escrito, se couber (até 12 caracteres); senão
 * a forma compacta calculada do próprio valor ("1.234.567,89" → "1,23 mi"), mantendo % ou x.
 * Antes cortava em 10 caracteres e "1.234.567,89" aparecia como "1.234.567," (revisão 2026-12-13).
 */
export function textoDoValor(escrito, valor) {
  const t = String(escrito).trim().replace(/\s+/g, " ");
  if (t.length <= 12) return t;
  const fim = (t.match(/(%|x)$/i) || [""])[0];
  const abs = Math.abs(valor);
  const [div, sufixo] = abs >= 1e9 ? [1e9, " bi"] : abs >= 1e6 ? [1e6, " mi"] : abs >= 1e4 ? [1e3, " mil"] : [1, ""];
  const n = (valor / div).toLocaleString("pt-BR", { maximumFractionDigits: valor / div >= 100 ? 0 : 2 });
  return encurtar(n + sufixo + fim, 12);
}

export function barrasDoGrafico(itens) {
  const barras = (itens || []).map((x) => String(x).trim()).filter(Boolean).map((x) => {
    // O valor é o ÚLTIMO número do item; o resto é o rótulo. "2021 182" = barra "2021" com 182
    // (com o primeiro número como valor, o ano virava a altura e as barras saíam iguais).
    const todos = [...x.matchAll(/[-+]?\d+(?:[.,]\d+)*(?:\s*(?:%|x\b|k\b|mil\b|mi\b|bi\b))?/gi)];
    const m = todos[todos.length - 1];
    if (!m) throw new Error(`barra sem número: "${x.slice(0, 40)}"`);
    const valor = numeroDaBarra(m[0]);
    if (!Number.isFinite(valor)) throw new Error(`número inválido na barra: "${m[0].trim()}"`);
    const rotulo = (x.slice(0, m.index) + x.slice(m.index + m[0].length)).replace(/\s+/g, " ").trim() || m[0].trim();
    // Negativo fica negativo: a barra desce do eixo zero (antes virava 0 e o rótulo dizia -200).
    return { rotulo: encurtar(rotulo, 24), valor, texto: textoDoValor(m[0], valor) };
  });
  if (barras.length < 2 || barras.length > 6) throw new Error("gráfico 3D exige de 2 a 6 barras");
  if (!barras.some((b) => b.valor !== 0)) throw new Error("gráfico 3D precisa de pelo menos um valor diferente de zero");
  return barras;
}

/** JSON seguro dentro de <script type="application/json">: "<" nunca fecha a tag. */
const jsonNaPagina = (o) => JSON.stringify(o).replace(/</g, "\\u003c");

export function buildCena3dHtml(spec) {
  const tpl = String(spec?.template || "");
  if (!MODELOS_3D.has(tpl)) throw new Error(`template 3D não suportado: ${tpl}`);
  const { width, height } = resolveDimensions(spec.aspect);
  const vertical = height > width;
  const tema = {
    bg: sanitizeHex(spec?.theme?.bg, "#0B0F19"),
    primary: sanitizeHex(spec?.theme?.primary, "#1E293B"),
    accent: sanitizeHex(spec?.theme?.accent, "#F97316"),
    text: sanitizeHex(spec?.theme?.text, "#F8FAFC"),
  };
  const titulo = String(spec?.title || "").slice(0, 90);
  const sub = String(spec?.subtitle || "").slice(0, 120);
  const dados = { tipo: tpl, largura: width, altura: height, tema, duracao: Math.max(1.5, Math.min(20, Number(spec?.duration_sec || 4.5))) };

  // Título: o tamanho cai com o comprimento, nunca abaixo do mínimo que a conferência exige.
  const base = vertical ? 84 : 72;
  const tamTitulo = Math.max(44, Math.round(base - Math.max(0, titulo.length - 22) * 1.1));
  let ui = "";
  if (tpl === "card_vidro_3d") {
    ui = `<div class="vidro-txt">
      <h1 class="anim" style="--d:.55s;font-size:${tamTitulo}px" data-texto>${escapeHtml(titulo)}</h1>
      ${sub ? `<p class="anim sub" style="--d:.8s" data-texto>${escapeHtml(sub)}</p>` : ""}
    </div>`;
  } else if (tpl === "card_globo_3d") {
    dados.rotas = rotasDoGlobo(spec?.items);
    ui = `${titulo ? `<h2 class="topo anim" style="--d:.1s;font-size:${Math.min(tamTitulo, 64)}px" data-texto>${escapeHtml(titulo)}</h2>` : ""}<div id="rotulos"></div>`;
  } else {
    dados.barras = barrasDoGrafico(spec?.items);
    ui = `${titulo ? `<h2 class="topo anim" style="--d:.1s;font-size:${Math.min(tamTitulo, 64)}px" data-texto>${escapeHtml(titulo)}</h2>` : ""}<div id="rotulos"></div>`;
  }

  return `<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8">
<style>
  :root { --bg: ${tema.bg}; --primary: ${tema.primary}; --accent: ${tema.accent}; --text: ${tema.text}; }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html, body { width: ${width}px; height: ${height}px; overflow: hidden; background: var(--bg); color: var(--text);
    font-family: "Liberation Sans", "DejaVu Sans", system-ui, sans-serif; }
  canvas { position: absolute; inset: 0; display: block; }
  .vidro-txt { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); width: ${vertical ? 70 : 52}%;
    text-align: center; display: flex; flex-direction: column; gap: 26px; z-index: 2; }
  .vidro-txt h1 { line-height: 1.08; font-weight: 900; text-shadow: 0 6px 30px rgba(0,0,0,.45); }
  .sub { font-size: ${vertical ? 38 : 34}px; opacity: .9; line-height: 1.25; }
  .topo { position: absolute; left: 7%; right: 7%; top: ${vertical ? 9 : 7}%; text-align: center; font-weight: 900; line-height: 1.1; z-index: 2;
    text-shadow: 0 6px 30px rgba(0,0,0,.5); }
  #rotulos { position: absolute; inset: 0; z-index: 2; pointer-events: none; }
  .rot { position: absolute; left: 0; top: 0; font-weight: 800; white-space: nowrap; padding: 8px 16px; border-radius: 999px;
    background: color-mix(in srgb, var(--bg) 72%, transparent); border: 2px solid color-mix(in srgb, var(--accent) 70%, transparent); }
  .rot.cidade { font-size: ${vertical ? 34 : 30}px; }
  .rot.valor { font-size: ${vertical ? 40 : 34}px; color: var(--accent); background: none; border: 0; padding: 0; text-shadow: 0 4px 18px rgba(0,0,0,.6); }
  .rot.eixo { font-size: ${vertical ? 32 : 28}px; background: none; border: 0; padding: 0; opacity: .92; }
  .anim { opacity: 0; transform: translateY(24px); }
  body.play .anim { animation: entra .6s cubic-bezier(.2,.8,.2,1) var(--d, 0s) forwards; }
  @keyframes entra { to { opacity: 1; transform: none; } }
</style></head>
<body>
<canvas id="c" width="${width}" height="${height}"></canvas>
${ui}
<script type="application/json" id="dados">${jsonNaPagina(dados)}</script>
<script>window.__MIRA_START__ = function () { document.body.classList.add("play"); };</script>
<script type="module">${CENA_JS}</script>
</body></html>`;
}

// Código fixo da cena (roda na página). Recebe os dados do JSON acima e expõe __MIRA_FRAME__.
const CENA_JS = String.raw`
import * as THREE from "/three.module.js";
const D = JSON.parse(document.getElementById("dados").textContent);
const W = D.largura, H = D.altura, T = D.tema, DUR = D.duracao;
const cor = (h) => new THREE.Color(h);
const renderer = new THREE.WebGLRenderer({ canvas: document.getElementById("c"), antialias: true, preserveDrawingBuffer: true });
renderer.setPixelRatio(1);
renderer.setSize(W, H, false);
renderer.outputColorSpace = THREE.SRGBColorSpace;
const cena = new THREE.Scene();
cena.background = cor(T.bg);
const camera = new THREE.PerspectiveCamera(H > W ? 50 : 38, W / H, 0.1, 100);
cena.add(new THREE.AmbientLight(0xffffff, 0.55));
const sol = new THREE.DirectionalLight(0xffffff, 1.6);
sol.position.set(3, 5, 6);
cena.add(sol);
const brilho = new THREE.PointLight(cor(T.accent), 30, 30);
brilho.position.set(-4, 2, 4);
cena.add(brilho);
const suave = (x) => { const t = Math.min(1, Math.max(0, x)); return t * t * (3 - 2 * t); };
const rotulos = document.getElementById("rotulos");
function rotulo(texto, classe) {
  const e = document.createElement("div");
  e.className = "rot " + classe;
  e.textContent = texto;
  e.setAttribute("data-texto", "");
  e.style.opacity = "0";
  rotulos.appendChild(e);
  return e;
}
const tela = new THREE.Vector3();
function posicionar(e, v, dx = 0, dy = 0) {
  tela.copy(v).project(camera);
  const x = (tela.x * 0.5 + 0.5) * W, y = (-tela.y * 0.5 + 0.5) * H;
  e.style.transform = "translate(" + Math.round(x - e.offsetWidth / 2 + dx) + "px," + Math.round(y - e.offsetHeight / 2 + dy) + "px)";
}
// Partículas de fundo (profundidade), sempre as mesmas: posições de uma sequência fixa.
{
  const n = 90, g = new THREE.BufferGeometry(), p = new Float32Array(n * 3);
  let s = 7;
  const r = () => { s = (s * 16807) % 2147483647; return s / 2147483647; };
  for (let i = 0; i < n; i++) { p[i * 3] = (r() - 0.5) * 22; p[i * 3 + 1] = (r() - 0.5) * 26; p[i * 3 + 2] = -6 - r() * 10; }
  g.setAttribute("position", new THREE.BufferAttribute(p, 3));
  cena.add(new THREE.Points(g, new THREE.PointsMaterial({ color: cor(T.accent), size: 0.07, transparent: true, opacity: 0.55 })));
}

let quadro = () => {};

if (D.tipo === "card_vidro_3d") {
  const dist = 10;
  camera.position.set(0, 0, dist);
  const vh = 2 * Math.tan((camera.fov * Math.PI) / 360) * dist, vw = vh * camera.aspect;
  const cw = vw * (H > W ? 0.84 : 0.62), ch = vh * (H > W ? 0.4 : 0.58), r = Math.min(cw, ch) * 0.09;
  const forma = new THREE.Shape();
  forma.moveTo(-cw / 2 + r, -ch / 2); forma.lineTo(cw / 2 - r, -ch / 2); forma.quadraticCurveTo(cw / 2, -ch / 2, cw / 2, -ch / 2 + r);
  forma.lineTo(cw / 2, ch / 2 - r); forma.quadraticCurveTo(cw / 2, ch / 2, cw / 2 - r, ch / 2);
  forma.lineTo(-cw / 2 + r, ch / 2); forma.quadraticCurveTo(-cw / 2, ch / 2, -cw / 2, ch / 2 - r);
  forma.lineTo(-cw / 2, -ch / 2 + r); forma.quadraticCurveTo(-cw / 2, -ch / 2, -cw / 2 + r, -ch / 2);
  const geo = new THREE.ExtrudeGeometry(forma, { depth: 0.18, bevelEnabled: true, bevelThickness: 0.06, bevelSize: 0.06, bevelSegments: 4, curveSegments: 10 });
  geo.center();
  const vidro = new THREE.Mesh(geo, new THREE.MeshStandardMaterial({ color: cor(T.primary), transparent: true, opacity: 0.62, roughness: 0.12, metalness: 0.25 }));
  const borda = new THREE.LineSegments(new THREE.EdgesGeometry(geo, 30), new THREE.LineBasicMaterial({ color: cor(T.accent), transparent: true, opacity: 0.9 }));
  // Brilho que atravessa o vidro: uma luz passando pela frente (nunca sai do cartão).
  const varredura = new THREE.PointLight(0xffffff, 40, cw * 0.9);
  cena.add(varredura);
  const grupo = new THREE.Group();
  grupo.add(vidro, borda);
  cena.add(grupo);
  const orbe = new THREE.Mesh(new THREE.SphereGeometry(Math.min(cw, ch) * 0.22, 40, 24), new THREE.MeshStandardMaterial({ color: cor(T.accent), emissive: cor(T.accent), emissiveIntensity: 0.35, roughness: 0.3 }));
  orbe.position.set(cw * 0.42, ch * 0.5, -1.2);
  cena.add(orbe);
  quadro = (t) => {
    const e = suave(t / 0.9);
    grupo.rotation.y = (1 - e) * -0.9 + Math.sin(t * 0.7) * 0.06;
    grupo.rotation.x = (1 - e) * 0.25 + Math.sin(t * 0.5) * 0.03;
    grupo.position.z = (1 - e) * -3;
    varredura.position.set(-cw * 0.6 + suave(t / DUR) * cw * 1.2, ch * 0.2, 1.2);
    orbe.position.y = ch * 0.5 + Math.sin(t * 1.3) * 0.15;
    camera.position.z = dist - t * 0.12;
  };
} else if (D.tipo === "card_globo_3d") {
  const R = 3;
  // Distância e descida da câmera: o globo fica abaixo da faixa do título nos dois formatos.
  const DIST = H > W ? 11.5 : 12.5, DESCE = H > W ? 0.6 : 0.9;
  camera.position.set(0, DESCE, DIST);
  camera.lookAt(0, DESCE, 0);
  const globo = new THREE.Group();
  cena.add(globo);
  globo.add(new THREE.Mesh(new THREE.SphereGeometry(R, 64, 40), new THREE.MeshStandardMaterial({ color: cor(T.primary), roughness: 0.7, metalness: 0.1 })));
  const linhas = new THREE.LineBasicMaterial({ color: cor(T.accent), transparent: true, opacity: 0.22 });
  const ponto = (lat, lon, r = R) => {
    const f = (lat * Math.PI) / 180, l = (lon * Math.PI) / 180;
    return new THREE.Vector3(r * Math.cos(f) * Math.sin(l), r * Math.sin(f), r * Math.cos(f) * Math.cos(l));
  };
  for (let lat = -60; lat <= 60; lat += 30) {
    const pts = []; for (let lon = 0; lon <= 360; lon += 6) pts.push(ponto(lat, lon, R * 1.002));
    globo.add(new THREE.Line(new THREE.BufferGeometry().setFromPoints(pts), linhas));
  }
  for (let lon = 0; lon < 360; lon += 30) {
    const pts = []; for (let lat = -90; lat <= 90; lat += 6) pts.push(ponto(lat, lon, R * 1.002));
    globo.add(new THREE.Line(new THREE.BufferGeometry().setFromPoints(pts), linhas));
  }
  const halo = new THREE.Mesh(new THREE.SphereGeometry(R * 1.08, 48, 32), new THREE.MeshBasicMaterial({ color: cor(T.accent), transparent: true, opacity: 0.08, side: THREE.BackSide }));
  cena.add(halo);
  // Gira o globo para o meio das rotas ficar de frente.
  let sx = 0, sy = 0, sz = 0;
  for (const [a, b] of D.rotas) for (const c of [a, b]) { const v = ponto(c.lat, c.lon); sx += v.x; sy += v.y; sz += v.z; }
  const meio = new THREE.Vector3(sx, sy, sz).normalize();
  const giroFinal = Math.atan2(-meio.x, meio.z), incl = Math.asin(Math.max(-0.6, Math.min(0.6, meio.y)));
  const cidades = new Map();
  const arcos = D.rotas.map(([a, b], i) => {
    for (const c of [a, b]) if (!cidades.has(c.nome)) {
      const m = new THREE.Mesh(new THREE.SphereGeometry(0.075, 16, 12), new THREE.MeshBasicMaterial({ color: cor(T.text) }));
      m.position.copy(ponto(c.lat, c.lon, R * 1.01));
      globo.add(m);
      cidades.set(c.nome, { malha: m, rot: rotulo(c.nome, "cidade"), entra: 0.6 + i * 0.75 });
    }
    const pa = ponto(a.lat, a.lon, R * 1.01), pb = ponto(b.lat, b.lon, R * 1.01);
    const alto = pa.clone().add(pb).normalize().multiplyScalar(R * (1.15 + pa.distanceTo(pb) / (R * 4)));
    const curva = new THREE.QuadraticBezierCurve3(pa, alto, pb);
    const geo = new THREE.TubeGeometry(curva, 80, 0.035, 8, false);
    const tubo = new THREE.Mesh(geo, new THREE.MeshBasicMaterial({ color: cor(T.accent) }));
    globo.add(tubo);
    const cometa = new THREE.Mesh(new THREE.SphereGeometry(0.09, 16, 12), new THREE.MeshBasicMaterial({ color: cor(T.accent) }));
    globo.add(cometa);
    return { geo, curva, cometa, ini: 0.6 + i * 0.75, dur: 1.1 };
  });
  const mundo = new THREE.Vector3(), frente = new THREE.Vector3();
  quadro = (t) => {
    const e = suave(t / 1.4);
    globo.rotation.y = giroFinal - (1 - e) * 0.9 + t * 0.03;
    globo.rotation.x = incl * e;
    globo.updateMatrixWorld(true);
    for (const a of arcos) {
      const p = Math.max(0, Math.min(1, (t - a.ini) / a.dur));
      a.geo.setDrawRange(0, Math.floor(a.geo.index.count * p / 3) * 3);
      a.cometa.visible = p > 0 && p < 1;
      a.cometa.position.copy(a.curva.getPoint(p));
    }
    // Rótulos: só os do lado de frente, e o que encostar em outro já posto fica escondido.
    const titulo = document.querySelector(".topo");
    const postos = titulo ? [titulo.getBoundingClientRect()] : [];
    for (const c of cidades.values()) {
      c.malha.getWorldPosition(mundo);
      frente.copy(mundo).sub(camera.position);
      const deFrente = mundo.clone().normalize().dot(camera.position.clone().normalize()) > 0.15;
      const visivel = deFrente && t >= c.entra;
      c.rot.style.opacity = visivel ? String(Math.min(1, (t - c.entra) / 0.3)) : "0";
      posicionar(c.rot, mundo, 0, -46);
      if (!visivel) continue;
      const r = c.rot.getBoundingClientRect();
      if (postos.some((o) => r.left < o.right && r.right > o.left && r.top < o.bottom && r.bottom > o.top)) c.rot.style.opacity = "0";
      else postos.push(r);
    }
    camera.position.z = DIST - t * 0.08;
  };
} else {
  // Eixo zero: a altura total cobre do menor ao maior valor; negativo desce abaixo do zero.
  const n = D.barras.length, max = Math.max(0, ...D.barras.map((b) => b.valor)), min = Math.min(0, ...D.barras.map((b) => b.valor));
  const maiorAbs = Math.max(...D.barras.map((b) => Math.abs(b.valor)));
  const CAM = H > W ? { y: 4.6, z: 15, alvo: 2.2 } : { y: 4, z: 12, alvo: 1.7 };
  camera.position.set(0, CAM.y, CAM.z);
  camera.lookAt(0, CAM.alvo, 0);
  const passo = H > W ? 1.1 : 1.6, larg = passo * 0.62, alt = H > W ? 5.2 : 3.1;
  const escala = alt / (max - min), zero = -min * escala; // y do eixo zero (0 quando não há negativo)
  const piso = min < 0 ? -0.5 : 0; // com negativo, o chão desce para a barra e o valor caberem acima dele
  const chao = new THREE.Mesh(new THREE.PlaneGeometry(passo * n + 2, 4), new THREE.MeshStandardMaterial({ color: cor(T.primary), roughness: 0.9 }));
  chao.rotation.x = -Math.PI / 2; chao.position.y = piso;
  cena.add(chao);
  const grade = new THREE.GridHelper(passo * n + 2, n * 2 + 2, cor(T.accent), cor(T.accent));
  grade.material.transparent = true; grade.material.opacity = 0.18; grade.position.y = piso + 0.01;
  cena.add(grade);
  if (min < 0) { // linha do zero, para a leitura de "acima" e "abaixo"
    const eixo0 = new THREE.Mesh(new THREE.BoxGeometry(passo * n + 0.6, 0.035, 0.035), new THREE.MeshBasicMaterial({ color: cor(T.text) }));
    eixo0.position.set(0, zero, larg / 2 + 0.05);
    cena.add(eixo0);
  }
  const NEG = "#f87171";
  const destaque = D.barras.findIndex((x) => Math.abs(x.valor) === maiorAbs);
  const barras = D.barras.map((b, i) => {
    const neg = b.valor < 0, h = Math.max(0.05, Math.abs(b.valor) * escala);
    const m = new THREE.Mesh(new THREE.BoxGeometry(larg, 1, larg), new THREE.MeshStandardMaterial({
      color: cor(neg ? NEG : i === destaque ? T.accent : T.text), roughness: 0.35, metalness: 0.15,
      emissive: cor(neg ? NEG : T.accent), emissiveIntensity: i === destaque ? 0.25 : 0,
    }));
    m.position.x = (i - (n - 1) / 2) * passo;
    cena.add(m);
    return { m, h, neg, ini: 0.45 + i * 0.18, valor: rotulo(b.texto, "valor"), eixo: rotulo(b.rotulo, "eixo") };
  });
  const topo = new THREE.Vector3(), base = new THREE.Vector3();
  quadro = (t) => {
    camera.position.x = Math.sin(t * 0.35) * 0.35;
    camera.lookAt(0, CAM.alvo, 0);
    for (const b of barras) {
      const e = suave((t - b.ini) / 0.9);
      const h = Math.max(0.001, b.h * e);
      b.m.scale.y = h;
      b.m.position.y = b.neg ? zero - h / 2 : zero + h / 2;
      // Valor na ponta da barra: em cima quando sobe, embaixo quando desce.
      topo.set(b.m.position.x, b.neg ? zero - h : zero + h, 0);
      base.set(b.m.position.x, piso, larg);
      b.valor.style.opacity = e > 0.6 ? "1" : "0";
      b.eixo.style.opacity = t > b.ini ? "1" : "0";
      posicionar(b.valor, topo, 0, b.neg ? 30 : -34);
      posicionar(b.eixo, base, 0, 36);
    }
  };
}

window.__MIRA_FRAME__ = (ms) => { quadro(ms / 1000); renderer.render(cena, camera); };
window.__MIRA_FRAME__(0);
window.__MIRA_PRONTO__ = true;
`;

/**
 * Conferência do texto no quadro final (roda na página, depois do último quadro). Devolve a
 * lista de problemas: texto pequeno demais, saindo da área segura ou por cima de outro texto.
 * Considera só elementos visíveis com texto próprio.
 */
export function conferirTextoNaPagina(minimoPx, margemPct) {
  const W = window.innerWidth, H = window.innerHeight;
  const mx = W * margemPct, my = H * margemPct;
  const visivel = (el) => {
    for (let e = el; e; e = e.parentElement) {
      const s = getComputedStyle(e);
      if (s.display === "none" || s.visibility === "hidden" || Number(s.opacity) < 0.5) return false;
    }
    return true;
  };
  const textos = [...document.querySelectorAll("body *")].filter((el) =>
    [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim()) && visivel(el));
  const problemas = [];
  const caixas = textos.map((el) => ({ el, r: el.getBoundingClientRect(), nome: el.textContent.trim().slice(0, 30) }));
  for (const { el, r, nome } of caixas) {
    const px = parseFloat(getComputedStyle(el).fontSize);
    if (px < minimoPx) problemas.push(`texto pequeno (${Math.round(px)}px < ${minimoPx}px): "${nome}"`);
    if (r.left < mx - 1 || r.top < my - 1 || r.right > W - mx + 1 || r.bottom > H - my + 1) problemas.push(`texto fora da área segura: "${nome}"`);
  }
  for (let i = 0; i < caixas.length; i++) for (let j = i + 1; j < caixas.length; j++) {
    const a = caixas[i], b = caixas[j];
    if (a.el.contains(b.el) || b.el.contains(a.el)) continue;
    const w = Math.min(a.r.right, b.r.right) - Math.max(a.r.left, b.r.left);
    const h = Math.min(a.r.bottom, b.r.bottom) - Math.max(a.r.top, b.r.top);
    if (w > 0 && h > 0 && w * h > 0.1 * Math.min(a.r.width * a.r.height, b.r.width * b.r.height)) problemas.push(`textos sobrepostos: "${a.nome}" e "${b.nome}"`);
  }
  return problemas;
}
