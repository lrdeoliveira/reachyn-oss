<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/me precisa dizer o papel do usuário: a tela usa esse campo para mostrar o que é só
 * do operador. Sem ele o botão de ligar/desligar o ComfyUI nunca aparecia (2026-12-07).
 */
class MeInformaPapelTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $papel): User
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();

        return User::factory()->create([
            'tenant_id' => $marca->id,
            'organization_id' => $marca->organization_id,
            'role' => $papel,
        ]);
    }

    public function test_operador_recebe_o_papel(): void
    {
        $this->actingAs($this->usuario('operator'))->getJson('/api/me')
            ->assertOk()->assertJson(['role' => 'operator']);
    }

    public function test_cliente_recebe_o_papel_de_cliente(): void
    {
        $this->actingAs($this->usuario('client'))->getJson('/api/me')
            ->assertOk()->assertJson(['role' => 'client']);
    }
}
