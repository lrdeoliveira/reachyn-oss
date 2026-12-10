<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Tenant;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * O item de vídeo da Galeria precisa dizer QUEM gerou. A imagem já gravava `model`; o vídeo saía
 * sem, e a etiqueta do motor sumia (caso real: vídeo do Grok de 2026-12-07 sem a informação).
 */
class VideoGravaQuemGerouTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        config(['services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
        Http::fake(['*/v1/video' => Http::response(['url' => 'https://example.com/public/reachyn/clip/x.mp4'])]);
    }

    private function rascunho(): Draft
    {
        return Draft::withoutGlobalScopes()->create([
            'tenant_id' => $this->marca->id, 'keyword' => 'raposa', 'status' => 'rascunho',
        ]);
    }

    public function test_video_grava_o_modelo_no_item_da_galeria(): void
    {
        $d = $this->rascunho();

        (new GenerateVideoJob($d->id, $this->marca->id, '/v1/video', ['prompt' => 'x'], 'video', 1, 'realista',
            modelName: 'Grok Imagine Vídeo'))->handle(app(UsageService::class));

        $item = Draft::withoutGlobalScopes()->find($d->id)->media[0];
        $this->assertSame('video', $item['kind']);
        $this->assertSame('Grok Imagine Vídeo', $item['model']);
    }

    public function test_sem_modelo_informado_nao_inventa_valor(): void
    {
        $d = $this->rascunho();

        (new GenerateVideoJob($d->id, $this->marca->id, '/v1/video', ['prompt' => 'x'], 'video', 1, 'realista'))
            ->handle(app(UsageService::class));

        $this->assertArrayNotHasKey('model', Draft::withoutGlobalScopes()->find($d->id)->media[0]);
    }
}
