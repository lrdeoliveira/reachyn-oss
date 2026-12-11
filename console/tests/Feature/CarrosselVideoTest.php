<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\StudioController;
use App\Jobs\GenerateCarouselVideoJob;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 🎠🎬 VÍDEO DO CARROSSEL — o que a geral de 2026-12-11 achou e isto trava:
 *
 *  (1) A CAPA ENTRA INTEIRA no primeiro quadro. Revelada em camadas, o vídeo abria 2,5 s só com o
 *      chapéu, sem a manchete.
 *  (2) VÍDEO MUDO LÊ MAIS RÁPIDO. O ritmo de locução (3,6 palavras/s) deixava 9 slides com 83 s.
 *  (3) ARTE-TOTAL NÃO VIRA VÍDEO. Ali o texto já está na imagem; recompor escreveria duas vezes.
 */
class CarrosselVideoTest extends TestCase
{
    use RefreshDatabase;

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
        config(['services.web.compose_token' => 'tok', 'services.web.url' => 'http://web.test']);
        Storage::fake('media');
    }

    private function carrossel(string $modo = 'editorial'): Draft
    {
        $fundo = fn (int $n) => "https://s3.example.com/public/reachyn/image/f{$n}.jpg";

        return Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'carrossel', 'carousel' => [
            'status' => 'ready', 'mode' => $modo, 'format' => 'retrato', 'tone' => 'light',
            'slides' => [
                ['index' => 1, 'role' => 'capa', 'blocks' => ['Chapéu curto', 'A manchete da capa'], 'status' => 'ready', 'image_url' => $fundo(1)],
                ['index' => 2, 'role' => 'hook', 'blocks' => ['A âncora do gancho', 'O contexto do gancho'], 'status' => 'ready', 'image_url' => $fundo(2)],
            ],
        ]]);
    }

    public function test_a_capa_entra_inteira_no_primeiro_quadro(): void
    {
        $compostos = [];
        Http::fake(['web.test/api/compose' => function ($req) use (&$compostos) {
            $compostos[] = $req['slide'];

            return Http::response('PNG', 200, ['Content-Type' => 'image/png']);
        }]);
        $d = $this->carrossel();

        $job = new GenerateCarouselVideoJob($d->id, $this->marca->id, [], [], 40, 0, false);
        $m = new \ReflectionMethod($job, 'montarQuadros');
        $beats = $m->invoke($job, $d, $this->marca);

        // capa = 1 quadro com os 2 blocos visíveis; gancho = 2 quadros (revelado em camadas)
        $this->assertCount(3, $beats);
        $this->assertSame('capa', $compostos[0]['role']);
        $this->assertSame(2, $compostos[0]['reveal']);
        $this->assertSame([1, 2], [$compostos[1]['reveal'], $compostos[2]['reveal']]);
        $this->assertSame('', $beats[0]['script']); // sem narração, nada a falar
    }

    public function test_video_mudo_le_mais_rapido_que_o_narrado(): void
    {
        $bloco = 'Muitas equipes aceleram as entregas com IA, só que passaram a revisar menos o que entra em produção.';

        $narrado = StudioController::carrosselDuracaoBloco($bloco, 'hook', false);
        $mudo = StudioController::carrosselDuracaoBloco($bloco, 'hook', false, false);

        $this->assertLessThan($narrado, $mudo);
        $this->assertGreaterThanOrEqual(1.6, StudioController::carrosselDuracaoBloco('Oi', 'hook', false, false));
        $this->assertLessThanOrEqual(6.0, StudioController::carrosselDuracaoBloco(str_repeat('palavra ', 80), 'hook', false, false));
    }

    public function test_arte_total_nao_vira_video(): void
    {
        Queue::fake();
        $d = $this->carrossel('arte-total');

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/carousel-video', ['draftId' => $d->id])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        Queue::assertNothingPushed();
    }
}
