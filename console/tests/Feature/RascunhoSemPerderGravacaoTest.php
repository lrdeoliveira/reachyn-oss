<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\StudioController;
use App\Jobs\GenerateVideoJob;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Varredura de concorrência de 2026-12-13: quem lê o rascunho, espera uma chamada lenta e grava
 * não pode apagar o que outro job ou outra aba gravou nesse tempo. Cada teste simula a gravação
 * alheia NO MEIO da chamada ao motor (pelo Http::fake) e confere que as duas ficam.
 */
class RascunhoSemPerderGravacaoTest extends TestCase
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
        config(['services.engine.url' => 'http://engine.test']);
    }

    /** Outro job anexa uma imagem enquanto o motor responde. */
    private function outroJobAnexa(Draft $d, string $url): void
    {
        DB::table('drafts')->where('id', $d->id)->update(['media' => json_encode(array_merge(
            json_decode((string) DB::table('drafts')->where('id', $d->id)->value('media'), true) ?: [],
            [['id' => 'outro', 'kind' => 'image', 'url' => $url]],
        ))]);
    }

    public function test_video_que_termina_nao_apaga_a_imagem_gravada_durante_a_geracao(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'media' => [['id' => 'antes', 'kind' => 'image', 'url' => 'https://x/antes.png']]]);
        Http::fake(['*/v1/video' => function () use ($d) {
            $this->outroJobAnexa($d, 'https://x/durante.png');

            return Http::response(['url' => 'https://x/video.mp4']);
        }, '*' => Http::response([])]);

        (new GenerateVideoJob($d->id, $this->marca->id, '/v1/video', ['prompt' => 'x'], 'video', 1, 'realista'))->handle(app(\App\Services\UsageService::class));

        $urls = array_column($d->refresh()->media, 'url');
        $this->assertSame(['https://x/antes.png', 'https://x/durante.png', 'https://x/video.mp4'], $urls);
    }

    public function test_texto_de_uma_rede_nao_apaga_o_de_outra_gerado_em_paralelo(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'keyword' => 'tema', 'texts' => ['instagram' => 'antigo']]);
        Http::fake(['*/v1/text' => function () use ($d) {
            // A outra aba (rede LinkedIn) grava enquanto esta espera o motor.
            DB::table('drafts')->where('id', $d->id)->update(['texts' => json_encode(['instagram' => 'antigo', 'linkedin' => 'texto do linkedin'])]);

            return Http::response(['post' => 'texto do x', 'image_prompt' => 'i']);
        }, '*' => Http::response([])]);

        $this->actingAs($this->cliente)->postJson('/api/studio/text', ['draftId' => $d->id, 'platform' => 'x', 'keyword' => 'tema'])->assertOk();

        $this->assertSame(['instagram' => 'antigo', 'linkedin' => 'texto do linkedin', 'x' => 'texto do x'], $d->refresh()->texts);
    }

    public function test_servir_redes_na_midia_final_usa_a_galeria_atual(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'media' => [['id' => 'f', 'kind' => 'video', 'url' => 'https://x/f.mp4', 'platforms' => ['youtube']]]]);
        $this->outroJobAnexa($d, 'https://x/nova.png'); // $d continua com a cópia antiga

        StudioController::servirRedesNaMidiaFinal($d, ['tiktok']);

        $media = $d->refresh()->media;
        $this->assertSame(['https://x/f.mp4', 'https://x/nova.png'], array_column($media, 'url'));
        $this->assertSame(['youtube', 'tiktok'], $media[0]['platforms']);
    }

    public function test_apagar_da_galeria_nao_leva_junto_o_que_chegou_depois(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'media' => [['id' => 'a', 'kind' => 'image', 'url' => 'https://x/a.png'], ['id' => 'b', 'kind' => 'image', 'url' => 'https://x/b.png']]]);
        $ok = false;
        DB::listen(function ($q) use ($d, &$ok) {
            // Logo depois que a rota lê o rascunho, um job anexa uma imagem.
            if (! $ok && str_starts_with(strtolower($q->sql), 'select') && str_contains($q->sql, '"drafts"')) {
                $ok = true;
                $this->outroJobAnexa($d, 'https://x/c.png');
            }
        });

        $this->actingAs($this->cliente)->deleteJson('/api/media/item', ['draft_id' => $d->id, 'id' => 'a'])->assertOk();

        $this->assertTrue($ok);
        $this->assertSame(['https://x/b.png', 'https://x/c.png'], array_column($d->refresh()->media, 'url'));
    }
}
