# Manual de uso

Guia para quem clonou o repositório e quer instalar, configurar e usar o Reachyn. Cada tela descrita aqui existe no código do Studio (`web/app/(dash)`). Para entender a arquitetura, leia antes `docs/O-QUE-FOI-CONSTRUIDO.md`.

Sumário

1. Requisitos
2. Instalação
3. Primeira configuração
4. Usando o Studio, tela por tela
5. Central de tarefas e como cancelar
6. Plano e uso
7. Solução de problemas

## 1. Requisitos

- Docker e Docker Compose v2.
- Um domínio (ou `localhost` em desenvolvimento) e, em produção, um proxy reverso com TLS. O `docker-compose.yml` traz rótulos do Traefik com o domínio de exemplo `example.com`; troque pelos seus.
- Chaves dos provedores de IA que você quer usar (todas opcionais, cada uma liga um conjunto de modelos). Veja `docs/CONECTAR-MODELOS-PAGOS.md`.
- Opcional, para publicar nas redes: uma conta no conector social descrito em `docs/PUBLICACAO-ZERNIO.md`.
- Para desenvolver sem Docker: PHP 8.3+ e Composer (console), Go (engine), Node.js e npm (web).

## 2. Instalação

### 2.1 Variáveis de ambiente

```bash
cp .env.example .env
```

Edite o `.env`. O compose **não sobe** se faltar alguma destas (ele avisa qual): `POSTGRES_PASSWORD`, `S3_KEY`, `S3_SECRET`, `FFMPEG_SERVICE_TOKEN`, `CAPTION_SERVICE_TOKEN`. Defina também:

- `APP_KEY` (o Laravel gera: `php artisan key:generate --show`), `APP_URL`, `STUDIO_URL` conforme seus endereços.
- `ENGINE_ADMIN_TOKEN` e `COMPOSE_TOKEN`: gere com `openssl rand -hex 32`.
- `DB_PASSWORD` / `DB_APP_PASSWORD`: a senha do papel de banco que a aplicação usa em tempo de execução (`reachyn_app`, sem poder de contornar a segurança por linha).
- `SEED_OPERATOR_EMAIL` e `SEED_OPERATOR_PASSWORD`: o primeiro operador (veja 2.3).

Nunca versione o `.env`.

### 2.2 Subir os serviços

Desenvolvimento local, com recarga automática (portas só em `127.0.0.1`):

```bash
docker compose -f docker-compose.dev.yml up -d --build
```

Nesse modo o serviço `migrate` roda as migrações sozinho antes de o console iniciar. O Studio abre em `http://localhost:3210` e o console em `http://localhost:8210`.

Produção:

```bash
docker compose build
docker compose up -d
```

Em produção o código vai dentro das imagens (não há bind mount). Para aplicar uma mudança de código, rebuilde o serviço e suba de novo.

Serviços do compose de produção: `postgres`, `console`, `worker` e `worker-anim` (filas do Laravel), `scheduler`, `engine`, `web`, `scality` (armazenamento S3), `gallery`, `ffmpeg-service`, `caption-service`, `bgutil-pot` e `landing`. O engine não publica porta.

### 2.3 Migrações e primeiro usuário

As migrações precisam de um papel de banco com permissão de DDL (o papel de execução não tem). Em produção rode uma vez, e a cada atualização:

```bash
docker compose run --rm \
  -e DB_USERNAME="$POSTGRES_USER" -e DB_PASSWORD="$POSTGRES_PASSWORD" \
  console php artisan migrate --force
```

Depois o seeder cria a organização e a marca iniciais, os prompts e o catálogo de modelos:

```bash
docker compose run --rm console php artisan db:seed --force
```

O primeiro **operador** só é criado se `SEED_OPERATOR_EMAIL` e `SEED_OPERATOR_PASSWORD` estiverem definidos. Não existe usuário ou senha padrão. Use uma senha forte e, depois do primeiro acesso, apague as duas variáveis do `.env`.

Para entrar: abra `/app/login` do console (o Studio redireciona para lá quando você não está logado). O painel do operador fica em `/admin`. O cadastro livre de novos usuários só funciona com `REGISTRATION_ENABLED=true`.

## 3. Primeira configuração

Faça nesta ordem, logado como operador.

### 3.1 Chaves de geração

Menu **Conta, Chaves API** (`/chaves-api`, só aparece para operador).

1. Em **Geração**, cole a chave de cada provedor que vai usar e salve. Ela é cifrada e vale na hora, sem reiniciar nada.
2. Use **Testar** para confirmar que a chave funciona.
3. Em **Pesquisa**, configure as chaves de busca, se for usar a etapa Pesquisar com fontes externas.
4. Em **Linhas de geração**, escolha por função (texto, imagem, vídeo, voz) o provedor principal e a reserva.

Alternativa: definir as variáveis `*_API_KEY` no `.env`. A lista completa está em `docs/CONECTAR-MODELOS-PAGOS.md`.

### 3.2 Modelos

Menu **Conta, Modelos** (`/modelos`) lista os modelos ativos para o cliente. O catálogo é editado no painel `/admin` (recurso de modelos de geração) ou por migration. Ative só os modelos cujo provedor você configurou; modelo ativo sem chave dá erro na geração. Detalhes e exemplo de migration em `docs/CONECTAR-MODELOS-PAGOS.md`.

### 3.3 Conectar as redes

Menu **Redes, Conexões** (`/conexoes`). Antes de conectar, deixe a conta da rede social logada no mesmo navegador.

1. Crie um **perfil** (um conjunto de contas, como "Marca" ou "Cliente X") em **+ Adicionar perfil**.
2. Clique na rede que quer conectar. O navegador abre o login da própria plataforma e volta para a tela.
3. A tela mostra quantas redes estão conectadas.
4. Se o botão **Ativar** de redes grátis aparecer, ele liga a sua conta própria no conector social.

O operador cadastra as contas do conector em **Chaves API**. Veja `docs/PUBLICACAO-ZERNIO.md`.

## 4. Usando o Studio, tela por tela

O menu lateral tem os grupos Conteúdo, Criar, Jogos e 3D, Galeria, Redes e Conta. Todo trabalho gira em torno de um **rascunho** (um tema). Com um rascunho aberto, tudo que você cria entra nele; sem rascunho, a peça vai só para a Galeria.

### Esteira (`/esteira`)

Lista todos os rascunhos da marca com a etapa de cada um (ideia, pesquisado, em produção, pronto, agendado, publicando, publicado, parcial, falhou) e um botão de próximo passo. É por aqui que você reabre uma peça antiga. A etapa é calculada, não marcada à mão.

### Pesquisar (`/`)

1. Escreva o tema.
2. Escolha onde pesquisar (web, Instagram, X, YouTube).
3. Clique em Pesquisar. Você recebe um resumo com as fontes. Há também Pesquisa profunda e **Criar sem pesquisa**, que abre o editor direto.

### Resumo (`/resumo`)

O resumo é o contexto que a IA usa para escrever o texto e os prompts de mídia. Edite-o antes de gerar: um resumo mais afiado dá posts melhores.

### Texto e legendas (`/editar`)

Marque as redes e a IA escreve o texto de cada uma, com o tamanho e o tom da rede. Dá para escolher PT ou EN por rede e editar à mão. Redes sem conta conectada aparecem bloqueadas. Salve o rascunho antes de sair.

### Mídia do post (`/midia`)

Aqui nada é gerado: você junta ao post o que já existe, escolhendo da Galeria ou subindo um arquivo. Mostra também para quais redes cada mídia vai.

### Imagem (`/imagem`)

Abas: **Imagem**, **GIF**, **Logo** e **Carrossel**.

- Em Imagem: formato (1:1, 9:16, 16:9, 4:5), estilo, cor, personagem da Biblioteca, referências, modelo e qualidade, câmera e lente. Escreva o prompt ou deixe vazio para usar o tema do rascunho. Você também pode partir de uma imagem sua.
- GIF: loop curto animado.
- Logo: logotipo a partir do texto.
- **Carrossel**: a IA propõe o plano dos slides, você revisa e depois gera as imagens.

Se você não escolher modelo, a imagem usa o padrão do catálogo (Nano Banana 3); o vídeo usa o motor padrão do catálogo. A escolha automática de modelo (quando a tela não manda um) ignora os modelos de máquina local, que só rodam quando você os escolhe.

Cada imagem tem ações de 1 clique: melhorar, remover fundo, reiluminar, novo fundo e "vestir com a marca" (título, logo e CTA conforme o Brand Kit).

### Vídeo (`/video`)

Cinco abas:

- **Filme**: o fluxo completo. Estilo e direção, depois Roteiro, Storyboard (um cartão por cena: gere o quadro, aprove, anime), Montar vídeo e Filme final. Escrever o roteiro custa só uma chamada de texto; revise antes de gastar com mídia. "Gerar tudo" enfileira as etapas pendentes e confere o saldo antes de começar.
- **Montar clipes**: você já tem clipes prontos (feitos fora)? Suba os MP4, ordene, escreva a fala de cada um e monte um filme com narração, legenda e trilha. A montagem não estica o vídeo: se uma fala for maior que o clipe, o botão fica travado e a mensagem diz qual cena encurtar.
- **Clipe rápido**: texto ou imagem vira um clipe, com opção de narração, legenda e música.
- **Animar foto**: dá movimento a uma imagem.
- **Cortes**: de um vídeo longo para cortes curtos.

### Biblioteca (`/biblioteca`)

Três seções: **Personagens** (com ficha e trava de identidade, para o personagem ser o mesmo em todas as cenas), **Cenários** e **Elementos** (objetos recorrentes). O que você cadastra entra nas cenas de imagem e de vídeo como referência.

### Áudio (`/audio`)

- **Narração**: texto para voz, com escolha de voz e modelo. O áudio vai para a Galeria.
- **Música**: descreva o estilo e o clima e receba uma trilha.

### Acabamento (`/acabamento`)

Trabalha em vídeos que já existem: **Redimensionar** (o mesmo vídeo em outro formato), **Juntar clipes**, **Legendar** (palavra por palavra) e **Texto animado**.

### Jogos e 3D

**Sprites** (`/sprite`), **3D** (`/3d`) e **Animação** (`/animacao`). Dependem de provedores específicos (sprites hospedados, malha 3D por API ou servidor ComfyUI). Sem a chave ou o servidor configurado, a geração correspondente não funciona. Em **Sprites** o fluxo é em etapas numeradas, e a âncora do 3D usa a mesma grade de campos (ângulo, altura da câmera, enquadramento, formato).

### Galeria (`/galeria`)

Toda a mídia gerada do workspace. É daqui que a Mídia do post e o Publicar escolhem arquivos, e onde ficam as edições de 1 clique.

### Aprovar (`/aprovar`)

Revisão final do rascunho: texto por rede e mídia anexada. Aprove para liberar a publicação. Há também uma fila de aprovações em `/aprovacoes`.

### Publicar (`/publicar`)

Escolha as redes e os perfis, publique agora ou agende (e cancele o agendamento depois). A publicação é assíncrona: a tela acompanha o andamento. O botão **+ Novo** abre o compositor "Novo post" (`/publicar?novo=1`), para subir mídia própria e publicar direto.

### Publicações (`/publicacoes`)

O histórico do que já foi ao ar, com busca e filtros por rede e status. Para cada item você pode repetir só as redes que falharam, republicar em todas ou publicar em redes novas. Apagar um registro remove só o registro no Reachyn; o post continua no ar.

### Conexões (`/conexoes`)

Veja 3.3.

### Marca e prompts, Paleta de Cores, Minha conta, Modelos e Manual

- **Marca e prompts** (`/prompts`): kit de marca, voz da marca e a biblioteca de prompts e personas.
- **Paleta de Cores** (`/paleta-de-cores`): paletas de cores curadas, com a aplicação de cada uma, para copiar o código HEX.
- **Minha conta** (`/conta`): senha, segurança e privacidade (exportar meus dados e solicitar exclusão da conta).
- **Modelos** (`/modelos`): catálogo dos modelos ativos.
- **Manual** (`/ajuda`): o manual interno do Studio.

## 5. Central de tarefas e como cancelar

Gerações demoradas (vídeo, GIF, música, ficha de personagem, animação, filme) entram na **Central de tarefas**, o sino no cabeçalho do Studio. Você pode navegar ou atualizar a página: o acompanhamento continua. Cada tarefa mostra o estado: gerando, pronto, falhou ou cancelada.

Para cancelar:

1. Abra o sino.
2. Clique em **Cancelar a tarefa em andamento** (ou **Cancelar as N tarefas**, quando há várias) ou no botão da tarefa que quer parar.
3. Confirme. O que está na fila não começa; o que já está gerando é descartado, e a cota usada volta.

As janelas do Studio (modais, galeria, refinar, editar com texto) fecham com a tecla **Esc**.

Gerar de novo depois do cancelamento funciona normalmente. Algumas gerações de provedor externo não podem ser interrompidas no fornecedor: nesses casos o resultado é descartado no Reachyn.

## 6. Plano e uso

**Conta, Plano e uso** (`/plano`) mostra o consumo do mês contra os limites do plano da sua organização e o saldo de créditos. Nesta edição não há cobrança: os limites funcionam como cota local, e o operador pode ajustar o plano de cada organização pelo painel `/admin`. Cada modelo mostra o custo em créditos no seletor, antes de você gerar.

## 7. Solução de problemas

| Sintoma | O que verificar |
|---|---|
| `docker compose up` recusa subir e cita uma variável | Defina `POSTGRES_PASSWORD`, `S3_KEY`, `S3_SECRET`, `FFMPEG_SERVICE_TOKEN` e `CAPTION_SERVICE_TOKEN` no `.env`. |
| Erro de banco "permission denied" ao migrar | A migração precisa do papel com DDL (veja 2.3), não do `reachyn_app`. |
| Não consigo entrar | Confirme `SEED_OPERATOR_EMAIL`/`SEED_OPERATOR_PASSWORD` antes do `db:seed`, e acesse `/app/login`. Se o e-mail pede verificação, o seeder já marca o operador como verificado. |
| Um modelo não aparece no seletor | O modelo precisa estar ativo (`is_active`), o plano da organização precisa alcançar o `min_plan`, e a lista é só dos modelos ativos. Confira em `/modelos`. |
| A geração falha com erro de provedor | A chave está vazia ou errada. Teste em `/chaves-api`. Escolha explícita de modelo não troca de provedor sozinha. |
| Erro 422 dizendo que o provedor não é suportado | O `provider` do modelo no catálogo não tem adaptador no engine. Veja a seção 6 de `docs/CONECTAR-MODELOS-PAGOS.md`. |
| Geração recusada por limite | Há um teto global de gerações por minuto no engine (`ENGINE_GEN_RATE_PER_MIN`, padrão 60) e a cota mensal do plano em `/plano`. |
| Vídeo ou música fica parado em "gerando" | Confirme que os serviços `worker` e `worker-anim` estão rodando (`docker compose ps`) e veja os logs. Cancele pela Central de tarefas e tente de novo. |
| Imagens e vídeos não aparecem na tela | A URL pública do armazenamento (`MEDIA_S3_PUBLIC_BASE`, e `NEXT_PUBLIC_MEDIA_BASE` no web em dev) precisa ser alcançável pelo navegador e coerente com o proxy. |
| Rede aparece bloqueada (cadeado) | Falta conectar a conta em Conexões. |
| "Ativação de redes grátis indisponível" | O cliente OAuth do conector não foi configurado. Rode `php artisan zernio:oauth-registrar` ou defina as variáveis `ZERNIO_OAUTH_*`. |
| Publicação falha em uma rede | Veja o motivo em Publicações e use repetir só as que falharam. Conta do conector pausada por falta de pagamento (402) também aparece como erro. |
| Publicado, mas sem link do post | A rede ainda estava processando. O link é buscado com tentativas limitadas (`ZERNIO_PERMALINK_*`); o post continua publicado. |
| Os testes falham no console | Rode `cd console && composer install && php artisan test`. Os testes usam SQLite em memória, sem depender dos serviços do compose. |

Antes de pedir ajuda, reúna a saída de `docker compose ps` e `docker compose logs --tail=100 <serviço>`. Remova chaves e endereços reais antes de compartilhar qualquer log.
