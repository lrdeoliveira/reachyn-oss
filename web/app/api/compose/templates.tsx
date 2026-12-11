// Templates de composição visual nativa do Reachyn.
// Renderizados por next/og (Satori -> SVG -> resvg-wasm). Sem browser, sem serviço externo, sem custo por imagem.
// Cada template é o equivalente a um "brand template" do Canva, porém nativo e white-label.

export type BrandKit = {
  name: string
  handle?: string
  initial?: string
  logoUrl?: string      // logo do tenant (opcional); se ausente, usa `initial` num quadrado colorido
  primary: string       // cor da marca (pill/kicker/logo)
  ink?: string          // cor do texto sobre superfície clara (CTA)
}

export type PostContent = {
  imageUrl: string      // imagem crua gerada pela IA (fundo)
  kicker?: string       // etiqueta curta (ex: "Oferta da semana")
  titulo: string        // manchete
  subtitulo?: string
  cta?: string          // texto do botão
  pager?: { index: number; total: number } // slide N de M (carrossel)
}

export type Formato = 'feed' | 'retrato' | 'story' | 'paisagem'

export const FORMATS: Record<Formato, { w: number; h: number; redes: string }> = {
  feed:     { w: 1080, h: 1080, redes: 'Instagram/Facebook feed (1:1)' },
  retrato:  { w: 1080, h: 1350, redes: 'Instagram/Pinterest retrato (4:5)' },
  story:    { w: 1080, h: 1920, redes: 'Stories/Reels/TikTok (9:16)' },
  paisagem: { w: 1200, h: 675,  redes: 'YouTube/LinkedIn/X paisagem (16:9)' },
}

// Marca a Logo do tenant: <img> se tiver logoUrl, senão um quadrado com a inicial.
function LogoMark({ kit, s }: { kit: BrandKit; s: number }) {
  const size = Math.round(92 * s)
  if (kit.logoUrl) {
    return (
      // eslint-disable-next-line @next/next/no-img-element
      <img
        src={kit.logoUrl}
        width={size}
        height={size}
        style={{ width: size, height: size, borderRadius: Math.round(24 * s), objectFit: 'cover' }}
        alt=""
      />
    )
  }
  return (
    <div
      style={{
        width: size, height: size, borderRadius: Math.round(24 * s),
        display: 'flex', alignItems: 'center', justifyContent: 'center',
        backgroundColor: kit.primary, color: '#fff',
        fontSize: Math.round(52 * s), fontWeight: 900,
      }}
    >
      {kit.initial ?? kit.name.charAt(0).toUpperCase()}
    </div>
  )
}

/**
 * Template "Post de Marca": veste a imagem crua da IA com a identidade do tenant.
 * Preenche as lacunas #1 (composição título+logo+CTA), #3 (brand kit) e #5 (multi-formato).
 */
export function PostDeMarca({
  w, h, kit, content,
}: {
  w: number; h: number; kit: BrandKit; content: PostContent
}) {
  const s = Math.min(w, h) / 1080                   // escala relativa (paisagem baixa reduz proporcional)
  const pad = Math.round(76 * s)
  const safeBottom = h >= 1600 ? Math.round(210 * s) : pad   // safe zone da UI de Stories
  const ink = kit.ink ?? '#141414'

  return (
    <div style={{ width: w, height: h, display: 'flex', position: 'relative', fontFamily: 'Inter' }}>
      {/* 1) imagem crua da IA cobrindo o canvas (satori busca a URL server-side) */}
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img
        src={content.imageUrl}
        width={w}
        height={h}
        style={{ objectFit: 'cover', position: 'absolute', top: 0, left: 0 }}
        alt=""
      />

      {/* 2) overlay de legibilidade (escurece topo e base, preserva o meio) */}
      <div
        style={{
          position: 'absolute', top: 0, left: 0, width: w, height: h, display: 'flex',
          background:
            'linear-gradient(180deg, rgba(0,0,0,0.55) 0%, rgba(0,0,0,0) 26%, rgba(0,0,0,0) 46%, rgba(0,0,0,0.86) 100%)',
        }}
      />

      {/* 3) conteúdo */}
      <div
        style={{
          position: 'relative', display: 'flex', flexDirection: 'column',
          justifyContent: 'space-between', width: w, height: h,
          paddingTop: Math.round(70 * s), paddingLeft: pad, paddingRight: pad, paddingBottom: safeBottom,
        }}
      >
        {/* topo: identidade da marca */}
        <div style={{ display: 'flex', alignItems: 'center' }}>
          <LogoMark kit={kit} s={s} />
          <div style={{ display: 'flex', flexDirection: 'column', marginLeft: Math.round(24 * s) }}>
            <div style={{ color: '#fff', fontSize: Math.round(40 * s), fontWeight: 900, lineHeight: 1.05 }}>
              {kit.name}
            </div>
            {kit.handle ? (
              <div
                style={{
                  color: 'rgba(255,255,255,0.72)', fontSize: Math.round(27 * s),
                  fontWeight: 400, marginTop: Math.round(4 * s),
                }}
              >
                {kit.handle}
              </div>
            ) : null}
          </div>
          {content.pager ? (
            <div
              style={{
                marginLeft: 'auto', display: 'flex', alignItems: 'center',
                backgroundColor: 'rgba(0,0,0,0.42)', color: '#fff',
                fontSize: Math.round(28 * s), fontWeight: 900,
                paddingTop: Math.round(8 * s), paddingBottom: Math.round(8 * s),
                paddingLeft: Math.round(20 * s), paddingRight: Math.round(20 * s),
                borderRadius: 999,
              }}
            >
              {content.pager.index + '/' + content.pager.total}
            </div>
          ) : null}
        </div>

        {/* base: mensagem + CTA */}
        <div style={{ display: 'flex', flexDirection: 'column' }}>
          {content.kicker ? (
            <div style={{ display: 'flex' }}>
              <div
                style={{
                  display: 'flex', backgroundColor: kit.primary, color: '#fff',
                  fontSize: Math.round(26 * s), fontWeight: 900, letterSpacing: Math.round(2 * s),
                  paddingTop: Math.round(12 * s), paddingBottom: Math.round(12 * s),
                  paddingLeft: Math.round(24 * s), paddingRight: Math.round(24 * s),
                  borderRadius: 999, textTransform: 'uppercase',
                }}
              >
                {content.kicker}
              </div>
            </div>
          ) : null}

          <div
            style={{
              color: '#fff', fontSize: Math.round(82 * s), fontWeight: 900, lineHeight: 1.04,
              marginTop: Math.round(26 * s), letterSpacing: Math.round(-1 * s),
            }}
          >
            {content.titulo}
          </div>

          {content.subtitulo ? (
            <div
              style={{
                color: 'rgba(255,255,255,0.9)', fontSize: Math.round(34 * s),
                fontWeight: 400, lineHeight: 1.3, marginTop: Math.round(20 * s),
              }}
            >
              {content.subtitulo}
            </div>
          ) : null}

          {content.cta ? (
            <div style={{ display: 'flex', marginTop: Math.round(40 * s) }}>
              <div
                style={{
                  display: 'flex', alignItems: 'center', backgroundColor: '#fff', color: ink,
                  fontSize: Math.round(34 * s), fontWeight: 900,
                  paddingTop: Math.round(22 * s), paddingBottom: Math.round(22 * s),
                  paddingLeft: Math.round(44 * s), paddingRight: Math.round(44 * s),
                  borderRadius: 999,
                }}
              >
                {content.cta + '  →'}
              </div>
            </div>
          ) : null}
        </div>
      </div>
    </div>
  )
}

// ── 🎠 Slide editorial de carrossel ────────────────────────────────────────────────────────────
// A imagem de fundo vem da IA; TODO o texto é composto aqui. Essa divisão é a decisão central da
// feature: gerador de imagem erra ortografia em PT-BR, corta palavra na borda e troca a fonte
// entre slides — e um carrossel só funciona se os N slides parecerem a MESMA peça.
//
// As regras abaixo não são gosto: são o design system destilado do sistema editorial de origem.
// Três níveis de hierarquia (âncora / contexto / metadado), texto nos dois terços inferiores,
// accent só em palavra-chave, e barra de progresso SEM NÚMERO — contador na arte é marca de
// template genérico, e o swipe já é nativo da rede.

export type SlideContent = {
  imageUrl?: string        // fundo gerado pela IA (ausente = fundo sólido no registro tonal)
  role: string             // capa | hook | mecanismo | prova | expansao | aplicacao | direcao | assinatura
  tag?: string             // rótulo funcional (vazio na capa e na assinatura)
  blocks: string[]         // blocos de copy na ordem de leitura
  accent?: string[]        // palavras-chave que recebem a cor da marca (máx. 3)
  index: number            // 1-based
  total: number
  tone?: 'light' | 'dark'  // registro tonal — vem do brief visual da marca, não de um default
  signature?: string       // assinatura de rodapé repetida em todos os slides
  // 🎞️ REVELADO POR CAMADAS (vídeo Vox): quantos blocos já estão VISÍVEIS. Ausente = todos
  // (o slide estático do carrossel, comportamento original).
  //
  // Os blocos ocultos são desenhados com opacity 0, NÃO removidos: o layout precisa ficar
  // idêntico pixel a pixel entre os quadros do mesmo slide, senão o texto que já estava na tela
  // se desloca quando o próximo bloco entra — e aí o corte lê como "mudou de slide", não como
  // "apareceu uma camada". É o que separa motion de slideshow.
  reveal?: number
}

// Paleta do slide conforme o registro tonal. `dark` e `light` NÃO são temas soltos: o brief visual
// da marca decide qual vale, e slide escuro aguenta menos texto que slide claro.
function slideSkin(tone: 'light' | 'dark', kit: BrandKit) {
  return tone === 'dark'
    ? { bg: '#141210', fg: '#ffffff', body: 'rgba(255,255,255,0.72)', meta: 'rgba(255,255,255,0.45)', rule: 'rgba(255,255,255,0.16)', accent: kit.primary }
    : { bg: '#F1ECE3', fg: '#141210', body: 'rgba(20,18,16,0.68)', meta: 'rgba(20,18,16,0.45)', rule: 'rgba(20,18,16,0.14)', accent: kit.primary }
}

// Texto com palavras-chave em cor de destaque. Satori não faz rich text inline, então cada palavra
// vira um span num container que quebra linha. Comparação sem acento/pontuação porque a IA devolve
// a palavra-chave no lema ("critério") e o texto a traz flexionada ("critérios,").
function Realce({
  texto, accent, cor, corAccent, size, weight, lh, s,
}: { texto: string; accent: string[]; cor: string; corAccent: string; size: number; weight: number; lh: number; s: number }) {
  const norm = (x: string) =>
    x.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]/g, '')
  const chaves = new Set(accent.map(norm).filter((x) => x.length > 2))
  const palavras = texto.split(/\s+/).filter(Boolean)
  return (
    <div style={{ display: 'flex', flexWrap: 'wrap', width: '100%' }}>
      {palavras.map((p, i) => {
        const n = norm(p)
        const hit = chaves.size > 0 && [...chaves].some((k) => n === k || (k.length > 4 && n.startsWith(k)))
        return (
          <div
            key={i}
            style={{
              display: 'flex', color: hit ? corAccent : cor,
              fontSize: size, fontWeight: hit ? Math.max(weight, 700) : weight,
              lineHeight: lh, marginRight: Math.round(size * 0.26), letterSpacing: Math.round(-0.5 * s),
            }}
          >
            {p}
          </div>
        )
      })}
    </div>
  )
}

export function SlideEditorial({
  w, h, kit, slide,
}: { w: number; h: number; kit: BrandKit; slide: SlideContent }) {
  const s = Math.min(w, h) / 1080
  const px = (n: number) => Math.round(n * s)
  const tone: 'light' | 'dark' = slide.tone === 'dark' ? 'dark' : 'light'
  const c = slideSkin(tone, kit)
  const pad = px(76)                       // margem horizontal segura (mín. 52px na régua, com folga)
  const capa = slide.role === 'capa'
  const assinatura = slide.role === 'assinatura'
  const accent = (slide.accent ?? []).slice(0, 3)
  const blocos = slide.blocks.filter((b) => b && b.trim())
  // Opacidade do bloco i no revelado por camadas (1 = visível). Ver SlideContent.reveal.
  const op = (i: number) => (slide.reveal == null || i < slide.reveal ? 1 : 0)
  const progresso = Math.max(0.08, Math.min(1, slide.index / Math.max(1, slide.total)))
  const temFoto = Boolean(slide.imageUrl)
  // MIOLO COM FOTO = foto nítida em cima + PAINEL sólido embaixo com o texto (2026-12-11).
  // Até aqui um véu creme cobria a foto inteira (72 a 98% de opacidade): a imagem paga sumia nos
  // slides 2 a N e a metade de cima ficava vazia. Agora o véu não existe: a foto aparece inteira
  // onde não há texto, e o texto mora num painel da cor do tom, com a emenda em degradê.
  const painel = temFoto && !capa && !assinatura
  // Na capa o texto corre em claro sobre a foto escurecida — contraste é regra, não estilo.
  const sobreFoto = temFoto && capa
  const fg = sobreFoto ? '#ffffff' : c.fg
  const body = sobreFoto ? 'rgba(255,255,255,0.82)' : c.body
  const meta = sobreFoto ? 'rgba(255,255,255,0.6)' : c.meta
  // Cabeçalho do miolo fica SOBRE a foto: claro, com uma sombra leve no topo para não depender dela.
  const metaTopo = painel ? 'rgba(255,255,255,0.92)' : meta
  // Story/Reels (9:16): a interface do aplicativo cobre o topo e a base. O texto respeita a zona segura.
  const alto = h / w > 1.6
  const padTopo = alto ? px(200) : px(46)
  const padBase = alto ? px(320) : px(64)
  // Âncora longa desce um degrau para o painel não engolir a foto.
  const ancora = blocos[0] ?? ''
  const tamAncora = ancora.length > 120 ? px(56) : ancora.length > 80 ? px(62) : px(68)
  const rgb = tone === 'dark' ? '20,18,16' : '241,236,227'

  const rodape = (
    <div style={{ display: 'flex', flexDirection: 'column', marginTop: px(34) }}>
      {slide.signature ? (
        <div style={{ display: 'flex', color: meta, fontSize: px(23), fontWeight: 400, marginBottom: px(16) }}>
          {slide.signature}
        </div>
      ) : null}
      <div style={{ display: 'flex', width: '100%', height: px(5), backgroundColor: c.rule, borderRadius: px(3) }}>
        <div style={{ display: 'flex', width: Math.round((w - pad * 2) * progresso), height: px(5), backgroundColor: kit.primary, borderRadius: px(3) }} />
      </div>
    </div>
  )

  const tag = slide.tag ? (
    <div style={{ display: 'flex', color: kit.primary, fontSize: px(26), fontWeight: 700, letterSpacing: px(3), textTransform: 'uppercase' }}>
      {slide.tag}
    </div>
  ) : null

  // Texto do miolo (âncora + contexto + extra). O mesmo bloco serve ao painel e ao slide sem foto.
  const miolo = (
    <div style={{ display: 'flex', flexDirection: 'column' }}>
      {/* NÍVEL 1 — âncora: o primeiro bloco é o que o olho vê primeiro. */}
      {blocos[0] ? (
        <div style={{ display: 'flex', opacity: op(0) }}>
          <Realce texto={blocos[0]} accent={accent} cor={fg} corAccent={kit.primary} size={tamAncora} weight={900} lh={1.06} s={s} />
        </div>
      ) : null}
      {/* NÍVEL 2 — contexto: explica a âncora, peso claramente menor. 40px é o piso de leitura no celular. */}
      {blocos[1] ? (
        <div style={{ display: 'flex', marginTop: px(28), opacity: op(1) }}>
          <Realce texto={blocos[1]} accent={accent} cor={body} corAccent={kit.primary} size={px(40)} weight={400} lh={1.32} s={s} />
        </div>
      ) : null}
      {blocos.length > 2 ? (
        <div style={{ display: 'flex', marginTop: px(18), opacity: op(2) }}>
          <Realce texto={blocos.slice(2).join(' ')} accent={accent} cor={body} corAccent={kit.primary} size={px(36)} weight={400} lh={1.32} s={s} />
        </div>
      ) : null}
    </div>
  )

  return (
    <div style={{ width: w, height: h, display: 'flex', position: 'relative', backgroundColor: c.bg, fontFamily: 'Inter' }}>
      {slide.imageUrl ? (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={slide.imageUrl} width={w} height={h} style={{ objectFit: 'cover', position: 'absolute', top: 0, left: 0 }} alt="" />
      ) : null}

      {/* Proteção: na capa o degradê escuro segura a manchete; no miolo só uma sombra no topo
          (para o nome da marca); na assinatura o fundo fica quase chapado, a marca é a protagonista. */}
      {slide.imageUrl ? (
        <div
          style={{
            position: 'absolute', top: 0, left: 0, width: w, height: h, display: 'flex',
            background: capa
              ? 'linear-gradient(180deg, rgba(0,0,0,0.42) 0%, rgba(0,0,0,0.08) 30%, rgba(0,0,0,0.72) 62%, rgba(0,0,0,0.92) 100%)'
              : painel
                ? 'linear-gradient(180deg, rgba(0,0,0,0.46) 0%, rgba(0,0,0,0) 20%, rgba(0,0,0,0) 100%)'
                : tone === 'dark'
                  ? 'linear-gradient(180deg, rgba(0,0,0,0.62) 0%, rgba(0,0,0,0.42) 40%, rgba(0,0,0,0.88) 100%)'
                  : 'linear-gradient(180deg, rgba(241,236,227,0.86) 0%, rgba(241,236,227,0.94) 45%, rgba(241,236,227,0.98) 100%)',
          }}
        />
      ) : null}

      {/* Accent bar — fio da cor da marca atravessando o topo. Repete em todos os slides. */}
      <div style={{ position: 'absolute', top: 0, left: 0, width: w, height: px(7), display: 'flex', backgroundColor: kit.primary }} />

      <div style={{ position: 'relative', display: 'flex', flexDirection: 'column', width: w, height: h }}>
        {/* NÍVEL 3 — metadado: nome da marca. Organiza sem competir. */}
        <div style={{ display: 'flex', flexDirection: 'column', paddingTop: padTopo, paddingLeft: pad, paddingRight: pad }}>
          <div style={{ display: 'flex', alignItems: 'center' }}>
            <div style={{ display: 'flex', color: metaTopo, fontSize: px(24), fontWeight: 700, letterSpacing: px(2), textTransform: 'uppercase' }}>
              {kit.name}
            </div>
            {kit.handle ? (
              <div style={{ display: 'flex', color: metaTopo, fontSize: px(24), fontWeight: 400, marginLeft: px(16) }}>
                {kit.handle}
              </div>
            ) : null}
            {capa && kit.logoUrl ? (
              // Capa: logo pequena e discreta — não compete com a headline.
              // eslint-disable-next-line @next/next/no-img-element
              <img src={kit.logoUrl} width={px(64)} height={px(64)} style={{ width: px(64), height: px(64), objectFit: 'contain', marginLeft: 'auto' }} alt="" />
            ) : null}
          </div>
          {!painel && tag ? <div style={{ display: 'flex', marginTop: px(34) }}>{tag}</div> : null}
        </div>

        {assinatura ? (
          // ASSINATURA = chamada para ação. A frase do plano é a protagonista; a marca assina
          // embaixo, dentro de uma pílula na cor da marca. Antes era o nome gigante e a frase
          // em cinza de 38px: o último slide não pedia nada a ninguém.
          <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center', flex: 1, paddingLeft: pad, paddingRight: pad }}>
            {kit.logoUrl ? (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={kit.logoUrl} width={px(200)} height={px(200)} style={{ width: px(200), height: px(200), objectFit: 'contain', marginBottom: px(48) }} alt="" />
            ) : null}
            {blocos[0] ? (
              <div style={{ display: 'flex', justifyContent: 'center', textAlign: 'center', color: fg, fontSize: blocos[0].length > 70 ? px(60) : px(72), fontWeight: 900, lineHeight: 1.08, letterSpacing: px(-1), opacity: op(0) }}>
                {blocos[0]}
              </div>
            ) : null}
            {blocos[1] ? (
              <div style={{ display: 'flex', justifyContent: 'center', textAlign: 'center', color: body, fontSize: px(40), fontWeight: 400, lineHeight: 1.3, marginTop: px(28), opacity: op(1) }}>
                {blocos[1]}
              </div>
            ) : null}
            <div style={{ display: 'flex', alignItems: 'center', marginTop: px(64), backgroundColor: kit.primary, borderRadius: px(60), paddingTop: px(22), paddingBottom: px(22), paddingLeft: px(48), paddingRight: px(48) }}>
              <div style={{ display: 'flex', color: '#ffffff', fontSize: px(36), fontWeight: 700, letterSpacing: px(1) }}>
                {kit.handle ? 'Siga ' + kit.handle : kit.name.toUpperCase()}
              </div>
            </div>
          </div>
        ) : painel ? (
          <div style={{ display: 'flex', flexDirection: 'column', flex: 1 }}>
            {/* A foto aparece aqui, sem nada por cima. */}
            <div style={{ display: 'flex', flex: 1, minHeight: px(alto ? 520 : 360) }} />
            {/* Emenda: a foto se dissolve no painel em vez de terminar numa linha dura. */}
            <div style={{ display: 'flex', width: w, height: px(150), background: `linear-gradient(180deg, rgba(${rgb},0) 0%, rgba(${rgb},0.86) 70%, rgba(${rgb},1) 100%)` }} />
            <div style={{ display: 'flex', flexDirection: 'column', width: w, backgroundColor: c.bg, paddingLeft: pad, paddingRight: pad, paddingBottom: padBase }}>
              {tag ? <div style={{ display: 'flex', marginBottom: px(22) }}>{tag}</div> : null}
              {miolo}
              {rodape}
            </div>
          </div>
        ) : (
          // Capa (texto sobre a foto) e slide sem foto: conteúdo ancorado embaixo.
          <div style={{ display: 'flex', flexDirection: 'column', flex: 1, justifyContent: 'flex-end', paddingLeft: pad, paddingRight: pad, paddingBottom: padBase }}>
            {capa ? (
              <div style={{ display: 'flex', flexDirection: 'column' }}>
                {/* Chapéu pequeno + manchete grande. Com um bloco só, ele É a manchete. */}
                {blocos[1] ? (
                  <div style={{ display: 'flex', opacity: op(0) }}>
                    <Realce texto={blocos[0]} accent={[]} cor={meta} corAccent={kit.primary} size={px(34)} weight={700} lh={1.2} s={s} />
                  </div>
                ) : null}
                <div style={{ display: 'flex', marginTop: blocos[1] ? px(20) : 0, opacity: op(blocos[1] ? 1 : 0) }}>
                  <Realce texto={blocos[1] ?? blocos[0] ?? ''} accent={accent} cor={fg} corAccent={kit.primary} size={px(88)} weight={900} lh={1.02} s={s} />
                </div>
              </div>
            ) : miolo}
            {rodape}
          </div>
        )}
      </div>
    </div>
  )
}

// ── Shot-card / "model sheet" de storyboard (documento por cena, estilo prancha de produção).
// Quadro grande + KEY IDEAS + tabela de specs (câmera/lente/mov/luz/áudio) + Director's Note.
// Renderiza como PNG paisagem pra baixar/aprovar/compartilhar — o equivalente nativo aos
// historia board.jpeg de referência.
export type ShotCardContent = {
  imageUrl: string          // quadro da cena (keyframe/imagem gerada) — do nosso storage
  projectTitle: string      // título do projeto/história/filme
  sequence?: string         // ex: "Introdução"
  shotNumber: number        // nº do shot/cena (1-based)
  shotTitle?: string        // título da cena
  camera?: string           // plano de câmera (ex: "Close-up")
  lighting?: string         // iluminação (ex: "Low-key")
  lens?: string             // ex: "85mm"
  movement?: string         // movimento da câmera
  duration?: string         // ex: "5s"
  format?: string           // ex: "16:9"
  audio?: string            // ex: "Vento, respiração"
  voiceover?: string        // locução
  directorNote?: string     // nota de direção (prosa)
  keyIdeas?: string[]       // conceitos-chave
  primary?: string          // cor de destaque da marca (default vermelho RedFox)
}

export function StoryboardCard({ w, h, content }: { w: number; h: number; content: ShotCardContent }) {
  const s = w / 1600
  const paper = '#f3efe6', ink = '#1c1a17', sub = '#6b6459', line = '#cfc7b8'
  const accent = content.primary || '#e24a31'
  const px = (n: number) => Math.round(n * s)
  const specs: [string, string][] = [
    ['Cena', content.shotTitle ? content.shotNumber + ' — ' + content.shotTitle : String(content.shotNumber)],
    ['Duração', content.duration || '—'],
    ['Formato', content.format || '16:9'],
    ['Câmera', content.camera || 'Livre'],
    ['Lente', content.lens || '—'],
    ['Movimento', content.movement || '—'],
    ['Iluminação', content.lighting || '—'],
    ['Áudio', content.audio || '—'],
  ]
  const shotLabel = (content.sequence ? content.sequence + ' — ' : '') + 'Shot ' + String(content.shotNumber).padStart(2, '0')
  return (
    <div style={{ width: w, height: h, display: 'flex', flexDirection: 'column', backgroundColor: paper, fontFamily: 'Inter', color: ink, padding: px(46) }}>
      {/* HEADER */}
      <div style={{ display: 'flex', alignItems: 'flex-end', justifyContent: 'space-between', borderBottom: px(3) + 'px solid ' + ink, paddingBottom: px(14) }}>
        <div style={{ display: 'flex', flexDirection: 'column' }}>
          <div style={{ display: 'flex', fontSize: px(20), fontWeight: 700, letterSpacing: px(3), color: accent, textTransform: 'uppercase' }}>Storyboard</div>
          <div style={{ display: 'flex', fontSize: px(46), fontWeight: 900, letterSpacing: px(-1), lineHeight: 1 }}>{content.projectTitle}</div>
        </div>
        <div style={{ display: 'flex', fontSize: px(32), fontWeight: 900, textTransform: 'uppercase' }}>{shotLabel}</div>
      </div>
      {/* MAIN: quadro (esq) + key ideas (dir) */}
      <div style={{ display: 'flex', flex: 1, marginTop: px(22) }}>
        <div style={{ display: 'flex', flexDirection: 'column', width: px(940) }}>
          <div style={{ display: 'flex', width: px(940), height: px(365), backgroundColor: '#000', border: px(2) + 'px solid ' + ink }}>
            {/* eslint-disable-next-line @next/next/no-img-element */}
            <img src={content.imageUrl} width={px(940)} height={px(365)} style={{ objectFit: 'cover' }} alt="" />
          </div>
        </div>
        <div style={{ display: 'flex', flexDirection: 'column', flex: 1, marginLeft: px(34) }}>
          {content.shotTitle ? <div style={{ display: 'flex', fontSize: px(30), fontWeight: 900, marginBottom: px(16) }}>{content.shotTitle}</div> : null}
          {(content.keyIdeas || []).slice(0, 8).map((k, i) => (
            <div key={i} style={{ display: 'flex', alignItems: 'flex-start', marginBottom: px(11), fontSize: px(24), lineHeight: 1.25 }}>
              <div style={{ display: 'flex', color: accent, marginRight: px(10), fontWeight: 900 }}>•</div>
              <div style={{ display: 'flex', flex: 1 }}>{k}</div>
            </div>
          ))}
        </div>
      </div>
      {/* BOTTOM: specs (esq) + Director's Note (dir) */}
      <div style={{ display: 'flex', marginTop: px(16), borderTop: px(2) + 'px solid ' + line, paddingTop: px(14) }}>
        <div style={{ display: 'flex', flexDirection: 'column', width: px(720) }}>
          {specs.map(([k, v], i) => (
            <div key={i} style={{ display: 'flex', borderBottom: px(1) + 'px solid ' + line, paddingTop: px(6), paddingBottom: px(6) }}>
              <div style={{ display: 'flex', width: px(190), fontSize: px(20), fontWeight: 700, color: sub, textTransform: 'uppercase', letterSpacing: px(1) }}>{k}</div>
              <div style={{ display: 'flex', flex: 1, fontSize: px(22) }}>{v}</div>
            </div>
          ))}
        </div>
        <div style={{ display: 'flex', flexDirection: 'column', flex: 1, marginLeft: px(34) }}>
          <div style={{ display: 'flex', fontSize: px(20), fontWeight: 900, color: accent, textTransform: 'uppercase', letterSpacing: px(2), marginBottom: px(10) }}>Director&apos;s Note</div>
          {content.directorNote ? <div style={{ display: 'flex', fontSize: px(24), lineHeight: 1.35 }}>{content.directorNote}</div> : null}
          {content.voiceover ? (
            <div style={{ display: 'flex', flexDirection: 'column', marginTop: px(16) }}>
              <div style={{ display: 'flex', fontSize: px(18), fontWeight: 700, color: sub, textTransform: 'uppercase', letterSpacing: px(2), marginBottom: px(6) }}>Locução</div>
              <div style={{ display: 'flex', fontSize: px(23), fontStyle: 'italic' }}>{'"' + content.voiceover + '"'}</div>
            </div>
          ) : null}
        </div>
      </div>
    </div>
  )
}
