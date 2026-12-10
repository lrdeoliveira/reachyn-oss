<?php

namespace Tests\Feature;

use App\Models\GenModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ImagemMinimaxH3ApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_migracao_cria_os_modelos_h3_pela_api_e_o_padrao_aponta_pra_ela(): void
    {
        // Os modelos H3 continuam no catálogo, mas DESLIGADOS desde 2026-12-09 (o MiniMax saiu do
        // Reachyn); o padrão de imagem passou a ser o gerador do Google.
        $this->assertSame('img-google-nano2', GenModel::DEFAULT_T2I);
        $padrao = GenModel::where('slug', GenModel::DEFAULT_T2I)->firstOrFail();
        $this->assertSame('google', $padrao->provider);
        $this->assertTrue($padrao->is_active);

        $m = GenModel::where('slug', 'img-api-h3')->firstOrFail();
        $this->assertSame('minimax', $m->provider);
        $this->assertSame('MiniMax-H3-Image', $m->provider_model_id);
        $this->assertFalse((bool) $m->is_active);
        $this->assertSame(4, (int) $m->cost_credits);
        $this->assertSame(5, $m->refsMax(), 'o H3 aceita referência (endpoint /images/edits)');

        $rapido = GenModel::where('slug', 'img-api-h3-rapido')->firstOrFail();
        $this->assertSame('MiniMax-H3-Image-Highspeed', $rapido->provider_model_id);

        $ref = GenModel::where('slug', 'img-api-h3-ref')->firstOrFail();
        $this->assertSame('image_to_image', $ref->subtype);
        $this->assertSame('minimax', $ref->provider);
    }

    public function test_video_h3_nasce_desligado(): void
    {
        $this->assertFalse((bool) DB::table('gen_models')->where('slug', 'vid-api-h3')->value('is_active'));
        $this->assertSame('MiniMax-H3', DB::table('gen_models')->where('slug', 'vid-api-h3')->value('provider_model_id'));
    }

    public function test_migracao_reativa_vid_simples(): void
    {
        DB::table('gen_models')->updateOrInsert(['slug' => 'vid-simples'], [
            'display_name' => 'Hailuo 2.3 API', 'kind' => 'video', 'provider' => 'minimax',
            'provider_model_id' => 'MiniMax-Hailuo-2.3', 'cost_credits' => 30, 'is_active' => false,
        ]);

        (require database_path('migrations/2026_12_07_210000_imagem_minimax_h3_pela_api.php'))->up();

        $this->assertTrue((bool) DB::table('gen_models')->where('slug', 'vid-simples')->value('is_active'));
    }
}
