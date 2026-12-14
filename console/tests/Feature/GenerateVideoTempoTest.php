<?php

namespace Tests\Feature;

use App\Jobs\GenerateMeshJob;
use App\Jobs\GenerateVideoJob;
use App\Models\Draft;
use App\Models\Tenant;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * A4 da revisão 7: orçamento de tempo do GenerateVideoJob, original gravada antes do
 * acabamento, retry que só refaz o acabamento, estorno único e duração por etapa.
 */
class GenerateVideoTempoTest extends TestCase
{
    use RefreshDatabase;

    private const ORIG = 'https://s3.example.com/public/reachyn/video/orig.mp4';

    private const ACABADO = 'https://s3.example.com/public/reachyn/video/acabado.mp4';

    private Draft $d;

    private int $tenantId;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.ffmpeg.url' => 'http://ffmpeg.test', 'services.ffmpeg.token' => 'tok']);
        $t = Tenant::factory()->create();
        $this->tenantId = $t->id;
        $this->d = Draft::withoutGlobalScopes()->create(['tenant_id' => $t->id, 'keyword' => 'x', 'media' => []]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function job(array $payload = ['prompt' => 'x'], string $kind = 'video'): GenerateVideoJob
    {
        return new GenerateVideoJob($this->d->id, $this->tenantId, '/v1/video', $payload, 'video', 1, 'realista', [], null, $kind);
    }

    public function test_orcamento_cobre_as_etapas_e_retry_after_fica_acima_do_maior_timeout(): void
    {
        $simples = $this->job();
        $this->assertSame(1300, $simples->timeout);

        $gif = $this->job(['_quadro' => ['prompt' => 'x']]);
        $this->assertGreaterThanOrEqual(600 + 1200, $gif->timeout);

        $musica = $this->job(['_max_seconds' => 30], 'audio');
        $this->assertGreaterThanOrEqual(1200 + 240, $musica->timeout);

        $acab = $this->job(['_acabar' => ['titulos' => []]]);
        $this->assertGreaterThanOrEqual(1200 + 420, $acab->timeout);

        $tudo = $this->job(['_quadro' => [], '_acabar' => ['titulos' => []], '_max_seconds' => 5], 'audio');
        $this->assertSame(GenerateVideoJob::TIMEOUT_MAX, $tudo->timeout);

        $retryAfter = (int) config('queue.connections.database.retry_after');
        foreach ([$simples, $gif, $musica, $acab, $tudo] as $j) {
            $this->assertGreaterThan($j->timeout, $retryAfter);
        }
        $this->assertGreaterThan(GenerateMeshJob::TIMEOUT_TEXTURA, $retryAfter);
        $this->assertStringContainsString('--timeout=2400', file_get_contents(base_path('../docker-compose.yml')));
    }

    public function test_original_fica_gravada_quando_o_acabamento_falha_e_nao_estorna(): void
    {
        Http::fake([
            '*/v1/video' => Http::response(['url' => self::ORIG]),
            'ffmpeg.test/finish-clip' => Http::response(['error' => 'x'], 500),
            '*' => Http::response([], 200),
        ]);
        $usage = Mockery::mock(UsageService::class);
        $usage->shouldNotReceive('refund');

        $this->job(['prompt' => 'x', '_acabar' => ['titulos' => ['itens' => []]]])->handle($usage);

        $m = $this->d->fresh()->media[0];
        $this->assertSame(self::ORIG, $m['url']);
        $this->assertSame(['acabamento'], $m['pendente']);
        $this->assertNotEmpty($m['aviso']);
        Http::assertSentCount(2); // motor 1x + acabamento 1x
    }

    public function test_nova_tentativa_refaz_so_o_acabamento_sem_chamar_o_motor(): void
    {
        Http::fake([
            '*/v1/video' => Http::response(['url' => self::ORIG]),
            'ffmpeg.test/finish-clip' => Http::sequence()
                ->push(['error' => 'x'], 500)
                ->push(['url' => self::ACABADO]),
            '*' => Http::response([], 200),
        ]);
        $usage = Mockery::mock(UsageService::class);
        $usage->shouldNotReceive('refund');
        $job = $this->job(['prompt' => 'x', '_acabar' => ['titulos' => ['itens' => []]]]);

        $job->handle($usage);   // 1ª: acabamento falha
        $job->handle($usage);   // retry: só acabamento

        $m = $this->d->fresh()->media;
        $this->assertCount(1, $m);
        $this->assertSame(self::ACABADO, $m[0]['url']);
        $this->assertArrayNotHasKey('pendente', $m[0]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/video'));
        $motor = Http::recorded(fn ($r) => str_contains($r->url(), '/v1/video'));
        $this->assertCount(1, $motor, 'o motor pago foi chamado só uma vez');
    }

    public function test_retry_sem_item_mas_com_original_guardada_nao_regenera(): void
    {
        Http::fake(['*' => Http::response([], 500)]);
        $job = $this->job();
        Cache::put("video:original:{$job->opId}", self::ORIG, 600);

        $job->handle(Mockery::mock(UsageService::class)->shouldNotReceive('refund')->getMock());

        $this->assertSame(self::ORIG, $this->d->fresh()->media[0]['url']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/v1/video'));
    }

    public function test_um_unico_estorno_mesmo_com_falha_e_failed(): void
    {
        Http::fake(['*/v1/video' => Http::response(['error' => 'invalido'], 400)]);
        $usage = Mockery::mock(UsageService::class);
        $usage->shouldReceive('refund')->once();
        $this->app->instance(UsageService::class, $usage);
        $job = $this->job();

        $job->handle($usage);
        $job->failed(new \RuntimeException('depois'));
        $job->handle($usage);
    }

    public function test_failed_com_original_gravada_mantem_a_midia_e_nao_estorna(): void
    {
        Http::fake([
            '*/v1/video' => Http::response(['url' => self::ORIG]),
            'ffmpeg.test/*' => Http::response([], 500),
        ]);
        $usage = Mockery::mock(UsageService::class);
        $usage->shouldNotReceive('refund');
        $this->app->instance(UsageService::class, $usage);
        $job = $this->job(['prompt' => 'x', '_acabar' => ['titulos' => []]]);
        $job->handle($usage);

        $job->failed(new \RuntimeException('timeout'));

        $this->assertSame(self::ORIG, $this->d->fresh()->media[0]['url']);
        $this->assertNull(Cache::get("draft:media_err:{$this->d->id}"));
    }

    public function test_registra_duracao_de_espera_geracao_e_acabamento(): void
    {
        Carbon::setTestNow('2026-12-13 10:00:00');
        $job = $this->job(['prompt' => 'x', '_acabar' => ['titulos' => []]]);
        Carbon::setTestNow('2026-12-13 10:00:30');  // 30 s na fila

        Http::fake([
            '*/v1/video' => function () {
                Carbon::setTestNow(now()->addSeconds(300));

                return Http::response(['url' => self::ORIG]);
            },
            'ffmpeg.test/finish-clip' => function () {
                Carbon::setTestNow(now()->addSeconds(45));

                return Http::response(['url' => self::ACABADO]);
            },
            '*' => Http::response([], 200),
        ]);

        $job->handle(Mockery::mock(UsageService::class));

        $m = $this->d->fresh()->media[0];
        $this->assertSame(self::ACABADO, $m['url']);
        $this->assertSame(30, $m['tempos']['espera_s']);
        $this->assertSame(300, $m['tempos']['geracao_s']);
        $this->assertSame(45, $m['tempos']['acabamento_s']);
    }

    public function test_acabamento_pula_se_o_orcamento_acabou(): void
    {
        Carbon::setTestNow('2026-12-13 10:00:00');
        $job = $this->job(['prompt' => 'x', '_acabar' => ['titulos' => []]]);
        Http::fake([
            '*/v1/video' => function () use ($job) {
                Carbon::setTestNow(now()->addSeconds($job->timeout - 30)); // sobra < margem

                return Http::response(['url' => self::ORIG]);
            },
            '*' => Http::response(['url' => self::ACABADO]),
        ]);

        $job->handle(Mockery::mock(UsageService::class));

        $m = $this->d->fresh()->media[0];
        $this->assertSame(self::ORIG, $m['url']);
        $this->assertSame(['acabamento'], $m['pendente']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'finish-clip'));
    }
}
