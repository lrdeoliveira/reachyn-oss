<?php

namespace Tests\Feature;

use App\Jobs\LimparGravacaoJob;
use App\Models\Draft;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** ✂️ Limpar gravação: corte bruto de um vídeo da Galeria pela transcrição. */
class LimparGravacaoTest extends TestCase
{
    use RefreshDatabase;

    private const VIDEO = 'https://s3.exemplo.test/public/reachyn/uploads/video_1.mp4';

    private Tenant $marca;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'client']);
        config([
            'filesystems.disks.media.url' => 'https://s3.exemplo.test/public',
            'services.engine.url' => 'http://engine.test',
            'services.ffmpeg.url' => 'http://ffmpeg.test',
        ]);
    }

    private function rascunho(): Draft
    {
        return Draft::factory()->create(['tenant_id' => $this->marca->id, 'media' => [['id' => 'm1', 'kind' => 'video', 'url' => self::VIDEO, 'duration' => 10.0]]]);
    }

    private function consumoDeTexto(): int
    {
        return (int) DB::table('usages')->where('tenant_id', $this->marca->id)->where('kind', 'text')->sum('count');
    }

    /** @param  list<array{0: string, 1: float, 2: float}>  $ps */
    private function transcricao(array $ps): void
    {
        Http::fake(['engine.test/v1/transcribe' => Http::response(['words' => array_map(fn ($p) => ['text' => $p[0], 'start' => $p[1], 'end' => $p[2]], $ps)])]);
    }

    public function test_planeja_cobra_e_enfileira_o_corte(): void
    {
        Queue::fake();
        $d = $this->rascunho();
        $this->transcricao([['Oi', 1.0, 1.3], ['gente', 1.4, 1.8], ['hoje', 5.0, 5.3], ['tem', 5.4, 5.7]]);

        $this->actingAs($this->cliente)->postJson('/api/acabamento/limpar-gravacao', ['url' => self::VIDEO, 'draft_id' => $d->id])
            ->assertOk()->assertJson(['ok' => true, 'pendente' => true, 'trechos' => 2]);

        Queue::assertPushed(LimparGravacaoJob::class, fn ($j) => $j->draftId === $d->id && $j->trechos === [[0.88, 1.98], [4.88, 5.88]]);
        $this->assertGreaterThan(0, $this->consumoDeTexto());
    }

    public function test_video_ja_limpo_nao_cobra_nem_enfileira(): void
    {
        Queue::fake();
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'media' => [['id' => 'm1', 'kind' => 'video', 'url' => self::VIDEO, 'duration' => 1.2]]]);
        $this->transcricao([['Oi', 0.1, 0.5], ['gente', 0.6, 1.0]]);

        $this->actingAs($this->cliente)->postJson('/api/acabamento/limpar-gravacao', ['url' => self::VIDEO, 'draft_id' => $d->id])->assertStatus(422);

        Queue::assertNothingPushed();
        $this->assertSame(0, $this->consumoDeTexto());
    }

    public function test_video_de_outra_marca_e_recusado_sem_chamar_o_engine(): void
    {
        Queue::fake();
        Http::fake();
        $outra = Tenant::factory()->create();
        $d = Draft::factory()->create(['tenant_id' => $outra->id, 'media' => [['id' => 'm1', 'kind' => 'video', 'url' => self::VIDEO]]]);

        $this->actingAs($this->cliente)->postJson('/api/acabamento/limpar-gravacao', ['url' => self::VIDEO, 'draft_id' => $d->id])->assertStatus(422);

        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_job_poe_o_video_limpo_na_galeria_e_mantem_o_original(): void
    {
        $d = $this->rascunho();
        Http::fake(['ffmpeg.test/keep-segments' => Http::response(['url' => 'https://s3.exemplo.test/public/reachyn/video/limpo.mp4', 'duration' => 6.5])]);

        (new LimparGravacaoJob($d->id, $this->marca->id, self::VIDEO, [[0.88, 1.98], [4.88, 5.88]]))->handle();

        $media = Draft::withoutGlobalScopes()->find($d->id)->media;
        $this->assertCount(2, $media);
        $this->assertSame(self::VIDEO, $media[0]['url']);
        $this->assertSame('corte-bruto', $media[1]['origem']);
        Http::assertSent(fn ($r) => $r['segments'] === [[0.88, 1.98], [4.88, 5.88]]);
    }

    public function test_job_que_falha_nao_mexe_na_galeria(): void
    {
        $d = $this->rascunho();
        Http::fake(['ffmpeg.test/*' => Http::response(['error' => 'x'], 500)]);

        (new LimparGravacaoJob($d->id, $this->marca->id, self::VIDEO, [[0.0, 1.0]]))->handle();

        $this->assertCount(1, Draft::withoutGlobalScopes()->find($d->id)->media);
    }
}
