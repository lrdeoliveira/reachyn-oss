<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** `style` fora da lista deixou de virar "realista" em silêncio: 422 com os estilos válidos. */
class CharacterEstiloTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->user = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
    }

    public function test_estilo_invalido_na_criacao_e_422_e_nao_cria(): void
    {
        $r = $this->actingAs($this->user)->postJson('/api/characters', ['name' => 'Gato', 'style' => 'cartoon'])->assertStatus(422);
        $this->assertStringContainsString('comic', (string) $r->json('error'));
        $this->assertSame(0, Character::count());
    }

    public function test_estilo_valido_e_gravado_como_pedido(): void
    {
        $this->actingAs($this->user)->postJson('/api/characters', ['name' => 'Gato', 'style' => 'comic'])->assertStatus(201)->assertJsonPath('character.style', 'comic');
    }

    public function test_estilo_invalido_na_edicao_e_422_e_preserva_o_atual(): void
    {
        $id = $this->actingAs($this->user)->postJson('/api/characters', ['name' => 'Gato', 'style' => 'anime'])->json('character.id');
        $this->actingAs($this->user)->patchJson("/api/characters/{$id}", ['style' => 'cartoon'])->assertStatus(422);
        $this->assertSame('anime', Character::find($id)->style);
    }
}
