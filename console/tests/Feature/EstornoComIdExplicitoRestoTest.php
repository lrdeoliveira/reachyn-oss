<?php

namespace Tests\Feature;

use App\Jobs\AnimationAssembleJob;
use App\Jobs\AnimationSceneJob;
use App\Jobs\AssembleFilmJob;
use App\Jobs\GenerateCharacterJob;
use App\Jobs\GenerateElementJob;
use App\Jobs\GenerateModelSheetJob;
use App\Jobs\GenerateScenarioJob;
use App\Jobs\GenerateStoryJob;
use App\Models\AnimationProject;
use App\Models\Character;
use App\Models\CreditTransaction;
use App\Models\Element;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Scenario;
use App\Models\Scene;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\AnimationFlow;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Segunda leva do estorno com id explícito (revisão 10): o que ainda caía no fallback pelo contexto
 * (história, personagem, folha de modelo, animação, montagem do filme, elenco da história e os estornos
 * SÍNCRONOS dos controllers). Cada teste faz dois débitos do mesmo tipo e valor e falha os jobs fora de
 * ordem: cada estorno tem de citar o SEU débito. O varredor que impede a regressão é
 * EstornosSemIdGuardaTest.
 */
class EstornoComIdExplicitoRestoTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $dono;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        $org = Organization::factory()->paying('studio', 100000)->create();
        $this->tenant = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $this->dono = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $org->id, 'role' => 'operator']);
    }

    /** @return array{0:int,1:int} ids de dois débitos de mesmo tipo, peso e valor */
    private function doisDebitos(string $tipo, ?int $custo, int $peso = 1): array
    {
        $usage = app(UsageService::class);
        $t = $this->tenant->fresh();
        $usage->tryConsume($t, $tipo, $peso, $custo);
        $a = (int) $usage->ultimoDebito();
        $usage->tryConsume($t, $tipo, $peso, $custo);

        return [$a, (int) $usage->ultimoDebito()];
    }

    /** Débitos citados pelos estornos do tipo, na ordem em que foram gravados. */
    private function citados(string $tipo): array
    {
        return CreditTransaction::query()->where('type', 'refund_generation')->where('reference_id', $tipo)->orderBy('id')->get()
            ->map(fn ($e) => (string) ($e->meta['estorna_debito'] ?? ''))->all();
    }

    public function test_historia_cada_job_estorna_o_proprio_debito_do_roteiro(): void
    {
        [$a, $b] = $this->doisDebitos('text', 5);
        $id = $this->tenant->id;
        $job = fn (int $d) => new GenerateStoryJob(0, $id, 'tema', 'x', 'y', 'pt-BR', 0, '', null, null, 5, '', $d);
        $job($b)->failed(new \RuntimeException('x'));
        $job($a)->failed(new \RuntimeException('x'));
        $this->assertSame([(string) $b, (string) $a], $this->citados('text'));
    }

    public function test_personagem_cada_job_estorna_o_proprio_debito(): void
    {
        [$a, $b] = $this->doisDebitos('image', 20);
        $id = $this->tenant->id;
        $job = fn (string $task, int $d) => new GenerateCharacterJob(0, $id, $task, [], 1, 20, null, null, null, $d);
        $job('base', $b)->failed(new \RuntimeException('x'));
        $job('edit', $a)->failed(new \RuntimeException('x'));
        $this->assertSame([(string) $b, (string) $a], $this->citados('image'));
    }

    public function test_folha_de_modelo_estorna_os_shots_que_falharam_no_debito_unico_da_reserva(): void
    {
        [$a, $b] = $this->doisDebitos('image', 9, 3); // reserva de 3 shots, 27 créditos cada
        $id = $this->tenant->id;
        $refund = function (int $d, int $falhos) use ($id) {
            $job = new GenerateModelSheetJob(0, $id, null, 'pt-BR', null, 1, 9, '', $d);
            $m = new \ReflectionMethod($job, 'refundFailed');
            $m->invoke($job, app(UsageService::class), $falhos);
        };
        $refund($b, 1);
        $refund($a, 2);
        $this->assertSame([(string) $b, (string) $a], $this->citados('image'));
        $valores = CreditTransaction::query()->where('type', 'refund_generation')->orderBy('id')->pluck('delta')->map(fn ($v) => abs((int) $v))->all();
        $this->assertSame([9, 18], $valores); // devolução PARCIAL: só os shots que falharam
    }

    public function test_cena_da_animacao_estorna_video_e_audio_nos_proprios_debitos(): void
    {
        [$va, $vb] = $this->doisDebitos('video', 60);
        [$aa, $ab] = $this->doisDebitos('audio', 1, 2);
        $p = AnimationProject::factory()->create(['tenant_id' => $this->tenant->id, 'storyboard' => [['video_status' => 'generating'], ['video_status' => 'generating']]]);
        $job = fn (int $i, int $v, int $au) => new AnimationSceneJob($p->id, $this->tenant->id, $i, [['text' => 'oi']], [], 1, 60, 2, '', null, null, $v, $au);
        $job(1, $vb, $ab)->failed(new \RuntimeException('x'));
        $job(0, $va, $aa)->failed(new \RuntimeException('x'));
        $this->assertSame([(string) $vb, (string) $va], $this->citados('video'));
        $this->assertSame([(string) $ab, (string) $aa], $this->citados('audio'));
    }

    public function test_montagem_da_animacao_estorna_short_e_efeitos_nos_proprios_debitos(): void
    {
        [$sa, $sb] = $this->doisDebitos('short', 440);
        [$ea, $eb] = $this->doisDebitos('effect', 3);
        $id = $this->tenant->id;
        $job = fn (int $s, int $e) => new AnimationAssembleJob(0, $id, [], '/v1/filmassemble', null, 3, [], 'animacao', $s, $e);
        $job($sb, $eb)->failed(new \RuntimeException('x'));
        $job($sa, $ea)->failed(new \RuntimeException('x'));
        $this->assertSame([(string) $sb, (string) $sa], $this->citados('short'));
        $this->assertSame([(string) $eb, (string) $ea], $this->citados('effect'));
    }

    public function test_montagem_do_filme_estorna_short_e_efeitos_nos_proprios_debitos(): void
    {
        [$sa, $sb] = $this->doisDebitos('short', 440);
        [$ea, $eb] = $this->doisDebitos('effect', 1);
        $id = $this->tenant->id;
        $job = fn (int $s, int $e) => new AssembleFilmJob(0, [], $id, 1, [], $s, $e);
        $job($sb, $eb)->failed(new \RuntimeException('x'));
        $job($sa, $ea)->failed(new \RuntimeException('x'));
        $this->assertSame([(string) $sb, (string) $sa], $this->citados('short'));
        $this->assertSame([(string) $eb, (string) $ea], $this->citados('effect'));
    }

    public function test_despacho_da_montagem_da_animacao_grava_os_ids_no_job(): void
    {
        $p = AnimationProject::factory()->create(['tenant_id' => $this->tenant->id, 'storyboard' => [['video_url' => 'https://x.test/a.mp4']]]);
        $this->assertNull(app(AnimationFlow::class)->dispatchAssemble($p, $this->tenant->fresh(), ['ambiencePrompt' => 'chuva']));
        $short = (int) CreditTransaction::query()->where('type', 'debit_generation')->where('reference_id', 'short')->value('id');
        $fx = (int) CreditTransaction::query()->where('type', 'debit_generation')->where('reference_id', 'effect')->value('id');
        $this->assertGreaterThan(0, $short);
        $this->assertGreaterThan(0, $fx);
        Queue::assertPushed(AnimationAssembleJob::class, fn ($j) => $j->debitoId === $short && $j->debitoEfeito === $fx);
    }

    public function test_elenco_da_historia_despacha_cada_job_com_o_proprio_debito(): void
    {
        Bus::fake();
        GenModel::updateOrCreate(['slug' => 'img-ultra'], [
            'display_name' => 'Ultra', 'kind' => 'image', 'subtype' => 'text_to_image', 'provider' => 'kie',
            'provider_model_id' => 'seedream/4.5-text-to-image', 'cost_credits' => 9, 'is_active' => true, 'min_plan' => null,
        ]);
        $m = $this->tenant->id;
        $p = Project::create(['tenant_id' => $m, 'name' => 'Historia', 'image_style' => 'aquarela']);
        $c1 = Character::create(['tenant_id' => $m, 'name' => 'Mel', 'description' => 'dachshund']);
        $c2 = Character::create(['tenant_id' => $m, 'name' => 'Rex', 'description' => 'pastor']);
        $s = Scenario::create(['tenant_id' => $m, 'name' => 'Feira', 'description' => 'feira de rua']);
        $e = Element::create(['tenant_id' => $m, 'name' => 'Coleira', 'categoria' => 'prop', 'description' => 'coleira vermelha']);
        Scene::create(['tenant_id' => $m, 'project_id' => $p->id, 'ordem' => 1, 'character_ids' => [$c1->id, $c2->id], 'scenario_id' => $s->id, 'element_ids' => [$e->id]]);

        $this->actingAs($this->dono)->postJson("/api/projects/{$p->id}/cast", [])->assertOk();

        $debitos = CreditTransaction::query()->where('type', 'debit_generation')->where('reference_id', 'image')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertCount(4, $debitos);
        $despachados = [];
        foreach ([GenerateCharacterJob::class, GenerateScenarioJob::class, GenerateElementJob::class] as $classe) {
            Bus::assertDispatched($classe, function ($j) use (&$despachados) {
                $despachados[] = $j->debitoId;

                return true;
            });
        }
        $this->assertEqualsCanonicalizing($debitos, $despachados); // um id por job, nenhum repetido nem nulo
    }

    public function test_estorno_sincrono_do_controller_cita_o_debito_de_cada_tentativa(): void
    {
        $this->actingAs($this->dono);
        // O engine não devolve URL: cada variação falha e devolve o crédito do SEU débito.
        $this->postJson('/api/studio/image-variations', ['prompt' => 'um gato', 'count' => 2])->assertStatus(502);
        $debitos = CreditTransaction::query()->where('type', 'debit_generation')->where('reference_id', 'image')->orderBy('id')->pluck('id')->map(fn ($v) => (string) $v)->all();
        $this->assertCount(2, $debitos);
        $this->assertSame($debitos, $this->citados('image'));
    }
}
