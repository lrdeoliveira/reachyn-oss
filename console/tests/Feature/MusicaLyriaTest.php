<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    protected function setUp(): void
    {
        parent::setUp();
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client',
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
}
