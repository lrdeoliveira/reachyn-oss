<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A jornada inteira de "gerar um vídeo direto", de ponta a ponta no servidor: pedir sem escolher
 * modelo → o padrão é o motor da ponte (nunca máquina local) → o job roda → o clipe aparece na
 * galeria com a etiqueta de quem gerou → cancelar depois de pronto não apaga nada.
 */
class JornadaGerarVideoTest extends TestCase
{
    use RefreshDatabase;

    public function test_pedir_video_sem_modelo_ate_aparecer_na_galeria_com_quem_gerou(): void
    {
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $u = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'operator']);
        config(['services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
        GenModel::updateOrCreate(['slug' => 'vid-grok'], [
            'display_name' => 'Grok Imagine Vídeo (Com Som · 6 ou 10 s)', 'kind' => 'video', 'subtype' => 'image_to_video',
            'provider' => 'cli-bridge', 'provider_model_id' => 'grok', 'cost_credits' => 30, 'is_active' => true,
            'min_plan' => null, 'capabilities' => [],
        ]);
        GenModel::updateOrCreate(['slug' => 'vid-local-wan14'], [
            'display_name' => 'Wan 2.2 14B (máquina local)', 'kind' => 'video', 'subtype' => 'image_to_video',
            'provider' => 'comfy', 'provider_model_id' => 'local:wan14-i2v', 'cost_credits' => 0, 'is_active' => true,
            'min_plan' => null, 'capabilities' => [],
        ]);
        Http::fake(['engine.test/*' => Http::response(['url' => 'https://s3.example.com/public/reachyn/clip/jornada.mp4'])]);

        // 1. Pede o vídeo sem escolher modelo (fila síncrona no teste: o job roda aqui mesmo).
        $pedido = $this->actingAs($u)->postJson('/api/studio/media', [
            'kind' => 'video', 'prompt' => 'uma xícara de café fumegante', 'scenes' => 1, 'aspect' => '9:16', 'duration' => '5',
        ])->assertOk()->json();
        $this->assertTrue($pedido['ok']);
        $draftId = (int) $pedido['draftId'];

        // 2. O engine recebeu o pedido para o motor da ponte, não para a máquina local.
        Http::assertSent(fn ($req) => str_contains($req->url(), 'engine.test')
            && str_contains(json_encode($req->data()), 'cli-bridge'));
        Http::assertNotSent(fn ($req) => str_contains(json_encode($req->data()), 'local:'));

        // 3. O clipe está no rascunho, com a etiqueta de quem gerou.
        $midia = collect(Draft::withoutGlobalScopes()->find($draftId)->media)->firstWhere('kind', 'video');
        $this->assertNotNull($midia, 'o vídeo não foi gravado no rascunho');
        $this->assertSame('https://s3.example.com/public/reachyn/clip/jornada.mp4', $midia['url']);
        $this->assertSame('Grok Imagine Vídeo (Com Som · 6 ou 10 s)', $midia['model']);

        // 4. E aparece na galeria.
        $galeria = $this->actingAs($u)->getJson('/api/media/list')->assertOk()->json();
        $this->assertStringContainsString('jornada.mp4', json_encode($galeria));

        // 5. Cancelar depois de pronto responde ok e não apaga o que já existe.
        $this->actingAs($u)->postJson('/api/generation/cancel', ['draftIds' => [$draftId]])->assertOk();
        $this->assertNotNull(collect(Draft::withoutGlobalScopes()->find($draftId)->media)->firstWhere('kind', 'video'));
    }
}
