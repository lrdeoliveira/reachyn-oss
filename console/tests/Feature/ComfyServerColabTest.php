<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** ☁️ Botão de ligar e desligar o ComfyUI no Google Colab (docs/COMFYUI-NO-COLAB.md). */
class ComfyServerColabTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $papel = 'client'): User
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();

        return User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => $papel]);
    }

    public function test_cliente_nao_ve_nem_liga_e_o_engine_nao_e_chamado(): void
    {
        Http::fake();
        $u = $this->usuario();

        $this->actingAs($u)->getJson('/api/comfy/server')->assertOk()->assertJson(['configured' => false]);
        $this->actingAs($u)->postJson('/api/comfy/server/start')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_operador_ve_o_status_do_engine(): void
    {
        Http::fake(['*/v1/comfy/server' => Http::response(['configured' => true, 'reachable' => true, 'service' => 'active', 'ready' => true, 'gpu' => 'L4'])]);

        $this->actingAs($this->usuario('operator'))->getJson('/api/comfy/server')
            ->assertOk()->assertJson(['service' => 'active', 'gpu' => 'L4']);
    }

    public function test_operador_liga_no_turbo_e_placa_estranha_nao_passa(): void
    {
        Http::fake(['*/v1/comfy/server/*' => Http::response(['configured' => true, 'reachable' => true, 'service' => 'activating', 'ready' => false])]);
        $op = $this->usuario('operator');

        $this->actingAs($op)->postJson('/api/comfy/server/start?gpu=g4')->assertOk()->assertJson(['ok' => true, 'service' => 'activating']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/comfy/server/start?gpu=G4'));

        $this->actingAs($op)->postJson('/api/comfy/server/start?gpu='.urlencode('L4&x=1'))->assertOk();
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/comfy/server/start'));

        $this->actingAs($op)->postJson('/api/comfy/server/reboot')->assertNotFound();
    }

    public function test_engine_recusando_vira_erro_claro(): void
    {
        Http::fake(['*/v1/comfy/server/*' => Http::response(['error' => 'controle do Colab não configurado'], 503)]);

        $this->actingAs($this->usuario('operator'))->postJson('/api/comfy/server/stop')
            ->assertStatus(502)->assertJson(['ok' => false, 'error' => 'controle do Colab não configurado']);
    }
}
