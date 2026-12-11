<?php

namespace Tests\Feature;

use App\Jobs\GenerateCarouselSlideJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 🎠✨ CARROSSEL — um slide é UM arquivo, e melhorar acontece no lugar.
 *
 * O QUE ISTO TRAVA (pedido de 2026-12-10: "deveria gerar com a opção de melhorar a
 * qualidade, e não gerar duas duplicatas"):
 *
 *  (1) MELHORAR NÃO CRIA ARQUIVO. O fundo do slide é ampliado, o mesmo texto é recomposto por cima
 *      e o item da galeria é TROCADO: mesmo id, mesma posição no carrossel, mesma quantidade.
 *  (2) FALHOU, NADA MUDA. Se a recomposição não sai, o slide ficaria sem o texto — então o slide
 *      antigo permanece e a cota volta.
 *  (3) REFAZER TAMBÉM TROCA. Antes cada rodada anexava outra imagem e a galeria acumulava versões
 *      do mesmo slide com o mesmo número de ordem.
 */
class CarrosselMelhorarTest extends TestCase
{
    use RefreshDatabase;

    private const FUNDO = 'https://s3.example.com/public/reachyn/image/fundo-1.jpg';

    private const SLIDE = 'https://s3.example.com/public/reachyn/uploads/image_slide-1.png';

    private Tenant $marca;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->operador = User::factory()->create([
            'tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'operator',
        ]);
        config([
            'services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x',
            'services.web.compose_token' => 'tok', 'services.web.url' => 'http://web.test',
        ]);
        Storage::fake('media');
        GenModel::query()->updateOrCreate(['slug' => 'edit-local-seedvr2'], [
            'display_name' => 'Melhorar 2×', 'kind' => 'image', 'subtype' => 'postproducao',
            'provider' => 'comfy', 'provider_model_id' => 'seedvr2-2x', 'cost_credits' => 0, 'is_active' => true,
        ]);
    }

    /** Carrossel de 2 slides já renderizados, com os dois na galeria do rascunho. */
    private function renderizado(string $modo = 'editorial'): Draft
    {
        $slides = [];
        $media = [];
        foreach ([1, 2] as $n) {
            $slides[] = [
                'index' => $n, 'role' => $n === 1 ? 'capa' : 'hook', 'tag' => '',
                'blocks' => ["Título do slide {$n}", 'Linha de apoio'], 'accent' => [],
                'image_url' => str_replace('fundo-1', "fundo-{$n}", self::FUNDO),
                'slide_url' => str_replace('slide-1', "slide-{$n}", self::SLIDE),
                'status' => 'ready',
            ];
            $media[] = [
                'id' => "m{$n}", 'kind' => 'image', 'url' => str_replace('slide-1', "slide-{$n}", self::SLIDE),
                'style' => 'carrossel', 'platforms' => ['instagram'], 'composed' => true,
                'carousel' => ['index' => $n, 'total' => 2],
            ];
        }

        return Draft::create([
            'tenant_id' => $this->marca->id, 'keyword' => 'teste',
            'carousel' => ['format' => 'retrato', 'mode' => $modo, 'slides' => $slides, 'status' => 'ready', 'platforms' => ['instagram']],
            'media' => $media,
        ]);
    }

    public function test_melhorar_troca_o_arquivo_do_slide_sem_criar_outro(): void
    {
        $d = $this->renderizado();
        Http::fake([
            'engine.test/v1/enhance' => Http::response(['url' => 'https://s3.example.com/public/reachyn/image/fundo-1-2x.png']),
            'web.test/api/compose' => Http::response('PNG', 200, ['Content-Type' => 'image/png']),
        ]);

        $r = $this->actingAs($this->operador)
            ->postJson('/api/studio/carousel-enhance', ['draftId' => $d->id, 'index' => 0])
            ->assertOk();

        $d->refresh();
        $slide = $d->carousel['slides'][0];
        $this->assertSame('https://s3.example.com/public/reachyn/image/fundo-1-2x.png', $slide['image_url']);
        $this->assertTrue($slide['enhanced']);
        $this->assertNotSame(self::SLIDE, $slide['slide_url']);

        // A galeria continua com DOIS itens, e o do slide 1 é o mesmo item com o arquivo novo.
        $this->assertCount(2, $d->media);
        $this->assertSame('m1', $d->media[0]['id']);
        $this->assertSame($slide['slide_url'], $d->media[0]['url']);
        $this->assertSame(['index' => 1, 'total' => 2], $d->media[0]['carousel']);
        $this->assertSame(['instagram'], $d->media[0]['platforms']);
        // O outro slide não foi tocado.
        $this->assertSame('m2', $d->media[1]['id']);
        $this->assertArrayNotHasKey('enhanced', $d->carousel['slides'][1]);
        $r->assertJsonPath('carousel.slides.0.enhanced', true);

        // O compositor recebeu o fundo NOVO: o texto é redesenhado, não ampliado junto.
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/api/compose')
            && $req['slide']['imageUrl'] === 'https://s3.example.com/public/reachyn/image/fundo-1-2x.png');
    }

    public function test_se_a_recomposicao_falha_o_slide_fica_como_estava(): void
    {
        $d = $this->renderizado();
        Http::fake([
            'engine.test/v1/enhance' => Http::response(['url' => 'https://s3.example.com/public/reachyn/image/fundo-1-2x.png']),
            'web.test/api/compose' => Http::response('erro', 500),
        ]);

        $this->actingAs($this->operador)
            ->postJson('/api/studio/carousel-enhance', ['draftId' => $d->id, 'index' => 0])
            ->assertStatus(502);

        $d->refresh();
        $this->assertSame(self::FUNDO, $d->carousel['slides'][0]['image_url']);
        $this->assertSame(self::SLIDE, $d->carousel['slides'][0]['slide_url']);
        $this->assertSame(self::SLIDE, $d->media[0]['url']);
    }

    public function test_slide_ainda_nao_renderizado_e_recusado_sem_chamar_o_motor(): void
    {
        $d = $this->renderizado();
        $c = $d->carousel;
        $c['slides'][1]['status'] = 'rendering';
        $d->update(['carousel' => $c]);
        Http::fake();

        $this->actingAs($this->operador)
            ->postJson('/api/studio/carousel-enhance', ['draftId' => $d->id, 'index' => 1])
            ->assertStatus(422);
        $this->actingAs($this->operador)
            ->postJson('/api/studio/carousel-enhance', ['draftId' => $d->id, 'index' => 7])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_arte_total_melhora_a_propria_imagem(): void
    {
        $d = $this->renderizado('arte-total');
        Http::fake(['engine.test/v1/enhance' => Http::response(['url' => 'https://s3.example.com/public/reachyn/image/arte-2x.png'])]);

        $this->actingAs($this->operador)
            ->postJson('/api/studio/carousel-enhance', ['draftId' => $d->id, 'index' => 0])
            ->assertOk();

        $d->refresh();
        $this->assertSame('https://s3.example.com/public/reachyn/image/arte-2x.png', $d->carousel['slides'][0]['slide_url']);
        $this->assertSame('https://s3.example.com/public/reachyn/image/arte-2x.png', $d->media[0]['url']);
        $this->assertFalse($d->media[0]['composed']);
        $this->assertCount(2, $d->media);
    }

    public function test_refazer_um_slide_troca_o_arquivo_em_vez_de_empilhar(): void
    {
        $d = $this->renderizado();
        $c = $d->carousel;
        $c['slides'][1]['enhanced'] = true;
        $d->update(['carousel' => $c]);

        GenerateCarouselSlideJob::gravarSlide($d->id, 1, 'https://s3.example.com/public/reachyn/image/fundo-novo.jpg', 'https://s3.example.com/public/reachyn/uploads/image_novo.png', true);

        $d->refresh();
        $this->assertCount(2, $d->media);
        $this->assertSame('m2', $d->media[1]['id']);
        $this->assertSame('https://s3.example.com/public/reachyn/uploads/image_novo.png', $d->media[1]['url']);
        // Fundo novo = pode ser melhorado de novo.
        $this->assertFalse($d->carousel['slides'][1]['enhanced']);
    }

    public function test_primeiro_render_anexa_o_slide_na_galeria(): void
    {
        $d = $this->renderizado();
        $d->update(['media' => []]);

        GenerateCarouselSlideJob::gravarSlide($d->id, 0, self::FUNDO, self::SLIDE, true);

        $d->refresh();
        $this->assertCount(1, $d->media);
        $this->assertSame('carrossel', $d->media[0]['style']);
        $this->assertSame(['index' => 1, 'total' => 2], $d->media[0]['carousel']);
        $this->assertNotEmpty($d->media[0]['id']);
    }
}
