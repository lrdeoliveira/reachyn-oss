<?php

namespace Tests\Feature;

use App\Jobs\GenerateCenaQuadroJob;
use App\Models\Character;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Cena de costas/perfil leva a vista solta do turnaround do personagem, além da base (2026-12-12).
 * Antes a cena só tinha a foto de frente e o gerador inventava as costas.
 */
class CenaVistaDoPersonagemTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://s3.exemplo.test/public';

    private User $cliente;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.media.url' => self::BASE, 'services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
        $org = Organization::factory()->paying('studio', 100000)->create();
        $this->tenant = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $org->id, 'role' => 'client']);
        foreach ([
            ['vid-teste', 'video', 'cli-bridge', 'teste-video', []],
            ['img-teste', 'image', 'cli-bridge', 'teste-img', ['refs' => true, 'refs_max' => 3]],
            ['img-uma-ref', 'image', 'cli-bridge', 'teste-img-1', ['refs' => true, 'refs_max' => 1]],
        ] as [$slug, $kind, $prov, $mid, $caps]) {
            GenModel::updateOrCreate(['slug' => $slug], [
                'display_name' => $slug, 'kind' => $kind, 'provider' => $prov, 'provider_model_id' => $mid,
                'subtype' => $kind === 'video' ? 'image_to_video' : 'text_to_image',
                'cost_credits' => 10, 'is_active' => true, 'min_plan' => null, 'capabilities' => $caps,
            ]);
        }
        Queue::fake();
    }

    private function ana(): Character
    {
        return Character::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Ana', 'base_url' => self::BASE.'/ana.png',
            'lock' => 'woman with her hair tied back and a yellow raincoat',
            'views' => ['front' => self::BASE.'/ana-frente.png', 'back' => self::BASE.'/ana-costas.png', 'left' => self::BASE.'/ana-perfil.png'],
        ]);
    }

    private function quadro(string $imagePrompt, string $modelo = 'img-teste'): void
    {
        $c = $this->ana();
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', [
            'tema' => 'Tema', 'aspect' => '9:16', 'duration' => '5', 'style' => 'cinematografico',
            'model' => 'vid-teste', 'image_model' => $modelo, 'char_ids' => [$c->id],
            'beats' => [['caption' => 'a', 'script' => 'Ela vai embora.', 'image_prompt' => $imagePrompt, 'sfx' => '']],
        ])->assertOk();
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => (int) $r->json('draftId'), 'index' => 0])->assertOk();
    }

    public function test_cena_de_costas_leva_a_base_e_a_vista_de_costas(): void
    {
        $this->quadro('Ana walks away, seen from behind, along a rainy street');

        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->payload['imageUrls'] === [self::BASE.'/ana.png', self::BASE.'/ana-costas.png']
            && str_contains($j->payload['prompt'], 'SAME character from the angle'));
    }

    public function test_cena_de_frente_segue_so_com_a_base(): void
    {
        // o lock tem "hair tied back": não pode virar pedido de costas
        $this->quadro('Ana smiles at the camera in a rainy street');

        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->payload['imageUrls'] === [self::BASE.'/ana.png']
            && ! str_contains($j->payload['prompt'], 'SAME character from the angle'));
    }

    public function test_motor_de_uma_ref_so_guarda_a_base(): void
    {
        $this->quadro('Ana de perfil olhando o mar', 'img-uma-ref');

        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->payload['imageUrls'] === [self::BASE.'/ana.png']
            && ! str_contains($j->payload['prompt'], 'SAME character from the angle'));
    }
}
