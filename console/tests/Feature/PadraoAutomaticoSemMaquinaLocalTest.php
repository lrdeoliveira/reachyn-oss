<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\GenerateController;
use App\Models\GenModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Quem não escolhe modelo nunca cai numa máquina local (desligada ou lenta); empate de custo segue o catálogo. */
class PadraoAutomaticoSemMaquinaLocalTest extends TestCase
{
    use RefreshDatabase;

    public function test_video_automatico_ignora_maquina_local_e_respeita_a_ordem_do_catalogo(): void
    {
        GenModel::query()->delete();
        $base = ['kind' => 'video', 'subtype' => 'image_to_video', 'is_active' => true, 'capabilities' => []];
        GenModel::create($base + ['slug' => 'vid-local', 'display_name' => 'Local', 'provider' => 'comfy', 'provider_model_id' => 'local:x', 'cost_credits' => 0, 'sort_order' => 1]);
        GenModel::create($base + ['slug' => 'vid-avatar', 'display_name' => 'Avatar', 'provider' => 'heygen', 'provider_model_id' => 'a', 'cost_credits' => 30, 'sort_order' => 15]);
        GenModel::create($base + ['slug' => 'vid-ponte', 'display_name' => 'Ponte', 'provider' => 'cli-bridge', 'provider_model_id' => 'grok', 'cost_credits' => 30, 'sort_order' => 0]);

        $this->assertSame('vid-ponte', GenerateController::maisBaratoComRefs('video', false)?->slug);
    }
}
