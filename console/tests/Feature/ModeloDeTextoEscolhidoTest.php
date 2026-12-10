<?php

namespace Tests\Feature;

use App\Models\GenModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 🧠 Toda geração de texto aceita o modelo escolhido na tela (pedido do dono, 2026-12-09).
 * Aqui: os ganchos, que antes iam sempre no padrão do engine. Com `textModel`, o console manda
 * `gen_lines.text` com o adapter do catálogo; sem ele, o payload segue como era.
 */
class ModeloDeTextoEscolhidoTest extends TestCase
{
    use RefreshDatabase;

    private function modelo(string $slug, string $adapter): void
    {
        GenModel::query()->updateOrCreate(['slug' => $slug], [
            'display_name' => $slug, 'kind' => 'text', 'subtype' => 'chat', 'provider' => 'cli-bridge',
            'provider_model_id' => $adapter, 'cost_credits' => 2, 'is_active' => true, 'is_unstable' => false,
        ]);
    }

    public function test_ganchos_mandam_o_modelo_escolhido_ao_engine(): void
    {
        $this->modelo('txt-claude', 'claude');
        Http::fake(['*' => Http::response(['hooks' => [['kind' => 'pergunta', 'text' => 'oi?']]], 200)]);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/generate/hooks', ['script' => 'um roteiro', 'textModel' => 'txt-claude'])->assertOk();
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/hooks')
            && ($req['gen_lines']['text']['model'] ?? null) === 'claude'
            && ($req['gen_lines']['text']['primary'] ?? null) === 'cli-bridge');
    }

    public function test_sem_escolha_o_payload_nao_leva_gen_lines(): void
    {
        $this->modelo('txt-rapido', 'mmx');
        Http::fake(['*' => Http::response(['hooks' => [['kind' => 'pergunta', 'text' => 'oi?']]], 200)]);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/generate/hooks', ['script' => 'um roteiro'])->assertOk();
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/hooks') && ! isset($req['gen_lines']));
    }
}
