<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\CenaController;
use App\Jobs\GenerateCenaQuadroJob;
use App\Jobs\GenerateVoxSceneJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🧊 Cena de CARD ANIMADO (roteiro genérico com `motion_dsl`): sem quadro, sem aprovação, sem custo;
 * o clipe vem do /v1/motioncard. No Vox o campo é descartado.
 */
class CenaDeCardTest extends TestCase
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
        foreach ([['vid-teste', 'video', 'teste-video'], ['img-teste', 'image', 'teste-img']] as [$slug, $kind, $mid]) {
            GenModel::updateOrCreate(['slug' => $slug], [
                'display_name' => $slug, 'kind' => $kind, 'provider' => 'cli-bridge', 'provider_model_id' => $mid,
                'subtype' => $kind === 'video' ? 'image_to_video' : 'text_to_image',
                'cost_credits' => 10, 'is_active' => true, 'min_plan' => null, 'capabilities' => [],
            ]);
        }
        Queue::fake();
    }

    private function videosUsados(): int
    {
        return (int) DB::table('usages')->where('tenant_id', $this->tenant->id)->where('kind', 'video')->sum('count');
    }

    private function storyboard(string $style = 'cinematografico'): int
    {
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', [
            'tema' => 'Vendas', 'aspect' => '9:16', 'duration' => '6', 'style' => $style, 'model' => 'vid-teste',
            'beats' => [
                ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door'],
                ['caption' => 'Vendas por ano', 'script' => 'As vendas triplicaram.', 'image_prompt' => 'a chart', 'motion_dsl' => 'grafico3d: 2023 12, 2024 36'],
                ['caption' => 'c', 'script' => 'Terceira frase.', 'image_prompt' => 'a blue door'],
            ],
        ])->assertOk();

        return (int) $r->json('draftId');
    }

    public function test_storyboard_guarda_o_card_fora_do_vox_e_descarta_no_vox(): void
    {
        $id = $this->storyboard();
        $this->assertSame('grafico3d: 2023 12, 2024 36', Draft::find($id)->story['vox']['beats'][1]['motion_dsl']);
        $this->assertArrayNotHasKey('motion_dsl', Draft::find($id)->story['vox']['beats'][0]);

        $vox = $this->storyboard('vox');
        $this->assertArrayNotHasKey('motion_dsl', Draft::find($vox)->story['vox']['beats'][1]);
    }

    public function test_card_nao_tem_quadro_e_animar_renderiza_sem_cobrar(): void
    {
        $id = $this->storyboard();
        $antes = $this->videosUsados();

        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 1])
            ->assertStatus(422)->assertJsonPath('etapa', 'card');

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $id, 'index' => 1])->assertOk();
        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => $j->endpoint === '/v1/motioncard' && $j->weight === 0 && $j->costCredits === 0
            && $j->payload['motion_dsl'] === 'grafico3d: 2023 12, 2024 36' && $j->payload['aspect'] === '9:16' && (float) $j->payload['duration'] === 6.0);
        $this->assertSame($antes, $this->videosUsados());
        $this->assertTrue(isset(Draft::find($id)->story['vox']['beats'][1]['pendente']));
    }

    public function test_gerar_tudo_manda_o_card_direto_e_as_outras_cenas_pelo_quadro(): void
    {
        $id = $this->storyboard();
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-gerar-tudo', ['draftId' => $id])
            ->assertOk()->assertJsonPath('enfileiradas', 3);
        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => $j->index === 1 && $j->endpoint === '/v1/motioncard');
        Queue::assertPushed(GenerateCenaQuadroJob::class, 2);
        Queue::assertNotPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->index === 1);
    }

    public function test_card_conta_como_quadro_pronto_e_aprovado_para_o_piloto(): void
    {
        $id = $this->storyboard();
        $q = CenaController::quadrosDasCenas(Draft::find($id)->story['vox']);
        $this->assertTrue($q[1]['pronto'] && $q[1]['aprovado'] && ! empty($q[1]['card']));
        $this->assertFalse($q[0]['pronto']);
    }

    public function test_trocar_a_diretiva_derruba_o_clipe_do_card(): void
    {
        $id = $this->storyboard();
        $d = Draft::find($id);
        $story = $d->story;
        $story['vox']['beats'][1]['clip_url'] = self::BASE.'/card.mp4';
        $d->update(['story' => $story]);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', [
            'draftId' => $id, 'tema' => 'Vendas', 'aspect' => '9:16', 'duration' => '6', 'style' => 'cinematografico', 'model' => 'vid-teste',
            'beats' => [
                ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door'],
                ['caption' => 'Vendas por ano', 'script' => 'As vendas triplicaram.', 'image_prompt' => 'a chart', 'motion_dsl' => 'grafico3d: 2023 12, 2024 40'],
                ['caption' => 'c', 'script' => 'Terceira frase.', 'image_prompt' => 'a blue door'],
            ],
        ])->assertOk();
        $this->assertArrayNotHasKey('clip_url', Draft::find($id)->story['vox']['beats'][1]);
    }

    public function test_job_do_card_grava_o_clipe_e_falha_sem_estornar(): void
    {
        $id = $this->storyboard();
        Http::fake(['engine.test/v1/motioncard' => Http::response(['url' => self::BASE.'/card.mp4'])]);
        (new GenerateVoxSceneJob($id, $this->tenant->id, 1, ['motion_dsl' => 'grafico3d: 2023 12, 2024 36'], 'video', 0, 0, '/v1/motioncard', 'cinematografico'))
            ->handle(app(UsageService::class));
        $this->assertSame(self::BASE.'/card.mp4', Draft::find($id)->story['vox']['beats'][1]['clip_url']);

        $antes = $this->videosUsados();
        (new GenerateVoxSceneJob($id, $this->tenant->id, 1, [], 'video', 0, 0, '/v1/motioncard', 'cinematografico'))->failed(new \RuntimeException('x'));
        $this->assertSame($antes, $this->videosUsados());
    }
}
