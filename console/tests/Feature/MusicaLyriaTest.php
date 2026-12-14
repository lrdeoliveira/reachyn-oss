<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🎵 MÚSICA PELO LYRIA (decisão do produto em 2026-12-11: "estamos usando Lyria Pro para músicas",
 * "não usa o KIE").
 *
 *  (1) Sem escolha, a peça registra que saiu do Lyria 3 Pro (a galeria mostra onde foi gerada).
 *  (2) Escolher outro Lyria manda ao engine o id do modelo, não o slug do catálogo.
 *  (3) A duração escolhida vai ao modelo como sugestão E ao job como corte exato.
 */
class MusicaLyriaTest extends TestCase
{
    use RefreshDatabase;

    private User $cliente;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client',
        ]);
        $this->operador = User::factory()->create([
            'tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'operator',
        ]);
        Queue::fake();
    }

    public function test_padrao_e_o_lyria_pro_com_duracao(): void
    {
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/music', ['prompt' => 'lo-fi calmo', 'instrumental' => true, 'seconds' => 30])
            ->assertOk()->assertJsonPath('ok', true);

        Queue::assertPushed(GenerateVideoJob::class, function (GenerateVideoJob $j) {
            return $j->endpoint === '/v1/music'
                && ! isset($j->payload['model'])
                && $j->payload['seconds'] === 30
                && $j->payload['_max_seconds'] === 30
                && $j->modelName === 'Lyria 3 Pro (Música inteira)';
        });
    }

    public function test_outro_lyria_vai_pelo_id_do_modelo(): void
    {
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/music', ['prompt' => 'samba', 'model' => 'audio-lyria-35'])
            ->assertOk();

        Queue::assertPushed(GenerateVideoJob::class, fn (GenerateVideoJob $j) => ($j->payload['model'] ?? null) === 'lyria-3.5'
            && $j->modelName === 'Lyria 3.5 (Geração atual)');
    }

    // Eleven Music v2.5: o engine recebe o id do modelo (music_v2_5), a letra, e a duração NÃO é cortada.
    public function test_eleven_music_com_letra_vai_pelo_id_e_sem_corte(): void
    {
        $this->actingAs($this->operador)
            ->postJson('/api/studio/music', ['prompt' => 'pop', 'lyrics' => "[Verse]\nolá mundo", 'model' => 'audio-eleven-music-25', 'seconds' => 90])
            ->assertOk()->assertJsonPath('ok', true);

        Queue::assertPushed(GenerateVideoJob::class, fn (GenerateVideoJob $j) => $j->payload['model'] === 'music_v2_5'
            && $j->payload['lyrics'] === "[Verse]\nolá mundo"
            && $j->payload['seconds'] === 90
            && ! isset($j->payload['_max_seconds'])
            && $j->modelName === 'Eleven Music v2.5'
            && $j->debitoId !== null); // o débito vai ao job pra o estorno citar o lançamento certo
    }

    public function test_eleven_music_instrumental_continua_cortando_na_duracao(): void
    {
        $this->actingAs($this->operador)
            ->postJson('/api/studio/music', ['prompt' => 'lo-fi', 'instrumental' => true, 'lyrics' => 'ignorada', 'model' => 'audio-eleven-music-25', 'seconds' => 30])
            ->assertOk();

        Queue::assertPushed(GenerateVideoJob::class, fn (GenerateVideoJob $j) => $j->payload['lyrics'] === ''
            && $j->payload['_max_seconds'] === 30);
    }

    public function test_letra_enorme_no_eleven_e_recusada_antes_de_cobrar(): void
    {
        $this->actingAs($this->operador)
            ->postJson('/api/studio/music', ['prompt' => 'pop', 'lyrics' => str_repeat('la ', 2000), 'model' => 'audio-eleven-music-25'])
            ->assertStatus(422);
        Queue::assertNothingPushed();
    }

    // Só do operador (2026-12-14): cliente não vê no catálogo nem consegue pedir pelo slug.
    public function test_eleven_music_e_so_do_operador(): void
    {
        $this->assertNull(GenModel::query()->visivelPara($this->cliente)->where('slug', 'audio-eleven-music-25')->first());
        $this->assertNotNull(GenModel::query()->visivelPara($this->operador)->where('slug', 'audio-eleven-music-25')->first());

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/music', ['prompt' => 'pop', 'lyrics' => "[Verse]\nolá", 'model' => 'audio-eleven-music-25', 'seconds' => 60]);
        Queue::assertNotPushed(GenerateVideoJob::class, fn (GenerateVideoJob $j) => ($j->payload['model'] ?? '') === 'music_v2_5');
    }

    public function test_catalogo_tem_o_eleven_ativo_e_o_padrao_segue_o_lyria(): void
    {
        $e = GenModel::where('slug', 'audio-eleven-music-25')->first();
        $l = GenModel::where('slug', 'audio-lyria-pro')->first();
        $this->assertTrue((bool) $e->is_active);
        $this->assertSame(['audio', 'music', 'elevenlabs', 'music_v2_5'], [$e->kind, $e->subtype, $e->provider, $e->provider_model_id]);
        $this->assertSame($l->cost_credits, $e->cost_credits);
        $this->assertSame($l->min_plan, $e->min_plan);
    }

    // As palavras cantadas que o engine devolve ficam no item da galeria, com a letra pedida.
    public function test_job_grava_palavras_e_letra_no_item(): void
    {
        $d = Draft::create(['tenant_id' => $this->cliente->tenant_id, 'keyword' => 'música']);
        Http::fake(['*/v1/music' => Http::response(['url' => 'https://s3.exemplo/musica.mp3', 'words' => [
            ['word' => 'olá', 'start' => 0.6, 'end' => 0.84], ['word' => 'mundo', 'start' => 0.9, 'end' => 1.44], ['invalido' => true],
        ]]), '*/trim-audio' => Http::response(['url' => 'https://s3.exemplo/musica.mp3']), '*' => Http::response([])]);

        $job = new GenerateVideoJob($d->id, $this->cliente->tenant_id, '/v1/music', ['prompt' => 'pop', 'lyrics' => "[Verse]\nolá mundo", 'model' => 'music_v2_5'], 'audio', 1, 'music', [], null, 'audio', 0, 'Eleven Music v2.5');
        $job->handle(app(UsageService::class));

        $item = collect($d->fresh()->media)->firstWhere('op', $job->opId);
        $this->assertSame([['word' => 'olá', 'start' => 0.6, 'end' => 0.84], ['word' => 'mundo', 'start' => 0.9, 'end' => 1.44]], $item['words']);
        $this->assertSame("[Verse]\nolá mundo", $item['letra']);
        $this->assertSame('Eleven Music v2.5', $item['model']);
    }
}
