<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Profile;
use App\Models\ProviderKey;
use App\Models\Tenant;
use App\Models\User;
use App\Models\ZernioKey;
use App\Scopes\TenantScope;
use App\Services\PublishingBilling;
use App\Services\ZernioPool;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 🆓 "ATIVAR MINHAS REDES GRÁTIS" — o cliente autoriza a conta Zernio dele (OAuth 2.1 + PKCE) e as
 * redes dele ocupam as 2 vagas grátis DELE. Os riscos: a conta de um cliente servir outro cliente,
 * o token girar errado (e a conexão morrer) e cobrar do cliente uma rede que não custa nada.
 */
class ZernioContaPropriaTest extends TestCase
{
    use RefreshDatabase;

    private array $redes = [];

    private int $seq = 0;

    /** refresh tokens que o Zernio falso ainda aceita */
    private array $refreshValidos = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.zernio.key' => 'k-original',
            'services.zernio.oauth_client_id' => 'late_cid_teste',
            'services.zernio.oauth_client_secret' => 'segredo',
            'services.studio.url' => 'https://studio.test',
            'app.url' => 'https://console.test',
        ]);
        Http::fake(fn (Request $req) => $this->zernio($req));
    }

    private function zernio(Request $req)
    {
        $url = $req->url();
        if (str_starts_with($url, 'https://zernio.com/api/oauth/token')) {
            parse_str($req->body(), $f);
            if (($f['client_secret'] ?? '') !== 'segredo') {
                return Http::response(['error' => 'invalid_client'], 401);
            }
            if ($f['grant_type'] === 'authorization_code') {
                if ($f['code'] !== 'codigo-bom' || empty($f['code_verifier'])) {
                    return Http::response(['error' => 'invalid_grant'], 400);
                }
            } elseif (! in_array($f['refresh_token'] ?? '', $this->refreshValidos, true)) {
                return Http::response(['error' => 'invalid_grant'], 400);
            }
            $n = ++$this->seq;
            $this->refreshValidos = ["rt-{$n}"]; // gira: o anterior deixa de valer

            return Http::response(['access_token' => "at-{$n}", 'refresh_token' => "rt-{$n}", 'expires_in' => 3600, 'token_type' => 'bearer']);
        }
        if (str_starts_with($url, 'https://zernio.com/api/oauth/revoke')) {
            $this->refreshValidos = [];

            return Http::response('', 200);
        }
        $chave = substr($req->header('Authorization')[0] ?? '', 7);
        $path = parse_url($url, PHP_URL_PATH);
        if ($path === '/v1/auth/verify') {
            return Http::response(['valid' => true, 'authType' => 'oauth', 'workspaceId' => 'ws-cliente']);
        }
        if ($req->method() === 'GET' && $path === '/v1/accounts') {
            return Http::response(['accounts' => $this->redes[$chave] ?? []]);
        }
        if ($req->method() === 'POST' && $path === '/v1/profiles') {
            return Http::response(['profile' => ['_id' => 'prof-'.(++$this->seq).'-'.$chave]]);
        }
        if ($req->method() === 'DELETE' && str_starts_with($path, '/v1/profiles/')) {
            return Http::response(['ok' => true]);
        }
        if ($req->method() === 'GET' && str_starts_with($path, '/v1/connect/')) {
            return Http::response(['authUrl' => 'https://oauth.exemplo/'.$chave]);
        }

        return Http::response(['error' => 'rota não simulada: '.$req->method().' '.$path], 500);
    }

    private function cliente(): array
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $u = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);

        return [$marca, $u];
    }

    private function contaPropria(Tenant $marca, array $extra = []): ZernioKey
    {
        $this->refreshValidos = ['rt-0'];

        return ZernioKey::create(['organization_id' => $marca->organization_id, 'label' => 'Conta própria', 'api_key' => 'at-0',
            'refresh_token' => 'rt-0', 'token_expires_at' => now()->addHour(), 'free_slots' => 2, ...$extra]);
    }

    public function test_ativar_autoriza_com_pkce_e_grava_a_conta_da_organizacao(): void
    {
        [$marca, $u] = $this->cliente();

        $ida = $this->actingAs($u)->get('/zernio/conectar')->assertRedirect();
        $url = $ida->headers->get('Location');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringStartsWith('https://zernio.com/oauth/authorize?', $url);
        $this->assertSame(['code', 'late_cid_teste', 'https://console.test/zernio/retorno', 'S256'],
            [$q['response_type'], $q['client_id'], $q['redirect_uri'], $q['code_challenge_method']]);
        $this->assertSame(43, strlen($q['code_challenge']));

        $this->actingAs($u)->get('/zernio/retorno?code=codigo-bom&state='.$q['state'].'&iss=https%3A%2F%2Fzernio.com')
            ->assertRedirect('https://studio.test/conexoes?gratis=ok');

        $k = ZernioKey::where('organization_id', $marca->organization_id)->sole();
        $this->assertTrue($k->is_active);
        $this->assertSame('ws-cliente', $k->workspace_id);
        $this->assertSame(2, $k->free_slots);
        $this->assertTrue($k->isOAuth());
    }

    public function test_retorno_com_state_errado_ou_de_outro_emissor_nao_grava_nada(): void
    {
        [, $u] = $this->cliente();
        $this->actingAs($u)->get('/zernio/conectar');
        $this->actingAs($u)->get('/zernio/retorno?code=codigo-bom&state=forjado')->assertRedirect('https://studio.test/conexoes?gratis=erro');

        $q = [];
        parse_str((string) parse_url($this->actingAs($u)->get('/zernio/conectar')->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->actingAs($u)->get('/zernio/retorno?code=codigo-bom&state='.$q['state'].'&iss=https%3A%2F%2Fmal.example')
            ->assertRedirect('https://studio.test/conexoes?gratis=erro');

        $this->assertSame(0, ZernioKey::count());
    }

    public function test_sem_cliente_oauth_a_ativacao_fica_indisponivel(): void
    {
        config(['services.zernio.oauth_client_id' => null, 'services.zernio.oauth_client_secret' => null]);
        [, $u] = $this->cliente();
        $this->actingAs($u)->get('/zernio/conectar')->assertStatus(503);
        $this->assertFalse($this->actingAs($u)->getJson('/api/connections')->json('conta_propria.disponivel'));

        ProviderKey::create(['provider' => 'zernio_oauth', 'api_key' => json_encode(['client_id' => 'c', 'client_secret' => 's'])]);
        $this->assertTrue($this->actingAs($u)->getJson('/api/connections')->json('conta_propria.disponivel'));
    }

    public function test_perfil_da_organizacao_nasce_na_conta_propria_e_outra_organizacao_nao_usa_ela(): void
    {
        [$marca] = $this->cliente();
        $propria = $this->contaPropria($marca);
        $pool = app(ZernioPool::class);

        $meu = $pool->criarProfile('Minha marca', null, $marca->organization_id);
        $this->assertSame($propria->id, $meu['zernio_key_id']);

        $outra = Organization::factory()->create();
        $deles = $pool->criarProfile('Outra marca', null, $outra->id);
        $this->assertNull($deles['zernio_key_id'], 'outra org vai para o pool do operador (aqui, a original)');
    }

    public function test_conectar_rede_leva_perfil_vazio_para_a_conta_propria_e_perfil_com_rede_fica(): void
    {
        [$marca, $u] = $this->cliente();
        Profile::create(['tenant_id' => $marca->id, 'name' => 'Vazio', 'zernio_profile_id' => 'prof-vazio', 'is_default' => true]);
        $cheio = Profile::create(['tenant_id' => $marca->id, 'name' => 'Cheio', 'zernio_profile_id' => 'prof-cheio']);
        $this->redes['k-original'][] = ['_id' => 'r1', 'platform' => 'instagram', 'profileId' => ['_id' => 'prof-cheio']];
        $propria = $this->contaPropria($marca);

        $this->actingAs($u)->get('/connect/youtube')->assertRedirect('https://oauth.exemplo/at-0');
        $this->assertSame($propria->id, Profile::withoutGlobalScopes()->where('name', 'Vazio')->value('zernio_key_id'));

        $this->actingAs($u)->get('/connect/youtube?profile='.$cheio->id)->assertRedirect('https://oauth.exemplo/k-original');
        $this->assertNull($cheio->fresh()->zernio_key_id, 'o Zernio não move rede entre contas');
    }

    public function test_token_vencido_renova_antes_da_chamada_e_o_refresh_gira(): void
    {
        [$marca] = $this->cliente();
        $propria = $this->contaPropria($marca, ['token_expires_at' => now()->subMinute()]);
        Profile::create(['tenant_id' => $marca->id, 'name' => 'M', 'zernio_profile_id' => 'prof-m', 'zernio_key_id' => $propria->id]);

        app(ZernioService::class)->listAccounts('prof-m');
        app(ZernioService::class)->listAccounts('prof-m'); // 2ª chamada usa o token novo, sem renovar de novo

        $propria->refresh();
        $this->assertSame('rt-1', $propria->refresh_token);
        $this->assertSame('at-1', $propria->api_key);
        $this->assertTrue($propria->token_expires_at->isFuture());
        $tokens = Http::recorded()->filter(fn ($p) => str_contains($p[0]->url(), '/oauth/token'))->count();
        $this->assertSame(1, $tokens);

        $this->artisan('zernio:oauth-renovar')->assertSuccessful();
        $this->assertSame('rt-2', $propria->fresh()->refresh_token);
    }

    public function test_redes_da_conta_propria_nao_entram_na_cobranca(): void
    {
        [$marca] = $this->cliente();
        $propria = $this->contaPropria($marca);
        Profile::create(['tenant_id' => $marca->id, 'name' => 'Grátis', 'zernio_profile_id' => 'prof-g', 'zernio_key_id' => $propria->id, 'is_default' => true]);
        Profile::create(['tenant_id' => $marca->id, 'name' => 'Pool', 'zernio_profile_id' => 'prof-p']);
        $this->redes['at-0'] = [['_id' => 'g1', 'platform' => 'instagram', 'profileId' => ['_id' => 'prof-g']], ['_id' => 'g2', 'platform' => 'youtube', 'profileId' => ['_id' => 'prof-g']]];
        $this->redes['k-original'] = [['_id' => 'p1', 'platform' => 'linkedin', 'profileId' => ['_id' => 'prof-p']]];

        $this->assertSame(1, app(PublishingBilling::class)->accountCount($marca->organization));
    }

    public function test_desligar_revoga_e_o_perfil_volta_ao_pool_ao_conectar(): void
    {
        [$marca, $u] = $this->cliente();
        $propria = $this->contaPropria($marca);
        Profile::create(['tenant_id' => $marca->id, 'name' => 'M', 'zernio_profile_id' => 'prof-m', 'zernio_key_id' => $propria->id, 'is_default' => true]);

        $this->actingAs($u)->deleteJson('/api/connections/conta-propria')->assertOk();
        $propria->refresh();
        $this->assertFalse($propria->is_active);
        $this->assertNull($propria->refresh_token);
        $this->assertSame([], $this->refreshValidos, 'autorização revogada no Zernio');
        $this->assertFalse($this->actingAs($u)->getJson('/api/connections')->json('conta_propria.ligada'));

        $this->actingAs($u)->get('/connect/instagram')->assertRedirect('https://oauth.exemplo/k-original');
        $this->assertNull(Profile::withoutGlobalScopes()->where('name', 'M')->value('zernio_key_id'));
    }
}
