<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Modelos de TEXTO pela assinatura, via reachyn-cli-bridge (pedido do dono, 2026-12-09:
 * "liga todos"). Até aqui o seletor de texto só tinha o MiniMax, e quando a janela dele zera
 * (aconteceu neste dia) todo texto do app para junto.
 *
 * Medido na VPS em 2026-12-09, pedido curto com saída JSON, pelos mesmos argumentos da ponte:
 * Antigravity 8 s, Claude 10 s, Grok 14 s. O Codex já existia como `txt-topo` (desligado e
 * marcado instável em 2026-10-04); volta ligado e a sonda `reachyn:check-text-health` o marca de
 * novo se continuar falhando.
 */
return new class extends Migration
{
    private const NOVOS = [
        ['txt-claude', 'Claude (Assinatura)', 'claude', 'Anthropic', 3],
        ['txt-topo', 'Codex (Assinatura)', 'codex', 'OpenAI', 4],
        ['txt-agy', 'Antigravity (Assinatura)', 'agy', 'Google Antigravity', 5],
        ['txt-grok', 'Grok (Assinatura)', 'grok', 'xAI', 6],
    ];

    public function up(): void
    {
        foreach (self::NOVOS as [$slug, $nome, $adapter, $upstream, $ordem]) {
            $dados = [
                'display_name' => $nome,
                'kind' => 'text',
                'subtype' => 'chat',
                'provider' => 'cli-bridge',
                'provider_model_id' => $adapter,
                'cost_credits' => 2,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode(['upstream' => $upstream, 'task_types' => ['Text Generation']]),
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
        DB::table('gen_models')->whereIn('slug', ['txt-claude', 'txt-agy', 'txt-grok'])->delete();
        DB::table('gen_models')->where('slug', 'txt-topo')->update([
            'display_name' => 'Avançado (assinatura)', 'is_active' => false, 'updated_at' => now(),
        ]);
    }
};
