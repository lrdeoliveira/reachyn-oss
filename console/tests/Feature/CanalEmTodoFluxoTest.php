<?php

namespace Tests\Feature;

use App\Jobs\GenerateCarouselPlanJob;
use App\Jobs\GenerateStoryImageJob;
use App\Jobs\GenerateStoryJob;
use App\Models\Approval;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Support\CanalDoPerfil;
use App\Support\Piloto\Aprendizados;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * As regras do canal e o estilo do canal valem também no estúdio manual, não só no piloto.
 */
class CanalEmTodoFluxoTest extends TestCase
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

    /** As notas moram no canal do perfil principal da marca, com ou sem piloto. */
    private function pilotoComRegra(): void
    {
        Profile::withoutGlobalScopes()->create(['tenant_id' => $this->marca->id, 'name' => 'Principal', 'is_default' => true, 'canal' => ['aprendizados' => [
            ['id' => 'a1', 'texto' => 'termine com uma pergunta', 'origem' => 'manual', 'tema' => '', 'em' => now()->toIso8601String(), 'regra' => true],
            ['id' => 'a2', 'texto' => 'só uma nota', 'origem' => 'video_recusado', 'tema' => '', 'em' => now()->toIso8601String(), 'regra' => false],
        ]]]);
    }

    public function test_roteiro_do_estudio_leva_as_regras_ligadas_da_marca(): void
    {
        $this->pilotoComRegra();
        Http::fake(['*/v1/beats' => Http::response(['beats' => [['caption' => 'c', 'script' => 's', 'image_prompt' => 'i']]])]);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-roteiro', ['prompt' => 'tema', 'style' => 'cinematografico'])->assertOk();

        Http::assertSent(function (HttpRequest $r) {
            $regras = (string) ($r['extra_rules'] ?? '');

            return str_contains($r->url(), '/v1/beats')
                && str_contains($regras, 'termine com uma pergunta')
                && ! str_contains($regras, 'só uma nota');
        });
    }

    public function test_regras_ja_mandadas_pelo_piloto_nao_se_repetem(): void
    {
        $this->pilotoComRegra();
        Http::fake(['*/v1/beats' => Http::response(['beats' => [['caption' => 'c', 'script' => 's', 'image_prompt' => 'i']]])]);
        $bloco = Aprendizados::noRoteiro(['termine com uma pergunta']);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-roteiro', ['prompt' => 'tema', 'script_rules' => "Canal de tecnologia.\n".$bloco])->assertOk();

        Http::assertSent(fn (HttpRequest $r) => substr_count((string) ($r['extra_rules'] ?? ''), 'termine com uma pergunta') === 1);
    }

    public function test_storyboard_do_estudio_usa_o_estilo_do_canal_so_quando_ligado_e_fora_do_vox(): void
    {
        Profile::withoutGlobalScopes()->create(['tenant_id' => $this->marca->id, 'name' => 'Principal', 'is_default' => true, 'canal' => ['style_spec' => [
            'diretriz_imagem' => 'grainy 35mm film, warm amber light',
            'paleta' => ['bg' => '#101010', 'primary' => '#202020', 'accent' => '#E24A31', 'text' => '#FFFFFF'],
        ]]]);
        $beats = [['caption' => 'c', 'script' => 'fala', 'image_prompt' => 'a city street at night']];

        $ligado = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', ['beats' => $beats, 'style' => 'cinematografico', 'estilo_do_canal' => true])->assertOk();
        $prompt = (string) $ligado->json('vox.beats.0.image_prompt');
        $this->assertStringContainsString('a city street at night', $prompt);
        $this->assertStringContainsString('grainy 35mm film', $prompt);

        $desligado = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', ['beats' => $beats, 'style' => 'cinematografico'])->assertOk();
        $this->assertStringNotContainsString('grainy', (string) $desligado->json('vox.beats.0.image_prompt'));

        $vox = $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', ['beats' => $beats, 'style' => 'vox', 'estilo_do_canal' => true])->assertOk();
        $this->assertStringNotContainsString('grainy', (string) $vox->json('vox.beats.0.image_prompt'));
    }

    public function test_regras_da_marca_vao_ao_motor_no_texto_na_historia_e_no_carrossel(): void
    {
        $this->pilotoComRegra();
        Http::fake(['*/v1/text' => Http::response(['post' => 'p', 'image_prompt' => 'i']), '*/v1/story' => Http::response([], 500), '*/v1/carousel' => Http::response([], 500)]);

        $this->actingAs($this->cliente)->postJson('/api/generate/text', ['keyword' => 'tema', 'brief' => 'b', 'platform' => 'instagram']);
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id]);
        try {
            app()->call([new GenerateStoryJob($d->id, $this->marca->id, 'tema', '', '', 'pt-BR', 0), 'handle']);
        } catch (\Throwable) {
            // o motor falso responde 500: aqui só importa o que foi pedido
        }
        try {
            app()->call([new GenerateCarouselPlanJob($d->id, $this->marca->id, ['topic' => 'tema']), 'handle']);
        } catch (\Throwable) {
        }

        foreach (['/v1/text', '/v1/story', '/v1/carousel'] as $rota) {
            Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), $rota)
                && str_contains((string) ($r['rules'] ?? ''), 'termine com uma pergunta')
                && ! str_contains((string) ($r['rules'] ?? ''), 'só uma nota'));
        }
    }

    public function test_rejeitar_na_aprovacao_com_motivo_vira_nota_da_marca(): void
    {
        Profile::withoutGlobalScopes()->create(['tenant_id' => $this->marca->id, 'name' => 'Principal', 'is_default' => true]);
        $a = Approval::withoutGlobalScopes()->create(['tenant_id' => $this->marca->id, 'keyword' => 'tema y', 'status' => 'pendente']);

        $this->actingAs($this->cliente)->postJson("/api/approvals/{$a->id}/reject", ['motivo' => 'Tom muito formal'])->assertOk();

        $notas = Aprendizados::daMarca($this->marca->id);
        $this->assertSame('Tom muito formal', $notas[0]['texto']);
        $this->assertSame('aprovacao_recusada', $notas[0]['origem']);
        $this->assertFalse($notas[0]['regra']);
    }

    public function test_rota_da_marca_lista_e_liga_regra_sem_piloto(): void
    {
        $this->pilotoComRegra();
        $api = $this->actingAs($this->cliente);
        $api->getJson('/api/canal/aprendizados')->assertOk()->assertJsonCount(2, 'aprendizados');
        $api->postJson('/api/canal/aprendizados', ['acao' => 'regra', 'id' => 'a2', 'regra' => true])->assertOk();
        $this->assertSame(['termine com uma pergunta', 'só uma nota'], Aprendizados::regrasDaMarca($this->marca->id));
        $api->postJson('/api/canal/aprendizados', ['acao' => 'criar', 'texto' => ''])->assertStatus(422);
    }

    public function test_salvar_o_canal_pela_tela_nao_apaga_nem_injeta_notas(): void
    {
        $this->pilotoComRegra();
        $perfil = Profile::withoutGlobalScopes()->where('tenant_id', $this->marca->id)->firstOrFail();

        $this->actingAs($this->cliente)->putJson("/api/profiles/{$perfil->id}/canal", [
            'horarios' => ['09:00'], 'aprendizados' => [['id' => 'x', 'texto' => 'injetada', 'regra' => true]],
        ])->assertOk();

        $this->assertSame(['termine com uma pergunta'], Aprendizados::regrasDaMarca($this->marca->id));
        $this->assertSame(['09:00'], CanalDoPerfil::de($perfil->refresh())['horarios']);
    }

    private function perfilComEstilo(): Profile
    {
        return Profile::withoutGlobalScopes()->create(['tenant_id' => $this->marca->id, 'name' => 'Principal', 'is_default' => true, 'canal' => ['style_spec' => [
            'diretriz_imagem' => 'grainy 35mm film, warm amber light',
            'diretriz_video' => 'slow dolly in',
            'paleta' => ['bg' => '#101010', 'primary' => '#202020', 'accent' => '#E24A31', 'text' => '#FFFFFF'],
        ]]]);
    }

    public function test_com_estilo_poe_o_bloco_uma_vez_e_encolhe_a_descricao(): void
    {
        $this->assertSame('cena estilo', CanalDoPerfil::comEstilo('cena', 'estilo'));
        $this->assertSame('cena estilo', CanalDoPerfil::comEstilo('cena estilo', 'estilo'), 'não repete');
        $this->assertSame('', CanalDoPerfil::comEstilo('', 'estilo'), 'descrição vazia continua vazia');
        $longo = CanalDoPerfil::comEstilo(str_repeat('a', 50), 'estilo', 20);
        $this->assertSame(20, mb_strlen($longo));
        $this->assertStringEndsWith(' estilo', $longo);
    }

    public function test_imagem_parada_leva_o_estilo_sem_a_parte_de_movimento(): void
    {
        $p = $this->perfilComEstilo();
        $this->assertStringContainsString('slow dolly in', CanalDoPerfil::promptDoEstilo($p));
        $parada = CanalDoPerfil::promptDoEstilo($p, false);
        $this->assertStringContainsString('grainy 35mm film', $parada);
        $this->assertStringContainsString('#E24A31', $parada);
        $this->assertStringNotContainsString('dolly', $parada);
    }

    public function test_cena_de_historia_usa_o_estilo_do_canal_so_quando_ligado(): void
    {
        Queue::fake();
        $this->perfilComEstilo();
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'story' => ['scenes' => [['image_prompt' => 'a lighthouse at dusk']]]]);

        $this->actingAs($this->cliente)->postJson('/api/studio/story-image', ['draftId' => $d->id, 'index' => 0, 'estilo_do_canal' => true])->assertOk();
        $this->actingAs($this->cliente)->postJson('/api/studio/story-image', ['draftId' => $d->id, 'index' => 0])->assertOk();

        $prompts = [];
        Queue::assertPushed(GenerateStoryImageJob::class, function ($job) use (&$prompts) {
            $prompts[] = (string) $job->payload['prompt'];

            return true;
        });
        $this->assertCount(2, $prompts);
        $this->assertStringContainsString('a lighthouse at dusk', $prompts[0]);
        $this->assertStringContainsString('grainy 35mm film', $prompts[0]);
        $this->assertStringNotContainsString('dolly', $prompts[0]);
        $this->assertStringNotContainsString('grainy', $prompts[1]);
    }

    public function test_capa_do_video_usa_as_cores_do_canal_so_quando_ligado(): void
    {
        $this->perfilComEstilo();
        config(['reachyn.media_base_url' => 'https://s3.exemplo.test']);
        Http::fake(['*/v1/thumbnail' => Http::response(['url' => 'https://s3.example.com/reachyn/thumb.jpg'])]);
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'keyword' => 'tema']);
        $video = 'https://www.youtube.com/watch?v=abc123def45';

        $this->actingAs($this->cliente)->postJson('/api/studio/thumbnail', ['draftId' => $d->id, 'videoUrl' => $video, 'estilo_do_canal' => true])->assertOk();
        $this->actingAs($this->cliente)->postJson('/api/studio/thumbnail', ['draftId' => $d->id, 'videoUrl' => $video])->assertOk();

        $pedidos = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/thumbnail'))->map(fn ($par) => $par[0]->data())->values();
        $this->assertSame(['texto' => '#FFFFFF', 'borda' => '#101010', 'caixa' => '#101010'], $pedidos[0]['cores']);
        $this->assertArrayNotHasKey('cores', $pedidos[1]);
    }
}
