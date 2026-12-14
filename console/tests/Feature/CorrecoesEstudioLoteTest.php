<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\HeygenStudioController;
use App\Jobs\GenerateApresentadorJob;
use App\Jobs\GenerateImageJob;
use App\Models\AnimationProject;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\AnimationFlow;
use App\Services\UsageService;
use App\Support\GenPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Lote de correções do Estúdio (2026-12-12): quadro-teste, A/B de pronúncia, áudio do apresentador, preço HeyGen por segundo, elenco e idioma de voz. */
class CorrecoesEstudioLoteTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'client']);
    }

    // ── 1. quadro-teste ──────────────────────────────────────────────────────
    public function test_testar_estilo_quadro_enfileira_job_com_payload_em_array(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)->postJson('/api/studio/testar-estilo-quadro', [
            'tema' => 'Um farol',
            'aspect' => '16:9',
            'spec' => ['nome' => 'X', 'diretriz_imagem' => 'flat vector', 'paleta' => ['bg' => '#000000', 'primary' => '#111111', 'accent' => '#38bdf8', 'text' => '#ffffff']],
        ])->assertOk()->assertJsonPath('ok', true);

        Queue::assertPushed(GenerateImageJob::class, fn (GenerateImageJob $j) => is_array($j->payload)
            && str_contains($j->payload['prompt'], 'Um farol')
            && $j->payload['aspect'] === '16:9'
            && $j->style === 'teste-estilo' && $j->weight === 1);
    }

    public function test_testar_estilo_quadro_estorna_a_cota_se_o_dispatch_falhar(): void
    {
        $this->mock(UsageService::class, function ($m): void {
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('tryConsume')->once()->andReturn(true);
            $m->shouldReceive('refund')->once();
        });
        Queue::shouldReceive('push')->andThrow(new \RuntimeException('fila fora'));
        $this->actingAs($this->cliente)->postJson('/api/studio/testar-estilo-quadro', [
            'spec' => ['nome' => 'X', 'diretriz_imagem' => 'flat vector', 'paleta' => ['bg' => '#000000', 'primary' => '#111111', 'accent' => '#38bdf8', 'text' => '#ffffff']],
        ])->assertStatus(502)->assertJsonPath('ok', false);
    }

    // ── 2. A/B de pronúncia cobra áudio ─────────────────────────────────────
    public function test_testar_ab_consome_audio_uma_vez_por_rodada(): void
    {
        $this->mock(UsageService::class, function ($m): void {
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('tryConsume')->once()->withArgs(fn ($t, $kind) => $kind === 'audio')->andReturn(true);
            $m->shouldReceive('refund')->never();
        });
        Http::fake(['*/v1/tts' => Http::response(['url' => 'https://s3.example.com/public/a.mp3'])]);
        $this->actingAs($this->cliente)->postJson('/api/pronuncias/testar-ab', ['palavra' => 'Nexusyn'])->assertOk();
    }

    public function test_testar_ab_estorna_se_nenhuma_voz_sair(): void
    {
        $this->mock(UsageService::class, function ($m): void {
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('tryConsume')->once()->andReturn(true);
            $m->shouldReceive('refund')->once()->withArgs(fn ($t, $kind) => $kind === 'audio');
        });
        Http::fake(['*/v1/tts' => Http::response(['error' => 'x'], 500)]);
        $this->actingAs($this->cliente)->postJson('/api/pronuncias/testar-ab', ['palavra' => 'Nexusyn'])->assertOk();
    }

    public function test_testar_ab_sem_cota_recusa_com_402_e_nao_chama_a_voz(): void
    {
        $this->mock(UsageService::class, fn ($m) => $m->shouldReceive('tryConsume')->andReturn(false));
        Http::fake();
        $this->actingAs($this->cliente)->postJson('/api/pronuncias/testar-ab', ['palavra' => 'Nexusyn'])->assertStatus(402);
        Http::assertNothingSent();
    }

    // ── 3. áudio do apresentador ────────────────────────────────────────────
    public function test_apresentador_com_audio_cobra_a_duracao_real_do_audio(): void
    {
        Queue::fake();
        config(['filesystems.disks.media.url' => 'https://s3.example.com/public']);
        Http::fake(['*/probe' => Http::response(['ok' => true, 'duration' => 62.4])]);
        $this->actingAs($this->cliente)->postJson('/api/studio/apresentador', [
            'mode' => 'avatar', 'avatarId' => 'av-1',
            'audioUrl' => 'https://s3.example.com/public/reachyn/audio/fala.mp3',
            'engine' => 'avatar_iv',
        ])->assertStatus(202);

        // 63 s (arredondado pra cima) × US$ do motor × 200
        $esperado = HeygenStudioController::creditosApresentador('avatar_iv', '1080p', 'avatar', 63);
        Queue::assertPushed(GenerateApresentadorJob::class, fn (GenerateApresentadorJob $j) => $j->creditCost === $esperado && $esperado > HeygenStudioController::creditosApresentador('avatar_iv', '1080p', 'avatar', 30));
    }

    public function test_apresentador_recusa_audio_sem_duracao_medida(): void
    {
        Queue::fake();
        config(['filesystems.disks.media.url' => 'https://s3.example.com/public']);
        Http::fake(['*/probe' => Http::response([], 500)]);
        $this->actingAs($this->cliente)->postJson('/api/studio/apresentador', [
            'mode' => 'avatar', 'avatarId' => 'av-1',
            'audioUrl' => 'https://s3.example.com/public/reachyn/audio/fala.mp3',
        ])->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_segundos_estimados_usa_o_maior_entre_roteiro_e_audio(): void
    {
        $c = HeygenStudioController::class;
        $this->assertSame(10, $c::segundosEstimados(str_repeat('a', 122), 4.0));
        $this->assertSame(45, $c::segundosEstimados('oi', 44.2));
        $this->assertSame(30, $c::segundosEstimados(''));
    }

    // ── 4. HeyGen Video 1 por segundo ───────────────────────────────────────
    public function test_preco_do_clipe_heygen_e_proporcional_ao_segundo(): void
    {
        $gm = GenModel::where('slug', 'vid-heygen-video')->firstOrFail();
        $q = GenPayload::quality($gm, '768p');
        $this->assertSame(35, GenPayload::precoClipe($gm, $q, 5));
        $this->assertSame(70, GenPayload::precoClipe($gm, $q, 10));
        $this->assertSame(42, GenPayload::precoClipe($gm, $q, 6));
        $this->assertSame(56, GenPayload::precoClipe($gm, $q, 8));
    }

    // ── 5. elenco do projeto inteiro ────────────────────────────────────────
    public function test_elenco_mantem_voz_entre_cenas_e_nao_repete_entre_personagens(): void
    {
        $heygen = GenModel::where('slug', 'audio-heygen-voice-1')->firstOrFail();
        $p = AnimationProject::withoutGlobalScopes()->create([
            'tenant_id' => $this->marca->id, 'mode' => 'animacao', 'lang' => 'pt-BR', 'title' => 'T', 'script' => 'x',
            'elements' => ['characters' => [['name' => 'Ana'], ['name' => 'Beto']]],
            'storyboard' => [
                ['dialogue' => [['character' => 'Ana', 'line' => 'Oi']]],
                ['dialogue' => [['character' => 'Beto', 'line' => 'Olá'], ['character' => 'Ana', 'line' => 'Tchau']]],
            ],
        ]);
        $flow = app(AnimationFlow::class);
        $mapa = $flow->vozesDoElenco($p, $this->marca, $heygen);
        $this->assertNotSame($mapa['ana'], $mapa['beto']);
        $this->assertSame($mapa, $flow->vozesDoElenco($p->fresh(), $this->marca, $heygen)); // persistido e estável
        $this->assertSame($mapa, $p->fresh()->elements['voz_elenco']['mapa']);
        $idiomas = collect($heygen->capabilities['heygen']['voices'])->pluck('language', 'id');
        $this->assertSame('pt-BR', $idiomas[$mapa['ana']]);
        $this->assertSame('pt-BR', $idiomas[$mapa['beto']]);
    }

    // ── 6. pt-PT fora do pt-BR ──────────────────────────────────────────────
    public function test_filtro_de_idioma_prefere_codigo_completo(): void
    {
        $vs = [['id' => 'a', 'language' => 'pt-BR'], ['id' => 'b', 'language' => 'pt-PT'], ['id' => 'c', 'language' => 'en-GB']];
        $this->assertSame(['a'], array_column(GenPayload::vozesDoIdioma($vs, 'pt-BR'), 'id'));
        $this->assertSame(['a', 'b'], array_column(GenPayload::vozesDoIdioma($vs, 'pt'), 'id')); // sem código exato → prefixo
        $this->assertSame(['c'], array_column(GenPayload::vozesDoIdioma($vs, 'en-GB'), 'id'));
        $this->assertSame(['c'], array_column(GenPayload::vozesDoIdioma($vs, 'en-US'), 'id')); // cai no prefixo

        $operador = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'operator']);
        $res = $this->actingAs($operador)->getJson('/api/studio/voices?lang=pt-BR&audioModel=audio-heygen-voice-1')->assertOk();
        $nomes = array_column($res->json('voices'), 'name');
        $this->assertNotContains('Matilde', $nomes);
        $this->assertNotContains('Duarte', $nomes);
        $this->assertContains('Murilo', $nomes);
    }

    // ── 8. prévias que expiram ──────────────────────────────────────────────
    public function test_migration_zera_previas_de_files2(): void
    {
        $m = GenModel::where('slug', 'audio-heygen-voice-1')->firstOrFail();
        $caps = $m->capabilities;
        $caps['heygen']['voices'][0]['preview_url'] = 'https://files2.heygen.ai/voice-design/previews/x.wav?Expires=1';
        DB::table('gen_models')->where('id', $m->id)->update(['capabilities' => json_encode($caps)]);

        (require database_path('migrations/2026_12_12_090000_zera_previas_heygen_expiradas.php'))->up();

        $vozes = GenModel::find($m->id)->capabilities['heygen']['voices'];
        $this->assertNull($vozes[0]['preview_url']);
        $this->assertSame([], array_filter($vozes, fn ($v) => str_contains((string) ($v['preview_url'] ?? ''), 'files2.heygen.ai')));
        $this->assertStringContainsString('resource2.heygen.ai', (string) $vozes[1]['preview_url']);
    }
}
