<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PrevizController;
use App\Http\Middleware\EnsureSubscribed;
use App\Jobs\GenerateVideoReferenciaJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use App\Support\PrevizPrompt;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🎬 Prévia em blocos (2026-12-11): o plano numérico vai ao Blender; nomes e textos ficam só no
 * prompt de 7 partes que acompanha o vídeo de referência.
 */
class PrevizTest extends TestCase
{
    use RefreshDatabase;

    private User $cliente;

    private User $operador;

    private const PLANO = [
        'duracao' => 6, 'aspecto' => '16:9', 'cenario' => 'rua',
        'atores' => [
            ['cor' => 'laranja', 'altura' => 1.75, 'acao' => 'corre', 'de' => [0, -6], 'para' => [0, 14], 'inicio' => 0, 'fim' => 5],
            ['cor' => 'branco', 'altura' => 1.2, 'acao' => 'parado', 'de' => [2, 2]],
        ],
        'objetos' => [['forma' => 'caixa', 'cor' => 'amarelo', 'tamanho' => 0.3, 'pos' => [2, 2.3, 1]]],
        'veiculos' => [['tipo' => 'carro', 'de' => [3, -30], 'para' => [3, 20], 'inicio' => 1, 'fim' => 6]],
        'camera' => ['movimento' => 'tracking', 'alvo' => '1'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureSubscribed::class);
        $t = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $t->id, 'organization_id' => $t->organization_id, 'role' => 'client']);
        $this->operador = User::factory()->create(['tenant_id' => $t->id, 'organization_id' => $t->organization_id, 'role' => 'operator']);
    }

    public function test_renderiza_e_devolve_video_prompt_de_7_partes_e_guarda_na_galeria(): void
    {
        Http::fake(['*/v1/mesh/render' => Http::response(['files' => [['name' => 'previz.mp4', 'mime' => 'video/mp4', 'url' => 'https://s3.example.com/p.mp4']]])]);

        $r = $this->actingAs($this->cliente)->postJson('/api/previz', [
            'plano' => self::PLANO,
            'nomes' => ['atores' => ['Ana', 'Leo'], 'objetos' => ['a lantern'], 'veiculos' => ['the black SUV']],
            'eventos' => [['segundo' => 3, 'texto' => 'Ana looks back over her shoulder.']],
            'visual' => 'Dawn, wet asphalt, engine roar.',
        ])->assertOk();

        $p = $r->json('prompt');
        $this->assertStringStartsWith('Generate a new film whose camera and motion follow video 1 exactly.', $p);
        $this->assertStringContainsString('The block with the orange-topped head is Ana, as in image 1.', $p);
        $this->assertStringContainsString('white-topped head is Leo, as in image 2', $p);
        $this->assertStringContainsString('The flat yellow box is a lantern.', $p);
        $this->assertStringContainsString('the black SUV, as in image 3', $p);
        $this->assertStringContainsString('as in image 4', $p); // o cenário
        $this->assertStringContainsString('Ana is 1.75 m tall.', $p);
        $this->assertStringContainsString('The camera tracks alongside the subject', $p);
        $this->assertStringContainsString('0-5s: Ana runs.', $p);
        $this->assertStringContainsString('At 3s: Ana looks back', $p);
        $this->assertStringContainsString('Dawn, wet asphalt', $p);
        $this->assertStringEndsWith('no color-coding is visible.', $p);
        $this->assertStringNotContainsString(' edit', strtolower($p));
        $this->assertSame([], $r->json('avisos')); // 20 m em 5 s = 4 m/s: corrida plausível
        $this->assertSame('https://s3.example.com/p.mp4', $r->json('video'));

        // Só o plano numérico foi ao Blender: nenhum nome nem texto livre.
        Http::assertSent(function (HttpRequest $req) {
            $corpo = json_encode($req->data());

            return str_contains($req->url(), '/v1/mesh/render') && $req['receita'] === 'previz'
                && ! str_contains($corpo, 'Ana') && ! str_contains($corpo, 'Dawn');
        });
        $this->assertSame(1, Draft::withoutGlobalScopes()->where('keyword', 'like', 'prévia 3d%')->count());
    }

    public function test_avisa_velocidade_irreal(): void
    {
        $plano = self::PLANO;
        $plano['atores'][0]['acao'] = 'anda';
        $plano['atores'][0]['fim'] = 1; // 20 m em 1 s andando
        $plano['veiculos'][0]['fim'] = 2; // 50 m em 1 s
        $out = PrevizPrompt::montar($plano, [], [], '');
        $this->assertCount(2, $out['avisos']);
        $this->assertStringContainsString('20.0 m/s', $out['avisos'][0]);
    }

    public function test_recusa_movimento_de_camera_desconhecido(): void
    {
        Http::fake();
        $plano = self::PLANO;
        $plano['camera']['movimento'] = 'import os';
        $this->actingAs($this->cliente)->postJson('/api/previz', ['plano' => $plano])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_sem_login_nao_renderiza(): void
    {
        Http::fake();
        $this->postJson('/api/previz', ['plano' => self::PLANO])->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_falha_do_render_vira_erro_claro(): void
    {
        Http::fake(['*/v1/mesh/render' => Http::response(['error' => 'bridge caiu'], 502)]);
        $this->actingAs($this->cliente)->postJson('/api/previz', ['plano' => self::PLANO])
            ->assertStatus(502)->assertJsonPath('ok', false);
    }

    // ── Vídeo final pela Higgsfield (Seedance 2.5 reference-to-video) ─────────────────────────

    private const MIDIA = 'https://media.example.com/reachyn';

    private function pedidoFinal(array $extra = []): array
    {
        return array_merge([
            'video' => self::MIDIA.'/mesh3d/previz.mp4',
            'prompt' => 'Generate a new film whose camera and motion follow video 1 exactly. The block with the orange-topped head is Ana, as in image 1.',
            'imagens' => [self::MIDIA.'/img/ana.png'],
            'duracao' => 5, 'aspecto' => '9:16', 'resolucao' => '720p',
        ], $extra);
    }

    private function ligarModelo(bool $ativo = true): void
    {
        config(['filesystems.disks.media.url' => self::MIDIA]);
        GenModel::whereIn('slug', array_keys(PrevizController::MODELOS_FINAL))->update(['is_active' => $ativo]);
    }

    public function test_final_desligado_enquanto_o_modelo_nao_esta_ativo(): void
    {
        Queue::fake();
        $this->ligarModelo(false);
        $this->actingAs($this->operador)->getJson('/api/previz/final')->assertOk()->assertJsonPath('disponivel', false);
        $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal())->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_final_cobra_pelo_segundo_gerado_e_manda_previa_e_fichas_na_ordem(): void
    {
        Queue::fake();
        $this->ligarModelo();
        $info = $this->actingAs($this->operador)->getJson('/api/previz/final')->assertOk()
            ->assertJsonPath('disponivel', true)->assertJsonPath('padrao', 'vid-higgsfield-seedance-20');
        $sd25 = collect($info->json('modelos'))->firstWhere('slug', 'vid-higgsfield-seedance-25');
        $this->assertSame(65.28, collect($sd25['faixas'])->firstWhere('key', '720p')['creditosPorSegundo']);

        $r = $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal(['modelo' => 'vid-higgsfield-seedance-25']))->assertStatus(202);
        $this->assertSame(327, $r->json('creditos')); // 0,3264 × 5 s × 200 = 326,4 → 327
        Queue::assertPushed(GenerateVideoReferenciaJob::class, function (GenerateVideoReferenciaJob $j) {
            return $j->payload['model'] === 'bytedance/seedance-2.5'
                && $j->payload['videoUrls'] === [self::MIDIA.'/mesh3d/previz.mp4']
                && $j->payload['imageUrls'] === [self::MIDIA.'/img/ana.png']
                && $j->payload['resolution'] === '720p' && $j->payload['duration'] === '5'
                && $j->creditCost === 327;
        });
        $this->actingAs($this->operador)->getJson('/api/previz/final/'.$r->json('jobId'))->assertOk()->assertJsonPath('status', 'queued');
        $this->assertSame(139, PrevizController::creditosFinal('480p', 5, 'vid-higgsfield-seedance-25')); // 0,1387 × 5 × 200 = 138,7
        $this->assertSame(100, PrevizController::creditosFinal('480p', 5)); // padrão Seedance 2.0: 0,0991 × 5 × 200 = 99,1
        // 4 s não serve: o modelo recusou a referência de 4,0 s em produção (2026-12-11).
        $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal(['duracao' => 4]))->assertStatus(422);
    }

    public function test_cada_modelo_tem_preco_e_limites_proprios(): void
    {
        Queue::fake();
        $this->ligarModelo();
        // Kling Omni: modo std/pro, até 10 s e 4 fichas. Pedido de 12 s cobra e manda 10 s.
        $fichas = array_map(fn ($n) => self::MIDIA."/img/f{$n}.png", range(1, 6));
        $r = $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal([
            'modelo' => 'vid-higgsfield-kling-omni', 'resolucao' => 'std', 'duracao' => 12, 'imagens' => $fichas,
        ]))->assertStatus(202);
        $this->assertSame(189, $r->json('creditos')); // 0,0945 × 10 × 200
        Queue::assertPushed(GenerateVideoReferenciaJob::class, fn ($j) => $j->payload['model'] === 'kling-video/omni'
            && $j->payload['resolution'] === 'std' && $j->payload['duration'] === '10' && count($j->payload['imageUrls']) === 4);

        $this->assertSame(130, PrevizController::creditosFinal('2k', 5, 'vid-higgsfield-minimax-h3'));
        // Faixa que o modelo não tem e modelo fora da lista: recusa sem cobrar.
        $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal(['modelo' => 'vid-higgsfield-kling-omni', 'resolucao' => '480p']))->assertStatus(422);
        $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal(['modelo' => 'vid-higgsfield-wan-3']))->assertStatus(422);
    }

    public function test_prompt_perde_so_as_citacoes_de_imagem_sem_ficha(): void
    {
        $p = 'Ana, as in image 1. The car is the SUV, as in image 2; its yellow end. Slabs are the location, as in image 3.';
        $this->assertSame('Ana, as in image 1. The car is the SUV; its yellow end. Slabs are the location.', PrevizController::semImagemSobrando($p, 1));
        $this->assertSame($p, PrevizController::semImagemSobrando($p, 3));
    }

    public function test_final_e_so_do_operador_saldo_pre_pago(): void
    {
        Queue::fake();
        $this->ligarModelo();
        $this->actingAs($this->cliente)->getJson('/api/previz/final')->assertOk()->assertJsonPath('disponivel', false);
        $this->actingAs($this->cliente)->postJson('/api/previz/final', $this->pedidoFinal())->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_final_recusa_midia_de_fora(): void
    {
        Queue::fake();
        $this->ligarModelo();
        $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal(['video' => 'https://evil.example.org/x.mp4']))->assertStatus(422);
        $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal(['imagens' => ['https://evil.example.org/a.png']]))->assertStatus(422);
        $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal(['resolucao' => '1080p']))->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_job_guarda_na_galeria_ou_estorna(): void
    {
        $t = $this->operador->tenant;
        Http::fake(['*/v1/video/referencia' => Http::sequence()
            ->push(['url' => self::MIDIA.'/video/final.mp4'])
            ->push(['error' => 'falhou'], 502)]);

        (new GenerateVideoReferenciaJob('j-ok', $t->id, $this->operador->id, ['model' => 'bytedance/seedance-2.5'], 327, 'Seedance 2.5'))->handle(app(UsageService::class));
        $st = Cache::get(GenerateVideoReferenciaJob::cacheKey('j-ok'));
        $this->assertSame('done', $st['status']);
        $this->assertSame(1, Draft::withoutGlobalScopes()->where('keyword', 'filme da prévia 3d')->count());

        $usage = $this->mock(UsageService::class);
        $usage->shouldReceive('refund')->once()->withArgs(fn ($tt, $k, $w, $c) => $k === 'video' && $c === 327);
        (new GenerateVideoReferenciaJob('j-erro', $t->id, $this->operador->id, ['model' => 'bytedance/seedance-2.5'], 327, 'Seedance 2.5'))->handle($usage);
        $this->assertSame('failed', Cache::get(GenerateVideoReferenciaJob::cacheKey('j-erro'))['status']);
    }

    public function test_final_estorna_se_o_dispatch_lancar(): void
    {
        $this->ligarModelo();
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new \RuntimeException('fila fora'));
        $usage = $this->mock(UsageService::class);
        $usage->shouldReceive('ultimoDebito')->andReturn(null);
        $usage->shouldReceive('tryConsume')->once()->andReturn(true);
        $usage->shouldReceive('refund')->once()->withArgs(fn ($tt, $k, $w, $c) => $k === 'video' && $c === 100);

        $r = $this->actingAs($this->operador)->postJson('/api/previz/final', $this->pedidoFinal(['resolucao' => '480p']))->assertStatus(503);
        $this->assertStringNotContainsString('fila fora', $r->getContent());
    }

    public function test_job_com_falha_na_galeria_nao_estorna_e_guarda_a_url(): void
    {
        $t = $this->operador->tenant;
        Http::fake(['*/v1/video/referencia' => Http::response(['url' => self::MIDIA.'/video/final.mp4'])]);
        Draft::creating(fn () => throw new \RuntimeException('banco caiu'));
        $usage = $this->mock(UsageService::class);
        $usage->shouldReceive('refund')->never();
        try {
            (new GenerateVideoReferenciaJob('j-galeria', $t->id, $this->operador->id, ['model' => 'x'], 327, 'Seedance 2.5'))->handle($usage);
        } finally {
            Draft::flushEventListeners();
        }
        $st = Cache::get(GenerateVideoReferenciaJob::cacheKey('j-galeria'));
        $this->assertSame('done', $st['status']);
        $this->assertSame(self::MIDIA.'/video/final.mp4', $st['url']);
        $this->assertNull($st['draftId']);
    }

    public function test_render_tem_semaforo_global_e_libera_o_slot(): void
    {
        Http::fake(['*/v1/mesh/render' => Http::sequence()
            ->push(['files' => [['name' => 'p.mp4', 'mime' => 'video/mp4', 'url' => 'https://s3.example.com/p.mp4']]])
            ->push('x', 500)]);
        $presos = [];
        for ($i = 0; $i < PrevizController::PREVIZ_SLOTS; $i++) {
            $presos[$i] = Cache::lock("previz:slot:{$i}", 60);
            $this->assertTrue($presos[$i]->get());
        }
        $this->actingAs($this->cliente)->postJson('/api/previz', ['plano' => self::PLANO])
            ->assertStatus(429)->assertJsonPath('ok', false);
        Http::assertNothingSent();

        $presos[0]->release(); // abriu uma vaga: renderiza e devolve o slot
        $this->actingAs($this->cliente)->postJson('/api/previz', ['plano' => self::PLANO])->assertOk();
        $l = Cache::lock('previz:slot:0', 5);
        $this->assertTrue($l->get(), 'o slot precisa ser liberado após o render');
        $l->release();

        // Falha do engine também libera.
        $this->actingAs($this->cliente)->postJson('/api/previz', ['plano' => self::PLANO])->assertStatus(502);
        $l = Cache::lock('previz:slot:0', 5);
        $this->assertTrue($l->get());
    }
}
