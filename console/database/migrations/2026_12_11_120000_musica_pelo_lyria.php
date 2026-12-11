<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Música pelo Lyria do Google (decisão do produto em 2026-12-11: "estamos usando Lyria Pro para
 * músicas", "não usa o KIE"). O Lyria 3 Pro é o padrão; o 3.5 é a geração atual e o Clip faz
 * trechos de até 30 s. Os modelos de máquina (YuE2 no Colab) continuam como estão.
 */
return new class extends Migration
{
    private const MODELOS = [
        ['audio-lyria-pro', 'Lyria 3 Pro (Música inteira)', 'lyria-3-pro-preview', 10],
        ['audio-lyria-35', 'Lyria 3.5 (Geração atual)', 'lyria-3.5', 20],
        ['audio-lyria-clip', 'Lyria 3 Clip (Trechos até 30 s)', 'lyria-3-clip-preview', 30],
    ];

    public function up(): void
    {
        foreach (self::MODELOS as [$slug, $nome, $id, $ordem]) {
            DB::table('gen_models')->updateOrInsert(['slug' => $slug], [
                'display_name' => $nome, 'kind' => 'audio', 'subtype' => 'music',
                'provider' => 'google', 'provider_model_id' => $id,
                'cost_credits' => 1, 'is_active' => true, 'sort_order' => $ordem,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', array_column(self::MODELOS, 0))->delete();
    }
};
