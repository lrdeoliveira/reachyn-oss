<?php

namespace Tests\Feature;

use App\Jobs\GenerateCarouselPlanJob;
use App\Jobs\GenerateCarouselSlideJob;
use App\Jobs\GenerateCarouselVideoJob;
use App\Jobs\GenerateImageJob;
use App\Jobs\GenerateVideoJob;
use App\Models\CreditTransaction;
use App\Models\Draft;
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
 * Pendência das revisões 8 e 9: os jobs fora da cena estornam pelo id do PRÓPRIO débito
 * (UsageService::ultimoDebito no despacho), não pelo contexto, que só vale com um único candidato.
 * Cada teste faz dois débitos do mesmo tipo e valor no mesmo lote e falha os jobs fora de ordem.
 */
class EstornoComIdExplicitoTest extends TestCase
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

    /** @return array{0:int,1:int} ids de dois débitos de mesmo tipo e valor, no mesmo lote */
    private function doisDebitos(string $tipo, ?int $custo): array
    {
        $usage = app(UsageService::class);
        $t = $this->tenant->fresh();
        $usage->tryConsume($t, $tipo, 1, $custo);
        $a = (int) $usage->ultimoDebito();
        $usage->tryConsume($t, $tipo, 1, $custo);

        return [$a, (int) $usage->ultimoDebito()];
    }

    /** Débito que o estorno mais recente cita. */
    private function citado(): string
    {
        return (string) (CreditTransaction::query()->where('type', 'refund_generation')->latest('id')->first()->meta['estorna_debito'] ?? '');
    }

    private function estornos(): int
    {
        return CreditTransaction::query()->where('type', 'refund_generation')->count();
    }

    public function test_imagem_cada_job_estorna_o_proprio_debito(): void
    {
        [$a, $b] = $this->doisDebitos('image', 20);
        $id = $this->tenant->id;
        (new GenerateImageJob(0, $id, [], 'x', 1, [], 20, null, null, 'natural', 0, $b))->failed(new \RuntimeException('x'));
        $this->assertSame((string) $b, $this->citado());
        (new GenerateImageJob(0, $id, [], 'x', 1, [], 20, null, null, 'natural', 0, $a))->failed(new \RuntimeException('x'));
        $this->assertSame((string) $a, $this->citado());
        $this->assertSame(2, $this->estornos());
    }

    public function test_video_e_efeitos_cada_job_estorna_o_proprio_debito(): void
    {
        [$a, $b] = $this->doisDebitos('short', 40);
        [$fa, $fb] = $this->doisDebitos('effect', 3);
        $id = $this->tenant->id;
        $job = fn (int $d, int $f) => new GenerateVideoJob(0, $id, '/v1/storyvideo', [], 'short', 1, 'historia', [], 40, 'video', 3, null, $d, $f);
        $job($b, $fb)->failed(new \RuntimeException('x'));
        $this->assertSame(
            [(string) $b, (string) $fb],
            CreditTransaction::query()->where('type', 'refund_generation')->orderBy('id')->get()->map(fn ($e) => $e->meta['estorna_debito'] ?? '')->all(),
        );
        $job($a, $fa)->failed(new \RuntimeException('x'));
        $this->assertSame(4, $this->estornos());
        $this->assertSame(2, CreditTransaction::query()->whereIn('meta->estorna_debito', [(string) $a, (string) $fa])->count());
    }

    public function test_musica_cada_job_estorna_o_proprio_debito(): void
    {
        [$a, $b] = $this->doisDebitos('audio', null);
        $id = $this->tenant->id;
        $job = fn (int $d) => new GenerateVideoJob(0, $id, '/v1/music', [], 'audio', 0, 'music', [], null, 'audio', 0, null, $d);
        $job($b)->failed(new \RuntimeException('x'));
        $this->assertSame((string) $b, $this->citado());
        $job($a)->failed(new \RuntimeException('x'));
        $this->assertSame((string) $a, $this->citado());
    }

    public function test_carrossel_plano_slide_e_video_estornam_o_proprio_debito(): void
    {
        $id = $this->tenant->id;
        [$a, $b] = $this->doisDebitos('text', 5);
        (new GenerateCarouselPlanJob(0, $id, [], null, 5, $b))->failed(new \RuntimeException('x'));
        $this->assertSame((string) $b, $this->citado());

        // Slide: a capa e o interno que esperava atrás dela falham juntos, cada um devolve o seu.
        [$capa, $interno, $outro] = [...$this->doisDebitos('image', 20), ...[$this->doisDebitos('image', 20)[0]]];
        (new GenerateCarouselSlideJob(0, $id, 0, [], 'editorial', 'feed', 1, 20, [['index' => 1, 'payload' => [], 'debito' => $interno]], null, $capa))
            ->failed(new \RuntimeException('x'));
        $citados = CreditTransaction::query()->where('type', 'refund_generation')->where('reference_id', 'image')->pluck('meta')->map(fn ($m) => $m['estorna_debito'] ?? '')->all();
        $this->assertEqualsCanonicalizing([(string) $capa, (string) $interno], $citados);
        $this->assertNotContains((string) $outro, $citados);

        [$s1, $s2] = $this->doisDebitos('short', 40);
        [$e1, $e2] = $this->doisDebitos('effect', 2);
        (new GenerateCarouselVideoJob(0, $id, [], [], 40, 2, true, $s2, $e2))->failed(new \RuntimeException('x'));
        $citados = CreditTransaction::query()->where('type', 'refund_generation')->whereIn('reference_id', ['short', 'effect'])->pluck('meta')->map(fn ($m) => $m['estorna_debito'] ?? '')->all();
        $this->assertEqualsCanonicalizing([(string) $s2, (string) $e2], $citados);
        $this->assertNotContains((string) $s1, $citados);
        $this->assertNotContains((string) $e1, $citados);
    }

    public function test_despacho_grava_o_id_do_proprio_debito_no_job(): void
    {
        $this->actingAs($this->dono);
        $this->postJson('/api/studio/music', ['prompt' => 'piano calmo', 'instrumental' => true])->assertOk()->assertJsonStructure(['solicitacao']);
        $debito = (int) CreditTransaction::query()->where('type', 'debit_generation')->where('reference_id', 'audio')->latest('id')->value('id');
        $this->assertGreaterThan(0, $debito);
        Queue::assertPushed(GenerateVideoJob::class, fn ($j) => $j->endpoint === '/v1/music' && $j->debitoId === $debito);
    }

    public function test_solicitacao_da_musica_e_o_op_do_item_do_job(): void
    {
        $this->actingAs($this->dono);
        $res = $this->postJson('/api/studio/music', ['prompt' => 'piano calmo', 'instrumental' => true])->assertOk();
        Queue::assertPushed(GenerateVideoJob::class, fn ($j) => $j->opId === $res->json('solicitacao'));
        $this->assertNotNull(Draft::find($res->json('draftId')));
    }
}
