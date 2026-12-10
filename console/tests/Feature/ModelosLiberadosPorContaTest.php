<?php

namespace Tests\Feature;

use App\Models\GenModel;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Conta com `allowed_models`: imagem e vídeo só dentro da lista; texto continua livre. */
class ModelosLiberadosPorContaTest extends TestCase
{
    use RefreshDatabase;

    private function cliente(?array $liberados): User
    {
        $marca = Tenant::factory()->create();
        $marca->organization->forceFill(['allowed_models' => $liberados])->save();
        TenantScope::flushActiveTenantCache();

        return User::factory()->create([
            'tenant_id' => $marca->id,
            'organization_id' => $marca->organization_id,
            'role' => 'client',
        ]);
    }

    private function modelos(): void
    {
        GenModel::query()->delete();
        $m = fn (string $slug, string $kind, int $ordem) => GenModel::create([
            'slug' => $slug, 'kind' => $kind, 'subtype' => $kind === 'video' ? 'image_to_video' : 'text_to_image',
            'display_name' => $slug, 'provider' => 'minimax', 'provider_model_id' => $slug,
            'is_active' => true, 'capabilities' => [], 'cost_credits' => 1, 'sort_order' => $ordem,
        ]);
        $m('img-h3', 'image', 1);
        $m('img-outra', 'image', 0);
        $m('vid-grok', 'video', 1);
        $m('vid-outro', 'video', 0);
        $m('txt-equilibrado', 'text', 1);
    }

    public function test_conta_restrita_so_ve_e_usa_os_liberados(): void
    {
        $this->modelos();
        $this->actingAs($this->cliente(['img-h3', 'vid-grok']));

        $this->assertSame(['img-h3'], collect($this->getJson('/api/gen-models?kind=image')->assertOk()->json('data'))->pluck('slug')->all());
        $this->assertNull(GenModel::resolveSelectable('img-outra', 'image', null));
        $this->assertNull(GenModel::resolveSelectable('vid-outro', 'video', null));
        $this->assertSame('vid-grok', GenModel::resolveSelectable('vid-grok', 'video', null)?->slug);
        // o "topo do catálogo" não escapa da lista, mesmo com sort_order menor fora dela
        $this->assertSame('img-h3', GenModel::topoDe('image', 'text_to_image', null)?->slug);
        // texto não é restringido
        $this->assertSame('txt-equilibrado', GenModel::resolveSelectable('txt-equilibrado', 'text', null)?->slug);
    }

    public function test_sem_lista_nada_muda(): void
    {
        $this->modelos();
        $this->actingAs($this->cliente(null));

        $this->assertSame('img-outra', GenModel::topoDe('image', 'text_to_image', null)?->slug);
        $this->assertSame('vid-outro', GenModel::resolveSelectable('vid-outro', 'video', null)?->slug);
    }

    public function test_cortesia_gera_sem_assinatura_e_debita_creditos(): void
    {
        $org = \App\Models\Organization::factory()->create(['plan' => 'pro', 'billing_status' => 'cortesia', 'credit_balance' => 100]);
        $marca = Tenant::factory()->for($org)->create();

        $this->assertTrue($org->hasGenerationPlan());
        $this->assertFalse($org->isExempt());
        $this->assertTrue(app(\App\Services\UsageService::class)->tryConsume($marca, 'video', 1, 30));
        $this->assertSame(70, (int) $org->fresh()->credit_balance);
    }
}
