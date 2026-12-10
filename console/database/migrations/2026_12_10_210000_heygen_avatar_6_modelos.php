<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adiciona os modelos Avatar 6 Turbo e Avatar 6 Pro ao catálogo de geração (gen_models).
 */
return new class extends Migration
{
    public function up(): void
    {
        $agora = now();
        $capabilities = json_encode([
            'task_types' => ['Lip Sync', 'Talking Photo', 'Avatar'],
            'resolutions' => ['1080p', '2k'],
            'upstream' => 'HeyGen',
            'refs' => true,
            'refs_max' => 1,
        ]);

        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'vid-heygen-avatar-6-turbo'],
            [
                'display_name' => 'Avatar 6 Turbo (Apresentador · até 2K)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'heygen',
                'provider_model_id' => 'heygen-avatar-6-turbo',
                'cost_credits' => 45,
                'cost_basis_micro' => 225000,
                'capabilities' => $capabilities,
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 4,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );

        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'vid-heygen-avatar-6-pro'],
            [
                'display_name' => 'Avatar 6 Pro (Apresentador · 2K Cinema)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'heygen',
                'provider_model_id' => 'heygen-avatar-6',
                'cost_credits' => 85,
                'cost_basis_micro' => 425000,
                'capabilities' => $capabilities,
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 5,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );
    }

    public function down(): void
    {
        DB::table('gen_models')
            ->whereIn('slug', ['vid-heygen-avatar-6-turbo', 'vid-heygen-avatar-6-pro'])
            ->delete();
    }
};
