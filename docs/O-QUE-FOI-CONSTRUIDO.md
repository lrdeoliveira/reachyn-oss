# O que foi construído

Este documento explica o Reachyn como ele é hoje: as peças, o fluxo de trabalho, os estúdios de criação e as garantias que o sistema oferece. Tudo aqui foi conferido contra o código deste repositório.

## 1. Em uma frase

O Reachyn é um estúdio de conteúdo multi-tenant. Você pesquisa um tema, a IA escreve o texto por rede, você gera imagem, vídeo, música e narração, aprova e publica nas redes sociais conectadas. Os provedores de IA são plugáveis: o catálogo de modelos e as chaves ficam no banco e na tela de operador, não no código.

## 2. Arquitetura

| Peça | Pasta | Tecnologia | Papel |
|---|---|---|---|
| Engine | `engine/` | Go | Geração de conteúdo e jobs de mídia. Fala com os provedores (texto, imagem, vídeo, voz, busca, rerank, malha 3D, sprites). API HTTP interna, sem porta publicada. |
| Console | `console/` | Laravel + Filament | Identidade (Sanctum), multi-tenant com RLS, catálogo de modelos, chaves, créditos/cota, publicação, painéis Filament (`/admin` do operador e `/app` do cliente) e a API `/api` que o web consome. |
| Web (Studio) | `web/` | Next.js | A interface de criação: Pesquisar, Imagem, Vídeo, Áudio, Biblioteca, Galeria, Aprovar, Publicar etc. Fala só com o console. |
| Mídia | `media/` | Python | `ffmpeg-service` (montagem de vídeo, ingestão, miniaturas, persistência no S3), `gallery` (galeria read-only), `caption-service` (legenda animada com Remotion). |
| Storage | compose | Scality (S3-compatível) | Guarda as mídias geradas. |
| Banco | compose | PostgreSQL | Dados do console, com RLS por tenant. |
| Landing | `landing/` | HTML estático | Site institucional. |

Fluxo de uma chamada: o navegador abre o web, o web chama o console (`/api`), o console valida o usuário e o tenant, cobra a cota e chama o engine. O engine escolhe o provedor pelo modelo pedido, gera, grava a mídia no S3 e devolve a URL. Jobs longos (vídeo, música, malha) rodam em fila do Laravel.

O engine só aceita chamadas administrativas (`/v1/admin/*`) com o token `ENGINE_ADMIN_TOKEN`, e tem um teto global de gerações por minuto (`ENGINE_GEN_RATE_PER_MIN`, padrão 60).

## 3. O fluxo de conteúdo

```
Pesquisar -> Resumo -> Texto e legendas -> Mídia do post -> Aprovar -> Publicar -> Publicações
                           ^                    ^
                           |                    |
                   Criar (Imagem, Vídeo, Áudio...) alimenta a Galeria
```

1. **Pesquisar** (`/`): você escreve um tema e escolhe a fonte (web, Instagram, X, YouTube). A IA devolve um resumo com fontes. Dá para pular a pesquisa.
2. **Resumo** (`/resumo`): o resumo vira o contexto de tudo que for gerado depois, e é editável.
3. **Texto e legendas** (`/editar`): a IA escreve o texto de cada rede marcada, no tamanho e tom da rede, em PT ou EN por rede.
4. **Criar** (grupo de telas Imagem, Vídeo, Áudio): gera as mídias. Tudo que se cria vai para a Galeria e, se há um post aberto, também entra nele.
5. **Mídia do post** (`/midia`): junta ao post o que já existe (da Galeria ou por upload).
6. **Aprovar** (`/aprovar`): revisão final. A fila de aprovação também existe em `/aprovacoes`.
7. **Publicar** (`/publicar`): dispara a publicação nas redes escolhidas, ou agenda. Também há o compositor "Novo post" (`/publicar?novo=1`) para subir mídia própria.
8. **Publicações** (`/publicacoes`): histórico, com repetição só das redes que falharam.

A **Esteira** (`/esteira`) lista todos os rascunhos da marca com a etapa de cada um (ideia, pesquisado, em produção, pronto, agendado, publicando, publicado, parcial, falhou). A etapa não é marcada à mão: é calculada pelo que o rascunho tem e pelo resultado real da publicação (`App\Support\Esteira`). Um post em que todas as redes falharam aparece como "falhou", não como publicado.

## 4. Os estúdios de criação

Os estúdios ficam no grupo **Criar** do menu. Cada tela tem abas no topo (a aba escolhida fica lembrada).

- **Imagem** (`/imagem`): abas Imagem (estilo, cor, personagem, referências, qualidade, câmera e lente), GIF, Logo e Carrossel. Aceita partir de uma imagem de referência.
- **Carrossel**: dentro de Imagem. O plano dos slides é revisado antes de gerar as imagens. A rota antiga `/carrossel` abre a aba certa.
- **Vídeo** (`/video`): abas Filme (estilo e direção, roteiro, storyboard, montagem, filme final), Montar clipes (clipes prontos viram um filme com voz, legenda e trilha), Clipe rápido (texto ou imagem para um clipe), Animar foto (movimento a partir de uma imagem) e Cortes (vídeo longo para cortes curtos).
- **Motion**: é a aba "Animar foto" do Vídeo (`/motion` redireciona para lá).
- **Cortes**: aba do Vídeo (`/cortes` redireciona).
- **Biblioteca** (`/biblioteca`): Personagens (ficha com trava de identidade), Cenários e Elementos. Valem para imagem e vídeo. `/personagens`, `/cenarios` e `/elementos` redirecionam para cá.
- **Áudio** (`/audio`): abas Narração (texto para voz) e Música (trilha a partir de uma descrição). `/musica` redireciona.
- **Acabamento** (`/acabamento`): trabalha em um vídeo que já existe: redimensionar para outro formato, juntar clipes, legendar palavra por palavra e texto animado.
- **Jogos e 3D**: Sprites (`/sprite`), 3D (`/3d`) e Animação (`/animacao`).
- **Galeria** (`/galeria`): toda a mídia gerada do workspace, com edição de 1 clique (melhorar, remover fundo, reiluminar, novo fundo).

Cada botão que gera com IA tem o seletor **Modelo**, com o custo em créditos. O catálogo de modelos é do banco (ver `docs/CONECTAR-MODELOS-PAGOS.md`).

## 5. Central de tarefas e cancelamento

Gerações demoradas (vídeo, GIF, música, ficha de personagem, animação, filme) entram na **Central de tarefas** (o sino `JobsBell` no cabeçalho do Studio). O acompanhamento continua mesmo se você navegar ou atualizar a página. A tarefa pode estar em andamento, pronta, falha ou cancelada.

Cancelar:

- No sino há o botão de cancelar uma tarefa ou todas as que estão em andamento, com confirmação.
- O web chama `POST /api/generation/cancel` com os ids dos rascunhos. O console grava o instante do cancelamento (`App\Support\CancelaGeracao`). Todo job enviado antes desse instante é descartado: o que está na fila nem começa, e o que já está gerando joga o resultado fora (middleware `ParaSeCancelada`, trait `CancelavelPeloUsuario`).
- A cota usada pela tarefa cancelada volta.
- Para o operador, o cancelamento também manda o engine interromper o servidor ComfyUI configurado em `COMFY_URL` (`POST /v1/comfy/interrupt`), se houver um.
- Uma geração nova enviada depois do cancelamento roda normalmente.
- Todos os modais fecham com Esc (`useFecharComEsc`, em `web/components/ui/Modal.tsx`).

## 6. Multi-tenant e isolamento (RLS)

- Cada organização (`organizations`) tem tenants (marcas). Quase todas as tabelas de dados têm `tenant_id`.
- O PostgreSQL usa **Row Level Security**: as migrations ligam `ENABLE ROW LEVEL SECURITY` nas tabelas de tenant, e a aplicação roda com um papel de banco sem privilégio de contornar as políticas. O middleware `SetCurrentTenant` grava o tenant da requisição na sessão do banco (`app.current_tenant`), então uma consulta esquecida de filtrar ainda não vê dados de outro tenant.
- Jobs de fila carregam o `tenant_id` do próprio rascunho e o religam antes de tocar no banco.
- Testes de isolamento ficam em `console/tests` (por exemplo `TenantIsolationTest`).

## 7. Cota e créditos

- Cada organização tem um plano com limites mensais por tipo de geração (`Organization::PLAN_LIMITS`: imagem, vídeo, short, história, áudio, texto) e um saldo de créditos. Cada ação tem um custo em créditos (`UsageService::CREDIT_COST`) e cada modelo pode ter o seu (`gen_models.cost_credits`).
- A tela **Plano e uso** (`/plano`) mostra o consumo do mês contra os limites locais. Nesta edição aberta não há cobrança: `payments_enabled` é sempre `false` e os middlewares de assinatura deixam passar. Os limites funcionam como cota local.
- Operador e organizações isentas não são debitados.
- O consumo é checado em tempo de execução, antes de a geração começar, e estornado quando a geração falha ou é cancelada.

## 8. Publicação

A publicação usa um conector social externo (Zernio). Veja `docs/PUBLICACAO-ZERNIO.md`.

## 9. Segurança embutida

- `/api` exige token (Sanctum). O engine não publica porta; só o console o chama, na rede interna do compose.
- Chaves de provedores ficam cifradas no banco (`provider_keys`) ou no `.env`. O compose falha ao subir se faltarem `POSTGRES_PASSWORD`, `S3_KEY`, `S3_SECRET`, `FFMPEG_SERVICE_TOKEN` e `CAPTION_SERVICE_TOKEN`.
- O token de integração (permissão `mcp`) só vale nas ferramentas MCP: `/api/*` recusa token pessoal sem a permissão `studio` (middleware `SoTokenDoApp`).
- Limites de taxa nas rotas sensíveis (autenticação, cancelamento, publicação, conexão).
- Não há senha ou usuário padrão. O primeiro operador só é criado se você definir `SEED_OPERATOR_EMAIL` e `SEED_OPERATOR_PASSWORD`.

## 10. Testes

| Parte | Comando | O que cobre |
|---|---|---|
| Console | `cd console && php artisan test` | Feature e unit (PHPUnit): isolamento de tenant, cota, publicação, cancelamento, catálogo de modelos, conexões. |
| Engine | `cd engine && go test ./...` | Roteamento por provedor, parsing de respostas, jobs de mídia, chaves. |
| Console (jornada) | `php artisan test --filter=JornadaGerarVideoTest` | Pede um vídeo sem escolher modelo e confere que o clipe chega ao rascunho e à galeria. |
| Web | `cd web && npx tsc --noEmit && npx vitest run` | Tipos e testes de componentes, hooks, bibliotecas e o padrão de interface. |
| ffmpeg-service | `media/ffmpeg-service/test_server.py` | Servidor de montagem. |

A CI do GitHub (`.github/`) roda estas verificações.

## 11. O que esta edição não inclui

Cobrança e planos pagos, as máquinas pessoais do operador (cada uma com seu túnel e controlador), scripts de deploy e operação de produção. Continua disponível o ComfyUI genérico por URL (`COMFY_URL`), e um caminho pronto para usar uma GPU do Google Colab como esse servidor, com o botão ☁️ Colab de ligar e desligar na barra lateral (só operador): ver [COMFYUI-NO-COLAB.md](COMFYUI-NO-COLAB.md).
