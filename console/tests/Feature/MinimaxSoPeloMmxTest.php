<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MinimaxSoPeloMmxTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_direta_da_minimax_fica_inativa_e_o_mmx_segue_ativo(): void
    {
        foreach (['img-padrao' => 'minimax', 'vid-simples' => 'minimax', 'img-cli-mmx' => 'cli-bridge', 'vid-mmx-cli' => 'cli-bridge'] as $slug => $prov) {
            DB::table('gen_models')->updateOrInsert(['slug' => $slug], [
                'display_name' => $slug, 'kind' => str_starts_with($slug, 'img') ? 'image' : 'video',
                'provider' => $prov, 'provider_model_id' => $slug, 'cost_credits' => 1, 'is_active' => true,
            ]);
        }

        (require database_path('migrations/2026_12_05_150000_minimax_so_pelo_mmx.php'))->up();

        $ativo = fn (string $s) => (bool) DB::table('gen_models')->where('slug', $s)->value('is_active');
        $this->assertFalse($ativo('img-padrao'));
        $this->assertFalse($ativo('vid-simples'));
        $this->assertTrue($ativo('img-cli-mmx'));
        $this->assertTrue($ativo('vid-mmx-cli'));
    }
}
