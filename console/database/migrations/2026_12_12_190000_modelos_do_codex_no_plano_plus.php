<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Modelos do Codex pelo plano Plus (2026-12-12): a assinatura passou do plano de entrada para o
 * Plus e a CLI passou a listar a família nova. Cada modelo entra como opção própria do seletor
 * de texto, escolhido na ponte por "codex@<modelo>" (mesmo desenho de claude@ e grok@).
 *
 * Medido na máquina local em 2026-12-12 com os argumentos da ponte, pedido curto: Astra 6 s, Sol 5 s,
 * Terra 4 s, Luna 3 s. `txt-topo` (Codex sem modelo escolhido) continua como está.
 */
return new class extends Migration
{
    private const NOVOS = [
        ['txt-codex-astra', 'GPT-6.3 Astra (Codex · Assinatura)', 'codex@gpt-6.3-astra', 20],
        ['txt-codex-sol', 'GPT-6.2 Sol (Codex · Assinatura)', 'codex@gpt-6.2-sol', 21],
        ['txt-codex-terra', 'GPT-6.1 Terra (Codex · Assinatura)', 'codex@gpt-6.1-terra', 22],
        ['txt-codex-luna', 'GPT-6 Luna (Codex · Assinatura)', 'codex@gpt-6-luna', 23],
    ];

    public function up(): void
    {
        foreach (self::NOVOS as [$slug, $nome, $adapter, $ordem]) {
            $dados = [
                'display_name' => $nome,
                'kind' => 'text',
                'subtype' => 'chat',
                'provider' => 'cli-bridge',
                'provider_model_id' => $adapter,
                'cost_credits' => 2,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode(['upstream' => 'OpenAI', 'task_types' => ['Text Generation']]),
                'is_active' => true,
                'is_unstable' => false,
                'unstable_reason' => null,
                'sort_order' => $ordem,
                'min_plan' => null,
                'updated_at' => now(),
            ];
            if (DB::table('gen_models')->where('slug', $slug)->exists()) {
                DB::table('gen_models')->where('slug', $slug)->update($dados);
            } else {
                DB::table('gen_models')->insert($dados + ['slug' => $slug, 'created_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', array_column(self::NOVOS, 0))->delete();
    }
};
