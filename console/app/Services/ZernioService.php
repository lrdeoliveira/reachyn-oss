<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\ProviderKey;
use App\Models\ZernioKey;
use App\Support\Networks;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Cliente da API Zernio (publish social white-label).
 * Porta de lib/zernio.ts.
 *
 * VÁRIAS CONTAS (2026-12-01): o operador pode ter várias contas Zernio (tabela zernio_keys), cada
 * uma com suas redes grátis. Cada profile do Zernio vive em UMA conta, então toda chamada usa a
 * chave da conta certa — resolvida aqui dentro, para os chamadores continuarem iguais:
 *   - por PROFILE (connectUrl, listAccounts($pid), deleteProfile): profiles.zernio_key_id;
 *   - por CONTA DE REDE (createPost, commentOnPost, disconnectAccount): a conta que a listou;
 *   - por POST (postUrl): a conta que publicou, ou tenta cada uma.
 * "Conta 0" = a chave original (provider_keys → ZERNIO_API_KEY), usada por profile sem zernio_key_id.
 */
class ZernioService
{
    private const BASE = 'https://api.zernio.com/v1';

    /** Conta da chave original (sem linha em zernio_keys). */
    public const LEGACY = 0;

    /** Redes que o cliente pode conectar (chave Zernio → rótulo + ícone).
     *  Alias mantido por retrocompatibilidade — a lista vive em App\Support\Networks. */
    public const NETWORKS = Networks::ALL;

    /** @var array<string,int> id da conta de rede → conta Zernio que a listou */
    private array $contaDaRede = [];

    /** @var array<string,string> id da conta do Pinterest → pasta (board) padrão dela */
    private array $pastaDoPinterest = [];

    /** @var array<string,int> id do post → conta Zernio que publicou */
    private array $contaDoPost = [];

    /** Chave original: provider_keys (página Chaves API, cifrada) → .env. '' = não configurada. */
    private function legacyKey(): string
    {
        $pk = ProviderKey::where('provider', 'zernio')->first();

        return (string) (($pk?->api_key ?: null) ?: config('services.zernio.key'));
    }

    private function key(int $conta = self::LEGACY): string
    {
        if ($conta === self::LEGACY) {
            $k = $this->legacyKey();
        } else {
            $zk = ZernioKey::find($conta);
            // Conta própria do cliente (OAuth): o token vale 1 h e é renovado aqui quando preciso.
            $k = $zk?->isOAuth() ? app(ZernioOAuth::class)->accessToken($zk) : (string) $zk?->api_key;
        }
        if ($k === '') {
            throw new RuntimeException($conta === self::LEGACY
                ? 'ZERNIO_API_KEY não configurada.'
                : "Conta Zernio #{$conta} sem chave.");
        }

        return $k;
    }

    private function client(int $timeout = 15, int $conta = self::LEGACY)
    {
        return Http::withToken($this->key($conta))->acceptJson()->timeout($timeout)->baseUrl(self::BASE);
    }

    /**
     * Todas as contas Zernio que servem perfis: a original (se tiver chave) + as cadastradas,
     * INCLUSIVE as do operador inativas (inativa só não recebe perfil novo) e as contas próprias de
     * clientes que estão ligadas.
     *
     * @return list<int>
     */
    public function contas(): array
    {
        // Conta própria de cliente que foi desligada não responde mais (token revogado): fica de fora.
        $ids = ZernioKey::where(fn ($q) => $q->whereNull('organization_id')->orWhere('is_active', true))
            ->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();

        return $this->legacyKey() !== '' ? [self::LEGACY, ...$ids] : $ids;
    }

    /** Conta Zernio onde vive um profile (pelo id do profile no Zernio). */
    public function contaDoProfile(?string $profileId): int
    {
        if (! $profileId) {
            return self::LEGACY;
        }

        return (int) (Profile::withoutGlobalScopes()->where('zernio_profile_id', $profileId)->value('zernio_key_id') ?? self::LEGACY);
    }

    /** Conta Zernio de uma conta de rede. Se ninguém a listou nesta instância, procura em todas. */
    private function contaDaRede(string $accountId): int
    {
        if (! isset($this->contaDaRede[$accountId])) {
            $contas = $this->contas();
            if (count($contas) <= 1) {
                return $contas[0] ?? self::LEGACY; // uma conta só: é ela, sem ir à rede perguntar
            }
            foreach ($contas as $conta) {
                try {
                    $this->contasDeRede($conta);
                } catch (\Throwable) {
                    continue; // conta pausada/fora do ar não impede achar a rede nas outras
                }
                if (isset($this->contaDaRede[$accountId])) {
                    break;
                }
            }
        }

        return $this->contaDaRede[$accountId] ?? self::LEGACY;
    }

    /**
     * Todas as redes conectadas numa conta Zernio (GET /accounts com a chave dela).
     * Lança exceção se a conta não responder (ex.: 402 = conta pausada por falta de pagamento).
     */
    public function contasDeRede(int $conta): array
    {
        $all = $this->client(15, $conta)->get('/accounts')->throw()->json('accounts') ?? [];
        // Só redes PUBLICÁVEIS. O provedor devolve também contas auxiliares (ex.: `pinterestads`,
        // a conta de anúncios que nasce junto com o Pinterest): elas não recebem post, não ocupam
        // vaga grátis e, se passassem, apareciam em Conexões como uma rede a mais.
        $validas = Networks::keys();
        $all = array_values(array_filter($all, fn ($a) => in_array($a['platform'] ?? '', $validas, true)));
        foreach ($all as $a) {
            if (isset($a['_id'])) {
                $this->contaDaRede[(string) $a['_id']] = $conta;
                if (($a['platform'] ?? '') === 'pinterest' && ! empty($a['metadata']['defaultBoardId'])) {
                    $this->pastaDoPinterest[(string) $a['_id']] = (string) $a['metadata']['defaultBoardId'];
                }
            }
        }

        return $all;
    }

    /**
     * Pasta (board) padrão de uma conta do Pinterest — a que o cliente escolheu ao conectar.
     *
     * O provedor pede `boardId` em TODO pin; sem ele o pin cai "na primeira pasta que o Pinterest
     * devolver", que não é necessariamente a padrão (caso real 2026-12-08: a primeira era uma
     * pasta pessoal antiga, não a da marca). null = conta sem pasta padrão ou provedor fora do ar;
     * aí o post segue sem `boardId` e vale a regra do provedor.
     */
    public function pastaDoPinterest(string $accountId): ?string
    {
        if (! isset($this->pastaDoPinterest[$accountId])) {
            try {
                $this->contasDeRede($this->contaDaRede($accountId));
            } catch (\Throwable) {
                return null;
            }
        }

        return $this->pastaDoPinterest[$accountId] ?? null;
    }

    /** Conta Zernio que tem um profile (para registrar um profile criado direto no painel). */
    public function contaQueTemProfile(string $profileId): int
    {
        foreach ($this->contas() as $conta) {
            try {
                $ids = array_column($this->client(15, $conta)->get('/profiles')->throw()->json('profiles') ?? [], '_id');
            } catch (\Throwable) {
                continue;
            }
            if (in_array($profileId, $ids, true)) {
                return $conta;
            }
        }

        return self::LEGACY;
    }

    /** true se o erro é a conta Zernio pausada por falta de pagamento (HTTP 402). */
    public static function pausada(\Throwable $e): bool
    {
        return $e instanceof RequestException && $e->response->status() === 402;
    }

    /** Cria um profile no signup do cliente. Retorna o _id. */
    public function createProfile(string $name, string $description = 'Reachyn', int $conta = self::LEGACY): string
    {
        $r = $this->client(15, $conta)->post('/profiles', compact('name', 'description'))->throw()->json();

        return $r['profile']['_id'];
    }

    public function deleteProfile(string $id): void
    {
        $this->client(15, $this->contaDoProfile($id))->delete("/profiles/{$id}")->throw();
    }

    /** URL de OAuth white-label: cliente autoriza a rede dele e volta pro Reachyn. */
    public function connectUrl(string $platform, string $profileId, string $redirectUrl): string
    {
        $r = $this->client(15, $this->contaDoProfile($profileId))->get("/connect/{$platform}", compact('profileId', 'redirectUrl'))->throw()->json();

        return $r['authUrl'];
    }

    /**
     * Redes conectadas. Com $profileId: só as daquele profile, lidas na conta Zernio dele.
     * Sem $profileId: as de TODAS as contas Zernio somadas; conta pausada (402) é pulada, porque
     * rede de conta pausada não publica. Qualquer outra falha sobe (quem cobra depende disso).
     */
    public function listAccounts(?string $profileId = null): array
    {
        if ($profileId) {
            $all = $this->contasDeRede($this->contaDoProfile($profileId));

            return array_values(array_filter($all, fn ($a) => ($a['profileId']['_id'] ?? null) === $profileId));
        }

        $todas = [];
        foreach ($this->contas() as $conta) {
            try {
                $todas = array_merge($todas, $this->contasDeRede($conta));
            } catch (\Throwable $e) {
                if (! self::pausada($e)) {
                    throw $e;
                }
                Log::warning('Zernio: conta pausada por falta de pagamento, ignorada na soma', ['conta' => $conta]);
            }
        }

        return $todas;
    }

    public function disconnectAccount(string $accountId): void
    {
        $this->client(15, $this->contaDaRede($accountId))->delete("/accounts/{$accountId}")->throw();
    }

    /**
     * Publica um post numa conta (mídia opcional via URL). publishNow=true publica na hora.
     *
     * @param  array<int,array{type:string,url:string}>  $mediaItems
     * @return array{ok:bool,id?:string,url?:string,detail?:string}
     */
    public function createPost(string $platform, string $accountId, string $content, ?string $title = null, array $mediaItems = [], bool $publishNow = true, array $platformData = []): array
    {
        // Dados específicos da rede (ex.: Reddit exige subreddit) — vão ANINHADOS no item de
        // platform (platformSpecificData), conforme o contrato do Zernio.
        $plat = ['platform' => $platform, 'accountId' => $accountId];
        if ($platform === 'pinterest' && empty($platformData['boardId']) && ($pasta = $this->pastaDoPinterest($accountId))) {
            $platformData['boardId'] = $pasta; // ver pastaDoPinterest
        }
        if ($platformData !== []) {
            $plat['platformSpecificData'] = $platformData;
        }
        $body = [
            'content' => $content,
            'platforms' => [$plat],
            'publishNow' => $publishNow,
        ];
        if ($title) {
            $body['title'] = $title;          // YouTube exige título
        }
        if ($mediaItems) {
            $body['mediaItems'] = $mediaItems;
        }
        try {
            // Publicar (upload de mídia + API da rede) é lento — costuma passar de 15s.
            // Timeout curto fazia o post ser publicado mas a plataforma reportar erro (falso negativo).
            $conta = $this->contaDaRede($accountId);
            $d = $this->client(120, $conta)->post('/posts', $body)->throw()->json();
            $post = $d['post'] ?? $d;
            $id = $post['_id'] ?? $d['_id'] ?? null;
            if ($id) {
                $this->contaDoPost[(string) $id] = $conta;
            }
            $url = self::permalink($post);
            // 🔗 A publicação é ASSÍNCRONA na rede. O create devolve 200 assim que o post entra na
            // fila do Zernio; o link só existe depois que a rede aceitou o upload — no vídeo do
            // YouTube isso levou 9s (caso real 2026-08-04, post 6a720e04). Sem o link a peça
            // publicada aparece sem lugar nenhum pra clicar, e "publiquei e sumiu" é exatamente
            // como o cliente descreve isso. Então espera o link nascer, com teto.
            if ($url === null && $id) {
                $url = $this->aguardaPermalink((string) $id);
            }

            return ['ok' => true, 'id' => $id, 'url' => $url];
        } catch (\Throwable $e) {
            Log::warning('Zernio createPost falhou', ['platform' => $platform, 'account' => $accountId, 'error' => $e->getMessage()]);

            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }

    /**
     * Link público do post dentro da rede, a partir do objeto `post` do Zernio.
     *
     * ⚠️ O campo é `platformPostUrl`, DENTRO de cada item de `platforms[]` — não `permalink`,
     * `postUrl` nem `url`, que era o que este código procurava e nunca achava (o link vinha null
     * em TODA publicação desde sempre, sem erro nenhum no log). Confirmado na resposta real da
     * API e em docs.zernio.com/posts/create-post. Os nomes antigos ficam como último recurso.
     */
    private static function permalink(array $post): ?string
    {
        foreach ($post['platforms'] ?? [] as $p) {
            $u = $p['platformPostUrl'] ?? $p['postUrl'] ?? $p['url'] ?? null;
            if (is_string($u) && $u !== '') {
                return self::absolutiza($u, (string) ($p['platform'] ?? ''));
            }
        }
        $u = $post['permalink'] ?? $post['postUrl'] ?? $post['url'] ?? null;

        return is_string($u) && $u !== '' ? $u : null;
    }

    /** Host público de cada rede que devolve permalink RELATIVO. */
    private const HOST_DA_REDE = ['reddit' => 'https://www.reddit.com'];

    /**
     * Garante link absoluto.
     *
     * O Reddit devolve o permalink como CAMINHO (`/r/x/comments/…`), não como URL. Gravado assim,
     * o `<a href>` do arquivo aponta pro nosso próprio domínio e o cliente clica num 404 — que é
     * a mesma experiência de não ter link nenhum, só que pior porque parece funcionar.
     * Rede relativa desconhecida: devolve null em vez de um link que leva pro lugar errado.
     */
    private static function absolutiza(string $url, string $platform): ?string
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }
        $host = self::HOST_DA_REDE[$platform] ?? null;

        return $host && str_starts_with($url, '/') ? $host.$url : null;
    }

    /**
     * Link público de um post JÁ PUBLICADO, por ID. null = o Zernio não tem link pra ele (post
     * sumido, ainda subindo, ou rede que não devolve permalink).
     */
    public function postUrl(string $postId): ?string
    {
        // Conta que publicou (se foi nesta instância); senão tenta cada conta até uma conhecer o post.
        $contas = isset($this->contaDoPost[$postId]) ? [$this->contaDoPost[$postId]] : $this->contas();
        foreach ($contas as $conta) {
            try {
                return self::permalink($this->client(30, $conta)->get("/posts/{$postId}")->throw()->json('post') ?? []);
            } catch (\Throwable $e) {
                // 404 é o caminho NORMAL aqui: o post é de outra conta e a próxima responde.
                // Avisar a cada tentativa enchia o log com 3 falsos alarmes por link buscado.
                if ($e instanceof RequestException && $e->response->status() === 404) {
                    continue;
                }
                Log::warning('Zernio postUrl falhou', ['post' => $postId, 'conta' => $conta, 'error' => $e->getMessage()]);
            }
        }

        return null;
    }

    /**
     * Relê o post até o link aparecer. Devolve null se estourar a espera.
     *
     * Teto curto DE PROPÓSITO: isto roda dentro do job de publicação, então esperar não trava
     * ninguém — mas o post JÁ ESTÁ publicado quando chegamos aqui, e ficar pendurado num upload
     * lento pra buscar um link é pior que entregar a publicação sem ele. Sem link, a peça continua
     * publicada e o arquivo só fica sem o atalho.
     */
    private function aguardaPermalink(string $postId): ?string
    {
        $tentativas = (int) config('services.zernio.permalink_tentativas', 5);
        $espera = (int) config('services.zernio.permalink_espera', 4);
        for ($i = 0; $i < $tentativas; $i++) {
            if ($espera > 0) {
                sleep($espera);
            }
            try {
                $p = $this->client(30, $this->contaDoPost[$postId] ?? self::LEGACY)->get("/posts/{$postId}")->throw()->json('post') ?? [];
            } catch (\Throwable $e) {
                continue; // blip na leitura não pode derrubar uma publicação que já deu certo
            }
            if ($u = self::permalink($p)) {
                return $u;
            }
            // A rede recusou depois do aceite: não vai nascer link nenhum, parar de esperar.
            if (in_array($p['status'] ?? '', ['failed', 'error'], true)) {
                return null;
            }
        }
        Log::info('Zernio: post publicado sem link no prazo', ['post' => $postId]);

        return null;
    }

    /**
     * Comenta num post JÁ PUBLICADO (POST /v1/inbox/comments/{postId}), como a própria conta.
     *
     * 👽 É o que destrava o Reddit: lá um post é de UM tipo só — post de imagem mostra a foto no
     * feed e NÃO tem corpo (o `content` vira só o título, verificado com 4 testes reais em
     * 2026-08-04). O texto completo entra logo abaixo, como PRIMEIRO COMENTÁRIO do autor — que é
     * o costume da própria rede. Sem `commentId`, o reply é de primeiro nível no post.
     *
     * ⚠️ NÃO confundir com o `firstComment` do create-post: aquele campo existe só para Facebook e
     * Instagram. Para o Reddit é este endpoint, num segundo passo depois de publicar.
     *
     * Best-effort DE PROPÓSITO: o post já está no ar quando isto roda. Falhar aqui não pode
     * derrubar a publicação (nem disparar estorno) — vira aviso no log e no resultado da rede.
     *
     * @return array{ok:bool,commentId?:string,detail?:string}
     */
    public function commentOnPost(string $postId, string $accountId, string $message): array
    {
        try {
            $d = $this->client(60, $this->contaDoPost[$postId] ?? $this->contaDaRede($accountId))->post("/inbox/comments/{$postId}", [
                'accountId' => $accountId,
                'message' => $message,
            ])->throw()->json();

            return ['ok' => (bool) ($d['success'] ?? true), 'commentId' => $d['data']['commentId'] ?? null];
        } catch (\Throwable $e) {
            Log::warning('Zernio commentOnPost falhou', [
                'post' => $postId, 'account' => $accountId, 'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }
}
