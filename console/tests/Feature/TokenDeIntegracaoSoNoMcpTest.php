<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** O token de integração (ability 'mcp') não abre a API do app; o do navegador ('studio') abre. */
class TokenDeIntegracaoSoNoMcpTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(): User
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();

        return User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'operator']);
    }

    public function test_token_mcp_e_recusado_na_api_do_app(): void
    {
        $token = $this->usuario()->createToken('mcp-cli', ['mcp'], now()->addDays(180))->plainTextToken;

        $this->withToken($token)->getJson('/api/me')->assertStatus(403);
        $this->withToken($token)->getJson('/api/connections')->assertStatus(403);
    }

    public function test_token_do_navegador_continua_valendo(): void
    {
        $token = $this->usuario()->createToken('studio', ['studio'], now()->addMinutes(15))->plainTextToken;

        $this->withToken($token)->getJson('/api/me')->assertOk();
    }

    public function test_sessao_sem_token_continua_valendo(): void
    {
        $this->actingAs($this->usuario())->getJson('/api/me')->assertOk();
    }
}
