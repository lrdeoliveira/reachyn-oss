<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MiniMax-H3-Image pelo mmx (CLI 1.0.31, 2026-12-05). Testado em produção: 1536x2720 em 9:16, ~13 s,
 * pela assinatura (cota "geral"). Aceita referência (edição/ancoragem via --image), por isso
 * `refs` — vira opção também do "Editar com texto" da Galeria.
 *
 * O vídeo MiniMax-H3 NÃO entra: o plano atual recusa ("tier does not support this model", 2068).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'img-mmx-h3'],
            [
                'display_name' => 'MiniMax H3 Image (2K · Formato livre · Edição)',
                'kind' => 'image',
                'subtype' => 'text_to_image',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'mmx-h3-image',
                'cost_credits' => 2,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode([
                    'async' => true, 'upstream' => 'MiniMax', 'refs' => true, 'refs_max' => 1,
                    'task_types' => ['Text to Image', 'Image to Image'],
                ]),
                'is_active' => true,
                'is_unstable' => false,
                'sort_order' => 0,
                'min_plan' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('gen_models')->where('slug', 'img-mmx-h3')->delete();
    }
};
