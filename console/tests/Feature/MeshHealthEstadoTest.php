<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * GET /api/mesh-health — `estado` separa "motor fora do ar" de "gerador desligado".
 * pronto = gerador respondeu · desligado = engine diz que não há gerador (decisão de ambiente) ·
 * indisponivel = engine/motor não respondeu ou deu erro. `ok` segue por compatibilidade.
 */
class MeshHealthEstadoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->actingAs(User::factory()->create([
            'tenant_id' => $marca->id,
            'organization_id' => $marca->organization_id,
            'role' => 'client',
        ]));
    }

    public function test_gerador_respondendo_e_pronto(): void
    {
        Http::fake(['engine.test/*' => Http::response(['ok' => true, 'nodes' => ['Hunyuan3D'], 'render' => true])]);

        $this->getJson('/api/mesh-health')
            ->assertOk()
            ->assertJsonPath('estado', 'pronto')
            ->assertJsonPath('ok', true)
            ->assertJsonPath('render', true);
    }

    public function test_gerador_nao_configurado_e_desligado_e_nao_ha_falha(): void
    {
        Http::fake(['engine.test/*' => Http::response([
            'ok' => false, 'nodes' => null, 'render' => true,
            'erro' => 'malha 3D: motor local não configurado (COMFY_URL)',
        ])]);

        $this->getJson('/api/mesh-health')
            ->assertOk()
            ->assertJsonPath('estado', 'desligado')
            ->assertJsonPath('ok', false)
            ->assertJsonPath('render', true);
    }

    public function test_engine_sem_nos_e_sem_erro_e_desligado(): void
    {
        Http::fake(['engine.test/*' => Http::response(['ok' => false, 'nodes' => [], 'render' => false])]);

        $this->getJson('/api/mesh-health')->assertOk()->assertJsonPath('estado', 'desligado');
    }

    public function test_motivo_estruturado_do_engine_vence_o_texto_do_erro(): void
    {
        Http::fake(['engine.test/*' => Http::response(['ok' => false, 'nodes' => null, 'render' => false, 'motivo' => 'falha', 'erro' => 'algo desligado no meio do texto'])]);
        $this->getJson('/api/mesh-health')->assertOk()->assertJsonPath('estado', 'indisponivel');
    }

    public function test_motivo_config_do_engine_e_desligado_qualquer_que_seja_o_texto(): void
    {
        Http::fake(['engine.test/*' => Http::response(['ok' => false, 'nodes' => null, 'render' => false, 'motivo' => 'config', 'erro' => 'modelo sem suporte'])]);
        $this->getJson('/api/mesh-health')->assertOk()->assertJsonPath('estado', 'desligado');
    }

    public function test_engine_fora_do_ar_e_indisponivel(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 7'));

        $this->getJson('/api/mesh-health')
            ->assertOk()
            ->assertJsonPath('estado', 'indisponivel')
            ->assertJsonPath('ok', false)
            ->assertJsonPath('nuvem', []);
    }

    public function test_engine_com_5xx_e_indisponivel(): void
    {
        Http::fake(['engine.test/*' => Http::response(['erro' => 'x'], 502)]);

        $this->getJson('/api/mesh-health')->assertOk()->assertJsonPath('estado', 'indisponivel');
    }

    public function test_motor_configurado_que_nao_responde_e_indisponivel(): void
    {
        Http::fake(['engine.test/*' => Http::response([
            'ok' => false, 'render' => false,
            'erro' => 'malha 3D: Get "http://host:8188/object_info": connection refused',
        ])]);

        $this->getJson('/api/mesh-health')->assertOk()->assertJsonPath('estado', 'indisponivel');
    }
}
