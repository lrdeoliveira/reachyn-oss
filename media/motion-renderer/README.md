# motion-renderer

Serviço interno que transforma uma diretiva curta (`motion_dsl` de uma cena do longform) num MP4
de 1,5 a 20 s, H.264 BT.709, por Chromium headless + ffmpeg. A rede fica bloqueada durante o
render; o MP4 é guardado pelo ffmpeg-service (`/persist-bytes`).

`POST /render/motion-card` (header `X-Service-Token`) com o `MotionCardSpec` do motor
(`engine/internal/content/motion_dsl.go`) → `{ url, avisos? }`. Erro de modelo ou de layout → 422.

## Diretivas

| Diretiva | Modelo | Limites |
|---|---|---|
| `linha: A, B, C` | `card_fluxo` | 2 a 6 etapas |
| `orbita: A, B, C @ NÚCLEO` | `card_orbital` | 2 a 6 satélites |
| `escada: A, B, C` | `card_escada` | 2 a 5 degraus |
| `compara: Antes \| Depois` | `card_comparacao` | 2 lados |
| `metricas: +120% Alcance, 3x Vendas` | `card_metricas` | 1 a 4 |
| `capa: Título \| Subtítulo` | `card_capa` | |
| `quadro: Título \| A, B` | `card_whiteboard` | 1 a 5 pontos |
| `minimal: Título \| Subtítulo` | `card_minimal` | |
| `boneco: Título \| Subtítulo` | `card_boneco_3d` (CSS) | |
| `vidro: Título \| Subtítulo` | `card_vidro_3d` (Three.js) | |
| `globo: São Paulo > Lisboa, Lisboa > Londres` | `card_globo_3d` (Three.js) | 1 a 4 rotas, ou 2 a 5 cidades em sequência |
| `grafico3d: Jan 12, Fev 30, Mar 45` | `card_grafico_3d` (Three.js) | 2 a 6 barras, cada uma com número |

As cores vêm da paleta do canal (`theme`: bg, primary, accent, text). Todo texto passa por
`escapeHtml` (CSS) ou entra como JSON e `textContent` (3D); nada de HTML vindo de fora.

## Modelos 3D (2026-12-13)

`cenas3d.mjs`. O Three.js 0.187.0 vem da própria imagem (`package.json`, versão fixa). A página
abre em `https://card.local/`, endereço que nunca sai para a rede: o interceptador responde a
página e os dois arquivos do Three.js, e bloqueia todo o resto. O WebGL roda na CPU (SwiftShader,
`--enable-unsafe-swiftshader`), já que a VPS não tem GPU.

O tempo é controlado: a página expõe `window.__MIRA_FRAME__(ms)` e o renderer chama quadro a
quadro, junto com o `currentTime` das animações CSS. Sem relógio, o mesmo pedido dá o mesmo vídeo.

- **vidro**: cartão de vidro que entra girando, borda na cor de destaque, luz passando pela frente.
- **globo**: gira até o meio das rotas ficar de frente; cada arco se desenha com um cometa na
  ponta; o rótulo da cidade entra quando a rota chega. Só cidades de `cidades.json` (130, com
  apelidos e sem acento: "SP", "New York", "Tokyo"); fora dela, 422 com o nome da cidade.
- **grafico3d**: o valor de cada barra é o ÚLTIMO número do item e o resto vira rótulo ("2021 182").
  Aceita milhar e decimal nos dois padrões ("1.234,56", "1,234.56", "1.200", "3,5") e os sufixos
  k/mil, mi e bi, que multiplicam a altura (o rótulo mostra o que foi escrito). Número malformado é
  recusado no motor e no renderer (`numeroDaBarra`, com as mesmas regras nos dois). Na diretiva, a
  vírgula entre dois dígitos é decimal e não separa barras. Em cima da barra vai o número como
  foi escrito, se tiver até 12 caracteres; mais longo, vira a forma compacta do próprio valor
  ("12.345.678,90" → "12,35 mi"), nunca um corte no meio. Rótulo acima de 24 caracteres ganha
  reticências. As barras crescem em sequência; a maior (em módulo) fica na cor de destaque; valor em
  cima e rótulo embaixo. Valor negativo desce de um eixo zero marcado, em vermelho, com o valor
  embaixo da ponta; a escala cobre do menor ao maior valor (antes virava 0 com o rótulo dizendo -200).
  Todas as barras em zero são recusadas no motor e no renderer.

## Card no roteiro da aba Vídeo (2026-12-13)

O roteiro genérico (fora do Vox) pode marcar uma cena como card: o beat ganha `motion_dsl` com
`grafico3d`, `globo` ou `vidro`. O convite fica no prompt do segmentador (`cardNoRoteiro` em
`engine/internal/content/longform.go`) e `cardsDoRoteiro` limpa a saída:

- só esses três modelos, e só diretiva que o parser aceita (cidade desconhecida cai);
- no máximo 1 card por peça de 3 a 7 cenas e 1 a cada 4 cenas acima disso; nenhum abaixo de 3;
- no Vox nunca (a colagem tem formato próprio). O console também descarta o campo no Vox;
- o número do card entra na checagem de fatos sem lastro, junto da fala.

No console (`CenaController`), a cena de card não tem quadro nem aprovação. "Gerar card",
`animar` e "Gerar tudo" enfileiram o render no `/v1/motioncard` do motor, que devolve o MP4 já
guardado. Esse render não usa cota nem crédito: é CPU nossa, e o freio é a trava `pendente` da
cena mais o limite da rota. As cores vêm da paleta do canal (`CanalDoPerfil::temaDoCard`). Para o
piloto, o card conta como quadro pronto e aprovado, e ele não aparece no portão dos quadros.
Trocar a diretiva derruba o clipe; apagar o campo devolve a cena ao caminho filmado.

`cidades.json` é a lista do globo. O motor leva uma cópia em
`engine/internal/content/cidades_globo.json`, e `TestCidadesDoGlobo_IgualAoRenderer` confere que
as duas são iguais.

## Conferência do texto

Antes de gravar, o renderer vai ao último quadro e confere todo texto visível:

- letra menor que 2,6% do lado menor (28 px em 1080);
- texto fora da área segura (4% de cada borda);
- dois textos um sobre o outro (mais de 10% da área do menor).

Nos modelos 3D isso reprova o render (422 `layout: ...`), antes de gastar tempo com os quadros.
Nos modelos antigos vira `avisos` na resposta, sem reprovar. No globo, um rótulo de cidade que
encostaria no título ou em outro rótulo fica escondido (o ponto continua).

## Medições (VPS, 2 CPUs, 4,5 s a 30 fps)

| Modelo | 9:16 | 16:9 |
|---|---|---|
| vidro | 14 a 19 s | 16 a 18 s |
| globo | 19 a 22 s | 17 s |
| grafico3d | 13 s | 14 s |
| métricas (CSS, para comparar) | 37 s | 38 s |

## Testes

`npm test` (`templates.test.mjs`, `cenas3d.test.mjs`). Render de verdade: com
`MOTION_NAO_ESCUTAR=1` o `server.mjs` só exporta `renderToMp4`; `ctx.soArquivo` grava o MP4 num
caminho em vez de guardar no storage, e `ctx.quadroFinal` salva o PNG do último quadro.
