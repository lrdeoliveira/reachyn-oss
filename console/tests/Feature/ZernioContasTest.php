<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Models\ZernioKey;
use App\Scopes\TenantScope;
use App\Services\ZernioPool;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 🆓 VÁRIAS CONTAS ZERNIO — as 2 primeiras redes de cada conta são grátis; 4 contas = 8 redes sem custo.
 *
 * O risco desta mudança é SILENCIOSO: um profile do Zernio só existe dentro de UMA conta. Chamar com
 * a chave errada devolve "não encontrado" ou publica em lugar nenhum. Por isso cada teste confere
 * QUAL CHAVE foi usada em cada chamada, não só o resultado.
 *
 * O Zernio falso guarda, por chave: as redes conectadas e os profiles criados. `k-pausada` responde
 * 402, como a conta original respondia em produção em 2026-12-01.
 */
class ZernioContasTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, list<array>> chave → redes conectadas */
    private array $redes = [];

    /** @var array<string, list<string>> chave → profiles criados */
    private array $profiles = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.zernio.key' => 'k-original', 'services.zernio.permalink_espera' => 0]);
        Http::fake(fn (Request $req) => $this->zernio($req));
    }

    private function zernio(Request $req)
    {
        $chave = substr($req->header('Authorization')[0] ?? '', 7);
        if ($chave === 'k-pausada') {
            return Http::response(['error' => 'Account paused: payment required', 'code' => 'PAYMENT_REQUIRED'], 402);
        }
        $path = parse_url($req->url(), PHP_URL_PATH);
        if ($req->method() === 'GET' && $path === '/v1/accounts') {
            return Http::response(['accounts' => $this->redes[$chave] ?? []]);
        }
        if ($req->method() === 'GET' && $path === '/v1/profiles') {
            return Http::response(['profiles' => array_map(fn ($id) => ['_id' => $id], $this->profiles[$chave] ?? [])]);
        }
        if ($req->method() === 'POST' && $path === '/v1/profiles') {
            $id = 'prof-'.(++$this->seq);
            $this->profiles[$chave][] = $id;

            return Http::response(['profile' => ['_id' => $id]]);
        }
        if ($req->method() === 'DELETE' && str_starts_with($path, '/v1/profiles/')) {
            return Http::response(['ok' => true]);
        }
        if ($req->method() === 'GET' && str_starts_with($path, '/v1/connect/')) {
            return Http::response(['authUrl' => 'https://oauth.exemplo/'.$chave]);
        }
        if ($req->method() === 'POST' && $path === '/v1/posts') {
            return Http::response(['post' => ['_id' => 'post-'.$chave, 'platforms' => [['platform' => 'instagram', 'platformPostUrl' => 'https://ig/'.$chave]]]]);
        }

        return Http::response(['error' => 'rota não simulada: '.$req->method().' '.$path], 500);
    }

    /** Conecta N redes num profile de uma chave (como se o cliente tivesse feito o OAuth). */
    private function conecta(string $chave, string $profileId, int $n = 1): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->redes[$chave][] = ['_id' => 'rede-'.(++$this->seq), 'platform' => 'instagram', 'profileId' => ['_id' => $profileId]];
        }
    }

    private function conta(string $chave, array $extra = []): ZernioKey
    {
        return ZernioKey::create(['label' => $chave, 'api_key' => $chave, ...$extra]);
    }

    /** Chaves usadas, na ordem, nas chamadas ao Zernio que batem com o método e o caminho. */
    private function chavesUsadas(string $metodo, string $caminho): array
    {
        return Http::recorded()
            ->filter(fn ($p) => $p[0]->method() === $metodo && parse_url($p[0]->url(), PHP_URL_PATH) === $caminho)
            ->map(fn ($p) => substr($p[0]->header('Authorization')[0] ?? '', 7))
            ->values()->all();
    }

    public function test_perfil_novo_vai_para_a_conta_com_mais_vagas_gratis(): void
    {
        $this->conta('k-a');
        $this->conta('k-b');
        $this->conecta('k-a', 'antigo', 1); // k-a tem 1 vaga livre, k-b tem 2

        $novo = app(ZernioPool::class)->criarProfile('Marca');

        $this->assertSame(['k-b'], $this->chavesUsadas('POST', '/v1/profiles'));
        $this->assertSame(ZernioKey::where('label', 'k-b')->value('id'), $novo['zernio_key_id']);
    }

    public function test_quatro_contas_dao_oito_redes_gratis_sem_repetir_conta(): void
    {
        foreach (['k-a', 'k-b', 'k-c', 'k-d'] as $c) {
            $this->conta($c);
        }
        $pool = app(ZernioPool::class);
        $usadas = [];
        for ($i = 0; $i < 4; $i++) {
            $novo = $pool->criarProfile("Marca {$i}");
            $chave = ZernioKey::find($novo['zernio_key_id'])->label;
            $usadas[] = $chave;
            $this->conecta($chave, $novo['id'], 2); // cada marca liga as 2 redes grátis da conta
        }

        $this->assertSame(['k-a', 'k-b', 'k-c', 'k-d'], $usadas, 'cada marca numa conta diferente');
        $this->assertSame(8, count(app(ZernioService::class)->listAccounts()), '8 redes somadas nas 4 contas');
    }

    public function test_sem_vaga_gratis_vai_para_a_conta_principal(): void
    {
        $this->conta('k-a');
        $this->conta('k-b', ['is_primary' => true]);
        $this->conecta('k-a', 'x', 2);
        $this->conecta('k-b', 'y', 2);

        $novo = app(ZernioPool::class)->criarProfile('Marca');

        $this->assertSame(ZernioKey::where('label', 'k-b')->value('id'), $novo['zernio_key_id']);
    }

    public function test_conta_inativa_nao_recebe_perfil_novo(): void
    {
        $this->conta('k-a', ['is_active' => false]);
        $this->conta('k-b');

        $novo = app(ZernioPool::class)->criarProfile('Marca');

        $this->assertSame(ZernioKey::where('label', 'k-b')->value('id'), $novo['zernio_key_id']);
    }

    public function test_listar_e_publicar_usam_a_chave_da_conta_do_perfil(): void
    {
        $marca = Tenant::factory()->create();
        $b = $this->conta('k-b');
        $this->conta('k-c');
        Profile::create(['tenant_id' => $marca->id, 'name' => 'Marca', 'zernio_profile_id' => 'prof-b', 'zernio_key_id' => $b->id, 'is_default' => true]);
        $this->conecta('k-b', 'prof-b', 1);
        $rede = $this->redes['k-b'][0]['_id'];

        $z = app(ZernioService::class);
        $this->assertCount(1, $z->listAccounts('prof-b'));
        $r = $z->createPost('instagram', $rede, 'oi');

        $this->assertTrue($r['ok']);
        $this->assertSame(['k-b'], $this->chavesUsadas('POST', '/v1/posts'));
        $this->assertSame('https://ig/k-b', $r['url']);
    }

    public function test_publicar_sem_ter_listado_antes_acha_a_conta_da_rede(): void
    {
        $this->conta('k-a');
        $this->conta('k-b');
        $this->conecta('k-b', 'prof-b', 1);
        $rede = $this->redes['k-b'][0]['_id'];

        $r = app(ZernioService::class)->createPost('instagram', $rede, 'oi'); // instância nova, mapa vazio

        $this->assertTrue($r['ok']);
        $this->assertSame(['k-b'], $this->chavesUsadas('POST', '/v1/posts'));
    }

    public function test_soma_de_redes_pula_conta_pausada(): void
    {
        config(['services.zernio.key' => 'k-pausada']);
        $this->conta('k-a');
        $this->conecta('k-a', 'p', 2);

        $this->assertCount(2, app(ZernioService::class)->listAccounts());
    }

    public function test_conta_de_anuncios_do_pinterest_nao_conta_como_rede(): void
    {
        $k = $this->conta('k-a');
        $this->redes['k-a'] = [
            ['_id' => 'pin', 'platform' => 'pinterest', 'profileId' => ['_id' => 'p']],
            ['_id' => 'pin-ads', 'platform' => 'pinterestads', 'parentAccountId' => 'pin', 'profileId' => ['_id' => 'p']],
            ['_id' => 'x', 'platform' => 'twitter', 'profileId' => ['_id' => 'p']],
        ];

        $redes = app(ZernioService::class)->contasDeRede($k->id);

        $this->assertSame(['pinterest', 'twitter'], array_column($redes, 'platform'));
        $this->assertSame(2, app(ZernioPool::class)->situacao($k->id)['usadas']); // 2 vagas, não 3
    }

    public function test_pin_vai_para_a_pasta_padrao_da_conta_do_pinterest(): void
    {
        $this->conta('k-a');
        $this->redes['k-a'] = [
            ['_id' => 'pin', 'platform' => 'pinterest', 'profileId' => ['_id' => 'p'], 'metadata' => ['defaultBoardId' => 'pasta-da-marca']],
            ['_id' => 'x', 'platform' => 'twitter', 'profileId' => ['_id' => 'p']],
        ];
        $z = app(ZernioService::class);

        $z->createPost('pinterest', 'pin', 'descrição', null, [['type' => 'image', 'url' => 'https://m/a.png']]);
        $z->createPost('twitter', 'x', 'texto');

        $posts = Http::recorded()->filter(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/posts'))->values();
        $this->assertSame('pasta-da-marca', $posts[0][0]->data()['platforms'][0]['platformSpecificData']['boardId']);
        $this->assertArrayNotHasKey('platformSpecificData', $posts[1][0]->data()['platforms'][0]);
    }

    public function test_conectar_rede_tira_o_perfil_da_conta_pausada(): void
    {
        config(['services.zernio.key' => 'k-pausada']);
        $marca = Tenant::factory()->create(['zernio_profile_id' => 'prof-velho']);
        TenantScope::flushActiveTenantCache();
        $cliente = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        Profile::create(['tenant_id' => $marca->id, 'name' => 'Marca', 'zernio_profile_id' => 'prof-velho', 'is_default' => true]);
        $nova = $this->conta('k-nova');

        $this->actingAs($cliente)->get('/connect/instagram')->assertRedirect('https://oauth.exemplo/k-nova');

        $perfil = Profile::withoutGlobalScopes()->where('tenant_id', $marca->id)->first();
        $this->assertSame($nova->id, $perfil->zernio_key_id);
        $this->assertNotSame('prof-velho', $perfil->zernio_profile_id);
        $this->assertSame($perfil->zernio_profile_id, $marca->fresh()->zernio_profile_id, 'espelho do tenant acompanha');
    }

    public function test_perfil_vazio_em_conta_lotada_muda_para_conta_com_vaga(): void
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $cliente = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        $a = $this->conta('k-a');
        $this->conta('k-b');
        $this->profiles['k-a'][] = 'prof-a';
        $this->conecta('k-a', 'outra-marca', 2); // k-a lotada por outra marca
        Profile::create(['tenant_id' => $marca->id, 'name' => 'Marca', 'zernio_profile_id' => 'prof-a', 'zernio_key_id' => $a->id, 'is_default' => true]);

        $this->actingAs($cliente)->get('/connect/instagram')->assertRedirect('https://oauth.exemplo/k-b');
    }

    public function test_perfil_com_rede_em_conta_lotada_fica_onde_esta(): void
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $cliente = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        $a = $this->conta('k-a');
        $this->conta('k-b');
        $this->conecta('k-a', 'prof-a', 2);
        Profile::create(['tenant_id' => $marca->id, 'name' => 'Marca', 'zernio_profile_id' => 'prof-a', 'zernio_key_id' => $a->id, 'is_default' => true]);

        // O Zernio não move rede entre contas: a 3ª rede sai paga em k-a, sem perder as 2 que existem.
        $this->actingAs($cliente)->get('/connect/instagram')->assertRedirect('https://oauth.exemplo/k-a');
    }

    public function test_operador_cadastra_conta_e_nao_remove_conta_em_uso(): void
    {
        $op = User::factory()->create(['role' => 'operator']);

        $id = $this->actingAs($op)->postJson('/api/admin/zernio-keys', ['label' => 'Conta 2', 'api_key' => 'k-dois'])
            ->assertOk()->json('id');
        $this->actingAs($op)->postJson('/api/admin/zernio-keys', ['label' => 'Pausada', 'api_key' => 'k-pausada'])
            ->assertStatus(422);

        $marca = Tenant::factory()->create();
        Profile::create(['tenant_id' => $marca->id, 'name' => 'M', 'zernio_profile_id' => 'p', 'zernio_key_id' => (int) $id]);
        $this->actingAs($op)->deleteJson("/api/admin/zernio-keys/{$id}")->assertStatus(422);

        $contas = $this->actingAs($op)->getJson('/api/admin/zernio-keys')->assertOk()->json('contas');
        $this->assertSame(['original', $id], array_column($contas, 'id'));
        $this->assertStringNotContainsString('k-dois', json_encode($contas), 'a chave nunca volta em claro');
    }

    public function test_cliente_nao_ve_as_contas_zernio(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'client']))
            ->getJson('/api/admin/zernio-keys')->assertForbidden();
    }
}
