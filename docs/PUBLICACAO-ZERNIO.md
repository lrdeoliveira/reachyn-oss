# Publicação nas redes (Zernio)

O Reachyn publica nas redes sociais por meio do **Zernio**, um conector social de terceiros. Este documento explica como a integração funciona e o que configurar. Nenhum id, chave ou nome de conta real aparece aqui: use os seus.

Código principal (todos em `console/`):

| Arquivo | Papel |
|---|---|
| `app/Services/ZernioService.php` | Cliente da API do Zernio: perfis, conexão de redes, posts, comentário, status. |
| `app/Services/ZernioPool.php` | Distribui os perfis entre várias contas Zernio para aproveitar as redes grátis de cada uma. |
| `app/Services/ZernioOAuth.php` | Autorização OAuth 2.1 (PKCE) para o cliente ligar a conta Zernio dele. |
| `app/Models/ZernioKey.php` | Uma conta Zernio (chave ou tokens OAuth, cifrados em repouso). |
| `app/Http/Controllers/Api/ConnectionController.php` | API de conexões que a tela Conexões usa. |
| `app/Http/Controllers/Api/ZernioKeyController.php` | CRUD das contas Zernio (operador). |
| `app/Services/PublishService.php` e `app/Jobs/PublishDraftJob.php` | Publicação assíncrona de um rascunho. |
| `routes/web.php` | Rotas `/connect/{rede}`, `/zernio/conectar` e `/zernio/retorno`. |

## 1. Conceitos

- **Perfil (profile)**: um agrupador de redes no Zernio. No Reachyn, cada marca (tenant) tem pelo menos um perfil padrão. Uma marca pode ter mais de um perfil (tabela `profiles`, coluna `zernio_profile_id`).
- **Conta de rede (account)**: uma rede social conectada a um perfil (uma página do Instagram, um canal do YouTube etc.). A conta de rede tem um id no Zernio.
- **Conta Zernio**: o login do Zernio que detém os perfis. Há dois tipos:
  - **Conta do operador**: você, dono da instalação, cadastra uma ou mais contas Zernio. A chave original vem de `ZERNIO_API_KEY` (ou da tela Chaves API); as demais ficam na tabela `zernio_keys` com `organization_id` nulo.
  - **Conta própria do cliente**: o cliente autoriza a conta Zernio dele por OAuth. Fica em `zernio_keys` com `organization_id` preenchido, e nenhuma conta própria entra no pool dos outros clientes.
- **Redes grátis**: o Zernio dá algumas redes sem custo por conta. O Reachyn guarda esse número em `free_slots` (padrão 2, ajustável por `ZERNIO_LEGACY_FREE_SLOTS` para a chave original). O pool usa as vagas grátis primeiro.

Redes que o Reachyn publica (lista única em `app/Support/Networks.php`): Instagram, Facebook, LinkedIn, TikTok, YouTube, X/Twitter, Threads, Pinterest, Reddit, Bluesky e Google Business.

## 2. O pool de chaves (várias contas)

`ZernioPool` decide em qual conta Zernio nasce cada perfil:

1. Perfil novo vai para a conta ativa com mais vagas grátis livres (vaga livre = `free_slots` menos redes já conectadas). Empate: a mais antiga.
2. Sem vaga grátis em lugar nenhum: a conta marcada como principal (`is_primary`), senão a chave original, senão a primeira conta ativa.
3. Ao conectar uma rede, o perfil muda de conta se a conta dele está pausada por falta de pagamento, ou se ele ainda não tem rede nenhuma e a conta dele lotou e existe outra com vaga. Perfil que já tem rede numa conta lotada fica onde está.

Toda chamada à API usa a chave da conta certa, resolvida dentro do `ZernioService`: por perfil, por conta de rede ou por post. Conta pausada (resposta 402) sai do cálculo sem derrubar as outras.

O operador gerencia as contas na tela **Chaves API** (`/chaves-api`, seção de contas do conector social), que usa as rotas `GET/POST /api/admin/zernio-keys` e `PATCH/DELETE /api/admin/zernio-keys/{id}`. A chave original também pode ser definida em `/api/admin/publish-keys`.

## 3. Conectar uma rede (fluxo OAuth da rede)

1. Na tela **Conexões** (`/conexoes`) o cliente escolhe um perfil e clica na rede.
2. O navegador vai para `GET /connect/{plataforma}?profile=<id>` no console.
3. O console valida que o perfil é do tenant, garante que existe um perfil no Zernio (criando-o na conta indicada pelo pool, se preciso) e redireciona para a URL de autorização que o Zernio devolve (`ZernioService::connectUrl`).
4. O usuário autoriza na própria rede. O Zernio devolve o navegador para `/conexoes/ok?rede=<plataforma>` no Studio.
5. A tela lista as redes conectadas (`GET /api/connections`), a partir de `ZernioService::listAccounts`.

Outras operações da API de conexões: criar um perfil adicional (`POST /api/connections/profile`, com limite de taxa), desconectar uma rede (`DELETE /api/connections`) e desligar a conta própria (`DELETE /api/connections/conta-propria`).

## 4. Conta própria do cliente ("Ativar minhas redes grátis")

O cliente pode autorizar a conta Zernio dele para usar as vagas grátis dela, em vez das do operador:

1. `GET /zernio/conectar` cria um par PKCE e um `state`, guarda na sessão e redireciona para a página de autorização do Zernio. Exige login, organização e que o cliente OAuth esteja configurado (senão responde 503).
2. `GET /zernio/retorno` confere `state`, organização e emissor (`iss`), troca o código por tokens e grava em `zernio_keys` (`api_key` guarda o access token, `refresh_token`, `token_expires_at`, `workspace_id`, `free_slots = 2`). Uma conta própria por organização: religar reaproveita a linha. Volta para `/conexoes?gratis=ok|erro|cancelado`.
3. O access token dura 1 hora e é renovado quando preciso (`ZernioOAuth::accessToken`). O refresh token gira a cada uso, por isso a renovação é serializada por conta (lock). Um agendador diário (`zernio:oauth-renovar`, 03:15) renova os tokens a vencer.
4. Desligar revoga o token no Zernio.

O cliente OAuth do Reachyn é registrado **uma vez** no Zernio, de duas formas:

- `php artisan zernio:oauth-registrar` (registra e guarda o segredo cifrado em `provider_keys`; use `--forcar` para registrar outro), ou
- definindo `ZERNIO_OAUTH_CLIENT_ID` e `ZERNIO_OAUTH_CLIENT_SECRET` no `.env`.

A URL de retorno que o registro usa vem de `ZernioOAuth::redirectUri()` e usa o endereço do console (`APP_URL`). Escopos pedidos: `accounts:write posts:write messaging:write`.

## 5. Publicar e acompanhar o status

1. Em **Publicar** o usuário escolhe as redes e publica agora ou agenda (`POST /api/studio/schedule`; cancelar com `/api/studio/unschedule`).
2. O console enfileira `PublishDraftJob` (timeout 1300 s, 1 tentativa). Publicar em N redes é sequencial e lento, por isso não roda dentro da requisição.
3. `PublishService::publishDraft` publica rede a rede com `ZernioService::createPost` (texto, mídia, título quando a rede exige, dados específicos como o subreddit do Reddit e a pasta padrão do Pinterest). A publicação é assíncrona na rede; o Reachyn espera o link público do post com tentativas limitadas (`ZERNIO_PERMALINK_TENTATIVAS`, padrão 5, e `ZERNIO_PERMALINK_ESPERA` em segundos, padrão 4). Sem link, o post continua publicado, só fica sem o atalho.
4. O job grava o resultado em `drafts.publish` e o status do rascunho vem do desfecho real (`Esteira::desfecho`): `publicado` (todas as redes ok), `parcial` (algumas) ou `falhou` (nenhuma). O job também grava um registro permanente em `publications` (texto, mídia e resultado por rede).
5. O Studio consulta `GET /api/studio/publish-status` até o estado `done`.
6. Em **Publicações** (`/publicacoes`) dá para repetir só as redes que falharam (`/retry`), republicar em todas (`/republish`) ou publicar em redes novas (`/repost`). Apagar um registro remove só o registro local; o post continua no ar na rede.

## 6. Variáveis de ambiente

| Variável | Para quê |
|---|---|
| `ZERNIO_API_KEY` | Chave da conta Zernio original (opcional se você cadastrar contas na tela Chaves API). |
| `ZERNIO_LEGACY_FREE_SLOTS` | Redes grátis da conta original. Padrão 2. |
| `ZERNIO_OAUTH_CLIENT_ID`, `ZERNIO_OAUTH_CLIENT_SECRET` | Cliente OAuth para "Ativar minhas redes grátis". Vazio = lê o que `zernio:oauth-registrar` gravou. |
| `ZERNIO_PERMALINK_TENTATIVAS`, `ZERNIO_PERMALINK_ESPERA` | Espera pelo link do post publicado. |
| `APP_URL`, `STUDIO_URL` | Endereços usados nos redirecionamentos de retorno. |

## 7. Segurança

- Chaves e tokens ficam cifrados (`encrypted` no model) e escondidos da API (`$hidden`).
- Nunca coloque a chave real em arquivo versionado: use o `.env` ou a tela Chaves API.
- As rotas de OAuth e de contas têm limite de taxa. O retorno do OAuth confere `state` e emissor (RFC 9207) antes de aceitar o código.
- Se uma chave vazar, gere outra no Zernio e atualize aqui. Apagar o commit não desfaz o vazamento.
