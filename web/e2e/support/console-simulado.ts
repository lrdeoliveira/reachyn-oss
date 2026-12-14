// 🧪 CONSOLE SIMULADO — o navegador fala com este dublê, nunca com o console Laravel de verdade.
//
// O web chama o console por caminho relativo (NEXT_PUBLIC_CONSOLE_URL="" no playwright.config):
// `/api/**`, `/sanctum/csrf-cookie`, `/logout` e a tela de login do painel (`/app/login`). Aqui
// cada uma dessas rotas é respondida com o MESMO formato do console (conferido em
// console/routes/api.php, StudioController, GenModelResource, UsageController e GeracaoController),
// com estado em memória por teste: rascunhos, mídias da galeria e tarefas na fila.
//
// Rota que o web chamar e não estiver simulada aqui responde 404 e vai para `naoSimuladas` — o
// passeio pelo menu falha listando quais são, em vez de seguir com uma resposta inventada.
import { readFileSync } from "node:fs";
import path from "node:path";
import type { Page, Request, Route } from "@playwright/test";

const FIXTURES = path.join(__dirname, "..", "fixtures");
const PNG = readFileSync(path.join(FIXTURES, "imagem.png"));
const MP4 = readFileSync(path.join(FIXTURES, "clipe.mp4"));

/** Mídia servida pelo próprio servidor de teste (mesma origem → passa na CSP img-src/media-src 'self'). */
export const MIDIA = "/e2e-midia";

export const USUARIA = {
  id: 7,
  name: "Ana Teste",
  email: "ana@marca-teste.local",
  senha: "Senha-de-teste-123",
};

const MARCA = { id: 31, name: "Café da Serra", slug: "cafe-da-serra" };

// Catálogo como o GenModelResource devolve para um CLIENTE (sem real_name/origem, que são do
// operador). A ordem é a do servidor (kind, sort_order): o primeiro de vídeo é o padrão da ponte.
export const MODELOS_VIDEO = [
  {
    slug: "vid-grok", display_name: "Grok Imagine Vídeo (Com Som · 6 ou 10 s)", kind: "video", subtype: "image_to_video",
    cost_credits: 30, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: null,
    film_tail: false, last_frame: false, multi_shots: false, own_account: false, refs_max: 1, premium: false, runs_on: "mac",
  },
  {
    slug: "vid-kie-seedance-pro", display_name: "Seedance 1.5 Pro", kind: "video", subtype: "text_to_video",
    cost_credits: 45, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: null,
    film_tail: true, last_frame: true, multi_shots: false, own_account: false, refs_max: 1, premium: false, runs_on: "nuvem",
  },
  {
    slug: "vid-premium", display_name: "Veo 3.1", kind: "video", subtype: "text_to_video",
    cost_credits: 120, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: "studio",
    film_tail: false, last_frame: false, multi_shots: false, own_account: false, refs_max: 0, premium: true, runs_on: "nuvem",
  },
];

export const MODELOS_IMAGEM = [
  {
    slug: "gemini-nano-banana-3", display_name: "Nano Banana 3", kind: "image", subtype: "text_to_image",
    cost_credits: 4, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: null,
    own_account: false, refs_max: 6, premium: false, runs_on: "nuvem",
  },
  {
    slug: "img-kie-flux-pro", display_name: "FLUX 1.1 Pro", kind: "image", subtype: "text_to_image",
    cost_credits: 8, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: null,
    own_account: false, refs_max: 0, premium: false, runs_on: "nuvem",
  },
];

const MODELOS_TEXTO = [
  { slug: "txt-equilibrado", display_name: "Equilibrado", kind: "text", subtype: "text", cost_credits: 1, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: null },
  { slug: "txt-rapido", display_name: "Rápido", kind: "text", subtype: "text", cost_credits: 1, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: null },
];
const MODELOS_AUDIO = [
  { slug: "audio-narracao-v3", display_name: "Narração v3", kind: "audio", subtype: "tts", cost_credits: 3, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: null },
  { slug: "audio-narracao", display_name: "Narração", kind: "audio", subtype: "tts", cost_credits: 2, capabilities: {}, is_unstable: false, unstable_reason: null, min_plan: null },
];

type Midia = {
  id: string; kind: string; url: string; style?: string | null; model?: string | null;
  w?: number | null; h?: number | null; bytes?: number | null; dur?: number | null; fps?: number | null;
};
type Rascunho = { id: number; keyword: string; media: Midia[]; updated_at: string; cancelado?: boolean };
type Pedido = { draftId: number; kind: string; prompt: string; model?: string; corpo: Record<string, unknown> };

const json = (route: Route, body: unknown, status = 200, headers: Record<string, string> = {}) =>
  route.fulfill({ status, contentType: "application/json", headers, body: JSON.stringify(body) });

export class ConsoleSimulado {
  /** Sessão do painel (cookie do Sanctum). Começa ativa; o teste de login desliga. */
  logado = true;
  rascunhos = new Map<number, Rascunho>();
  /** Pedidos de geração recebidos (o corpo cru do POST /api/studio/media). */
  pedidos: Pedido[] = [];
  /** draftIds que o web mandou cancelar. */
  cancelados: number[] = [];
  /** Mutações que chegaram SEM o X-XSRF-TOKEN do Sanctum (o console real responderia 419). */
  semCsrf: string[] = [];
  /** Rotas do console que o web chamou e não estão simuladas. */
  naoSimuladas = new Set<string>();
  /** Rotas chamadas (método + caminho), na ordem — o passeio usa para saber o que cada tela pediu. */
  chamadas: string[] = [];
  private ultimaChamada = 0;
  private proximoId = 500;

  constructor(private readonly base: string) {}

  /** Liga o dublê na página. Tudo o que é do console passa por aqui; o resto segue para o Next. */
  async instalar(page: Page): Promise<void> {
    const eDoConsole = (u: URL) =>
      u.origin === this.base &&
      (u.pathname.startsWith("/api/") || u.pathname.startsWith("/sanctum/") || u.pathname === "/logout" || u.pathname.startsWith("/app/"));
    await page.route((u) => eDoConsole(u), (route, req) => this.responder(route, req));
    await page.route((u) => u.origin === this.base && u.pathname.startsWith(`${MIDIA}/`), (route) => {
      const p = new URL(route.request().url()).pathname;
      const video = p.endsWith(".mp4");
      return route.fulfill({ status: 200, contentType: video ? "video/mp4" : "image/png", body: video ? MP4 : PNG });
    });
  }

  /** Simula o worker terminando a geração: a mídia entra no rascunho (e, portanto, na galeria). */
  concluir(draftId: number): Midia {
    const r = this.rascunhos.get(draftId);
    if (!r) throw new Error(`rascunho ${draftId} não existe no console simulado`);
    const p = [...this.pedidos].reverse().find((x) => x.draftId === draftId);
    if (!p) throw new Error(`nenhum pedido de geração para o rascunho ${draftId}`);
    const m = this.midiaDoPedido(p);
    r.media.push(m);
    r.updated_at = new Date().toISOString().replace("T", " ").slice(0, 19);
    return m;
  }

  /** Espera a tela parar de chamar o console (nenhum pedido novo por `quietoMs`). */
  async aguardarSilencio(quietoMs = 600, limiteMs = 10_000): Promise<void> {
    const ate = Date.now() + limiteMs;
    while (Date.now() < ate) {
      if (Date.now() - this.ultimaChamada >= quietoMs) return;
      await new Promise((r) => setTimeout(r, 100));
    }
  }

  /** Põe uma peça pronta na galeria (como se tivesse sido gerada antes). */
  semear(kind: "image" | "video", keyword: string, model?: string): Midia {
    const r = this.novoRascunho(keyword);
    this.pedidos.push({ draftId: r.id, kind, prompt: keyword, model, corpo: {} });
    return this.concluir(r.id);
  }

  /** Coloca N tarefas "em andamento" no armazenamento do navegador (estado que a Central lê no F5). */
  static tarefasNoNavegador(n: number, agora = Date.now()) {
    return Array.from({ length: n }, (_, i) => ({
      id: `draft-media-${agora - i * 1000}-e2e${i}`,
      type: "draft-media",
      label: `🎬 Vídeo — tarefa de teste ${i + 1}`,
      href: "/galeria",
      status: "running",
      createdAt: agora - i * 1000,
      tenantId: String(MARCA.id),
      draftId: 900 + i,
      baseline: 0,
    }));
  }

  private novoRascunho(keyword: string): Rascunho {
    const id = ++this.proximoId;
    const r: Rascunho = { id, keyword, media: [], updated_at: new Date().toISOString().replace("T", " ").slice(0, 19) };
    this.rascunhos.set(id, r);
    return r;
  }

  private midiaDoPedido(p: Pedido): Midia {
    const id = `m${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
    if (p.kind === "video") {
      // Etiqueta de quem gerou = display_name do modelo (é o que o console grava em media[].model).
      const modelo = MODELOS_VIDEO.find((m) => m.slug === p.model) ?? MODELOS_VIDEO[0];
      return { id, kind: "video", url: `${MIDIA}/${id}.mp4`, style: "video", model: modelo.display_name, w: 720, h: 1280, dur: 6, fps: 24, bytes: MP4.length };
    }
    const modelo = MODELOS_IMAGEM.find((m) => m.slug === p.model) ?? MODELOS_IMAGEM[0];
    return { id, kind: "image", url: `${MIDIA}/${id}.png`, style: "realista", model: modelo.display_name, w: 1024, h: 1024, bytes: PNG.length };
  }

  private draftJson(r: Rascunho) {
    return {
      id: r.id, keyword: r.keyword, research: null, texts: {}, texts_meta: {}, media: r.media,
      image_prompt: null, image_url: null, video_url: null, status: "draft", etapa: "midia",
      published_platforms: [], published_deliveries: [], youtube_title: "", scheduled_at: null, story: null, film: null, carousel: null,
    };
  }

  private me() {
    return {
      id: USUARIA.id, name: USUARIA.name, email: USUARIA.email, role: "client",
      tenant: { id: MARCA.id, name: MARCA.name, plan: "studio", voice_id: null },
      organization: { id: 12, name: "Café da Serra Ltda", plan: "studio" },
      brands: [MARCA], active_tenant_id: MARCA.id,
    };
  }

  private usage() {
    return {
      ok: true, plan: "studio", limits: { image: 400, video: 60, veo: 10 }, usage: { image: 12, video: 3, veo: 0 },
      networks: 2, billing_status: "active", generation_active: true, publishing_active: true, payments_enabled: false,
      voice_id: null, content_lang: "pt-BR",
      brand_kit: { name: MARCA.name, handle: "@cafedaserra", initial: "C", logoUrl: null, primary: "#e24a31", ink: "#ffffff" },
      credits: {
        balance: 1840, monthly: 2500, exempt: false, costs: { image: 4, video: 30, veo: 120 },
        text_costs: { pesquisa: 1, resumo: 1, texto: 1, roteiro: 2, pacote: 1 },
        packs: [{ credits: 500, price: 49 }], recent: [],
      },
      bill: { base: 250, networks: 2, publishingPerAccount: 45, publishingCost: 90, total: 340 },
    };
  }

  private galeria() {
    const items = [...this.rascunhos.values()]
      .filter((r) => r.media.length > 0)
      .sort((a, b) => b.id - a.id)
      .flatMap((r) => [...r.media].reverse().map((m) => ({
        id: m.id, kind: m.kind, url: m.url, style: m.style ?? null, scene: null, model: m.model ?? null, image_model: null,
        origin: null, w: m.w ?? null, h: m.h ?? null, bytes: m.bytes ?? null, dur: m.dur ?? null, fps: m.fps ?? null,
        draft_id: r.id, keyword: r.keyword, date: r.updated_at,
      })));
    return { ok: true, items };
  }

  private async responder(route: Route, req: Request): Promise<void> {
    const u = new URL(req.url());
    const p = u.pathname;
    const m = req.method();
    const q = u.searchParams;
    this.ultimaChamada = Date.now();
    this.chamadas.push(`${m} ${p}`);

    // ——— Sanctum + login do painel (Filament) ———
    if (p === "/sanctum/csrf-cookie") {
      return route.fulfill({ status: 204, headers: { "set-cookie": "XSRF-TOKEN=e2e-xsrf-token; Path=/; SameSite=Lax" } });
    }
    if (p === "/app/login" && m === "GET") return route.fulfill({ status: 200, contentType: "text/html; charset=utf-8", body: TELA_LOGIN });
    if (p === "/app/login" && m === "POST") {
      const f = new URLSearchParams(req.postData() ?? "");
      if (f.get("email") !== USUARIA.email || f.get("password") !== USUARIA.senha) {
        return route.fulfill({ status: 422, contentType: "text/html; charset=utf-8", body: TELA_LOGIN.replace("<!--erro-->", '<p role="alert">Essas credenciais não correspondem aos nossos registros.</p>') });
      }
      this.logado = true;
      // LoginResponse do console: redireciona para o estúdio (services.studio.url → "/").
      return route.fulfill({ status: 302, headers: { location: "/" } });
    }
    if (p === "/logout") { this.logado = false; return route.fulfill({ status: 204 }); }

    if (m !== "GET" && m !== "HEAD" && !req.headers()["x-xsrf-token"]) this.semCsrf.push(`${m} ${p}`);
    if (!this.logado) return json(route, { message: "Unauthenticated." }, 401);

    const corpo = (() => { try { return JSON.parse(req.postData() ?? "{}") as Record<string, unknown>; } catch { return {}; } })();

    // ——— Sessão, plano e catálogo ———
    if (p === "/api/me") return json(route, this.me());
    if (p === "/api/usage") return json(route, this.usage());
    if (p === "/api/provider-credit") return json(route, { message: "This action is unauthorized." }, 403);
    if (p === "/api/gen-models") {
      const kind = q.get("kind");
      const data = kind === "video" ? MODELOS_VIDEO : kind === "image" ? MODELOS_IMAGEM
        : kind === "text" ? MODELOS_TEXTO : kind === "audio" ? MODELOS_AUDIO : [];
      return json(route, { data });
    }

    // ——— Geração e galeria ———
    if (p === "/api/studio/draft" && m === "GET") {
      const r = this.rascunhos.get(Number(q.get("id")));
      return r ? json(route, { ok: true, draft: this.draftJson(r) }) : json(route, { message: "No query results for model [App\\Models\\Draft]." }, 404);
    }
    if (p === "/api/studio/media" && m === "POST") {
      const kind = String(corpo.kind ?? "");
      const prompt = String(corpo.prompt ?? "").trim();
      if (!prompt) return json(route, { ok: false, error: "descreva o que gerar" }, 422);
      const existente = corpo.draftId ? this.rascunhos.get(Number(corpo.draftId)) : undefined;
      const r = existente ?? this.novoRascunho(prompt.slice(0, 60));
      const pedido: Pedido = { draftId: r.id, kind, prompt, model: corpo.model ? String(corpo.model) : undefined, corpo };
      this.pedidos.push(pedido);
      if (kind === "video") {
        // Vídeo vai para a FILA (StudioController::media, ramo do clipe): só o draftId volta.
        return json(route, { ok: true, draftId: r.id, message: "Vídeo em geração — aparece na galeria em alguns minutos." });
      }
      if (kind === "image") {
        // Imagem do motor padrão é síncrona: a resposta já traz o item e a lista de mídias.
        const item = this.midiaDoPedido(pedido);
        r.media.push(item);
        return json(route, { ok: true, draftId: r.id, item, items: [item], media: r.media });
      }
      return json(route, { ok: false, error: `tipo ${kind} não simulado` }, 422);
    }
    if (p === "/api/generation/cancel" && m === "POST") {
      const ids = (corpo.draftIds as number[] | undefined) ?? [];
      this.cancelados.push(...ids);
      for (const id of ids) { const r = this.rascunhos.get(id); if (r) r.cancelado = true; }
      return json(route, { ok: true, cancelados: ids, maquinas: null });
    }
    if (p === "/api/media/list") return json(route, this.galeria());

    // ——— Listas que as telas carregam ao abrir (vazias, como numa marca nova) ———
    const vazias: Record<string, unknown> = {
      "/api/characters": [],
      "/api/scenarios": [],
      "/api/elements": [],
      "/api/projects": [],
      "/api/connections": { ok: true, accounts: [], manual: [], networks: [], profiles: [] },
      "/api/studio/voices": { ok: true, voices: [] },
      "/api/studio/apresentadores": { ok: true, avatars: [], voices: [], engines: [{ id: "heygen-avatar-6-turbo", label: "Avatar 6 Turbo", credits: 35 }] },
      "/api/studio/dublagem/idiomas": { ok: true, languages: ["English", "Spanish", "Portuguese"] },
      "/api/estilos": { ok: true, grupos: [] },
      "/api/prompts": { ok: true, data: [], prompts: [] },
      "/api/pronuncias": { ok: true, pronuncias: [], perfis: [], velocidadePadrao: { curto: 1.05, longo: 0.95 }, limites: { min: 0.7, max: 1.3 } },
      "/api/approvals": [],
      // Rotas que a tela usa e o simulador não conhecia (revisão de 2026-12-13): sem elas o menu e o
      // celular caíam em erro na navegação.
      "/api/piloto": { ok: true, ligado_no_servidor: false, pilotos: [], perfis: [] },
      "/api/piloto/central": { ok: true, esperam: ["aguardando_roteiro", "aguardando_quadros", "aguardando_pacote"], trabalhando: ["tema", "fontes", "roteiro", "producao", "vitrine", "estoque"], rodadas: [] },
      "/api/media/lixeira": { ok: true, items: [], dias: 30 },
      "/api/canal/aprendizados": { ok: true, aprendizados: [] },
      "/api/studio/pacote": { ok: true, pacote: { titulos: [], titulo_escolhido: "", descricao: "", tags: [], hashtags: [], capitulos: [], creditos: [] }, editado: false, link_padrao: "", avisos: [], plano: { cenas: 0, duracao: 0 } },
      "/api/studio/anti-estatico": { ok: true, avisos: [], plano: { cenas: 0, duracao: 0 } },
      "/api/studio/brand-kit": { ok: true, brand_kit: this.usage().brand_kit },
      "/api/studio/brand-voice": { ok: true, brand_voice: "" },
      "/api/onboarding": { ok: true, steps: { connected: false, media: this.galeria().items.length > 0, studio: false, published: false } },
      "/api/notify-prefs": { ok: true, prefs: { generation_ready: true, approvals_digest: true, credits_low: true, trial_ending: true } },
      "/api/publications": { ok: true, items: [], page: Number(q.get("page") ?? 1), per_page: 24, total: 0, has_more: false },
      // Motores próprios desligados neste ambiente (é o que o engine responde sem ComfyUI/malha).
      "/api/comfy/health": { ok: false, checkpoint: "" },
      "/api/mesh-health": { ok: false, render: false },
      // Saldo do agregador: o engine não soube dizer → a tela não mostra nada (StudioController::saldoProvedor).
      "/api/studio/saldo": { ok: false },
      "/api/studio/pipeline": {
        ok: true,
        etapas: [["ideia", "Ideia"], ["pesquisado", "Pesquisado"], ["producao", "Em produção"], ["pronto", "Pronto para publicar"],
          ["agendado", "Agendado"], ["publicando", "Publicando"], ["parcial", "Publicado em parte"], ["falhou", "Não publicou"], ["publicado", "Publicado"]]
          .map(([id, rotulo]) => ({ id, rotulo, total: 0 })),
        itens: [], total: 0, truncado: false, vazias: 0,
      },
    };
    if (m === "GET" && p in vazias) return json(route, vazias[p]);
    if (p === "/api/studio/pacote" && m === "PATCH") return json(route, { ok: true, pacote: corpo, aplicado_youtube: false });

    this.naoSimuladas.add(`${m} ${p}`);
    return json(route, { message: `rota ${m} ${p} não simulada no e2e` }, 404);
  }
}

// Dublê da tela de login do painel (Filament, /app/login). O Livewire do Filament não existe
// aqui: o que importa para o web é o contrato — sem sessão ele manda para /app/login, e o login
// certo devolve para "/" (LoginResponse do console).
const TELA_LOGIN = `<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><title>Entrar — Reachyn</title></head>
<body style="font-family:system-ui;background:#161210;color:#eee;display:grid;place-items:center;min-height:100vh">
<form method="post" action="/app/login" style="display:flex;flex-direction:column;gap:10px;width:320px">
  <h1>Entre na sua conta</h1>
  <!--erro-->
  <label>E-mail<input name="email" type="email" autocomplete="username" style="display:block;width:100%"></label>
  <label>Senha<input name="password" type="password" autocomplete="current-password" style="display:block;width:100%"></label>
  <button type="submit">Entrar</button>
</form>
</body></html>`;
