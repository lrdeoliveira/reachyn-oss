<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Imagem pelo Codex (2026-12-12): com o plano Plus a CLI do Codex gera imagem (GPT Image) na
 * assinatura. Entra como modelo de imagem pela ponte de CLIs, só texto para imagem. Medido:
 * 41 s na máquina local e 47 s na VPS.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dados = [
            'display_name' => 'GPT Image (Codex · Assinatura)',
            'kind' => 'image',
            'subtype' => 'text_to_image',
            'provider' => 'cli-bridge',
            'provider_model_id' => 'codex',
            'cost_credits' => 2,
            'cost_basis_micro' => 0,
            'capabilities' => json_encode(['async' => true, 'upstream' => 'OpenAI', 'task_types' => ['Text to Image']]),
            'is_active' => true,
            'is_unstable' => false,
            'sort_order' => 3,
            'min_plan' => null,
            'updated_at' => now(),
        ];
        if (DB::table('gen_models')->where('slug', 'img-cli-codex')->exists()) {
            DB::table('gen_models')->where('slug', 'img-cli-codex')->update($dados);
        } else {
            DB::table('gen_models')->insert($dados + ['slug' => 'img-cli-codex', 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('gen_models')->where('slug', 'img-cli-codex')->delete();
    }
};
