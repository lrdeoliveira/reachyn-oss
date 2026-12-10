<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Galeria: item antigo gravado SEM `id` no media do rascunho (caso real 2026-12-05,
 * incidente-anterior). A listagem dá a ele um id sintético "url:<md5>" e a
 * exclusão precisa casar por esse id — antes respondia 200 sem apagar e o item voltava.
 */
class GaleriaExcluirItemSemIdTest extends TestCase
{
    use RefreshDatabase;

    private User $cliente;

    private Tenant $marca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => 'client',
        ]);
    }

    public function test_item_sem_id_e_excluido_pelo_id_sintetico(): void
    {
        $url = 'https://exemplo.test/fora-do-storage.jpg'; // fora do nosso storage: não tenta apagar objeto
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'antigo', 'media' => [
            ['kind' => 'image', 'url' => $url],
            ['id' => 'fica-1', 'kind' => 'image', 'url' => 'https://exemplo.test/outra.jpg'],
        ]]);

        $this->actingAs($this->cliente)
            ->deleteJson('/api/media/item', ['draft_id' => $d->id, 'id' => 'url:'.md5($url)])
            ->assertOk();

        $this->assertSame(['fica-1'], array_column($d->fresh()->media, 'id'));
    }

    public function test_id_que_nao_existe_devolve_404_e_nao_mexe(): void
    {
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'x', 'media' => [
            ['id' => 'a', 'kind' => 'image', 'url' => 'https://exemplo.test/a.jpg'],
        ]]);

        $this->actingAs($this->cliente)
            ->deleteJson('/api/media/item', ['draft_id' => $d->id, 'id' => ''])
            ->assertStatus(404);

        $this->assertCount(1, $d->fresh()->media);
    }
}
