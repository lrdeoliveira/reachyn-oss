<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Modelos de TEXTO que o agente do Grok expõe na mesma assinatura (`grok models`), escolhidos por
 * `-m` (pedido do dono, 2026-12-09: "temos outros modelos dentro do grok").
 *
 * `provider_model_id = grok@<modelo>`: a ponte resolve em textAdapterFor e o engine libera em
 * cliTextAdapter. Medido na VPS em 2026-12-09 com um pedido de três ganchos em JSON, todos
 * responderam: Claude Sonnet 5.5 7 s, Composer 2.5 10 s, Muse Spark 1.3 10 s, GPT-6.2 Sol 14 s,
 * Claude Fable 5.2 16 s, Gemini 3.8 Flash 22 s, Gemini 4 Neon 26 s (Grok 4.7, o padrão: 32 s).
 */
return new class extends Migration
{
    private const MODELOS = [
        ['txt-grok-sonnet', 'Claude Sonnet 5.5 (via Grok)', 'claude-sonnet-5-5', 'Anthropic', 10],
        ['txt-grok-fable', 'Claude Fable 5.2 (via Grok)', 'claude-fable-5-2', 'Anthropic', 11],
        ['txt-grok-gpt', 'GPT-6.2 Sol (via Grok)', 'gpt-6.2-sol', 'OpenAI', 12],
        ['txt-grok-gemini', 'Gemini 4 Neon (via Grok)', 'gemini-4-neon', 'Google', 13],
        ['txt-grok-gemini-flash', 'Gemini 3.8 Flash (via Grok)', 'gemini-3.8-flash', 'Google', 14],
        ['txt-grok-composer', 'Composer 2.5 (via Grok)', 'composer-2.5', 'Cursor', 15],
        ['txt-grok-muse', 'Muse Spark 1.3 (via Grok)', 'muse-spark-1.3', 'Meta', 16],
    ];

    public function up(): void
    {
        foreach (self::MODELOS as [$slug, $nome, $modelo, $upstream, $ordem]) {
            $dados = [
                'display_name' => $nome,
                'kind' => 'text',
                'subtype' => 'chat',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'grok@'.$modelo,
                'cost_credits' => 2,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode(['upstream' => $upstream, 'via' => 'grok', 'task_types' => ['Text Generation']]),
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
        DB::table('gen_models')->where('slug', 'txt-grok')->update(['display_name' => 'Grok 4.7 (Assinatura)', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', array_column(self::MODELOS, 0))->delete();
    }
};
