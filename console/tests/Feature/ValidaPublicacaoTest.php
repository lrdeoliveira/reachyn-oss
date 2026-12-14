<?php

namespace Tests\Feature;

use App\Jobs\PublishDraftJob;
use App\Models\Draft;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\PublishService;
use App\Services\ZernioService;
use App\Support\Esteira;
use App\Support\ValidaPublicacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** ✅ Validação automática antes de publicar (seção 7, item 6). */
class ValidaPublicacaoTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    /** @var list<string> redes que chegaram ao provedor */
    private array $enviadas = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'client']);
        Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Perfil', 'zernio_profile_id' => 'z1', 'is_default' => true]);
        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn(array_map(fn ($p) => ['platform' => $p, '_id' => 'c-'.$p], ['instagram', 'linkedin', 'twitter', 'youtube']));
        $zernio->shouldReceive('createPost')->andReturnUsing(function (string $plat) {
            $this->enviadas[] = $plat;

            return ['ok' => true, 'id' => 'p-'.$plat, 'url' => null];
        });
        $this->app->instance(ZernioService::class, $zernio);
    }

    public function test_regras_por_rede(): void
    {
        $semMidia = Draft::factory()->create(['tenant_id' => $this->marca->id, 'texts' => ['instagram' => 'a', 'youtube' => 'b', 'linkedin' => 'c']]);
        $this->assertSame(['instagram', 'youtube'], array_keys(ValidaPublicacao::doEnvio($semMidia, ['instagram', 'youtube', 'linkedin'])));

        $soImagem = Draft::factory()->create(['tenant_id' => $this->marca->id, 'texts' => ['instagram' => 'a', 'youtube' => 'b'],
            'media' => [['kind' => 'image', 'url' => 'https://s3.exemplo/a.jpg'], ['kind' => 'video', 'url' => 'https://s3.exemplo/cena1.mp4', 'scene' => 1]]]);
        $this->assertSame(['youtube'], array_keys(ValidaPublicacao::doEnvio($soImagem, ['instagram', 'youtube']))); // clipe de cena não é o vídeo final

        // No X, link conta 23 caracteres: 250 de texto + link longo cabe; 290 de texto não.
        $link = 'https://exemplo.com/'.str_repeat('a', 80);
        $x = Draft::factory()->create(['tenant_id' => $this->marca->id, 'texts' => ['twitter' => str_repeat('a', 250).' '.$link]]);
        $this->assertNull(ValidaPublicacao::daRede($x, 'twitter'));
        $x->update(['texts' => ['twitter' => str_repeat('a', 290)]]);
        $this->assertSame('o texto tem 290 caracteres e o limite da rede é 280', ValidaPublicacao::daRede($x->fresh(), 'twitter'));
    }

    public function test_envio_e_agenda_recusam_com_o_motivo_de_cada_rede(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'texts' => ['instagram' => 'legenda', 'linkedin' => str_repeat('x', 3001)]]);

        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $d->id])->assertStatus(422)
            ->assertJsonPath('problemas.instagram', 'esta rede exige imagem ou vídeo, e a peça não tem nenhum')
            ->assertJsonPath('problemas.linkedin', 'o texto tem 3001 caracteres e o limite da rede é 3000');
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', ['draftId' => $d->id, 'scheduledAt' => now()->addDay()->toIso8601String(), 'platforms' => ['instagram']])
            ->assertStatus(422)->assertJsonPath('error', 'Corrija antes de publicar — Instagram: esta rede exige imagem ou vídeo, e a peça não tem nenhum.');
        $this->assertNull($d->fresh()->scheduled_at);
        Queue::assertNothingPushed();
    }

    public function test_na_hora_de_publicar_so_a_rede_com_problema_falha(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'texts' => ['instagram' => 'legenda', 'linkedin' => 'texto'],
            'media' => [['kind' => 'image', 'url' => 'https://s3.exemplo/a.jpg']]]);
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', ['draftId' => $d->id, 'scheduledAt' => now()->addMinutes(5)->toIso8601String()])->assertOk();

        // Depois de agendado, o texto do LinkedIn passou do limite.
        $d->update(['texts' => ['instagram' => 'legenda', 'linkedin' => str_repeat('x', 3100)], 'publish' => ['state' => 'running'] + $d->fresh()->publish]);
        (new PublishDraftJob($d->id))->handle(app(PublishService::class));

        $this->assertSame(['instagram'], $this->enviadas);
        $res = collect($d->fresh()->publish['results'])->keyBy('platform');
        $this->assertTrue($res['instagram']['ok']);
        $this->assertFalse($res['linkedin']['ok']);
        $this->assertSame('não publicado: o texto tem 3100 caracteres e o limite da rede é 3000', $res['linkedin']['detail']);
    }

    /** Revisão 6, achado 03: rede escolhida que perdeu o texto depois de agendar falha, não some. */
    public function test_rede_que_perdeu_o_texto_depois_de_agendar_sai_como_falha(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'texts' => ['instagram' => 'legenda', 'linkedin' => 'texto'],
            'media' => [['kind' => 'image', 'url' => 'https://s3.exemplo/a.jpg']]]);
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', ['draftId' => $d->id, 'scheduledAt' => now()->addMinutes(5)->toIso8601String(), 'platforms' => ['instagram', 'linkedin']])->assertOk();

        $d->update(['texts' => ['instagram' => 'legenda', 'linkedin' => ''], 'publish' => ['state' => 'running'] + $d->fresh()->publish]);
        (new PublishDraftJob($d->id))->handle(app(PublishService::class));

        $this->assertSame(['instagram'], $this->enviadas);
        $pub = $d->fresh()->publish;
        $res = collect($pub['results'])->keyBy('platform');
        $this->assertTrue($res['instagram']['ok']);
        $this->assertFalse($res['linkedin']['ok']);
        $this->assertSame('não publicado: o texto para esta rede está vazio', $res['linkedin']['detail']);
        $this->assertSame(Esteira::PARCIAL, Esteira::desfecho($pub['results']), 'publicada em parte, não publicada');
    }
}
