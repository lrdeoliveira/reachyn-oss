<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Texto: Claude Sonnet 5.5 e Claude Haiku 5.5 pela assinatura do Claude (CLI na VPS), no lugar do
 * Antigravity (agy), que ficou sem cota ("Individual quota reached", 2026-12-12). Pedido do
 * O dono em 2026-12-12: "vamos usar o sonnet ou haiku via claude".
 *
 * `provider_model_id = claude@<modelo>`: a ponte resolve em textAdapterFor (--model) e o engine
 * libera em cliTextAdapter. Medido na VPS em 2026-12-12: Sonnet 5,0 s e Haiku 4,2 s num "ok".
 *
 * O txt-agy só é DESLIGADO (is_active=false), não apagado: volta com um update se a cota voltar.
 * A imagem do agy (img-agy) não muda.
 */
return new class extends Migration
{
    private const MODELOS = [
        ['txt-claude-sonnet', 'Claude Sonnet 5.5 (Assinatura)', 'claude-sonnet-5-5', 4],
        ['txt-claude-haiku', 'Claude Haiku 5.5 (Assinatura)', 'claude-haiku-5-5', 5],
    ];

    public function up(): void
    {
        foreach (self::MODELOS as [$slug, $nome, $modelo, $ordem]) {
            $dados = [
                'display_name' => $nome,
                'kind' => 'text',
                'subtype' => 'chat',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'claude@'.$modelo,
                'cost_credits' => 2,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode(['upstream' => 'Anthropic', 'via' => 'claude', 'task_types' => ['Text Generation']]),
                'is_active' => true,
                'is_unstable' => false,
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
        DB::table('gen_models')->where('slug', 'txt-agy')->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', array_column(self::MODELOS, 0))->delete();
        DB::table('gen_models')->where('slug', 'txt-agy')->update(['is_active' => true, 'updated_at' => now()]);
    }
};
