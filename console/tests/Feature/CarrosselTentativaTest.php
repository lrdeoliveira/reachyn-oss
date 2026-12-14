<?php

namespace Tests\Feature;

use App\Jobs\GenerateCarouselSlideJob;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 🎠 A5 (revisão 7) — erro por slide, tentativa por rodada.
 *
 *  (1) Uma resposta ATRASADA de uma rodada antiga não sobrescreve o slide que a rodada nova já
 *      refez (nem marca erro por cima dele).
 *  (2) A capa que falha marca as dependentes como `cancelado`, e a retomada refaz só os slides em
 *      erro (custo = nº de erros), sem tocar nos prontos.
 */
class CarrosselTentativaTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://s3.example.com/public/reachyn/image/';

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
        config([
            'services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x',
            'services.web.compose_token' => 'tok', 'services.web.url' => 'http://web.test',
        ]);
        Storage::fake('media');
    }

    /** @param  array<int,array<string,mixed>>  $estados  mescla por slide (índice 0-based) */
    private function plano(int $n, array $estados = []): Draft
    {
        $slides = [];
        for ($i = 0; $i < $n; $i++) {
            $slides[] = array_merge([
                'index' => $i + 1, 'role' => $i === 0 ? 'capa' : 'hook', 'tag' => '',
                'blocks' => ['Bloco '.($i + 1)], 'accent' => [],
                'image' => ['subject' => 'a red balloon'],
            ], $estados[$i] ?? []);
        }

        return Draft::create([
            'tenant_id' => $this->marca->id, 'keyword' => 'teste',
            'carousel' => ['format' => 'retrato', 'mode' => 'editorial', 'slides' => $slides, 'status' => 'ready'],
        ]);
    }

    private function job(Draft $d, int $i, ?string $attempt, array $rest = []): GenerateCarouselSlideJob
    {
        return new GenerateCarouselSlideJob(
            $d->id, $this->marca->id, $i, ['prompt' => 'x', 'aspect' => '4:5'], 'editorial', 'retrato', 1, null, $rest, $attempt,
        );
    }

    public function test_resposta_atrasada_de_tentativa_antiga_nao_sobrescreve_o_slide_valido(): void
    {
        // O slide 3 foi refeito: a rodada NOVA ('nova') já gravou o resultado bom.
        $d = $this->plano(5, [2 => [
            'status' => 'ready', 'attempt' => 'nova',
            'image_url' => self::URL.'bom-fundo.jpg', 'slide_url' => self::URL.'bom-slide.png',
        ]]);
        Http::fake([
            'engine.test/v1/image' => Http::response(['url' => self::URL.'velho-fundo.jpg']),
            'web.test/api/compose' => Http::response('PNG', 200, ['Content-Type' => 'image/png']),
        ]);

        // A rodada VELHA ('velha') só agora devolve a resposta.
        $this->job($d, 2, 'velha')->handle(app(UsageService::class));

        $slide = $d->fresh()->carousel['slides'][2];
        $this->assertSame(self::URL.'bom-slide.png', $slide['slide_url']);
        $this->assertSame(self::URL.'bom-fundo.jpg', $slide['image_url']);
        $this->assertSame('ready', $slide['status']);
        $this->assertSame('nova', $slide['attempt']);
        // Rodada obsoleta nem chama o motor (a imagem não é paga à toa).
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/v1/image'));
    }

    public function test_falha_atrasada_de_tentativa_antiga_nao_marca_erro_no_slide_novo(): void
    {
        $d = $this->plano(3, [1 => [
            'status' => 'ready', 'attempt' => 'nova',
            'image_url' => self::URL.'bom-fundo.jpg', 'slide_url' => self::URL.'bom-slide.png',
        ]]);

        $this->job($d, 1, 'velha')->failed(new \RuntimeException('timeout'));

        $slide = $d->fresh()->carousel['slides'][1];
        $this->assertSame('ready', $slide['status']);
        $this->assertArrayNotHasKey('error', $slide);
    }

    public function test_gravar_slide_com_tentativa_diferente_devolve_null(): void
    {
        $d = $this->plano(2, [0 => ['status' => 'rendering', 'attempt' => 'atual']]);

        $this->assertNull(GenerateCarouselSlideJob::gravarSlide($d->id, 0, 'a', 'b', false, false, 'outra'));
        $this->assertSame('rendering', $d->fresh()->carousel['slides'][0]['status']);

        $this->assertNotNull(GenerateCarouselSlideJob::gravarSlide($d->id, 0, 'a', 'b', false, false, 'atual'));
        $this->assertSame('ready', $d->fresh()->carousel['slides'][0]['status']);
    }

    public function test_capa_que_falha_marca_as_dependentes_como_canceladas(): void
    {
        $d = $this->plano(4, [
            0 => ['status' => 'rendering', 'attempt' => 'r1'],
            1 => ['status' => 'rendering', 'attempt' => 'r1'],
            2 => ['status' => 'rendering', 'attempt' => 'r1'],
            3 => ['status' => 'rendering', 'attempt' => 'r1'],
        ]);
        Http::fake(['engine.test/v1/image' => Http::response(['error' => 'x'], 503)]);
        $rest = [['index' => 1, 'payload' => []], ['index' => 2, 'payload' => []], ['index' => 3, 'payload' => []]];

        $this->job($d, 0, 'r1', $rest)->handle(app(UsageService::class));

        $slides = $d->fresh()->carousel['slides'];
        $this->assertSame('error', $slides[0]['status']);
        $this->assertArrayNotHasKey('cancelado', $slides[0]);
        foreach ([1, 2, 3] as $i) {
            $this->assertSame('error', $slides[$i]['status']);
            $this->assertTrue($slides[$i]['cancelado']);
        }
    }

    public function test_retomar_refaz_so_os_slides_em_erro_e_grava_a_tentativa(): void
    {
        Queue::fake();
        $d = $this->plano(4, [
            0 => ['status' => 'error', 'error' => 'falhou'],
            1 => ['status' => 'error', 'error' => 'cancelado: ...', 'cancelado' => true],
            2 => ['status' => 'ready', 'image_url' => self::URL.'f.jpg', 'slide_url' => self::URL.'s.png'],
            3 => ['status' => 'error', 'error' => 'cancelado: ...', 'cancelado' => true],
        ]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/carousel-render', ['draftId' => $d->id, 'retomar' => true])
            ->assertOk()->assertJson(['ok' => true, 'slides' => 3]);

        // Capa + 2 dependentes na mesma rodada: UM job (a capa), com os 2 na bagagem.
        Queue::assertPushed(GenerateCarouselSlideJob::class, 1);
        Queue::assertPushed(GenerateCarouselSlideJob::class, fn ($j) => $j->index === 0
            && collect($j->rest)->pluck('index')->all() === [1, 3] && $j->attempt !== null);

        $slides = $d->fresh()->carousel['slides'];
        $this->assertSame('ready', $slides[2]['status']);
        $this->assertArrayNotHasKey('attempt', $slides[2]);
        foreach ([0, 1, 3] as $i) {
            $this->assertSame('rendering', $slides[$i]['status']);
            $this->assertArrayNotHasKey('cancelado', $slides[$i]);
            $this->assertNotEmpty($slides[$i]['attempt']);
        }
    }

    public function test_retomar_slide_interno_com_capa_pronta_enfileira_um_job_por_slide(): void
    {
        Queue::fake();
        $d = $this->plano(4, [
            0 => ['status' => 'ready', 'image_url' => self::URL.'capa.jpg', 'slide_url' => self::URL.'capa.png'],
            2 => ['status' => 'error', 'error' => 'falhou'],
        ]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/carousel-render', ['draftId' => $d->id, 'retomar' => true])
            ->assertOk()->assertJson(['slides' => 1]);

        Queue::assertPushed(GenerateCarouselSlideJob::class, 1);
        Queue::assertPushed(GenerateCarouselSlideJob::class, fn ($j) => $j->index === 2 && $j->rest === []);
    }

    public function test_retomar_sem_erro_e_recusado(): void
    {
        Queue::fake();
        $d = $this->plano(2, [0 => ['status' => 'ready', 'image_url' => 'x'], 1 => ['status' => 'ready']]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/carousel-render', ['draftId' => $d->id, 'retomar' => true])
            ->assertStatus(422);

        Queue::assertNotPushed(GenerateCarouselSlideJob::class);
    }
}
