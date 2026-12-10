<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🎞️ GIF (2026-12-10): sem imagem, o GIF gera primeiro o QUADRO (modelo de imagem escolhido) e
 * depois anima esse quadro com o motor de vídeo escolhido. Texto direto para vídeo saía torto.
 */
class GifQuadroPrimeiroTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'client',
        ]);
        GenModel::create(['slug' => 'vid-teste', 'kind' => 'video', 'provider' => 'cli-bridge',
            'provider_model_id' => 'grok', 'display_name' => 'Vídeo teste', 'is_active' => true, 'cost_credits' => 0]);
        GenModel::create(['slug' => 'img-teste', 'kind' => 'image', 'provider' => 'cli-bridge',
            'provider_model_id' => 'agy', 'subtype' => 'text_to_image', 'display_name' => 'Imagem teste', 'is_active' => true, 'cost_credits' => 0]);
    }

    public function test_sem_imagem_o_job_leva_o_quadro_e_o_motor_escolhido(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'gif', 'prompt' => 'um carro andando na chuva', 'aspect' => '9:16',
            'model' => 'img-teste', 'videoModel' => 'vid-teste',
        ])->assertOk()->assertJsonPath('ok', true);

        Queue::assertPushed(GenerateVideoJob::class, function (GenerateVideoJob $j) {
            return $j->endpoint === '/v1/gif'
                && ($j->payload['_quadro']['provider'] ?? null) === 'cli-bridge'
                && ($j->payload['_quadro']['model'] ?? null) === 'agy'
                && ($j->payload['gen_lines']['video']['primary'] ?? null) === 'grok'
                && ! isset($j->payload['imageUrl']);
        });
    }

    public function test_motor_de_animacao_desconhecido_e_422(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'gif', 'prompt' => 'x', 'videoModel' => 'nao-existe',
        ])->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_job_gera_o_quadro_e_anima_ele(): void
    {
        Http::fake([
            '*/v1/image' => Http::response(['url' => 'https://example.com/public/reachyn/image/q.png']),
            '*/v1/gif' => Http::response(['url' => 'https://example.com/public/reachyn/gif/g.gif']),
            '*' => Http::response([], 200),
        ]);
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'carro', 'status' => 'draft']);
        $job = new GenerateVideoJob($d->id, $this->marca->id, '/v1/gif',
            ['prompt' => 'carro', '_quadro' => ['prompt' => 'carro', 'provider' => 'cli-bridge', 'model' => 'agy']],
            'video', 1, 'gif', [], 0, 'image');
        $job->handle(app(UsageService::class));

        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/gif')
            && $r['imageUrl'] === 'https://example.com/public/reachyn/image/q.png'
            && ! isset($r['_quadro']));
        $this->assertSame('https://example.com/public/reachyn/gif/g.gif', $d->fresh()->media[0]['url'] ?? null);
    }
}
