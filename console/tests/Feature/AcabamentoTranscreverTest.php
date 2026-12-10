<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AcabamentoController;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ✂️ Acabamento › Legendar: a transcrição é a única parte que passa pelo servidor.
 *
 * O vídeo é finalizado no navegador; aqui só se descobre o que foi falado e quando. As três
 * garantias que importam: só mídia do nosso storage (anti-SSRF), palavra vazia não vira legenda,
 * e falha do transcritor não custa nada ao cliente.
 */
class AcabamentoTranscreverTest extends TestCase
{
    use RefreshDatabase;

    private const VIDEO = 'https://s3.exemplo.test/public/reachyn/uploads/video_1.mp4';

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
        config([
            'filesystems.disks.media.url' => 'https://s3.exemplo.test/public',
            'services.engine.url' => 'http://engine.test',
        ]);
    }

    private function consumoDeTexto(): int
    {
        return (int) DB::table('usages')->where('tenant_id', $this->marca->id)->where('kind', 'text')->sum('count');
    }

    public function test_devolve_palavras_com_tempo_e_descarta_as_vazias(): void
    {
        Http::fake(['engine.test/v1/transcribe' => Http::response(['text' => 'Oi mundo', 'words' => [
            ['text' => 'Oi', 'start' => 0.12, 'end' => 0.40],
            ['text' => ' ', 'start' => 0.40, 'end' => 0.45],
            ['text' => 'mundo', 'start' => 0.45, 'end' => 0.98],
        ]])]);

        $this->actingAs($this->cliente)->postJson('/api/acabamento/transcrever', ['videoUrl' => self::VIDEO])
            ->assertOk()
            ->assertJson(['ok' => true, 'palavras' => [
                ['texto' => 'Oi', 'inicio' => 0.12, 'fim' => 0.4],
                ['texto' => 'mundo', 'inicio' => 0.45, 'fim' => 0.98],
            ]])
            ->assertJsonCount(2, 'palavras');

        Http::assertSent(fn ($req) => $req['videoUrl'] === self::VIDEO);
    }

    /** Anti-SSRF: o engine baixa a URL — só pode ser arquivo do nosso storage. */
    public function test_recusa_video_de_fora_sem_chamar_o_engine(): void
    {
        Http::fake();

        $this->actingAs($this->cliente)->postJson('/api/acabamento/transcrever', ['videoUrl' => 'https://evil.test/a.mp4'])
            ->assertStatus(422)->assertJson(['ok' => false]);

        Http::assertNothingSent();
        $this->assertSame(0, $this->consumoDeTexto());
    }

    public function test_falha_do_transcritor_nao_cobra(): void
    {
        Http::fake(['engine.test/v1/transcribe' => Http::response(['error' => 'fora do ar'], 500)]);

        $this->actingAs($this->cliente)->postJson('/api/acabamento/transcrever', ['videoUrl' => self::VIDEO])
            ->assertStatus(502)->assertJson(['ok' => false]);

        $this->assertSame(0, $this->consumoDeTexto(), 'o que foi reservado tem de voltar');
    }

    public function test_video_sem_fala_nao_cobra(): void
    {
        Http::fake(['engine.test/v1/transcribe' => Http::response(['text' => '', 'words' => []])]);

        $this->actingAs($this->cliente)->postJson('/api/acabamento/transcrever', ['videoUrl' => self::VIDEO])
            ->assertStatus(502);

        $this->assertSame(0, $this->consumoDeTexto());
    }

    public function test_exige_login(): void
    {
        $this->postJson('/api/acabamento/transcrever', ['videoUrl' => self::VIDEO])->assertStatus(401);
    }

    public function test_normaliza_tempo_invalido(): void
    {
        $this->assertSame(
            [['texto' => 'a', 'inicio' => 1.0, 'fim' => 1.0]],
            AcabamentoController::palavras([
                ['text' => 'a', 'start' => 1.0, 'end' => 0.5],   // fim antes do início → fim = início
                ['text' => 'b'],                                  // sem tempo → fora
                'lixo',
            ]),
        );
    }
}
