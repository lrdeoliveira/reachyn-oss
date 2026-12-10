<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Alinha os modelos de texto para os 3 pilares definitivos do Reachyn:
 * 1. Google AI Studio (gemini-3.8-flash) -> 'txt-google-flash'
 * 2. Cursor CLI Bridge (cursor-agent)   -> 'txt-cursor'
 * 3. MMX CLI Bridge (minimax text)       -> 'txt-rapido'
 *
 * Desativa o modelo legado 'txt-topo' (codex), que falhava por timeout/stdin.
 */
return new class extends Migration
{
    public function up(): void
    {
        $agora = now();

        // 1. Desativa 'txt-topo' (codex suspenso)
        DB::table('gen_models')
            ->where('slug', 'txt-topo')
            ->update([
                'is_active' => false,
                'updated_at' => $agora,
            ]);

        // 2. Cadastra/ativa 'txt-google-flash' (Google AI Studio Gemini 3.8 Flash)
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'txt-google-flash'],
            [
                'display_name' => 'Flash (Google AI Studio)',
                'kind' => 'text',
                'subtype' => 'chat',
                'provider' => 'google',
                'provider_model_id' => 'gemini-3.8-flash',
                'cost_credits' => 1,
                'cost_basis_micro' => 1000,
                'capabilities' => json_encode([
                    'task_types' => ['Text Generation'],
                    'upstream' => 'Google',
                ]),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 0,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );

        // 3. Cadastra/ativa 'txt-cursor' (Cursor Agent via cli-bridge)
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'txt-cursor'],
            [
                'display_name' => 'Cursor Agent (Assinatura)',
                'kind' => 'text',
                'subtype' => 'chat',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'cursor',
                'cost_credits' => 2,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode([
                    'task_types' => ['Text Generation'],
                    'upstream' => 'Cursor',
                ]),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 1,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );

        // 4. Garante/ativa 'txt-rapido' (MMX via cli-bridge)
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'txt-rapido'],
            [
                'display_name' => 'MMX (Assinatura)',
                'kind' => 'text',
                'subtype' => 'chat',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'mmx',
                'cost_credits' => 1,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode([
                    'task_types' => ['Text Generation'],
                    'upstream' => 'MiniMax',
                ]),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 2,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );

        // 5. Garante que img-cli-cursor está ativo e com flags corretas
        DB::table('gen_models')
            ->where('slug', 'img-cli-cursor')
            ->update([
                'is_active' => true,
                'updated_at' => $agora,
            ]);
    }

    public function down(): void
    {
        DB::table('gen_models')
            ->whereIn('slug', ['txt-google-flash', 'txt-cursor'])
            ->delete();

        DB::table('gen_models')
            ->where('slug', 'txt-topo')
            ->update([
                'is_active' => true,
            ]);
    }
};
