<?php

namespace Tests\Feature;

use App\Models\Publication;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Checklist de primeiro uso: "publicou" só com entrega real (A7, revisão 7). */
class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function cliente(): array
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $u = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);

        return [$marca, $u];
    }

    public function test_sem_publicacao_nada_marcado_e_devolve_ids_para_a_dispensa(): void
    {
        [$marca, $u] = $this->cliente();

        $this->actingAs($u)->getJson('/api/onboarding')->assertOk()
            ->assertJsonPath('user_id', $u->id)
            ->assertJsonPath('tenant_id', $marca->id)
            ->assertJsonPath('steps.published', false)
            ->assertJsonPath('steps.publish_failed', false);
    }

    public function test_so_falhas_nao_conta_como_publicou_e_sinaliza_resolver(): void
    {
        [$marca, $u] = $this->cliente();
        Publication::record($marca->id, 'draft', 1, 'k', 'texto', [], [
            ['platform' => 'linkedin', 'ok' => false, 'detail' => 'token expirado'],
        ]);

        $this->actingAs($u)->getJson('/api/onboarding')->assertOk()
            ->assertJsonPath('steps.published', false)
            ->assertJsonPath('steps.publish_failed', true);
    }

    public function test_uma_entrega_real_conta_mesmo_com_falha_parcial(): void
    {
        [$marca, $u] = $this->cliente();
        Publication::record($marca->id, 'draft', 2, 'k', 'texto', [], [
            ['platform' => 'linkedin', 'ok' => true, 'id' => 'p1'],
            ['platform' => 'x', 'ok' => false, 'detail' => 'erro'],
        ]);

        $this->actingAs($u)->getJson('/api/onboarding')->assertOk()
            ->assertJsonPath('steps.published', true)
            ->assertJsonPath('steps.publish_failed', false);
    }

    public function test_publicacao_de_outra_marca_nao_conta(): void
    {
        [, $u] = $this->cliente();
        $outra = Tenant::factory()->create();
        Publication::record($outra->id, 'draft', 3, 'k', 'texto', [], [['platform' => 'x', 'ok' => true]]);

        $this->actingAs($u)->getJson('/api/onboarding')->assertOk()->assertJsonPath('steps.published', false);
    }
}
