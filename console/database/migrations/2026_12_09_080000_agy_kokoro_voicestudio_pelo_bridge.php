<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Novo provedor do cli-bridge (2026-12-09):
 *
 *  - img-agy: imagem por um CLI de assinatura exposto pelo sidecar opcional (CLI_BRIDGE_URL).
 *    Entra ativo; desative no painel se você não tem o sidecar.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'img-agy'],
            [
                'display_name' => 'Antigravity Imagine (Nano Banana · Assinatura)',
                'kind' => 'image',
                'subtype' => 'text_to_image',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'agy',
                'cost_credits' => 2,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode([
                    'async' => true,
                    'upstream' => 'Google Antigravity',
                    'task_types' => ['Text to Image'],
                ]),
                'is_active' => true,
                'is_unstable' => false,
                'sort_order' => 2,
                'min_plan' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', [
            'img-agy',
        ])->delete();
    }
};
