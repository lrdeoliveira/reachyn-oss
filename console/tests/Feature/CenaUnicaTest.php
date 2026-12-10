<?php

namespace Tests\Feature;

use App\Jobs\GenerateCenaQuadroJob;
use App\Jobs\GenerateVideoJob;
use App\Jobs\GenerateVoxSceneJob;
use App\Models\Character;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Support\EstiloCatalogo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🎬 GERADOR ÚNICO DE CENA (aba Vídeo): quadro → aprovar → animar, e "Gerar tudo" enfileirando as
 * MESMAS etapas. Cobre o que o pedido do dono exigiu: um só gerador (com refs, trava de identidade
 * e a mesma arte no Vox), checkpoint obrigatório do quadro e pré-voo de crédito do lote.
 */
class CenaUnicaTest extends TestCase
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
            ['vid-mmx-cli', 'video', 'cli-bridge', 'mmx-video', []],
            ['vid-teste', 'video', 'cli-bridge', 'teste-video', []],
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

    /** Salva um storyboard de 2 cenas e devolve o draftId. */
    private function storyboard(array $extra = []): int
    {
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', array_merge([
            'tema' => 'Tema de teste', 'aspect' => '9:16', 'duration' => '5',
            'style' => 'cinematografico', 'model' => 'vid-teste',
            'beats' => [
                ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall', 'sfx' => ''],
                ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall', 'sfx' => ''],
            ],
        ], $extra))->assertOk();

        return (int) $r->json('draftId');
    }

    /** Põe quadro (aprovado ou não) direto no rascunho — sem rodar job. */
    private function comQuadro(int $draftId, int $i, bool $aprovado, ?string $clip = null): void
    {
        $d = Draft::find($draftId);
        $story = $d->story;
        $story['vox']['beats'][$i]['frame_url'] = self::BASE.'/quadro'.$i.'.png';
        $story['vox']['beats'][$i]['frame_ok'] = $aprovado;
        unset($story['vox']['beats'][$i]['pendente']);
        if ($clip) {
            $story['vox']['beats'][$i]['clip_url'] = $clip;
        }
        $d->update(['story' => $story]);
    }

    public function test_animar_sem_quadro_ou_sem_aprovacao_e_recusado_sem_gastar(): void
    {
        $id = $this->storyboard();

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $id, 'index' => 0])
            ->assertStatus(422)->assertJsonPath('etapa', 'quadro');

        $this->comQuadro($id, 0, false);
        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $id, 'index' => 0])
            ->assertStatus(422)->assertJsonPath('etapa', 'aprovar');

        Queue::assertNothingPushed();
    }

    public function test_aprovar_exige_quadro_e_destrava_a_animacao_a_partir_do_quadro(): void
    {
        $id = $this->storyboard();
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-aprovar', ['draftId' => $id, 'index' => 0])->assertStatus(422);

        $this->comQuadro($id, 0, false);
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-aprovar', ['draftId' => $id, 'index' => 0, 'approved' => true])->assertOk();
        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $id, 'index' => 0])->assertOk();

        Queue::assertPushed(GenerateVoxSceneJob::class, function ($job) {
            // genérico: o clipe é i2v DO QUADRO aprovado
            return $job->endpoint === '/v1/video'
                && $job->payload['imageUrl'] === self::BASE.'/quadro0.png'
                && $job->payload['imageUrls'] === [self::BASE.'/quadro0.png'];
        });
    }

    public function test_quadro_generico_leva_refs_trava_de_identidade_e_direcao_do_estilo(): void
    {
        $c = Character::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Mel', 'base_url' => self::BASE.'/mel.png',
            'lock' => 'female golden retriever; pink collar with a gold tag',
        ]);
        $id = $this->storyboard([
            'estilo_id' => 'claymation', 'char_ids' => [$c->id],
            'img_base' => self::BASE.'/cenario.png', 'image_model' => 'img-teste',
        ]);

        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 1])->assertOk();

        Queue::assertPushed(GenerateCenaQuadroJob::class, function ($job) {
            $p = $job->payload;

            return $job->endpoint === '/v1/image'
                && $p['imageUrls'] === [self::BASE.'/cenario.png', self::BASE.'/mel.png']
                && ($p['anchorIdentity'] ?? false) === true
                && str_contains($p['prompt'], 'a blue door')          // a cena certa (índice 1)
                && str_contains($p['prompt'], 'pink collar')          // identity lock POR CENA
                && ($p['persona'] ?? '') === EstiloCatalogo::direcao('claymation', 'image'); // direção do catálogo, resolvida no servidor
        });
    }

    public function test_quadro_vox_usa_o_motor_de_colagem_e_o_clipe_anima_a_mesma_imagem(): void
    {
        // O motor do Vox (vid-mmx-cli) é só do operador desde 2026-12-07 (GenModel::SLUGS_SO_OPERADOR).
        $this->cliente->update(['role' => 'operator']);
        $id = $this->storyboard(['style' => 'vox', 'model' => '', 'duration' => '6']);

        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 0])->assertOk();
        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->endpoint === '/v1/voximage'
            && $j->payload['image_prompt'] === 'a red door in a wall' && $j->animar === null);

        $this->comQuadro($id, 0, true);
        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $id, 'index' => 0])->assertOk();
        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => $j->endpoint === '/v1/voxscene'
            && $j->payload['image_url'] === self::BASE.'/quadro0.png');
    }

    public function test_cena_em_geracao_nao_aceita_segundo_disparo(): void
    {
        $id = $this->storyboard();
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 0])->assertOk();
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 0])->assertStatus(409);
    }

    public function test_gerar_tudo_enfileira_as_mesmas_etapas_e_respeita_quadro_pendente_de_aprovacao(): void
    {
        $id = $this->storyboard();
        // cena 0: quadro gerado e NÃO aprovado → fica de fora; cena 1: sem nada → quadro + animação encadeada
        $this->comQuadro($id, 0, false);

        $r = $this->actingAs($this->cliente)->postJson('/api/studio/cena-gerar-tudo', ['draftId' => $id])->assertOk();
        $this->assertSame(1, $r->json('enfileiradas'));
        $this->assertNotEmpty($r->json('avisos'));

        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => $j->index === 1
            && $j->animar !== null && $j->animar['endpoint'] === '/v1/video');
        Queue::assertNotPushed(GenerateVoxSceneJob::class);
    }

    public function test_gerar_tudo_anima_direto_a_cena_com_quadro_aprovado(): void
    {
        $id = $this->storyboard();
        $this->comQuadro($id, 0, true);
        $this->comQuadro($id, 1, true, self::BASE.'/clipe1.mp4'); // já pronta: fora do lote

        $this->actingAs($this->cliente)->postJson('/api/studio/cena-gerar-tudo', ['draftId' => $id])->assertOk()
            ->assertJsonPath('enfileiradas', 1);
        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => $j->index === 0);
        Queue::assertNotPushed(GenerateCenaQuadroJob::class);
    }

    public function test_gerar_tudo_recusa_antes_de_reservar_quando_o_saldo_nao_cobre_o_lote(): void
    {
        $this->tenant->organization->update(['credit_balance' => 5]);
        $id = $this->storyboard();

        $this->actingAs($this->cliente)->postJson('/api/studio/cena-gerar-tudo', ['draftId' => $id])
            ->assertStatus(402)->assertJsonPath('balance', 5);

        Queue::assertNothingPushed();
        $this->assertSame(5, (int) $this->tenant->organization->fresh()->credit_balance); // nada foi debitado
    }

    public function test_salvar_o_storyboard_mantem_quadro_e_derruba_so_o_que_mudou(): void
    {
        $id = $this->storyboard();
        $this->comQuadro($id, 0, true, self::BASE.'/c0.mp4');
        $this->comQuadro($id, 1, true, self::BASE.'/c1.mp4');

        // cena 0: só a frase muda → quadro/aprovação ficam, clipe cai.
        // cena 1: a ilustração muda → tudo cai.
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', [
            'draftId' => $id, 'style' => 'cinematografico', 'model' => 'vid-teste', 'duration' => '5',
            'beats' => [
                ['caption' => 'a', 'script' => 'Frase nova.', 'image_prompt' => 'a red door in a wall'],
                ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a green door'],
            ],
        ])->assertOk();

        $b = $r->json('vox.beats');
        $this->assertSame(self::BASE.'/quadro0.png', $b[0]['frame_url']);
        $this->assertTrue($b[0]['frame_ok']);
        $this->assertArrayNotHasKey('clip_url', $b[0]);
        $this->assertArrayNotHasKey('frame_url', $b[1]);
        $this->assertArrayNotHasKey('clip_url', $b[1]);
    }

    public function test_vox_virou_item_do_catalogo_de_estilos_no_grupo_formato(): void
    {
        $v = $this->actingAs($this->cliente)->getJson('/api/estilos?kind=video')->assertOk();
        $formato = collect($v->json('grupos'))->firstWhere('familia', 'Formato');
        $this->assertContains('formato-vox', array_column($formato['itens'], 'id'));
        $img = $this->actingAs($this->cliente)->getJson('/api/estilos?kind=image')->json('grupos');
        $this->assertNotContains('Formato', array_column($img, 'familia'));
    }

    public function test_montagem_vox_pede_a_tipografia_animada_do_formato(): void
    {
        Bus::fake();
        $id = $this->storyboard();
        $this->actingAs($this->cliente)->postJson('/api/studio/vox-montar', [
            'draftId' => $id, 'style' => 'vox', 'aspect' => '9:16', 'music' => false,
            'clipUrls' => [self::BASE.'/a.mp4', self::BASE.'/b.mp4'],
            'narration' => true, 'subtitles' => true, 'scripts' => ['Primeira.', 'Segunda.'], 'durations' => [6, 6],
        ])->assertOk();

        Bus::assertDispatched(GenerateVideoJob::class, function ($job) {
            $p = (fn () => $this->payload)->call($job);

            return ($p['subtitleAnim'] ?? null) === 'vox';
        });
    }

    public function test_quadro_vox_pede_a_segunda_arte_e_o_job_grava_as_duas(): void
    {
        $id = $this->storyboard(['style' => 'vox', 'model' => '', 'duration' => '6', 'beats' => [
            ['caption' => 'a', 'script' => 'O preço subiu, e ninguém viu.', 'image_prompt' => 'a red door', 'image_prompt_b' => 'an empty wallet', 'sfx' => ''],
            ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door', 'sfx' => ''],
        ]]);
        $this->actingAs($this->cliente)->postJson('/api/studio/cena-quadro', ['draftId' => $id, 'index' => 0])->assertOk();
        Queue::assertPushed(GenerateCenaQuadroJob::class, fn ($j) => ($j->payload['image_prompt_b'] ?? null) === 'an empty wallet');

        Http::fake(['engine.test/*' => Http::response(['url' => self::BASE.'/a.png', 'url_b' => self::BASE.'/b.png'])]);
        (new GenerateCenaQuadroJob($id, $this->tenant->id, 0, '/v1/voximage', ['image_prompt' => 'x', 'image_prompt_b' => 'y']))->handle();
        $b = Draft::find($id)->story['vox']['beats'][0];
        $this->assertSame(self::BASE.'/a.png', $b['frame_url']);
        $this->assertSame(self::BASE.'/b.png', $b['frame_b_url']);
    }

    public function test_montagem_vox_das_cenas_prontas_usa_o_acabamento_do_formato(): void
    {
        Bus::fake();
        $id = $this->storyboard(['style' => 'vox', 'model' => '', 'duration' => '6']);
        $this->comQuadro($id, 0, true, self::BASE.'/c0.mp4');
        $this->comQuadro($id, 1, true, self::BASE.'/c1.mp4');
        $d = Draft::find($id);
        $story = $d->story;
        $story['vox']['beats'][0]['frame_b_url'] = self::BASE.'/b0.png';
        $d->update(['story' => $story]);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-montar', [
            'draftId' => $id, 'style' => 'vox', 'aspect' => '9:16', 'music' => false,
            'clipUrls' => [self::BASE.'/c0.mp4', self::BASE.'/c1.mp4'], 'narration' => true, 'subtitles' => true,
        ])->assertOk();

        Bus::assertDispatched(GenerateVideoJob::class, function ($job) {
            $p = (fn () => $this->payload)->call($job);

            return $job->endpoint === '/v1/voxassemble' && count($p['cenas']) === 2
                && $p['cenas'][0]['image_b_url'] === self::BASE.'/b0.png' && $p['cenas'][1]['image_b_url'] === ''
                && $p['subtitles'] === true;
        });
    }

    public function test_montagem_leva_capa_e_faixa_do_acervo_ao_engine(): void
    {
        Bus::fake();
        $this->actingAs($this->cliente)->postJson('/api/studio/vox-montar', [
            'aspect' => '9:16', 'music' => false,
            'clipUrls' => [self::BASE.'/a.mp4', self::BASE.'/b.mp4'],
            'coverUrl' => self::BASE.'/capa.jpg', 'coverFirstFrames' => false, 'musicUrl' => self::BASE.'/trilha.mp3',
        ])->assertOk();

        Bus::assertDispatched(GenerateVideoJob::class, function ($job) {
            $p = (fn () => $this->payload)->call($job);

            return $job->endpoint === '/v1/filmassemble' && $p['coverUrl'] === self::BASE.'/capa.jpg'
                && $p['coverFirstFrames'] === false && $p['musicUrl'] === self::BASE.'/trilha.mp3';
        });
    }

    public function test_montagem_sem_capa_nao_manda_campo_e_o_formato_decide(): void
    {
        Bus::fake();
        $this->actingAs($this->cliente)->postJson('/api/studio/vox-montar', [
            'aspect' => '9:16', 'music' => false, 'clipUrls' => [self::BASE.'/a.mp4', self::BASE.'/b.mp4'],
            'coverUrl' => self::BASE.'/capa.png',
        ])->assertOk();

        Bus::assertDispatched(GenerateVideoJob::class, function ($job) {
            $p = (fn () => $this->payload)->call($job);

            return $p['coverUrl'] === self::BASE.'/capa.png' && ! array_key_exists('coverFirstFrames', $p)
                && ! array_key_exists('musicUrl', $p);
        });
    }

    public function test_capa_ou_faixa_de_fora_do_acervo_e_recusada_antes_de_cobrar(): void
    {
        Bus::fake();
        foreach ([
            ['coverUrl' => 'https://evil.test/capa.jpg'],
            ['coverUrl' => self::BASE.'/nao-e-imagem.mp4'],
            ['musicUrl' => self::BASE.'/nao-e-audio.jpg'],
        ] as $extra) {
            $this->actingAs($this->cliente)->postJson('/api/studio/vox-montar', [
                'aspect' => '9:16', 'clipUrls' => [self::BASE.'/a.mp4', self::BASE.'/b.mp4'],
            ] + $extra)->assertStatus(422);
        }
        Bus::assertNotDispatched(GenerateVideoJob::class);
    }
}
