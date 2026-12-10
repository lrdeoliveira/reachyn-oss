<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adiciona os modelos do HeyGen ao catálogo (gen_models):
 *   - vid-heygen-video: HeyGen Video 1 (Cena · Fotorrealismo) para t2v/i2v via /v3/models/videos
 *   - vid-heygen-avatar: HeyGen Avatar (Apresentador · Lip Sync) para fala sincronizada via /v3/videos
 */
return new class extends Migration
{
    public function up(): void
    {
        $agora = now();

        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'vid-heygen-video'],
            [
                'display_name' => 'HeyGen Video 1 (Cena · Fotorrealismo)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'heygen',
                'provider_model_id' => 'heygen-video-1',
                'cost_credits' => 30,
                'cost_basis_micro' => 150000,
                'capabilities' => json_encode([
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 10],
                    'aspect_ratios' => ['16:9', '9:16'],
                    'resolutions' => ['768p', '480p', '2k'],
                    'upstream' => 'HeyGen',
                    'refs' => true,
                    'refs_max' => 1,
                ]),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 15,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );

        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'vid-heygen-avatar'],
            [
                'display_name' => 'HeyGen Avatar (Apresentador · Lip Sync)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'heygen',
                'provider_model_id' => 'heygen-avatar',
                'cost_credits' => 60,
                'cost_basis_micro' => 300000,
                'capabilities' => json_encode([
                    'task_types' => ['Lip Sync', 'Talking Photo'],
                    'upstream' => 'HeyGen',
                    'refs' => true,
                    'refs_max' => 1,
                ]),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 6,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );
    }

    public function down(): void
    {
        DB::table('gen_models')
            ->whereIn('slug', ['vid-heygen-video', 'vid-heygen-avatar'])
            ->delete();
    }
};
