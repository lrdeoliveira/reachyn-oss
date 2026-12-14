<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Prompt;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use App\Support\EstiloCatalogo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🎨 Catálogo único de estilos (docs/PROPOSTA-CATALOGO-ESTILOS.md).
 * Trava: o catálogo é servido igual para todas as marcas; a direção e a técnica são resolvidas NO
 * SERVIDOR pelo id (texto/estilo vindos do cliente não valem); a direção chega ao prompt como as
 * personas chegam; as personas do próprio cliente seguem funcionando ao lado.
 */
class CatalogoEstilosTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => 'client',
        ]);
        $this->mock(UsageService::class, function ($m) {
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('tryConsume')->andReturn(true);
            $m->shouldReceive('refund');
            $m->shouldReceive('weightFor')->andReturn(1);
        });
    }

    private function persona(string $title, string $kind, string $content, ?int $tenantId = null): Prompt
    {
        return Prompt::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenantId ?? $this->marca->id, 'title' => $title, 'kind' => $kind, 'content' => $content,
        ]);
    }

    private function imagemFake(): void
    {
        Http::fake(['*/v1/image' => Http::response(['url' => 'https://example.com/x.jpg'])]);
    }

    // ——— o catálogo em si ———

    public function test_catalogo_nao_vaza_fonte_provedor_nem_marca_e_cabe_no_teto(): void
    {
        $proibido = '/pixar|budo|antares|disney|ghibli|kodak|vogue|madison|openai|gemini|midjourney|minimax|nano.?banana|higgsfield/i';
        $ids = [];
        foreach (EstiloCatalogo::todos() as $e) {
            $this->assertNotContains($e['id'], $ids, 'id duplicado');
            $ids[] = $e['id'];
            $this->assertDoesNotMatchRegularExpression($proibido, $e['titulo'].' '.$e['imagem'].' '.$e['video']);
            foreach (['imagem', 'video'] as $k) {
                if ($e[$k] !== null) {
                    $this->assertLessThanOrEqual(1000, mb_strlen($e[$k]), "{$e['id']}/{$k} passa do teto de direção");
                }
            }
        }
        // Segunda leva e formatos presentes.
        foreach (['terror-fotorreal', 'tatuagem-estencil', 'caixa-colecionador', 'mockup-vestuario', 'asmr-textura',
            'formato-gancho-viral', 'formato-produto-360', 'formato-videoclipe', 'formato-brand-story', 'formato-motion-design'] as $id) {
            $this->assertNotNull(EstiloCatalogo::achar($id), $id);
        }
    }

    public function test_tecnicas_do_catalogo_existem_no_engine(): void
    {
        $validas = ['realista', '3d', 'anime', 'comic', 'aquarela', 'cyberpunk', 'minimalista', 'produto', 'pintura', 'pixel',
            'epico', 'macro', 'livro', 'arquitetura', 'editorial', 'claymation', 'colagem', 'vintage', 'ilustracao'];
        foreach (EstiloCatalogo::todos() as $e) {
            if ($e['imagem'] !== null) {
                $this->assertContains($e['tecnica'], $validas, $e['id']);
            }
        }
    }

    public function test_endpoint_serve_o_catalogo_agrupado_sem_o_texto_da_direcao(): void
    {
        $r = $this->actingAs($this->cliente)->getJson('/api/estilos?kind=image')->assertOk();
        $grupos = array_column($r->json('grupos'), 'familia');
        $this->assertSame(['Foto e cinema', 'Produto e comida', '3D', 'Ilustração', 'Pintura', 'Gráfico', 'Retrô e futuro'], $grupos);
        $this->assertStringNotContainsString('Shot on a 35mm', $r->getContent()); // texto fica no servidor
        $itens = array_merge(...array_column($r->json('grupos'), 'itens'));
        $clay = array_values(array_filter($itens, fn ($i) => $i['id'] === 'claymation'))[0] ?? null;
        $this->assertSame('claymation', $clay['tecnica'] ?? null); // o front grava a técnica base do item

        $v = $this->actingAs($this->cliente)->getJson('/api/estilos?kind=video')->assertOk();
        $this->assertSame('Formato', last($v->json('grupos'))['familia']);
        $formatos = array_column(last($v->json('grupos'))['itens'], 'id');
        $this->assertContains('formato-gancho-viral', $formatos);
        // Formato não existe em imagem.
        $this->assertNotContains('Formato', $grupos);
    }

    public function test_catalogo_e_igual_para_todas_as_marcas_e_exige_login(): void
    {
        $outra = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $u2 = User::factory()->create(['tenant_id' => $outra->id, 'organization_id' => $outra->organization_id, 'role' => 'client']);

        $a = $this->actingAs($this->cliente)->getJson('/api/estilos?kind=image')->json('grupos');
        $b = $this->actingAs($u2)->getJson('/api/estilos?kind=image')->json('grupos');
        $this->assertSame($a, $b);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/estilos')->assertUnauthorized();
        $this->actingAs($this->cliente)->getJson('/api/estilos?kind=audio')->assertStatus(422);
    }

    // ——— resolução no servidor ———

    public function test_direcao_e_tecnica_do_estilo_chegam_ao_engine_resolvidas_pelo_id(): void
    {
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'um boneco', 'estiloId' => 'claymation',
            'persona' => 'texto forjado pelo cliente', // não vale quando há estiloId
        ])->assertOk();

        $esperada = EstiloCatalogo::direcao('claymation', 'image');
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/image')
            && ($req['persona'] ?? '') === $esperada
            && ($req['style'] ?? '') === 'claymation'); // sem Técnica no pedido: usa a base do estilo
    }

    public function test_tecnica_escolhida_no_seletor_proprio_prevalece_sobre_a_do_estilo(): void
    {
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'um boneco', 'estiloId' => 'claymation', 'style' => 'anime',
        ])->assertOk();

        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/image')
            && ($req['persona'] ?? '') === EstiloCatalogo::direcao('claymation', 'image')
            && ($req['style'] ?? '') === 'anime');
    }

    public function test_estilo_desconhecido_cai_no_comportamento_de_antes(): void
    {
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'uma praia', 'estiloId' => 'nao-existe', 'style' => 'anime',
        ])->assertOk();

        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/image')
            && ! isset($req['persona']) && ($req['style'] ?? '') === 'anime');
    }

    public function test_formato_de_video_nao_vale_para_imagem(): void
    {
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'um carro', 'estiloId' => 'formato-gancho-viral',
        ])->assertOk();

        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/image') && ! isset($req['persona']));
    }

    public function test_estilo_de_video_chega_ao_job_com_a_direcao_de_video(): void
    {
        Queue::fake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'video', 'prompt' => 'um produto', 'estiloId' => 'formato-gancho-viral', 'scenes' => 1,
            'persona' => 'forjado',
        ])->assertOk();

        $esperada = EstiloCatalogo::direcao('formato-gancho-viral', 'video');
        Queue::assertPushed(GenerateVideoJob::class, function ($job) use ($esperada) {
            $payload = (fn () => $this->payload)->call($job);

            return ($payload['persona'] ?? '') === $esperada;
        });
    }

    public function test_cor_do_cliente_entra_depois_da_direcao_do_estilo(): void
    {
        $cor = $this->persona('🎨 Cor: Minha', 'image', 'warm teal shadows and orange skin, soft halation on highlights, lifted blacks and gentle grain over everything');
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'uma rua', 'estiloId' => 'noite-urbana', 'corPersonaId' => $cor->id,
        ])->assertOk();

        $base = EstiloCatalogo::direcao('noite-urbana', 'image');
        Http::assertSent(function ($req) use ($base, $cor) {
            $p = $req['persona'] ?? '';

            return str_starts_with($p, $base) && str_contains($p, $cor->content) && mb_strlen($p) <= 1200;
        });
    }

    public function test_cor_de_outra_marca_nao_entra(): void
    {
        $outra = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $alheia = $this->persona('🎨 Cor: Alheia', 'image', 'segredo da concorrente '.str_repeat('x', 120), $outra->id);
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'uma rua', 'estiloId' => 'noite-urbana', 'corPersonaId' => $alheia->id,
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['persona'] ?? '') === EstiloCatalogo::direcao('noite-urbana', 'image'));
    }

    // ——— o que já existia segue de pé ———

    public function test_persona_propria_do_cliente_continua_funcionando(): void
    {
        $p = $this->persona('Meus estilos: Granulado', 'image', 'heavy grain, high contrast');
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'um carro', 'personaId' => $p->id,
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['persona'] ?? '') === 'heavy grain, high contrast');
    }

    public function test_diretor_de_fotografia_segue_buscado_por_titulo_no_automatico(): void
    {
        $this->persona('🎬 Diretor de Fotografia', 'image', 'describe physics, not adjectives');
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'uma barista', 'style' => 'realista',
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['persona'] ?? '') === 'describe physics, not adjectives');
    }

    public function test_estilo_do_catalogo_vence_o_diretor_automatico(): void
    {
        $this->persona('🎬 Diretor de Fotografia', 'image', 'describe physics, not adjectives');
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'uma barista', 'estiloId' => 'cinema-naturalista',
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['persona'] ?? '') === EstiloCatalogo::direcao('cinema-naturalista', 'image'));
    }

    public function test_so_a_cor_escolhida_substitui_a_direcao_automatica(): void
    {
        $this->persona('🎬 Diretor de Fotografia', 'image', 'describe physics, not adjectives');
        $cor = $this->persona('🎨 Cor: Minha', 'image', 'warm teal shadows, orange skin');
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'uma rua', 'corPersonaId' => $cor->id,
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['persona'] ?? '') === 'warm teal shadows, orange skin');
    }

    public function test_persona_propria_mais_cor_se_somam(): void
    {
        $p = $this->persona('Meus estilos: Granulado', 'image', 'heavy grain, high contrast');
        $cor = $this->persona('🎨 Cor: Minha', 'image', 'warm teal shadows, orange skin, lifted blacks and gentle halation across the frame');
        $this->imagemFake();

        $this->actingAs($this->cliente)->postJson('/api/studio/media', [
            'kind' => 'image', 'prompt' => 'um carro', 'personaId' => $p->id, 'corPersonaId' => $cor->id,
        ])->assertOk();

        Http::assertSent(fn ($req) => str_starts_with($req['persona'] ?? '', 'heavy grain, high contrast')
            && str_contains($req['persona'], 'warm teal shadows'));
    }

    public function test_estilo_pelo_endpoint_generate_image_tambem_resolve_no_servidor(): void
    {
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $u = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        config(['services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
        GenModel::updateOrCreate(['slug' => 'img-rapido'], [
            'display_name' => 'Motor', 'kind' => 'image', 'subtype' => 'text_to_image', 'provider' => 'kie',
            'provider_model_id' => 'seedream/4.5', 'cost_credits' => 5, 'is_active' => true, 'min_plan' => null, 'capabilities' => [],
        ]);
        $this->imagemFake();

        $this->actingAs($u)->postJson('/api/generate/image', [
            'prompt' => 'um castelo', 'model' => 'img-rapido', 'estiloId' => 'fantasia-epica',
            'style' => 'anime', 'persona' => 'forjado pelo cliente',
        ])->assertOk();

        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/image')
            && ($req['persona'] ?? '') === EstiloCatalogo::direcao('fantasia-epica', 'image')
            && ($req['style'] ?? '') === 'anime'); // a Técnica escolhida prevalece (2026-12-07)
    }
}
