<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Profile;
use App\Models\Publication;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\PublishService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 📦 Pacote de publicação + anti-estático + arquivo do canal + pauta + agenda em lote (Antares).
 *
 * O que estes testes travam: nada aqui chama IA (Http::fake sem rota responde erro e o teste
 * confere que nenhuma chamada saiu), tudo é escopado pela marca, e o lote reusa o agendamento
 * comum — o worker reachyn:publish-due não precisa saber que a peça veio de um lote.
 */
class PacoteDePublicacaoTest extends TestCase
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
        Http::fake();
    }

    private function perfil(array $canal = []): Profile
    {
        return Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Canal', 'is_default' => true, 'canal' => $canal ?: null]);
    }

    /** Vídeo narrado horizontal de 8 cenas × 10 s, com vídeo final de 80 s na galeria. */
    private function videoLongo(array $attrs = []): Draft
    {
        $scenes = [];
        $media = [['kind' => 'video', 'url' => 'https://s3.exemplo/final.mp4', 'w' => 1920, 'h' => 1080, 'dur' => 80.0]];
        for ($i = 1; $i <= 8; $i++) {
            $scenes[] = ['title' => "Bloco $i", 'voiceover' => "Fala da cena $i.", 'video_url' => "https://s3.exemplo/c$i.mp4", 'audio_url' => "https://s3.exemplo/n$i.mp3"];
            $media[] = ['kind' => 'audio', 'url' => "https://s3.exemplo/n$i.mp3", 'style' => 'narracao', 'scene' => $i, 'dur' => 10.0];
        }
        $media[] = ['kind' => 'audio', 'url' => 'https://s3.exemplo/trilha.mp3', 'style' => 'music'];

        return Draft::factory()->create(array_merge([
            'tenant_id' => $this->marca->id,
            'keyword' => 'mar salgado',
            'story' => ['title' => 'Por que o mar é salgado', 'theme' => 'mar salgado', 'scenes' => $scenes],
            'media' => $media,
            'texts' => ['youtube' => "Por que o mar é salgado? 3 motivos\n#MarSalgado", 'instagram' => 'post #ciencia'],
            'research' => ['results' => [['title' => 'Oceano', 'url' => 'https://fonte.exemplo/oceano']]],
        ], $attrs));
    }

    public function test_pacote_sai_do_rascunho_sem_chamar_ia(): void
    {
        $this->perfil(['link_padrao' => 'https://meucanal.exemplo']);
        $d = $this->videoLongo();

        $r = $this->actingAs($this->cliente)->getJson('/api/studio/pacote?draftId='.$d->id)->assertOk();
        $p = $r->json('pacote');
        $this->assertCount(2, $p['titulos']);
        $this->assertSame(['0:00', '0:10', '0:20', '0:30', '0:40', '0:50', '1:00', '1:10'], array_column($p['capitulos'], 'tempo'));
        $this->assertStringContainsString("Fala da cena 1.\n\nFala da cena 2.", $p['descricao']);
        $this->assertStringContainsString('https://meucanal.exemplo', $p['descricao']);
        $this->assertStringContainsString('Música: trilha original gerada por IA', $p['descricao']);
        $this->assertStringContainsString('https://fonte.exemplo/oceano', $p['descricao']);
        $this->assertContains('#MarSalgado', $p['hashtags']);
        $this->assertTrue($p['longo_horizontal']);
        $this->assertFalse($r->json('editado'));
        $this->assertSame(80.0, (float) $r->json('plano.duracao'));
        $this->assertTrue($r->json('plano.medida'));
        Http::assertNothingSent();
    }

    public function test_short_vertical_nao_tem_capitulos(): void
    {
        $d = $this->videoLongo(['media' => [['kind' => 'video', 'url' => 'https://s3.exemplo/f.mp4', 'w' => 1080, 'h' => 1920, 'dur' => 80.0]]]);
        $p = $this->actingAs($this->cliente)->getJson('/api/studio/pacote?draftId='.$d->id)->assertOk()->json('pacote');
        $this->assertSame([], $p['capitulos']);
        $this->assertSame('vertical', $p['capitulos_motivo']);
        $this->assertStringNotContainsString('Capítulos:', $p['descricao']);
    }

    public function test_edicao_fica_salva_e_aplica_no_texto_do_youtube(): void
    {
        $d = $this->videoLongo();
        $this->actingAs($this->cliente)->patchJson('/api/studio/pacote', [
            'draftId' => $d->id,
            'titulos' => ['Título A', 'Título B'],
            'titulo_escolhido' => 'Título B',
            'descricao' => 'Minha descrição',
            'tags' => ['mar'],
            'hashtags' => ['MarSalgado'],
            'aplicar_youtube' => true,
        ])->assertOk()->assertJson(['ok' => true, 'aplicado_youtube' => true]);

        $d->refresh();
        $this->assertSame('Título B', $d->pacote['titulo_escolhido']);
        $this->assertSame("Minha descrição\n\n#MarSalgado", $d->texts['youtube']);
        $this->assertSame('post #ciencia', $d->texts['instagram']); // outras redes intactas

        $r = $this->actingAs($this->cliente)->getJson('/api/studio/pacote?draftId='.$d->id)->assertOk();
        $this->assertTrue($r->json('editado'));
        $this->assertSame('Minha descrição', $r->json('pacote.descricao'));
        $this->assertNotEmpty($r->json('pacote.capitulos')); // capítulos seguem os do vídeo atual

        $this->assertFalse($this->actingAs($this->cliente)->getJson('/api/studio/pacote?regerar=1&draftId='.$d->id)->json('editado'));
    }

    public function test_aplicar_no_youtube_nao_cria_rede_nova(): void
    {
        $d = $this->videoLongo(['texts' => ['instagram' => 'só instagram']]);
        $this->actingAs($this->cliente)->patchJson('/api/studio/pacote', ['draftId' => $d->id, 'descricao' => 'x', 'aplicar_youtube' => true])
            ->assertStatus(422);
        $this->assertArrayNotHasKey('youtube', $d->refresh()->texts);
    }

    public function test_pacote_de_outra_marca_da_404(): void
    {
        $alheio = Draft::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->actingAs($this->cliente)->getJson('/api/studio/pacote?draftId='.$alheio->id)->assertNotFound();
        $this->actingAs($this->cliente)->patchJson('/api/studio/pacote', ['draftId' => $alheio->id, 'descricao' => 'x'])->assertNotFound();
    }

    public function test_anti_estatico_avisa_sem_bloquear_e_respeita_o_canal(): void
    {
        $this->perfil(['tempo_max_fonte' => 12, 'mesmo_tipo_max' => 6]);
        // 7 imagens iguais de ~2,8 s cada: mesma fonte por ~19 s e 7 cenas seguidas de imagem.
        $scenes = array_fill(0, 7, ['voiceover' => 'Uma fala um pouco mais longa aqui.', 'image_url' => 'https://s3.exemplo/igual.jpg']);
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'story' => ['scenes' => $scenes]]);

        $r = $this->actingAs($this->cliente)->getJson('/api/studio/anti-estatico?draftId='.$d->id)->assertOk();
        $regras = array_column($r->json('avisos'), 'regra');
        $this->assertContains('fonte', $regras);
        $this->assertContains('mesmo_tipo', $regras);
        $this->assertNotContains('estatico', $regras); // imagem no vídeo narrado já entra com zoom lento
        $this->assertFalse($r->json('plano.medida')); // sem narração medida, o tempo é estimado
    }

    public function test_canal_do_perfil_salva_e_anota_o_backlog(): void
    {
        $p = $this->perfil();
        Draft::factory()->create(['tenant_id' => $this->marca->id, 'keyword' => 'Por que o mar é salgado', 'texts' => ['x' => 'y']]);
        Publication::create(['tenant_id' => $this->marca->id, 'source_type' => 'draft', 'source_id' => '99', 'keyword' => 'como nascem as nuvens', 'status' => 'publicado']);

        $r = $this->actingAs($this->cliente)->putJson("/api/profiles/{$p->id}/canal", [
            'link_padrao' => 'https://meucanal.exemplo',
            'horarios' => ['19:00', '12:00'],
            'backlog' => ['O mar é salgado por quê', 'Como nascem as nuvens', 'Por que o céu é azul'],
        ])->assertOk();
        $this->assertSame(['12:00', '19:00'], $r->json('canal.horarios'));
        $this->assertSame([true, true, false], array_column($r->json('pauta.itens'), 'produzido'));
        $this->assertSame('Por que o céu é azul', $r->json('pauta.proximo'));
        $this->assertSame('https://meucanal.exemplo', $p->refresh()->canal['link_padrao']);

        $this->actingAs($this->cliente)->putJson("/api/profiles/{$p->id}/canal", ['link_padrao' => 'ftp://x'])->assertStatus(422);
        $this->actingAs($this->cliente)->putJson("/api/profiles/{$p->id}/canal", ['horarios' => ['meio-dia']])->assertStatus(422);

        $outro = Profile::create(['tenant_id' => Tenant::factory()->create()->id, 'name' => 'alheio']);
        $this->actingAs($this->cliente)->getJson("/api/profiles/{$outro->id}/canal")->assertNotFound();
    }

    public function test_checar_tema_acha_o_parecido_e_ignora_o_proprio_rascunho(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'keyword' => 'Por que o mar é salgado', 'texts' => ['x' => 'y']]);
        $this->actingAs($this->cliente)->getJson('/api/studio/pauta/checar?tema='.urlencode('o mar é salgado por quê'))
            ->assertOk()->assertJson(['repetido' => true, 'parecido_com' => ['id' => $d->id]]);
        $this->actingAs($this->cliente)->getJson('/api/studio/pauta/checar?draftId='.$d->id.'&tema='.urlencode('o mar é salgado'))
            ->assertOk()->assertJson(['repetido' => false]);
        $this->actingAs($this->cliente)->getJson('/api/studio/pauta/checar?tema=')->assertStatus(422);
    }

    public function test_lote_agenda_as_prontas_e_explica_as_puladas(): void
    {
        Queue::fake();
        $this->perfil(['horarios' => ['12:00', '19:00']]);
        $pronta = fn () => Draft::factory()->create([
            'tenant_id' => $this->marca->id,
            'texts' => ['youtube' => 'texto'],
            'media' => [['kind' => 'video', 'url' => 'https://s3.exemplo/v.mp4']],
        ]);
        $a = $pronta();
        $b = $pronta();
        $semMidia = Draft::factory()->create(['tenant_id' => $this->marca->id, 'texts' => ['youtube' => 'texto']]);

        $r = $this->actingAs($this->cliente)->postJson('/api/studio/schedule-batch', [
            'draftIds' => [$a->id, $b->id, $semMidia->id],
            'timezone' => 'America/Sao_Paulo',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertCount(2, $r->json('agendados'));
        $this->assertSame($semMidia->id, $r->json('pulados.0.draftId'));
        $this->assertStringContainsString('Não está pronta', $r->json('pulados.0.motivo'));

        $horas = collect([$a->refresh(), $b->refresh()])->map(fn ($d) => $d->scheduled_at->setTimezone('America/Sao_Paulo')->format('H:i'))->sort()->values()->all();
        $this->assertSame(['12:00', '19:00'], $horas);
        $this->assertSame('scheduled', $a->publish['state']);
        $this->assertNotSame($a->scheduled_at->toIso8601String(), $b->scheduled_at->toIso8601String());
        Queue::assertNothingPushed(); // agendar não publica
    }

    public function test_lote_nao_reagenda_peca_ja_agendada_e_valida_o_pedido(): void
    {
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule-batch', ['draftIds' => []])->assertStatus(422);
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule-batch', ['draftIds' => range(1, 31)])->assertStatus(422);

        $agendada = Draft::factory()->create([
            'tenant_id' => $this->marca->id,
            'texts' => ['youtube' => 'texto'],
            'media' => [['kind' => 'video', 'url' => 'https://s3.exemplo/v.mp4']],
            'publish' => ['state' => 'scheduled', 'platforms' => ['youtube']],
            'scheduled_at' => now()->addDay(),
        ]);
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/schedule-batch', ['draftIds' => [$agendada->id]])->assertOk();
        $this->assertFalse($r->json('ok'));
        $this->assertStringContainsString('Agendado', $r->json('pulados.0.motivo'));
    }

    public function test_titulo_escolhido_no_pacote_vai_ao_youtube_quando_o_envio_nao_traz_titulo(): void
    {
        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'youtube', '_id' => 'acc1']]);
        $zernio->shouldReceive('createPost')->once()
            ->withArgs(fn ($rede, $conta, $texto, $titulo) => $titulo === 'Título do pacote')
            ->andReturn(['ok' => true, 'id' => 'v1', 'url' => null]);

        $d = Draft::factory()->create([
            'tenant_id' => $this->marca->id, 'keyword' => 'mar salgado', 'texts' => ['youtube' => 'descrição'],
            'media' => [['kind' => 'video', 'url' => 'https://s3.exemplo/filme.mp4']],
            'pacote' => ['titulo_escolhido' => 'Título do pacote'],
            'publish' => ['platforms' => ['youtube'], 'youtube_title' => ''],
        ]);
        (new PublishService($zernio))->publishDraft($d);
    }
}
