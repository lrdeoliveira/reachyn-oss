<?php

namespace Tests\Feature;

use App\Jobs\GenerateCenaQuadroJob;
use App\Jobs\GenerateVoxSceneJob;
use App\Models\Character;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🎞️ Vídeo → Filme com QUADRO INICIAL e QUADRO FINAL por cena: o clipe gera o movimento entre os dois.
 * Cobre (a) o payload do quadro com fim, (b) a continuidade que reaproveita o final anterior sem gerar,
 * (c) o animar que só manda o quadro final ao motor com a capability `last_frame`, (d) a preservação do
 * `frame_fim_url` ao salvar o storyboard.
 */
class CenaQuadroFimTest extends TestCase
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
            ['vid-com-fim', 'video', 'minimax', 'MiniMax-H3', ['last_frame' => true]],
            ['vid-sem-fim', 'video', 'cli-bridge', 'teste-video', []],
            ['img-teste', 'image', 'cli-bridge', 'teste-img', ['refs' => true, 'refs_max' => 3]],
        ] as [$slug, $kind, $prov, $mid, $caps]) {
            GenModel::updateOrCreate(['slug' => $slug], [
                'display_name' => $slug, 'kind' => $kind, 'provider' => $prov, 'provider_model_id' => $mid,
                'subtype' => $kind === 'video' ? 'image_to_video' : 'text_to_image',
                'cost_credits' => 10, 'is_active' => true, 'min_plan' => null, 'capabilities' => $caps,
            ]);
        }
        Queue::fake();
    }

    /** Storyboard genérico de 2 cenas, cada uma com início e fim. */
    private function storyboard(array $extra = []): int
    {
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', array_merge([
            'tema' => 'Tema de teste', 'aspect' => '9:16', 'duration' => '5',
            'style' => 'cinematografico', 'model' => 'vid-com-fim', 'image_model' => 'img-teste',
            'beats' => [
                ['caption' => 'a', 'script' => 'Ela abre a porta.', 'image_prompt' => 'a woman holding a closed red door', 'image_prompt_fim' => 'the same woman, the red door now wide open', 'sfx' => ''],
                ['caption' => 'b', 'script' => 'Ela entra na sala.', 'image_prompt' => 'a woman at the open door', 'image_prompt_fim' => 'the same woman standing inside the room', 'sfx' => ''],
            ],
        ], $extra))->assertOk();

        return (int) $r->json('draftId');
    }

    private function beat(int $draftId, int $i): array
    {
        return Draft::find($draftId)->story['vox']['beats'][$i];
    }

    /** Põe campos direto no beat (sem rodar job). */
    private function poe(int $draftId, int $i, array $campos): void
    {
        $d = Draft::find($draftId);
        $story = $d->story;
        $story['vox']['beats'][$i] = array_merge($story['vox']['beats'][$i], $campos);
        $d->update(['story' => $story]);
    }

    // ───────────── (a) payload do quadro com fim ─────────────

    public function test_quadro_com_fim_reserva_duas_imagens_e_leva_o_prompt_do_fim_com_a_trava_de_identidade(): void
    {
        $c = Character::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Ana', 'base_url' => self::BASE.'/ana.png',
            'lock' => 'woman with a short black bob and a yellow raincoat',
        ]);
        $id = $this->storyboard(['char_ids' => [$c->id], 'img_base' => self::BASE.'/sala.png']);

        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 0])->assertOk();

        Queue::assertPushed(GenerateCenaQuadroJob::class, function ($j) {
            $f = $j->fim;

            return $j->endpoint === '/v1/image' && $j->imagens === 2 && $j->inicialUrl === null
                && str_contains($j->payload['prompt'], 'closed red door')
                && $f !== null
                && str_contains($f['payload']['prompt'], 'now wide open')
                && str_contains($f['payload']['prompt'], 'yellow raincoat')   // trava de identidade também no fim
                && str_contains($f['payload']['prompt'], 'SAME shot')         // ancora o fim no inicial
                && $f['refs_extra'] === [self::BASE.'/sala.png', self::BASE.'/ana.png']
                && $f['refs_max'] === 3;
        });
    }

    public function test_job_gera_inicial_e_final_com_o_inicial_como_referencia_e_grava_o_par(): void
    {
        $id = $this->storyboard();
        Http::fake(['engine.test/*' => Http::sequence()->push(['url' => self::BASE.'/ini.png'])->push(['url' => self::BASE.'/fim.png'])]);

        $fim = ['payload' => ['prompt' => 'o fim', 'aspect' => '9:16'], 'refs_extra' => [self::BASE.'/ana.png'], 'refs_max' => 3];
        (new GenerateCenaQuadroJob($id, $this->tenant->id, 0, '/v1/image', ['prompt' => 'o inicio'], 'img-teste', 10, null, $fim, null, 2))->handle();

        $enviadas = Http::recorded()->map(fn ($par) => $par[0]);
        $this->assertCount(2, $enviadas);
        $this->assertSame([self::BASE.'/ini.png', self::BASE.'/ana.png'], $enviadas[1]['imageUrls']); // inicial PRIMEIRO
        $b = $this->beat($id, 0);
        $this->assertSame(self::BASE.'/ini.png', $b['frame_url']);
        $this->assertSame(self::BASE.'/fim.png', $b['frame_fim_url']);
        $this->assertFalse($b['frame_ok']);
        $this->assertArrayNotHasKey('frame_encadeado', $b);
    }

    public function test_se_o_quadro_final_falha_nada_e_gravado_e_as_duas_imagens_sao_estornadas(): void
    {
        $id = $this->storyboard();
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 0])->assertOk();
        $saldoDepois = (int) $this->tenant->organization->fresh()->credit_balance;

        Http::fake(['engine.test/*' => Http::sequence()->push(['url' => self::BASE.'/ini.png'])->push(['error' => 'recusado'], 422)]);
        $fim = ['payload' => ['prompt' => 'o fim'], 'refs_extra' => [], 'refs_max' => 3];
        (new GenerateCenaQuadroJob($id, $this->tenant->id, 0, '/v1/image', ['prompt' => 'o inicio'], 'img-teste', 10, null, $fim, null, 2))->handle();

        $b = $this->beat($id, 0);
        $this->assertArrayNotHasKey('frame_url', $b);
        $this->assertArrayNotHasKey('frame_fim_url', $b);
        $this->assertArrayNotHasKey('pendente', $b);
        $this->assertSame($saldoDepois + 20, (int) $this->tenant->organization->fresh()->credit_balance, 'estornou as 2 imagens reservadas');
    }

    // ───────────── (b) continuidade: o final da anterior vira o início, sem gerar ─────────────

    public function test_encadear_reaproveita_o_final_anterior_e_gera_so_uma_imagem(): void
    {
        $id = $this->storyboard();
        $this->poe($id, 0, ['frame_url' => self::BASE.'/ini0.png', 'frame_fim_url' => self::BASE.'/fim0.png', 'frame_ok' => true]);

        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 1])->assertOk();
        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->index === 1
            && $j->imagens === 1 && $j->inicialUrl === self::BASE.'/fim0.png' && $j->encadeado === true);

        Http::fake(['engine.test/*' => Http::response(['url' => self::BASE.'/fim1.png'])]);
        $fim = ['payload' => ['prompt' => 'o fim'], 'refs_extra' => [], 'refs_max' => 3];
        (new GenerateCenaQuadroJob($id, $this->tenant->id, 1, '/v1/image', ['prompt' => 'x'], 'img-teste', 10, null, $fim, self::BASE.'/fim0.png', 1, [], true))->handle();

        Http::assertSentCount(1); // só o final foi gerado
        $b = $this->beat($id, 1);
        $this->assertSame(self::BASE.'/fim0.png', $b['frame_url']);
        $this->assertSame(self::BASE.'/fim1.png', $b['frame_fim_url']);
        $this->assertTrue($b['frame_encadeado']);
    }

    public function test_encadear_sem_final_da_anterior_pede_a_anterior_primeiro_e_desligado_gera_o_par_proprio(): void
    {
        $id = $this->storyboard();
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 1])
            ->assertStatus(422)->assertJsonPath('etapa', 'anterior');
        Queue::assertNothingPushed();

        $off = $this->storyboard(['encadear' => false]);
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $off, 'index' => 1])->assertOk();
        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->draftId === $off && $j->imagens === 2 && $j->inicialUrl === null);
    }

    public function test_gerar_tudo_encadeia_em_ordem_e_o_preflight_conta_as_imagens_certas(): void
    {
        $id = $this->storyboard();
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/cena-gerar-tudo', ['draftId' => $id])->assertOk();
        $this->assertSame(2, $r->json('enfileiradas'));
        // clipe 10+10; cena 0 = inicial+final (2×10); cena 1 = só o final (1×10)  → 10+10+20+10
        $this->assertSame(50, $r->json('custo_estimado'));

        // UM job de quadro (a cabeça da cadeia) com a cena 1 esperando atrás dele
        Queue::assertPushed(GenerateCenaQuadroJob::class, 1);
        Queue::assertPushed(GenerateCenaQuadroJob::class, function ($j) {
            return $j->index === 0 && $j->imagens === 2 && count($j->depois) === 1
                && $j->depois[0]['index'] === 1 && $j->depois[0]['imagens'] === 1 && $j->depois[0]['encadeado'] === true
                && $j->animar['endpoint'] === '/v1/filmclip';
        });

        // quando a cabeça termina, ela dispara a seguinte COM o final que acabou de gerar
        Http::fake(['engine.test/*' => Http::sequence()->push(['url' => self::BASE.'/ini0.png'])->push(['url' => self::BASE.'/fim0.png'])]);
        $cabeca = null;
        Queue::assertPushed(GenerateCenaQuadroJob::class, function ($j) use (&$cabeca) {
            $cabeca = $j;

            return true;
        });
        $cabeca->handle();

        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->index === 1 && $j->inicialUrl === self::BASE.'/fim0.png' && $j->depois === []);
        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => $j->index === 0 && $j->endpoint === '/v1/filmclip'
            && $j->payload['imageUrl'] === self::BASE.'/ini0.png' && $j->payload['endImageUrl'] === self::BASE.'/fim0.png');
    }

    public function test_refazer_o_quadro_da_anterior_ressincroniza_o_inicio_da_cena_que_continua_dela(): void
    {
        $id = $this->storyboard();
        $this->poe($id, 0, ['frame_url' => self::BASE.'/ini0.png', 'frame_fim_url' => self::BASE.'/fim0.png', 'frame_ok' => true]);
        $this->poe($id, 1, ['frame_url' => self::BASE.'/fim0.png', 'frame_fim_url' => self::BASE.'/fim1.png', 'frame_ok' => true, 'frame_encadeado' => true, 'clip_url' => self::BASE.'/c1.mp4']);

        Http::fake(['engine.test/*' => Http::sequence()->push(['url' => self::BASE.'/ini0b.png'])->push(['url' => self::BASE.'/fim0b.png'])]);
        $fim = ['payload' => ['prompt' => 'o fim'], 'refs_extra' => [], 'refs_max' => 3];
        (new GenerateCenaQuadroJob($id, $this->tenant->id, 0, '/v1/image', ['prompt' => 'x'], 'img-teste', 10, null, $fim, null, 2))->handle();

        $b = $this->beat($id, 1);
        $this->assertSame(self::BASE.'/fim0b.png', $b['frame_url']);
        $this->assertFalse($b['frame_ok']);
        $this->assertArrayNotHasKey('clip_url', $b);
    }

    // ───────────── (c) animar: quadro final só com a capability ─────────────

    public function test_animar_manda_o_quadro_final_so_quando_o_motor_tem_a_capability(): void
    {
        $id = $this->storyboard();
        $this->poe($id, 0, ['frame_url' => self::BASE.'/ini0.png', 'frame_fim_url' => self::BASE.'/fim0.png', 'frame_ok' => true]);
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $id, 'index' => 0])->assertOk();
        $this->assertSame([], $r->json('avisos'));
        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => $j->endpoint === '/v1/filmclip'
            && $j->payload['imageUrl'] === self::BASE.'/ini0.png' && $j->payload['endImageUrl'] === self::BASE.'/fim0.png'
            && isset($j->payload['transicao']) && $j->payload['gen_lines']['video']['provider'] === 'minimax');

        // motor SEM last_frame: a cena é de quadro único — anima só do inicial pelo caminho de
        // sempre, sem aviso (não há par a perder).
        Queue::fake();
        $sem = $this->storyboard(['model' => 'vid-sem-fim']);
        $this->poe($sem, 0, ['frame_url' => self::BASE.'/ini0.png', 'frame_fim_url' => self::BASE.'/fim0.png', 'frame_ok' => true]);
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $sem, 'index' => 0])->assertOk();
        $this->assertSame([], (array) $r->json('avisos'));
        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => $j->endpoint === '/v1/video'
            && ! isset($j->payload['endImageUrl']) && $j->payload['imageUrl'] === self::BASE.'/ini0.png');
    }

    public function test_animar_sem_o_quadro_final_pede_para_refazer_o_quadro(): void
    {
        $id = $this->storyboard();
        $this->poe($id, 0, ['frame_url' => self::BASE.'/ini0.png', 'frame_ok' => true]);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $id, 'index' => 0])
            ->assertStatus(422)->assertJsonPath('etapa', 'quadro');
        $this->poe($id, 0, ['frame_ok' => false]);
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-aprovar', ['draftId' => $id, 'index' => 0, 'approved' => true])
            ->assertStatus(422); // a aprovação é do PAR: sem o final gerado não aprova
        Queue::assertNothingPushed();
    }

    public function test_job_do_clipe_escreve_o_movimento_pelo_transition_e_manda_o_par_ao_filmclip(): void
    {
        $id = $this->storyboard();
        Http::fake([
            'engine.test/v1/transition' => Http::response(['prompt' => 'Slow push-in as the door swings open.']),
            'engine.test/v1/filmclip' => Http::response(['url' => self::BASE.'/clipe0.mp4']),
        ]);
        $payload = [
            'prompt' => '', 'duration' => '5', 'aspect' => '9:16', 'imageUrl' => self::BASE.'/ini0.png', 'endImageUrl' => self::BASE.'/fim0.png',
            'transicao' => ['contexto' => 'Ela abre a porta.', 'reserva' => 'reserva'],
        ];
        (new GenerateVoxSceneJob($id, $this->tenant->id, 0, $payload, 'video', 1, 10, '/v1/filmclip', 'cinematografico'))->handle($this->app->make(UsageService::class));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/transition')
            && $r['imageUrl'] === self::BASE.'/ini0.png' && $r['endImageUrl'] === self::BASE.'/fim0.png' && $r['hint'] === 'Ela abre a porta.');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/filmclip')
            && $r['prompt'] === 'Slow push-in as the door swings open.' && $r['endImageUrl'] === self::BASE.'/fim0.png' && ! isset($r['transicao']));
        $this->assertSame(self::BASE.'/clipe0.mp4', $this->beat($id, 0)['clip_url']);
    }

    // ───────────── (d) preservação do frame_fim_url ─────────────

    public function test_salvar_o_storyboard_mantem_o_quadro_final_so_se_o_prompt_do_fim_nao_mudou(): void
    {
        $id = $this->storyboard();
        foreach ([0, 1] as $i) {
            $this->poe($id, $i, ['frame_url' => self::BASE."/ini$i.png", 'frame_fim_url' => self::BASE."/fim$i.png", 'frame_ok' => true, 'clip_url' => self::BASE."/c$i.mp4"]);
        }

        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', [
            'draftId' => $id, 'style' => 'cinematografico', 'model' => 'vid-com-fim', 'duration' => '5',
            'beats' => [
                // cena 0: nada mudou → o par inteiro fica
                ['caption' => 'a', 'script' => 'Ela abre a porta.', 'image_prompt' => 'a woman holding a closed red door', 'image_prompt_fim' => 'the same woman, the red door now wide open'],
                // cena 1: só o fim mudou → o inicial fica, o final cai, a aprovação do par e o clipe caem
                ['caption' => 'b', 'script' => 'Ela entra na sala.', 'image_prompt' => 'a woman at the open door', 'image_prompt_fim' => 'the woman sitting on a sofa'],
            ],
        ])->assertOk();

        $b = $r->json('vox.beats');
        $this->assertSame(self::BASE.'/fim0.png', $b[0]['frame_fim_url']);
        $this->assertTrue($b[0]['frame_ok']);
        $this->assertSame(self::BASE.'/c0.mp4', $b[0]['clip_url']);
        $this->assertSame(self::BASE.'/ini1.png', $b[1]['frame_url']);
        $this->assertArrayNotHasKey('frame_fim_url', $b[1]);
        $this->assertFalse($b[1]['frame_ok']);
        $this->assertArrayNotHasKey('clip_url', $b[1]);
        $this->assertSame('the woman sitting on a sofa', $b[1]['image_prompt_fim']); // a allowlist deixa o campo passar
    }

    public function test_cena_que_continua_da_anterior_perde_a_aprovacao_quando_o_final_anterior_cai(): void
    {
        $id = $this->storyboard();
        $this->poe($id, 0, ['frame_url' => self::BASE.'/ini0.png', 'frame_fim_url' => self::BASE.'/fim0.png', 'frame_ok' => true]);
        $this->poe($id, 1, ['frame_url' => self::BASE.'/fim0.png', 'frame_fim_url' => self::BASE.'/fim1.png', 'frame_ok' => true, 'frame_encadeado' => true, 'clip_url' => self::BASE.'/c1.mp4']);

        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', [
            'draftId' => $id, 'style' => 'cinematografico', 'model' => 'vid-com-fim', 'duration' => '5',
            'beats' => [
                ['caption' => 'a', 'script' => 'Ela abre a porta.', 'image_prompt' => 'a woman holding a closed red door', 'image_prompt_fim' => 'outro final'],
                ['caption' => 'b', 'script' => 'Ela entra na sala.', 'image_prompt' => 'a woman at the open door', 'image_prompt_fim' => 'the same woman standing inside the room'],
            ],
        ])->assertOk();

        $b = $r->json('vox.beats');
        $this->assertArrayNotHasKey('frame_fim_url', $b[0]);
        $this->assertFalse($b[1]['frame_ok']);                      // o início dela era o final que caiu
        $this->assertArrayNotHasKey('clip_url', $b[1]);
        $this->assertSame(self::BASE.'/fim0.png', $b[1]['frame_url']); // a imagem fica; refazer a anterior ressincroniza
    }

    // ───────────── catálogo ─────────────

    public function test_migracao_marca_last_frame_no_h3_sem_ativar_o_motor(): void
    {
        $antes = (bool) DB::table('gen_models')->where('slug', 'vid-api-h3')->value('is_active');
        $m = GenModel::where('slug', 'vid-api-h3')->firstOrFail();

        $this->assertTrue($m->capabilities['last_frame']);
        $this->assertTrue($m->aceitaQuadroFinal());
        $this->assertFalse($antes, 'a flag descreve o motor; ativar depende do teste real pago');
        $this->assertSame(['Text to Video', 'Image to Video'], $m->capabilities['task_types'], 'o resto das capabilities ficou intacto');
        $hailuo = GenModel::updateOrCreate(['slug' => 'vid-simples'], [
            'display_name' => 'Hailuo 2.3', 'kind' => 'video', 'provider' => 'minimax', 'provider_model_id' => 'MiniMax-Hailuo-2.3',
            'cost_credits' => 30, 'is_active' => true, 'capabilities' => ['task_types' => ['Image to Video']],
        ]);
        $this->assertFalse($hailuo->aceitaQuadroFinal(), 'Hailuo 2.3 não aceita último quadro');
    }

    public function test_motor_sem_quadro_final_nao_gera_nem_cobra_o_fim(): void
    {
        $id = $this->storyboard(['model' => 'vid-sem-fim']);
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 0])->assertOk();
        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->fim === null && $j->imagens === 1);
    }
}
