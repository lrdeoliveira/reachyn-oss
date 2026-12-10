<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Grok pelo reachyn-cli-bridge (adapter `grok`), na assinatura.
 *
 * Medido na ponte da VPS em 2026-12-07:
 *   - imagem 9:16 → JPG 720x1280 em cerca de 35 s;
 *   - vídeo a partir de imagem, 5 s em 720p → MP4 h264 + aac (com som) em 99 s; o quadro segue
 *     a proporção da imagem dada (816x1104 no teste), não o formato pedido;
 *   - vídeo só por texto, 10 s em 720p 9:16 → 720x1280 em 78 s.
 *
 * A imagem entra SEM `refs`: o adapter aceita imagem de referência, mas esse caminho não foi
 * medido — declarar sem provar é o que queima geração do cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'img-grok'],
            [
                'display_name' => 'Grok Imagine (Rápido · Assinatura)',
                'kind' => 'image',
                'subtype' => 'text_to_image',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'grok',
                'cost_credits' => 2,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode([
                    'async' => true, 'upstream' => 'xAI',
                    'task_types' => ['Text to Image'],
                ]),
                'is_active' => true,
                'is_unstable' => false,
                'sort_order' => 1,
                'min_plan' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'vid-grok'],
            [
                'display_name' => 'Grok Imagine Vídeo (Com Som · 5 ou 10 s)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'grok',
                'cost_credits' => 30,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode([
                    'async' => true, 'upstream' => 'xAI', 'durations' => [5, 10],
                    'task_types' => ['Text to Video', 'Image to Video'],
                ]),
                'is_active' => true,
                'is_unstable' => false,
                'sort_order' => 11,
                'min_plan' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', ['img-grok', 'vid-grok'])->delete();
    }
};
