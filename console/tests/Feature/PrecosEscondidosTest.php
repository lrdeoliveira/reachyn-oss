<?php

namespace Tests\Feature;

use App\Models\GenModel;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 💸 Reachyn de uso interno (2026-12-10): o catálogo não manda preço para a tela. */
class PrecosEscondidosTest extends TestCase
{
    use RefreshDatabase;

    public function test_sem_a_opcao_o_catalogo_vem_sem_preco(): void
    {
        config(['services.reachyn.mostrar_precos' => false]);
        GenModel::query()->delete();
        GenModel::create(['slug' => 'img-teste', 'display_name' => 'Teste', 'kind' => 'image', 'subtype' => 'text_to_image',
            'provider' => 'cli-bridge', 'provider_model_id' => 'x', 'cost_credits' => 7, 'is_active' => true, 'sort_order' => 1,
            'capabilities' => ['cli-bridge' => ['qualities' => [['key' => 'hd', 'label' => 'HD', 'p' => 9]]]]]);
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $u = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'operator']);

        $m = $this->actingAs($u)->getJson('/api/gen-models?kind=image')->assertOk()->json('data.0');
        $this->assertNull($m['cost_credits']);
        $this->assertNull($m['qualities'][0]['p']);
        $this->assertSame('hd', $m['qualities'][0]['key']);
        // O preço continua no banco (cobrança interna igual).
        $this->assertSame(7, GenModel::where('slug', 'img-teste')->value('cost_credits'));
    }
}
