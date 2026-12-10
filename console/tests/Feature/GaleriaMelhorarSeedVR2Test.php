<?php

namespace Tests\Feature;

use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ✨ Melhorar da Galeria (op=upscale) vai para o SeedVR2 do GPU pequena quando o modelo
 * edit-local-seedvr2 está ativo (2026-12-05): payload comfy "seedvr2-2x", grátis, PNG.
 * Sem ele, segue o caminho de nuvem de antes.
 */
class GaleriaMelhorarSeedVR2Test extends TestCase
{
    use RefreshDatabase;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'operator' // GPU pequena é só do operador (2026-12-07),
        ]);
        config(['services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
    }

    private function seedvr2(bool $ativo = true): void
    {
        GenModel::query()->updateOrCreate(['slug' => 'edit-local-seedvr2'], [
            'display_name' => 'Melhorar 2×', 'kind' => 'image', 'subtype' => 'postproducao',
            'provider' => 'comfy', 'provider_model_id' => 'seedvr2-2x', 'cost_credits' => 0, 'is_active' => $ativo,
        ]);
    }

    public function test_melhorar_usa_o_seedvr2_local(): void
    {
        $this->seedvr2();
        Http::fake(['engine.test/v1/enhance' => Http::response(['url' => 'https://exemplo.test/ampliada.png'])]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/enhance', ['imageUrl' => 'https://s3.example.com/public/reachyn/image/teste-inexistente.png', 'op' => 'upscale'])
            ->assertOk()
            ->assertJsonPath('item.url', 'https://exemplo.test/ampliada.png');

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/enhance')
            && $req['provider'] === 'comfy' && $req['model'] === 'seedvr2-2x' && $req['ext'] === 'png');
    }

    public function test_sem_o_modelo_ativo_nao_vai_para_o_servidor_local(): void
    {
        $this->seedvr2(false);
        Http::fake();

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/enhance', ['imageUrl' => 'https://s3.example.com/public/reachyn/image/teste-inexistente.png', 'op' => 'upscale'])
            ->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_rosto_e_maos_vai_para_o_servidor_local(): void
    {
        GenModel::query()->updateOrCreate(['slug' => 'edit-local-rosto-mao'], [
            'display_name' => 'Rosto e mãos', 'kind' => 'image', 'subtype' => 'postproducao',
            'provider' => 'comfy', 'provider_model_id' => 'rosto-mao', 'cost_credits' => 0, 'is_active' => true,
        ]);
        Http::fake(['engine.test/v1/enhance' => Http::response(['url' => 'https://exemplo.test/corrigida.png'])]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/enhance', ['imageUrl' => 'https://s3.example.com/public/reachyn/image/teste-inexistente.png', 'op' => 'rosto_mao'])
            ->assertOk()
            ->assertJsonPath('item.style', 'rosto-e-maos');

        Http::assertSent(fn ($req) => $req['provider'] === 'comfy' && $req['model'] === 'rosto-mao');
    }

    public function test_rosto_e_maos_desligado_nao_cai_na_nuvem(): void
    {
        GenModel::query()->where('slug', 'edit-local-rosto-mao')->update(['is_active' => false]);
        Http::fake();

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/enhance', ['imageUrl' => 'https://s3.example.com/public/reachyn/image/teste-inexistente.png', 'op' => 'rosto_mao'])
            ->assertNotFound();
        Http::assertNothingSent();
    }
}
