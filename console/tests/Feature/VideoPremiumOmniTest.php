<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Vídeo PREMIUM com áudio nativo pelo Gemini Omni 1.2 Flash (2026-12-10).
 *
 * O Veo 3.1 preview saiu do ar em 22/10/2026. O que estes testes travam:
 *  - a migration cria o vid-google-omni INATIVO, com o preço por duração da doc oficial;
 *  - inativo, o premium recusa ANTES de cobrar (antes cobrava e estornava a cada clique);
 *  - ativo, o botão ⭐ (premium=true sem modelo) e a escolha explícita do modelo vão pra
 *    /v1/veo com o model id e a duração, cobrando 76 (5 s) ou 146 (10 s) créditos;
 *  - o catálogo do web só lista o modelo quando ativo, com a marca `premium`.
 */
class VideoPremiumOmniTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tenant $tenant;

    /** @var list<?int> custos passados ao tryConsume */
    private array $cobrado = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'organization_id' => $this->tenant->organization_id,
            'role' => 'client',
        ]);
        $this->mock(UsageService::class, function ($m) {
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('tryConsume')->andReturnUsing(function ($t, $kind, $weight, $cost = null) {
                $this->cobrado[] = $cost;

                return true;
            });
            $m->shouldReceive('refund');
            $m->shouldReceive('weightFor')->andReturn(10);
        });
    }

    private function omni(): GenModel
    {
        return GenModel::where('slug', GenModel::PREMIUM_VIDEO)->firstOrFail();
    }

    private function ligar(): void
    {
        $this->omni()->update(['is_active' => true]);
    }

    private function draft(): Draft
    {
        return Draft::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'keyword' => 'raposa no outono']);
    }

    private function jobDisparado(): GenerateVideoJob
    {
        $achado = null;
        Queue::assertPushed(GenerateVideoJob::class, function (GenerateVideoJob $job) use (&$achado) {
            $achado = $job;

            return true;
        });

        return $achado;
    }

    public function test_migration_cria_o_modelo_inativo_com_preco_por_duracao(): void
    {
        $m = $this->omni();

        $this->assertFalse((bool) $m->is_active);
        $this->assertSame('google', $m->provider);
        $this->assertSame('gemini-omni-1.2-flash', $m->provider_model_id);
        $this->assertTrue((bool) $m->capabilities['veo']);
        // US$0,069504/s (5.792 tokens/s × US$12/1M) + folga de US$0,03, a US$0,005 por crédito.
        $q = $m->capabilities['google']['qualities'][0];
        $this->assertSame(76, $q['p5']);
        $this->assertSame(146, $q['p10']);
        $this->assertSame(146, (int) $m->cost_credits);
        $this->assertSame(725040, (int) $m->cost_basis_micro);
        $this->assertSame([5, 10], $m->duracoes());
    }

    public function test_inativo_o_premium_recusa_sem_cobrar_e_sem_job(): void
    {
        Queue::fake();
        $d = $this->draft();

        $this->actingAs($this->user)->postJson('/api/studio/media', [
            'draftId' => $d->id, 'kind' => 'video', 'premium' => true, 'prompt' => 'raposa',
        ])->assertStatus(422)->assertJsonPath('ok', false);

        Queue::assertNothingPushed();
        $this->assertSame([], $this->cobrado);
    }

    public function test_inativo_o_modelo_nao_aparece_no_catalogo_do_web(): void
    {
        $slugs = collect($this->actingAs($this->user)->getJson('/api/gen-models?kind=video')->assertOk()->json('data'))->pluck('slug');

        $this->assertNotContains(GenModel::PREMIUM_VIDEO, $slugs);
    }

    public function test_ativo_aparece_no_catalogo_marcado_como_premium(): void
    {
        $this->ligar();

        $item = collect($this->actingAs($this->user)->getJson('/api/gen-models?kind=video')->assertOk()->json('data'))
            ->firstWhere('slug', GenModel::PREMIUM_VIDEO);

        $this->assertNotNull($item);
        $this->assertTrue($item['premium']);
        $this->assertSame(76, $item['qualities'][0]['p5']);
        $this->assertSame(146, $item['qualities'][0]['p10']);
    }

    public function test_botao_premium_sem_modelo_vai_pro_omni_com_5s_e_76_creditos(): void
    {
        $this->ligar();
        Queue::fake();
        $d = $this->draft();

        $this->actingAs($this->user)->postJson('/api/studio/media', [
            'draftId' => $d->id, 'kind' => 'video', 'premium' => true, 'prompt' => 'raposa', 'duration' => '5',
        ])->assertOk()->assertJsonPath('ok', true);

        $job = $this->jobDisparado();
        $this->assertSame('/v1/veo', $job->endpoint);
        $this->assertSame('veo', $job->usageKind);
        $this->assertSame('gemini-omni-1.2-flash', $job->payload['model']);
        $this->assertSame(5, $job->payload['duration']);
        $this->assertSame(76, $job->costCredits);
        $this->assertSame([76], $this->cobrado);
        $this->assertSame($this->omni()->display_name, $job->modelName);
    }

    public function test_escolha_explicita_de_10s_cobra_146(): void
    {
        $this->ligar();
        Queue::fake();
        $d = $this->draft();

        $this->actingAs($this->user)->postJson('/api/studio/media', [
            'draftId' => $d->id, 'kind' => 'video', 'model' => GenModel::PREMIUM_VIDEO, 'prompt' => 'raposa', 'duration' => '10',
        ])->assertOk();

        $job = $this->jobDisparado();
        $this->assertSame('/v1/veo', $job->endpoint);
        $this->assertSame(10, $job->payload['duration']);
        $this->assertSame(146, $job->costCredits);
        $this->assertSame([146], $this->cobrado);
    }

    public function test_rota_veo_inativa_recusa_sem_chamar_o_engine(): void
    {
        Http::fake();
        $d = $this->draft();

        $this->actingAs($this->user)->postJson('/api/studio/veo', ['draftId' => $d->id])
            ->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame([], $this->cobrado);
    }

    public function test_rota_veo_ativa_manda_o_model_id_e_cobra_5s(): void
    {
        $this->ligar();
        Http::fake(['*' => Http::response(['url' => 'https://s3.example.com/public/reachyn/veo/x.mp4'])]);
        $d = $this->draft();

        $this->actingAs($this->user)->postJson('/api/studio/veo', ['draftId' => $d->id])->assertOk();

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/veo')
            && $req['model'] === 'gemini-omni-1.2-flash'
            && $req['duration'] === 5);
        $this->assertSame([76], $this->cobrado);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
