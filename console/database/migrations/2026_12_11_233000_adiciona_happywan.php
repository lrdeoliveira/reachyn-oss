<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HappyWan (Alibaba) pela API da Higgsfield, 2026-12-11 (pedido do dono: "pode fazer").
 * Texto/imagem → vídeo, 2 a 45 s, áudio nativo. Teste real: 480p 5 s em ~3 min, qualidade no
 * nível do Seedance 2.5 pela metade do preço. Preço do POST /estimate, régua de 200 créditos
 * por US$: 480p US$0,05/s · 720p 0,10 · 1080p 0,20. Só do operador (provider higgsfield).
 */
return new class extends Migration
{
    public function up(): void
    {
        $faixas = ['480p' => 0.05, '720p' => 0.10, '1080p' => 0.20];
        $qualities = [];
        foreach ($faixas as $k => $usd) {
            $qualities[] = ['key' => $k, 'label' => $k, 'p5' => (int) ceil(round($usd * 5 * 200, 4)), 'p10' => (int) ceil(round($usd * 10 * 200, 4))];
        }
        DB::table('gen_models')->updateOrInsert(['slug' => 'vid-higgsfield-happywan'], [
            'display_name' => 'HappyWan (Até 45 s · Áudio Nativo)',
            'kind' => 'video', 'subtype' => 'image_to_video',
            'provider' => 'higgsfield', 'provider_model_id' => 'alibaba/happy-wan',
            'cost_credits' => $qualities[0]['p5'],
            'cost_basis_micro' => 250000,
            'capabilities' => json_encode([
                'task_types' => ['Text to Video', 'Image to Video'],
                'durations' => [5, 10],
                'aspect_ratios' => ['16:9', '9:16', '1:1', '4:3', '3:4', '21:9'],
                'audio' => true, 'async' => true,
                'refs' => true, 'refs_max' => 1,
                'upstream' => 'Higgsfield',
                'usd_por_segundo' => $faixas,
                'higgsfield' => ['qualities' => $qualities, 'default_quality' => '480p'],
            ]),
            'is_active' => true, 'min_plan' => null, 'sort_order' => 39,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('gen_models')->where('slug', 'vid-higgsfield-happywan')->delete();
    }
};
