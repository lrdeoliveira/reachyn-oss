<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Saldo da conta no agregador (/api/provider-credit).
 *
 * O teste que MAIS importa aqui é o 403 pro cliente: o payload cita o provedor pelo nome, o que
 * fura o white-label (guideline #6) se vazar. Em prod não existe usuário `client` pra exercitar
 * esse caminho manualmente — então ele só fica coberto aqui.
 */
class ProviderCreditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        Cache::flush();
        // Cada teste liga só o provedor que quer exercitar; os outros ficam desligados pra
        // não virarem chamada externa acidental.
        config([
            'services.elevenlabs.key' => '',
            'services.heygen.key' => '',
            'services.cli_bridge.url' => '',
            'services.higgsfield.key' => '',
        ]);
    }

    private function usuario(string $role): User
    {
        return User::factory()->create([
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => $role,
        ]);
    }

    public function test_cliente_nao_ve_o_saldo_do_provedor(): void
    {
        config(['services.elevenlabs.key' => 'chave-eleven']);
        Http::fake(['api.elevenlabs.io/*' => Http::response(['character_count' => 1, 'character_limit' => 2])]);

        $this->actingAs($this->usuario('client'))
            ->getJson('/api/provider-credit')
            ->assertForbidden();

        // Nem deve TENTAR falar com o provedor num pedido não autorizado.
        Http::assertNothingSent();
    }

    public function test_operador_ve_o_saldo(): void
    {
        config(['services.elevenlabs.key' => 'chave-eleven']);
        Http::fake(['api.elevenlabs.io/*' => Http::response([
            'character_count' => 1000,
            'character_limit' => 10000,
            'next_character_count_reset_unix' => 1785340800,
            'tier' => 'creator',
        ])]);

        $this->actingAs($this->usuario('operator'))
            ->getJson('/api/provider-credit')
            ->assertOk()
            ->assertJson(['ok' => true, 'provider' => 'ElevenLabs', 'balance' => 9000]);
    }

    public function test_operador_ve_saldo_da_carteira_heygen(): void
    {
        config(['services.heygen.key' => 'chave-heygen']);
        Http::fake(['api.heygen.com/v3/users/me' => Http::response([
            'data' => [
                'billing_type' => 'wallet',
                'wallet' => [
                    'currency' => 'usd',
                    'remaining_balance' => 49.73,
                ],
            ],
        ])]);

        $res = $this->actingAs($this->usuario('operator'))
            ->getJson('/api/admin/provider-balances')
            ->assertOk()
            ->assertJson(['ok' => true, 'provider' => 'HeyGen', 'balance' => 49.73]);

        $heygen = collect($res->json('provedores'))->firstWhere('id', 'heygen');
        $this->assertNotNull($heygen);
        $this->assertTrue($heygen['ok']);
        $this->assertSame('moeda', $heygen['tipo']);
        $this->assertSame('USD', $heygen['unidade']);
        $this->assertSame(49.73, $heygen['saldo']);
    }

    /** Provedor fora do ar não pode virar erro na sidebar — devolve ok:false e o componente some. */
    public function test_falha_do_provedor_devolve_ok_false_sem_quebrar(): void
    {
        config(['services.elevenlabs.key' => 'chave-eleven']);
        Http::fake(['api.elevenlabs.io/*' => Http::response(null, 500)]);

        $this->actingAs($this->usuario('operator'))
            ->getJson('/api/provider-credit')
            ->assertOk()
            ->assertJson(['ok' => false]);
    }

    public function test_sem_chave_configurada_nao_chama_o_provedor(): void
    {
        // Nenhum provedor configurado (o setUp já zera os outros).
        Http::fake();

        $this->actingAs($this->usuario('operator'))
            ->getJson('/api/provider-credit')
            ->assertOk()
            ->assertJson(['ok' => false]);

        Http::assertNothingSent();
    }

    // ---- Painel completo (/api/admin/provider-balances) ----

    public function test_painel_recusa_nao_operador(): void
    {
        Http::fake();

        $this->actingAs($this->usuario('client'))
            ->getJson('/api/admin/provider-balances')
            ->assertForbidden();

        Http::assertNothingSent();
    }

    /** Cada item carrega seu próprio ok/erro sem derrubar os outros. */
    public function test_painel_isola_falha_de_um_provedor(): void
    {
        config([
            'services.elevenlabs.key' => 'chave-eleven',
        ]);
        Http::fake([
            'api.elevenlabs.io/*' => Http::response([
                'tier' => 'creator',
                'character_count' => 28079,
                'character_limit' => 333478,
                'next_character_count_reset_unix' => 1785340800,
            ]),
        ]);

        $r = $this->actingAs($this->usuario('operator'))
            ->getJson('/api/admin/provider-balances')
            ->assertOk()
            ->json('provedores');

        $por = collect($r)->keyBy('id');

        // ElevenLabs é cota de caracteres: o saldo é o que RESTA do limite.
        $this->assertTrue($por['elevenlabs']['ok']);
        $this->assertSame('caracteres', $por['elevenlabs']['tipo']);
        $this->assertSame(333478 - 28079, $por['elevenlabs']['saldo']);
        $this->assertSame(333478, $por['elevenlabs']['limite']);
        $this->assertSame(28079, $por['elevenlabs']['usado']);
        $this->assertNotNull($por['elevenlabs']['reset_em']);

        // Provedores sem endpoint de saldo aparecem declarados, nunca com número inventado.
        foreach (['minimax', 'google'] as $id) {
            $this->assertFalse($por[$id]['ok']);
            $this->assertNull($por[$id]['saldo']);
        }
    }

    /** 401 do ElevenLabs é escopo faltando (user_read) — não pode virar "sem saldo". */
    public function test_elevenlabs_401_vira_erro_de_permissao(): void
    {
        config(['services.elevenlabs.key' => 'chave-sem-escopo']);
        Http::fake([
            'api.elevenlabs.io/*' => Http::response(['detail' => ['status' => 'missing_permissions']], 401),
        ]);

        $eleven = collect(
            $this->actingAs($this->usuario('operator'))
                ->getJson('/api/admin/provider-balances')
                ->assertOk()
                ->json('provedores')
        )->firstWhere('id', 'elevenlabs');

        $this->assertFalse($eleven['ok']);
        $this->assertStringContainsString('permissão', $eleven['erro']);
    }

    /** A chave do provedor nunca pode sair no payload. */
    public function test_payload_nao_vaza_chave(): void
    {
        config(['services.elevenlabs.key' => 'segredo-eleven-123']);
        Http::fake([
            'api.elevenlabs.io/*' => Http::response(['character_count' => 1, 'character_limit' => 2]),
        ]);

        $bruto = $this->actingAs($this->usuario('operator'))
            ->getJson('/api/admin/provider-balances')
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('segredo-eleven-123', $bruto);
    }

    /** Higgsfield: a leitura vem do timer da VPS (comando provedor:higgsfield-saldo). */
    public function test_higgsfield_mostra_a_leitura_gravada_pelo_timer(): void
    {
        $this->artisan('provedor:higgsfield-saldo', ['--creditos' => '1234', '--plano' => 'plus'])->assertSuccessful();

        $hf = collect($this->actingAs($this->usuario('operator'))
            ->getJson('/api/admin/provider-balances')->assertOk()->json('provedores'))->firstWhere('id', 'higgsfield');

        $this->assertTrue($hf['ok']);
        $this->assertEquals(1234, $hf['saldo']);
        $this->assertSame('plus', $hf['plano']);
        $this->assertSame('creditos', $hf['tipo']);
    }

    public function test_higgsfield_sem_leitura_ou_velha_vira_erro(): void
    {
        $semLeitura = collect($this->actingAs($this->usuario('operator'))
            ->getJson('/api/admin/provider-balances')->json('provedores'))->firstWhere('id', 'higgsfield');
        $this->assertFalse($semLeitura['ok']);
        $this->assertNull($semLeitura['saldo']);

        $this->artisan('provedor:higgsfield-saldo', ['--creditos' => '50'])->assertSuccessful();
        $this->travel(30)->minutes();
        Cache::forget('provider:balances:v2');

        $velha = collect($this->getJson('/api/admin/provider-balances')->json('provedores'))->firstWhere('id', 'higgsfield');
        $this->assertFalse($velha['ok']);
        $this->assertStringContainsString('velha', $velha['erro']);
    }

    public function test_higgsfield_erro_da_cli_aparece(): void
    {
        $this->artisan('provedor:higgsfield-saldo', ['--erro' => 'CLI deslogada'])->assertSuccessful();

        $hf = collect($this->actingAs($this->usuario('operator'))
            ->getJson('/api/admin/provider-balances')->json('provedores'))->firstWhere('id', 'higgsfield');
        $this->assertFalse($hf['ok']);
        $this->assertSame('CLI deslogada', $hf['erro']);
    }

    public function test_comando_exige_creditos_ou_erro(): void
    {
        $this->artisan('provedor:higgsfield-saldo')->assertFailed();
    }

    public function test_refresh_limpa_cache_e_consulta_provedores_novamente(): void
    {
        config([
            'services.heygen.key' => 'chave-heygen',
            'services.elevenlabs.key' => 'chave-eleven',
        ]);

        Http::fake([
            'api.heygen.com/v3/users/me' => Http::sequence()
                ->push(['data' => ['wallet' => ['currency' => 'USD', 'remaining_balance' => 10.00]]])
                ->push(['data' => ['wallet' => ['currency' => 'USD', 'remaining_balance' => 25.50]]]),
            'api.elevenlabs.io/*' => Http::sequence()
                ->push(['character_count' => 100, 'character_limit' => 1000, 'tier' => 'creator'])
                ->push(['character_count' => 200, 'character_limit' => 2000, 'tier' => 'creator']),
        ]);

        $op = $this->usuario('operator');

        // 1ª chamada popula os caches
        $r1 = $this->actingAs($op)->getJson('/api/admin/provider-balances')->assertOk()->json('provedores');
        $por1 = collect($r1)->keyBy('id');
        $this->assertEquals(10.0, $por1['heygen']['saldo']);
        $this->assertSame(900, $por1['elevenlabs']['saldo']);

        // 2ª chamada sem refresh usa cache (não bate nos provedores)
        $r2 = $this->actingAs($op)->getJson('/api/admin/provider-balances')->assertOk()->json('provedores');
        $por2 = collect($r2)->keyBy('id');
        $this->assertEquals(10.0, $por2['heygen']['saldo']);
        Http::assertSentCount(2);

        // 3ª chamada com ?refresh=1 limpa o cache e busca valores atualizados
        $r3 = $this->actingAs($op)->getJson('/api/admin/provider-balances?refresh=1')->assertOk()->json('provedores');
        $por3 = collect($r3)->keyBy('id');
        $this->assertEquals(25.5, $por3['heygen']['saldo']);
        $this->assertSame(1800, $por3['elevenlabs']['saldo']);
        Http::assertSentCount(4);
    }

    public function test_higgsfield_api_saldo_e_recarga_menos_consumo(): void
    {
        config(['services.higgsfield.key' => 'kid:segredo']);
        $this->artisan('provedor:higgsfield-recarga', ['usd' => 20, '--em' => '2026-12-11T00:00:00Z'])->assertSuccessful();
        Http::fake(['*/v1/provedores/higgsfield' => Http::response(['semSaldoDesde' => null]), 'api.higgsfield.ai/models/usage*' => Http::response([
            'time_series' => [['bucket' => '2026-12-01T00:00:00', 'results' => [
                ['model' => 'bytedance/seedance-2.5/reference-to-video', 'cost' => '0.6935'],
                ['model' => 'z-image/turbo', 'cost' => '0.0150'],
            ]]],
            'total' => 2, 'page' => 1, 'limit' => 100,
        ])]);

        $res = $this->actingAs($this->usuario('operator'))->getJson('/api/provider-credit')->assertOk();
        $hf = collect($res->json('provedores'))->firstWhere('id', 'higgsfield-api');

        $this->assertTrue($hf['ok']);
        $this->assertSame('moeda', $hf['tipo']);
        $this->assertEqualsWithDelta(19.29, $hf['saldo'], 0.001);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'start=2026-12-11T00%3A00%3A00Z')
            && $r->header('Authorization')[0] === 'Key kid:segredo');
        $this->assertStringNotContainsString('segredo', $res->getContent());
    }

    public function test_higgsfield_api_recusa_por_saldo_zera_o_card(): void
    {
        config(['services.higgsfield.key' => 'kid:segredo']);
        $this->artisan('provedor:higgsfield-recarga', ['usd' => 20, '--em' => '2026-12-11T00:00:00Z'])->assertSuccessful();
        Http::fake([
            'api.higgsfield.ai/models/usage*' => Http::response(['time_series' => [], 'total' => 0]),
            '*/v1/provedores/higgsfield' => Http::response(['semSaldoDesde' => '2026-12-11T22:00:00Z']),
        ]);
        $hf = collect($this->actingAs($this->usuario('operator'))->getJson('/api/provider-credit')->json('provedores'))
            ->firstWhere('id', 'higgsfield-api');

        $this->assertTrue($hf['ok']);
        $this->assertSame(0, (int) $hf['saldo']); // a conta daria US$20, mas a API recusou
        $this->assertStringContainsString('Recarregue', $hf['erro']);
    }

    public function test_higgsfield_api_recarga_posterior_a_recusa_volta_ao_saldo_calculado(): void
    {
        config(['services.higgsfield.key' => 'kid:segredo']);
        $this->artisan('provedor:higgsfield-recarga', ['usd' => 20, '--em' => '2026-12-11T00:00:00Z'])->assertSuccessful();
        $this->artisan('provedor:higgsfield-recarga', ['usd' => 10, '--em' => '2026-12-11T23:00:00Z'])->assertSuccessful();
        Http::fake([
            'api.higgsfield.ai/models/usage*' => Http::response(['time_series' => [], 'total' => 0]),
            '*/v1/provedores/higgsfield' => Http::response(['semSaldoDesde' => '2026-12-11T22:00:00Z']),
        ]);
        $hf = collect($this->actingAs($this->usuario('operator'))->getJson('/api/provider-credit')->json('provedores'))
            ->firstWhere('id', 'higgsfield-api');

        $this->assertEqualsWithDelta(30.0, $hf['saldo'], 0.001);
        $this->assertNull($hf['erro']);
    }

    public function test_recarga_avisa_o_engine_e_tolera_falha(): void
    {
        Http::fake(['*/v1/provedores/higgsfield' => Http::response('erro', 500)]);
        $this->artisan('provedor:higgsfield-recarga', ['usd' => 5])->assertSuccessful();
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/v1/provedores/higgsfield'));

        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('fora'));
        $this->artisan('provedor:higgsfield-recarga', ['usd' => 5])->assertSuccessful();
    }

    public function test_higgsfield_api_sem_recarga_nao_chama_a_api(): void
    {
        config(['services.higgsfield.key' => 'kid:segredo']);
        Http::fake();
        $res = $this->actingAs($this->usuario('operator'))->getJson('/api/provider-credit')->assertOk();
        $hf = collect($res->json('provedores'))->firstWhere('id', 'higgsfield-api');

        $this->assertFalse($hf['ok']);
        $this->assertStringContainsString('provedor:higgsfield-recarga', $hf['erro']);
        Http::assertNothingSent();
    }

    public function test_recarga_exige_valor_positivo(): void
    {
        $this->artisan('provedor:higgsfield-recarga', ['usd' => '0'])->assertFailed();
    }
}
