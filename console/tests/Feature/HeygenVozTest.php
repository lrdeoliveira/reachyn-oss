<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\HeygenStudioController;
use App\Http\Middleware\EnsureSubscribed;
use App\Models\AnimationProject;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use App\Support\GenPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🎙️ HeyGen no catálogo (2026-12-11): Voice 1 escolhível em qualquer narração (vozes PT e EN do
 * próprio modelo, cobrança por caractere), Video 1 com preço por duração e Avatar 6 por segundo.
 * A HeyGen segue SÓ DO OPERADOR (gasta o saldo pré-pago da conta dele; decisão de 2026-12-07).
 */
class HeygenVozTest extends TestCase
{
    use RefreshDatabase;

    private const MURILO = 'd703f08d1ef34302a36945aa3efc7b3f'; // 1ª voz em português da lista

    private Tenant $marca;

    private User $operador;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureSubscribed::class);
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create(['voice_id' => 'vozDaContaEleven01']);
        TenantScope::flushActiveTenantCache();
        $this->operador = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'operator']);
        $this->cliente = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'client']);
    }

    public function test_migracao_cadastra_voice_video_1_e_tira_o_avatar_generico(): void
    {
        $voz = GenModel::where('slug', 'audio-heygen-voice-1')->firstOrFail();
        $this->assertSame('heygen', $voz->provider);
        $this->assertSame('heygen-voice-1', $voz->provider_model_id);
        $this->assertSame('text_to_speech', $voz->subtype);
        $this->assertSame(15_000_000, $voz->capabilities['heygen']['micro_usd_por_milhao_chars']);
        $vozes = collect($voz->capabilities['heygen']['voices']);
        $this->assertCount(61, $vozes);
        $this->assertCount(11, $vozes->filter(fn ($v) => str_starts_with($v['language'], 'pt')));
        $this->assertCount(50, $vozes->filter(fn ($v) => str_starts_with($v['language'], 'en')));

        $turbo = GenModel::where('slug', 'audio-heygen-voice-1-turbo')->firstOrFail();
        $this->assertSame(4_000_000, $turbo->capabilities['heygen']['micro_usd_por_milhao_chars']);

        $video = GenModel::where('slug', 'vid-heygen-video')->firstOrFail();
        $q = GenPayload::quality($video, null);
        $this->assertSame([35, 70], [$q['p5'], $q['p10']]);

        $this->assertFalse((bool) GenModel::where('slug', 'vid-heygen-avatar')->value('is_active'));
    }

    public function test_lista_de_vozes_segue_o_modelo_e_o_idioma(): void
    {
        Http::fake(['*/v1/voices*' => Http::response(['voices' => [['id' => 'vozDaContaEleven01', 'name' => 'Conta']]])]);
        $api = $this->actingAs($this->operador);

        $en = $api->getJson('/api/studio/voices?lang=en-US&audioModel=audio-heygen-voice-1')->assertOk();
        $this->assertTrue($en->json('own'));
        // Código completo primeiro: en-US traz só as vozes en-US (não as 36 de en-GB/AU/IN...).
        $this->assertCount(14, $en->json('voices'));
        foreach ($en->json('voices') as $v) {
            $this->assertSame('en-US', $v['language']);
        }
        $nomes = array_column($en->json('voices'), 'name');
        $ordenados = $nomes;
        usort($ordenados, 'strcasecmp');
        $this->assertSame($ordenados, $nomes);

        $pt = $api->getJson('/api/studio/voices?lang=pt-BR&audioModel=audio-heygen-voice-1-turbo')->assertOk();
        $this->assertCount(9, $pt->json('voices')); // pt-BR; Matilde e Duarte (pt-PT) ficam de fora

        // Sem modelo (ou modelo sem vozes próprias): a lista da conta, como sempre.
        $conta = $api->getJson('/api/studio/voices?lang=pt-BR')->assertOk();
        $this->assertNull($conta->json('own'));
        $this->assertSame('vozDaContaEleven01', $conta->json('voices.0.id'));
    }

    public function test_narracao_heygen_troca_a_voz_da_conta_e_cobra_por_caractere(): void
    {
        $cobrancas = [];
        $this->mock(UsageService::class, function ($m) use (&$cobrancas): void {
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('tryConsume')->andReturnUsing(function ($t, $kind, $w, $cost = null) use (&$cobrancas): bool {
                $cobrancas[] = [$kind, $cost];

                return true;
            });
            $m->shouldReceive('refund');
        });
        Http::fake(['*/v1/tts' => Http::response(['url' => 'https://s3.example.com/public/a.mp3'])]);

        $texto = str_repeat('Olá mundo. ', 111); // 1.221 caracteres → US$ 0,0183 → 3,66 → 4 créditos
        $this->actingAs($this->operador)->postJson('/api/studio/tts', [
            'text' => trim($texto), 'audioModel' => 'audio-heygen-voice-1', 'lang' => 'pt-BR',
        ])->assertOk();

        $this->assertSame([['audio', 4]], $cobrancas);
        Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/v1/tts')
            && $req->data()['ttsModel'] === 'heygen-voice-1'
            && $req->data()['voiceId'] === self::MURILO);
    }

    public function test_cliente_nao_ve_nem_usa_a_voz_da_heygen(): void
    {
        Http::fake(['*/v1/voices*' => Http::response(['voices' => [['id' => 'vozDaContaEleven01', 'name' => 'Conta']]]),
            '*/v1/tts' => Http::response(['url' => 'https://s3.example.com/public/a.mp3'])]);
        $api = $this->actingAs($this->cliente);

        $lista = $api->getJson('/api/studio/voices?lang=pt-BR&audioModel=audio-heygen-voice-1')->assertOk();
        $this->assertNull($lista->json('own'));
        $this->assertSame('vozDaContaEleven01', $lista->json('voices.0.id'));

        $api->postJson('/api/studio/tts', ['text' => 'Olá', 'audioModel' => 'audio-heygen-voice-1'])->assertOk();
        Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/v1/tts')
            && ($req->data()['ttsModel'] ?? '') !== 'heygen-voice-1');
    }

    public function test_operador_clona_a_voz_na_heygen_e_ela_passa_a_valer_nos_modelos_heygen(): void
    {
        config(['services.heygen.key' => 'chave-de-teste']);
        $this->mock(UsageService::class, function ($m): void {
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('tryConsume')->andReturn(true);
            $m->shouldReceive('refund');
        });
        Http::fake([
            'api.heygen.com/v3/models/audio/voices/vozClonadaHeygen01' => Http::response(['data' => ['voice_id' => 'vozClonadaHeygen01', 'status' => 'ACTIVE']]),
            'api.heygen.com/v3/models/audio/voices' => Http::response(['data' => ['voice_id' => 'vozClonadaHeygen01']], 202),
            '*/v1/tts' => Http::response(['url' => 'https://s3.example.com/public/a.mp3']),
        ]);
        $api = $this->actingAs($this->operador);

        $api->post('/api/studio/voice-clone', ['provider' => 'heygen', 'file' => UploadedFile::fake()->create('voz.wav', 200, 'audio/wav')])
            ->assertOk()->assertJson(['ok' => true, 'voice_id' => 'vozClonadaHeygen01', 'provider' => 'heygen', 'pendente' => false]);
        $this->assertSame('vozClonadaHeygen01', $this->marca->refresh()->heygen_voice_id);
        $this->assertSame('vozDaContaEleven01', $this->marca->voice_id); // a voz da conta (ElevenLabs) não muda
        Http::assertSent(fn (HttpRequest $req) => $req->url() === 'https://api.heygen.com/v3/models/audio/voices'
            && $req->hasHeader('x-api-key', 'chave-de-teste')
            && $req->data()['mode'] === 'instant'
            && $req->data()['audio'][0]['type'] === 'base64' && $req->data()['audio'][0]['media_type'] === 'audio/wav');

        // Aparece no topo da lista do modelo, nos dois idiomas, e a narração a usa.
        foreach (['pt-BR', 'en-US'] as $lang) {
            $lista = $api->getJson("/api/studio/voices?lang={$lang}&audioModel=audio-heygen-voice-1")->assertOk();
            $this->assertSame(['id' => 'vozClonadaHeygen01', 'name' => 'Minha voz (clonada)', 'language' => $lang], $lista->json('voices.0'));
        }
        $api->postJson('/api/studio/tts', ['text' => 'Olá mundo.', 'audioModel' => 'audio-heygen-voice-1', 'voice_id' => 'vozClonadaHeygen01'])->assertOk();
        Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/v1/tts') && $req->data()['voiceId'] === 'vozClonadaHeygen01');
    }

    public function test_clonagem_na_heygen_recusa_cliente_formato_errado_e_voz_que_falhou(): void
    {
        config(['services.heygen.key' => 'chave-de-teste']);
        Http::fake([
            'api.heygen.com/v3/models/audio/voices/vozQueFalhou0001' => Http::response(['data' => ['status' => 'FAILED', 'failure_reason' => 'INVALID_AUDIO']]),
            'api.heygen.com/v3/models/audio/voices' => Http::response(['data' => ['voice_id' => 'vozQueFalhou0001']], 202),
        ]);
        $wav = fn () => UploadedFile::fake()->create('voz.wav', 200, 'audio/wav');

        $this->actingAs($this->cliente)->post('/api/studio/voice-clone', ['provider' => 'heygen', 'file' => $wav()])->assertStatus(403);
        Http::assertNothingSent();

        $api = $this->actingAs($this->operador);
        $api->post('/api/studio/voice-clone', ['provider' => 'heygen', 'file' => UploadedFile::fake()->create('voz.ogg', 200, 'audio/ogg')])->assertStatus(422);
        Http::assertNothingSent();

        $api->post('/api/studio/voice-clone', ['provider' => 'heygen', 'file' => $wav()])->assertStatus(502)->assertJson(['ok' => false]);
        $this->assertNull($this->marca->refresh()->heygen_voice_id);

        // A tela só fica sabendo da voz clonada na HeyGen quando quem pergunta é o operador.
        $this->marca->update(['heygen_voice_id' => 'vozClonadaHeygen01']);
        $this->assertSame('vozClonadaHeygen01', $this->actingAs($this->operador)->getJson('/api/usage')->assertOk()->json('heygen_voice_id'));
        $this->assertNull($this->actingAs($this->cliente)->getJson('/api/usage')->assertOk()->json('heygen_voice_id'));
    }

    public function test_voz_para_modelo_mantem_a_escolhida_e_nao_mexe_em_modelo_sem_lista(): void
    {
        $heygen = GenModel::where('slug', 'audio-heygen-voice-1')->firstOrFail();
        $this->assertSame('a3a4aa242aaf431ea8ec2c4b3bb332fa', GenPayload::vozParaModelo($heygen, 'a3a4aa242aaf431ea8ec2c4b3bb332fa', 'pt-BR'));
        $this->assertSame(self::MURILO, GenPayload::vozParaModelo($heygen, '', 'pt-BR'));
        $this->assertStringStartsWith('en', collect($heygen->capabilities['heygen']['voices'])
            ->firstWhere('id', GenPayload::vozParaModelo($heygen, 'outra', 'en-US'))['language']);

        $eleven = GenModel::where('slug', 'audio-narracao')->first();
        $this->assertSame('qualquer', GenPayload::vozParaModelo($eleven, 'qualquer', 'pt-BR'));
        $this->assertSame(1, GenPayload::custoNarracao($eleven, null, str_repeat('a', 5000)) ?? 1);
    }

    public function test_elenco_ganha_vozes_diferentes_do_modelo(): void
    {
        $heygen = GenModel::where('slug', 'audio-heygen-voice-1')->firstOrFail();
        $mapa = GenPayload::vozesDoElenco($heygen, ['contaA', 'contaB', 'contaA', 'a3a4aa242aaf431ea8ec2c4b3bb332fa'], 'pt-BR');
        $this->assertCount(3, $mapa);
        $this->assertNotSame($mapa['contaA'], $mapa['contaB']); // personagens não dividem a voz
        $this->assertSame('a3a4aa242aaf431ea8ec2c4b3bb332fa', $mapa['a3a4aa242aaf431ea8ec2c4b3bb332fa']); // já é do modelo: fica
        $idiomas = collect($heygen->capabilities['heygen']['voices'])->pluck('language', 'id');
        $this->assertStringStartsWith('pt', $idiomas[$mapa['contaA']]);

        $eleven = GenModel::where('slug', 'audio-narracao')->first();
        $this->assertSame(['x' => 'x'], GenPayload::vozesDoElenco($eleven, ['x'], 'pt-BR'));
    }

    public function test_animacao_guarda_o_modelo_de_voz_so_quando_permitido(): void
    {
        Queue::fake();
        $p = AnimationProject::create([
            'tenant_id' => $this->marca->id, 'title' => 'T', 'mode' => 'animacao', 'sequence_mode' => 'solto',
            'style' => 'anime', 'aspect' => '9:16', 'script' => 'x', 'elements' => ['characters' => []], 'storyboard' => [],
        ]);

        $this->actingAs($this->cliente)->postJson("/api/animation/{$p->id}/scenes", ['audioModel' => 'audio-heygen-voice-1'])->assertStatus(422);
        $this->assertArrayNotHasKey('audio_model', $p->fresh()->elements);

        $this->actingAs($this->operador)->postJson("/api/animation/{$p->id}/scenes", ['audioModel' => 'audio-heygen-voice-1-turbo'])->assertOk();
        $this->assertSame('audio-heygen-voice-1-turbo', $p->fresh()->elements['audio_model']);
        $this->assertSame([], $p->fresh()->elements['characters']); // o resto do JSON fica

        $this->actingAs($this->operador)->postJson("/api/animation/{$p->id}/scenes", ['audioModel' => ''])->assertOk();
        $this->assertArrayNotHasKey('audio_model', $p->fresh()->elements);
    }

    public function test_apresentador_cobra_por_segundo(): void
    {
        // 30 s de Avatar 6 Turbo em 1080p = 30 × 0,05 × 200
        $this->assertSame(300, HeygenStudioController::creditosApresentador('heygen-avatar-6-turbo', '1080p', 'avatar', 30));
        $this->assertSame(870, HeygenStudioController::creditosApresentador('heygen-avatar-6', '2k', 'avatar', 30));
        // Avatar 4 com foto é mais barato que com avatar de estúdio
        $this->assertSame(231, HeygenStudioController::creditosApresentador('avatar_iv', '1080p', 'image', 30));
        $this->assertSame(483, HeygenStudioController::creditosApresentador('avatar_iv', '1080p', 'avatar', 30));
        // 122 caracteres = 10 s; vazio (áudio enviado) = 30 s; curto = mínimo 5 s
        $this->assertSame(10, HeygenStudioController::segundosEstimados(str_repeat('a', 122)));
        $this->assertSame(30, HeygenStudioController::segundosEstimados(''));
        $this->assertSame(5, HeygenStudioController::segundosEstimados('oi'));
    }
}
