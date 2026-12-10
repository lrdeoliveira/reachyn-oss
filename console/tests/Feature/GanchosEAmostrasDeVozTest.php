<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\StudioController;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 🎣 POST /api/generate/hooks e 🔊 POST /api/studio/voice-samples.
 *
 * Ganchos: texto puro, repassa ao motor só o que a tela precisa e recusa pedido vazio antes de
 * cobrar. Amostras: a rodada inteira é UMA narração — o que se trava aqui é o teto de 6 vozes,
 * o corte da frase, o descarte de id que o provedor não lista, a tolerância a voz que falha e o
 * fato de amostra não virar rascunho na galeria.
 */
class GanchosEAmostrasDeVozTest extends TestCase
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
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => 'client',
        ]);
        Cache::forget('studio:voice_ids:v2');
    }

    /** @return array<int,array{id:string,name:string}> */
    private function vozes(int $n): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = ['id' => "vozteste{$i}", 'name' => "Voz {$i}"];
        }

        return $out;
    }

    public function test_ganchos_sem_auth_e_401(): void
    {
        $this->postJson('/api/generate/hooks', ['opening' => 'x'])->assertStatus(401);
    }

    public function test_ganchos_sem_roteiro_e_422_e_nao_chama_o_motor(): void
    {
        Http::fake();
        $this->actingAs($this->cliente)
            ->postJson('/api/generate/hooks', ['brief' => '  ', 'opening' => '', 'script' => ''])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_ganchos_repassa_ao_motor_e_devolve_as_tres_aberturas(): void
    {
        Http::fake(['*/v1/hooks' => Http::response(['hooks' => [
            ['kind' => 'pergunta', 'text' => 'Como um bipe virou o mapa do seu celular?'],
            ['kind' => 'choque', 'text' => 'O GPS nasceu de um susto.'],
            ['kind' => 'cena', 'text' => 'Em 1957, dois cientistas ouvem um bipe vindo do céu.'],
        ]])]);

        $this->actingAs($this->cliente)
            ->postJson('/api/generate/hooks', [
                'brief' => 'A origem do GPS',
                'opening' => 'Um sinal de rádio assustou o mundo.',
                'script' => 'Dois cientistas ouviram o bipe e tiveram uma ideia.',
                'maxChars' => 61,
            ])
            ->assertOk()
            ->assertJsonCount(3, 'hooks')
            ->assertJsonPath('hooks.0.kind', 'pergunta');

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/hooks')
            && $req['opening'] === 'Um sinal de rádio assustou o mundo.'
            && $req['maxChars'] === 61
            && $req['lang'] === 'pt-BR');
    }

    public function test_amostras_sem_texto_e_422(): void
    {
        Http::fake();
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/voice-samples', ['text' => ' ', 'voice_ids' => ['vozteste1']])
            ->assertStatus(422);
    }

    public function test_amostras_sem_voz_valida_e_422_e_nao_gera(): void
    {
        Http::fake(['*/v1/voices*' => Http::response(['voices' => $this->vozes(2)])]);
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/voice-samples', [
                'text' => 'Um sinal de rádio assustou o mundo.',
                'voice_ids' => ['vozdesconhecida', '../etc/passwd', 'curta'],
            ])
            ->assertStatus(422);
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/v1/tts'));
    }

    public function test_amostras_gera_no_maximo_seis_com_a_frase_curta_e_sem_criar_rascunho(): void
    {
        Http::fake([
            '*/v1/voices*' => Http::response(['voices' => $this->vozes(8)]),
            '*/v1/tts' => Http::response(['url' => 'https://example.com/public/reachyn/audio/a.mp3']),
        ]);
        $longo = 'Em 1957, um sinal de rádio vindo do espaço assustou o mundo. Dois cientistas ouviram o bipe e tiveram uma ideia absurda.';
        $rascunhosAntes = Draft::withoutGlobalScopes()->count();

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/voice-samples', [
                'text' => $longo,
                'voice_ids' => array_column($this->vozes(8), 'id'),
            ])
            ->assertOk()
            ->assertJsonCount(6, 'samples')
            ->assertJsonPath('samples.0.voice_id', 'vozteste1')
            ->assertJsonPath('text', 'Em 1957, um sinal de rádio vindo do espaço assustou o mundo.');

        Http::assertSentCount(7); // 1 lista de vozes + 6 narrações
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/tts')
            && $req['text'] === 'Em 1957, um sinal de rádio vindo do espaço assustou o mundo.');
        $this->assertSame($rascunhosAntes, Draft::withoutGlobalScopes()->count(), 'amostra não pode virar rascunho');
    }

    public function test_amostras_voz_que_falha_volta_em_failed_sem_derrubar_as_outras(): void
    {
        Http::fake([
            '*/v1/voices*' => Http::response(['voices' => $this->vozes(2)]),
            '*/v1/tts' => Http::sequence()
                ->push(['url' => 'https://example.com/public/reachyn/audio/a.mp3'])
                ->push(['error' => 'x'], 500),
        ]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/voice-samples', [
                'text' => 'Um sinal de rádio assustou o mundo.',
                'voice_ids' => ['vozteste1', 'vozteste2'],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'samples')
            ->assertJsonPath('failed.0', 'vozteste2');
    }

    public function test_amostras_quando_nenhuma_sai_e_502(): void
    {
        Http::fake([
            '*/v1/voices*' => Http::response(['voices' => $this->vozes(1)]),
            '*/v1/tts' => Http::response(['error' => 'x'], 500),
        ]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/voice-samples', [
                'text' => 'Um sinal de rádio assustou o mundo.',
                'voice_ids' => ['vozteste1'],
            ])
            ->assertStatus(502)
            ->assertJsonPath('ok', false);
    }

    public function test_frase_de_amostra_corta_sem_quebrar_palavra(): void
    {
        $this->assertSame('', StudioController::fraseDeAmostra("  \n "));
        $this->assertSame('Curta.', StudioController::fraseDeAmostra('Curta.'));

        $semPonto = str_repeat('palavra ', 40);
        $frase = StudioController::fraseDeAmostra($semPonto);
        $this->assertLessThanOrEqual(140, mb_strlen($frase));
        $this->assertStringEndsWith('palavra', $frase);
    }

    public function test_vozes_pedem_ao_engine_o_idioma_da_narracao(): void
    {
        Http::fake(['*/v1/voices*' => Http::response(['voices' => $this->vozes(2)])]);

        $this->actingAs($this->cliente)->getJson('/api/studio/voices?lang=en-US')->assertOk()->assertJsonPath('ok', true);
        $this->actingAs($this->cliente)->getJson('/api/studio/voices?lang=xx')->assertOk();

        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/voices') && str_contains($req->url(), 'lang=en-US'));
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/voices') && str_contains($req->url(), 'lang=pt-BR'));
    }
}
