<?php

namespace App\Services;

use App\Models\ProviderKey;
use App\Models\ZernioKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * "ATIVAR MINHAS REDES GRÁTIS" (2026-12-08): o cliente autoriza a conta Zernio DELE e as redes dele
 * ocupam as 2 vagas grátis da conta dele, não as do operador.
 *
 * É o caminho oficial do Zernio para plataforma que age na conta de outra pessoa (docs.zernio.com/oauth):
 * OAuth 2.1 com PKCE S256. A documentação pede para nunca pedir a chave de API ao usuário.
 *
 *  - Cliente OAuth do Reachyn: registrado UMA vez (`php artisan zernio:oauth-registrar`), guardado
 *    cifrado em provider_keys('zernio_oauth') ou nas variáveis ZERNIO_OAUTH_CLIENT_ID/SECRET.
 *  - Access token: 1 h. Refresh token: 30 dias e GIRA a cada uso (o antigo vale só 60 s depois);
 *    por isso a renovação é serializada por conta (lock) e roda todo dia no agendador.
 *  - Escopos: só o que o Reachyn chama (perfis/redes, posts, comentário do 1º post).
 */
class ZernioOAuth
{
    public const ISSUER = 'https://zernio.com';

    private const AUTHORIZE = 'https://zernio.com/oauth/authorize';

    private const TOKEN = 'https://zernio.com/api/oauth/token';

    private const REVOKE = 'https://zernio.com/api/oauth/revoke';

    private const REGISTER = 'https://zernio.com/api/oauth/register';

    private const VERIFY = 'https://api.zernio.com/v1/auth/verify';

    public const SCOPES = 'accounts:write posts:write messaging:write';

    /** @return array{client_id:string,client_secret:string}|null */
    public function credenciais(): ?array
    {
        $id = (string) config('services.zernio.oauth_client_id');
        $secret = (string) config('services.zernio.oauth_client_secret');
        if ($id === '' || $secret === '') {
            $salvo = json_decode((string) ProviderKey::where('provider', 'zernio_oauth')->first()?->api_key, true);
            $id = (string) ($salvo['client_id'] ?? '');
            $secret = (string) ($salvo['client_secret'] ?? '');
        }

        return $id !== '' && $secret !== '' ? ['client_id' => $id, 'client_secret' => $secret] : null;
    }

    public function disponivel(): bool
    {
        return $this->credenciais() !== null;
    }

    public function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').'/zernio/retorno';
    }

    /**
     * Registra o cliente OAuth do Reachyn no Zernio (uma vez) e guarda id+segredo cifrados.
     * O segredo só aparece nesta resposta do Zernio: não é impresso nem logado.
     */
    public function registrar(): string
    {
        $r = Http::acceptJson()->timeout(20)->post(self::REGISTER, [
            'client_name' => 'Reachyn',
            'redirect_uris' => [$this->redirectUri()],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'client_secret_post',
            'scope' => self::SCOPES,
        ])->throw()->json();
        if (empty($r['client_id']) || empty($r['client_secret'])) {
            throw new RuntimeException('Registro sem client_id/client_secret.');
        }
        ProviderKey::updateOrCreate(['provider' => 'zernio_oauth'], ['api_key' => json_encode([
            'client_id' => $r['client_id'],
            'client_secret' => $r['client_secret'],
            'registration_access_token' => $r['registration_access_token'] ?? null,
            'registration_client_uri' => $r['registration_client_uri'] ?? null,
        ])]);

        return (string) $r['client_id'];
    }

    /** PKCE: verificador aleatório e o desafio S256 dele. @return array{0:string,1:string} */
    public static function pkce(): array
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return [$verifier, $challenge];
    }

    public function authorizeUrl(string $state, string $challenge): string
    {
        $c = $this->credenciais() ?? throw new RuntimeException('Cliente OAuth não configurado.');

        return self::AUTHORIZE.'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $c['client_id'],
            'redirect_uri' => $this->redirectUri(),
            'scope' => self::SCOPES,
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token:string,refresh_token:string,expires_in:int} */
    private function token(array $campos): array
    {
        $c = $this->credenciais() ?? throw new RuntimeException('Cliente OAuth não configurado.');
        $r = Http::asForm()->acceptJson()->timeout(20)->post(self::TOKEN, $campos + $c);
        if (! $r->successful() || ! $r->json('access_token') || ! $r->json('refresh_token')) {
            throw new RuntimeException('Troca de token recusada (HTTP '.$r->status().' '.($r->json('error') ?? '').').');
        }

        return ['access_token' => $r->json('access_token'), 'refresh_token' => $r->json('refresh_token'), 'expires_in' => (int) ($r->json('expires_in') ?: 3600)];
    }

    /** Troca o código do retorno pelos tokens. */
    public function trocarCodigo(string $code, string $verifier): array
    {
        return $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'code_verifier' => $verifier,
        ]);
    }

    /** Workspace que o cliente escolheu na tela de consentimento. */
    public function workspace(string $accessToken): ?string
    {
        $r = Http::withToken($accessToken)->acceptJson()->timeout(15)->get(self::VERIFY);

        return $r->successful() ? ($r->json('workspaceId') ?: null) : null;
    }

    /**
     * Access token válido da conta, renovando se faltar menos de 5 min. Serializado por conta: o
     * refresh token gira, e duas renovações ao mesmo tempo derrubariam a autorização.
     */
    public function accessToken(ZernioKey $k, bool $forcar = false): string
    {
        if (! $forcar && $k->token_expires_at && $k->token_expires_at->isAfter(now()->addMinutes(5))) {
            return (string) $k->api_key;
        }

        return Cache::lock('zernio-oauth-'.$k->id, 30)->block(20, function () use ($k, $forcar) {
            $k->refresh(); // outro processo pode ter renovado enquanto esperávamos
            if (! $forcar && $k->token_expires_at && $k->token_expires_at->isAfter(now()->addMinutes(5))) {
                return (string) $k->api_key;
            }
            $t = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => (string) $k->refresh_token]);
            $k->update([
                'api_key' => $t['access_token'],
                'refresh_token' => $t['refresh_token'],
                'token_expires_at' => now()->addSeconds($t['expires_in']),
            ]);

            return $t['access_token'];
        });
    }

    /** Revoga a autorização (todos os tokens dela). Falha não impede desligar do lado do Reachyn. */
    public function revogar(ZernioKey $k): void
    {
        $c = $this->credenciais();
        if (! $c || ! $k->refresh_token) {
            return;
        }
        try {
            Http::asForm()->timeout(15)->post(self::REVOKE, ['token' => (string) $k->refresh_token] + $c);
        } catch (\Throwable) {
            // sem rede: o cliente ainda pode revogar em Settings > Connected apps
        }
    }
}
