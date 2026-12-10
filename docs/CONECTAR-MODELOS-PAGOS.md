# Conectar modelos pagos

O Reachyn não fixa nenhum fornecedor de IA no código das telas. Cada modelo que aparece no seletor "Modelo" é uma linha da tabela `gen_models`, e cada fornecedor é alimentado por uma chave. Este documento explica as duas peças e como adicionar um modelo novo. Aqui os nomes de provedores podem aparecer, porque é documentação técnica.

## 1. Visão geral

```
tela (seletor Modelo)  ->  console: gen_models (slug, provider, provider_model_id, custo)
                                  |
                                  v   envia no pedido: provider + model (+ spec)
                           engine (Go): roteia pelo provider
                                  |
                                  v   usa a chave do provider (tela Chaves API ou .env)
                              API do fornecedor
```

- O **console** guarda o catálogo (`gen_models`) e as chaves (`provider_keys`, cifradas).
- O **web** só conhece o `slug` e o nome público. O `provider` e o `provider_model_id` nunca são enviados ao cliente (`GenModelResource`).
- O **engine** recebe do console o `provider` e o `model` de cada pedido e chama a API certa.

## 2. A tabela `gen_models`

Criada em `console/database/migrations/2026_06_26_010000_create_gen_models_table.php`.

| Coluna | Significado |
|---|---|
| `slug` | Id estável e único, usado pelo web e pelo engine (ex.: `img-google-nb3`). |
| `display_name` | Nome que o cliente vê. Sem nome de fornecedor, se você quer white-label. |
| `kind` | `video`, `image`, `audio` ou `text`. |
| `subtype` | Refinamento opcional (`text_to_image`, `image_to_video`, `postproducao`...). |
| `provider` | Quem executa: `google`, `kie`, `magnific`, `higgsfield`, `heygen`, `elevenlabs`, `minimax`, `comfy`, `cli-bridge`, entre outros. É a chave de roteamento no engine. Interno. |
| `provider_model_id` | O id do modelo no fornecedor (ex.: `gemini-3-pro-image`). Interno. |
| `provider_endpoint` | Endpoint específico, se o fornecedor precisar. Interno e opcional. |
| `cost_credits` | Créditos cobrados do cliente por uso. `null` = não precificado. |
| `cost_basis_micro` | Custo do fornecedor em micro-dólar (1 US$ = 1.000.000). Serve para calcular margem. Interno. |
| `capabilities` | JSON com o que o modelo faz (ver abaixo). |
| `is_active` | Liga/desliga. **Nasce desligado**; só aparece para o cliente quando ativo. |
| `is_unstable`, `unstable_reason` | Marca o modelo como instável, com um motivo que o seletor mostra. |
| `min_plan` | Plano mínimo que libera o modelo (`starter`, `pro`, `studio`, `enterprise`, `unlimited`). `null` = todos. |
| `sort_order` | Ordem na lista. |

**Ordem e padrão.** A API `GET /api/gen-models` devolve os modelos ativos ordenados por `kind` e depois por `sort_order` (crescente). Isso define a ordem do seletor. O modelo usado quando o usuário não escolhe nada vem de constantes em `App\Models\GenModel` (`DEFAULT_T2I` para texto-para-imagem, `DEFAULT_VIDEO` para vídeo); troque o slug lá se quiser outro padrão. Esses slugs precisam existir e estar ativos, ou o padrão não resolve.

### `capabilities`

JSON livre que o web e o engine leem. Chaves usadas com frequência:

| Chave | Uso |
|---|---|
| `refs` | O modelo aceita imagem de referência. |
| `async` | O provedor trabalha de forma assíncrona (o engine faz polling). |
| `upstream` | Rótulo informativo do fornecedor. |
| `task_types` | Lista de tarefas (`Text to Image`, `Image to Image`...). |
| `kie`, `magnific` | Especificação de parâmetros para provedores "schema-driven" (nomes de campos, proporções, durações). Ver `GenPayload::motorSpec`. |
| `last_frame` | O modelo de vídeo aceita quadro final além do inicial. |

Veja modelos reais nas migrations do diretório `console/database/migrations` (procure por `gen_models`).

## 3. Chaves dos provedores

### Tela Chaves API (operador)

Em `/chaves-api` (menu Conta, visível só para operadores). As chaves ficam organizadas por função (pesquisa, geração, publicação). Para cada provedor:

- cole a chave e salve (`PUT /api/admin/gen-keys`): ela é cifrada no banco e enviada ao engine na hora, **sem redeploy**;
- use **Testar** (`POST /api/admin/gen-keys/test`) para validar a chave contra o fornecedor antes de depender dela;
- **Remover** (`DELETE /api/admin/gen-keys/{provedor}`) volta a usar a chave do `.env`, se houver.

Provedores aceitos pela tela, hoje (`GenerationKeys::PROVIDERS`): `google`, `minimax`, `elevenlabs`, `heygen`, `higgsfield`, `kie` e `spriterrific`. Para `google` e `minimax` também dá para sobrescrever a URL base e o modelo de texto.

A mesma tela tem **Linhas de geração** (`/api/admin/gen-lines`): por função (texto, imagem, vídeo, voz) você escolhe o provedor principal e a reserva. Opções por função: texto `google`/`cli-bridge`; imagem `google`/`cli-bridge`/`higgsfield`/`kie`; vídeo `google`/`cli-bridge`/`heygen`/`higgsfield`/`kie`; voz `cli-bridge`/`elevenlabs`.

### Variáveis de ambiente

Se você prefere o `.env` (ou quer o padrão antes de abrir a tela), as chaves lidas pelo engine são:

| Variável | Fornecedor / uso |
|---|---|
| `GOOGLE_API_KEY` (alias `GEMINI_API_KEY`) | Texto, imagem e vídeo do Google. |
| `MINIMAX_API_KEY` | Texto, imagem, voz e vídeo do MiniMax. |
| `OLLAMA_API_KEY` | LLM de reserva. |
| `ELEVENLABS_API_KEY` | Narração, transcrição, clonagem e dublagem. |
| `HEYGEN_API_KEY` | Vídeo e avatar com lip sync. |
| `HIGGSFIELD_API_KEY`, `HIGGSFIELD_API_SECRET` | Imagem e vídeo (se a chave vier em duas partes, use as duas). |
| `MAGNIFIC_API_KEY` | Imagem, edição, vídeo e fala sincronizada. |
| `KIE_API_KEY` | Agregador multi-modal de vídeo e imagem. |
| `SPRITERRIFIC_API_KEY`, `SPRITERRIFIC_API_BASE` | Sprites hospedados. |
| `RUNNINGHUB_API_KEY` | Animação por workflow hospedado. |
| `TRIPO_API_KEY`, `MESHY_API_KEY` | Malha 3D por API. |
| `TAVILY_API_KEY`, `BRAVE_API_KEY`, `JINA_API_KEY`, `SCRAPECREATORS_API_KEY` | Pesquisa, busca e rerank. |
| `COMFY_URL` e `COMFY_CKPT`, `COMFY_LORA`, `COMFY_QWEN_LORA`, `COMFY_YUE2_CKPT` | Servidor ComfyUI opcional (URL base e nomes de arquivos de modelo). Vazio = desligado. |
| `CLI_BRIDGE_URL`, `CLI_BRIDGE_TOKEN` | Sidecar opcional que expõe CLIs locais de IA como provedor (`cli-bridge`). |
| `ENGINE_ADMIN_TOKEN` | Token que o console usa para falar com o engine (não é de fornecedor). |

Todas ficam **vazias** no `.env.example`. Provedor sem chave fica desligado: os modelos dele devem permanecer com `is_active = false`, ou o cliente verá erro ao usá-los.

## 4. Como o engine roteia por provedor

O console monta o pedido com o `provider` e o `provider_model_id` do `gen_models` (por exemplo `GenPayload::videoGenLine`). O engine, em `engine/internal/content`, escolhe o caminho pelo `provider`:

- **Imagem** (`content.go`): `kie`, `higgsfield`, `magnific`, `cli-bridge`, `comfy`, `google` e o caminho padrão do MiniMax.
- **Vídeo** (`longform.go`, `clipModelOrdered`): `cli-bridge`, `comfy`, `magnific`, `kie`, `google`, `higgsfield`, `heygen` e `minimax`.
- **Voz** (`provider/speech`): `elevenlabs`, `google`, `minimax` e `cli-bridge`.
- **Música** (`provider/music`): `minimax`, `kie`, `comfy` e `cli-bridge`.
- **Texto** (`provider/llm`): Google, MiniMax e Ollama, com reserva.

Regras importantes:

- **Escolha explícita não tem fallback entre provedores.** Se o modelo escolhido falha, o engine devolve o erro (e o console estorna a cota) em vez de cair em outro fornecedor e cobrar escondido.
- **Provider que o engine não conhece** devolve 422 com mensagem clara. Isso significa que você cadastrou um `provider` novo no catálogo sem implementar o adaptador no engine.
- Chaves enviadas pela tela substituem as do `.env` em tempo de execução (`genkeys`); campo vazio mantém o `.env`.

## 5. Adicionar um modelo novo (fornecedor que o engine já suporta)

Crie uma migration. Use `updateOrInsert` por `slug`, para poder rodar de novo sem duplicar. Exemplo para uma imagem pelo Google:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $slug = 'img-google-exemplo';
        $dados = [
            'display_name' => 'Imagem Exemplo (aceita referência)',
            'kind' => 'image',
            'subtype' => 'text_to_image',
            'provider' => 'google',
            'provider_model_id' => 'ID-DO-MODELO-NO-FORNECEDOR',
            'cost_credits' => 7,            // o que o cliente paga
            'cost_basis_micro' => 34000,    // o que o fornecedor cobra, em micro-dólar
            'capabilities' => json_encode(['refs' => true, 'async' => true, 'task_types' => ['Text to Image', 'Image to Image']]),
            'is_active' => true,
            'is_unstable' => false,
            'sort_order' => 10,
            'min_plan' => null,
            'updated_at' => now(),
        ];
        if (DB::table('gen_models')->where('slug', $slug)->exists()) {
            DB::table('gen_models')->where('slug', $slug)->update($dados);
        } else {
            DB::table('gen_models')->insert($dados + ['slug' => $slug, 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('gen_models')->where('slug', 'img-google-exemplo')->delete();
    }
};
```

Depois:

1. `php artisan migrate`.
2. Em `/chaves-api`, cadastre e teste a chave do provedor (ou defina a variável no `.env`).
3. Abra a tela de criação e confira que o modelo aparece no seletor com o custo certo. A tela **Modelos** (`/modelos`) lista o catálogo ativo.
4. Gere um item de teste.

Como pensar o custo: `cost_credits` costuma ser `ceil(cost_basis_micro / 5000)` nas migrations existentes, ou seja, 1 crédito para cada US$ 0,005 de custo. Ajuste a régua para o seu negócio.

Você também pode criar e editar modelos no painel do operador (`/admin`, recurso de modelos de geração), sem migration. A migration tem a vantagem de ser versionada e reproduzível.

## 6. Provedor que o engine ainda não conhece

Adicionar um fornecedor novo exige código no engine:

1. Crie o pacote do adaptador em `engine/internal/provider/<tipo>/` (siga um existente, como `image/google.go`).
2. Acrescente o `case "<provider>"` no roteador de `engine/internal/content` do tipo certo (imagem, vídeo, música ou voz).
3. Se ele precisa de chave configurável pela tela, inclua o campo em `engine/internal/genkeys/genkeys.go` e a entrada em `GenerationKeys::PROVIDERS` no console.
4. Escreva testes (`*_test.go`) com um servidor HTTP falso, como os adaptadores existentes.
5. Cadastre o modelo no `gen_models` com o novo `provider`.

## 7. Cuidados

- Nunca versione chaves. Use a tela ou o `.env` (que está no `.gitignore`).
- Cada geração em provedor pago gasta saldo real. Teste com poucas unidades antes de liberar para clientes.
- Modelo novo nasce com `is_active = false` na criação pelo painel; em migration você define explicitamente.
- Marque `is_unstable` quando um fornecedor oscilar: o seletor passa a avisar o cliente.
