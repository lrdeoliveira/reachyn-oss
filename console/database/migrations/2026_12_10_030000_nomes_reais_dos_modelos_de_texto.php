<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * pedido do dono (2026-12-10): os modelos de TEXTO voltam ao nome real ("precisamos voltar o
 * nome dos modelos de texto"). Desfaz só a parte de texto de 2026_12_10_020000; imagem, vídeo e
 * narração seguem com nome neutro. O down() devolve os nomes neutros.
 */
return new class extends Migration
{
    /** slug => [nome real, nome neutro] */
    private const NOMES = [
        'txt-claude' => ['Claude (Assinatura)', 'Texto · Principal'],
        'txt-topo' => ['Codex (Assinatura)', 'Texto · Técnico'],
        'txt-agy' => ['Antigravity (Assinatura)', 'Texto · Estúdio B'],
        'txt-grok' => ['Grok 4.7 (Assinatura)', 'Texto · Rápido'],
        'txt-grok-sonnet' => ['Claude Sonnet 5.5 (via Grok)', 'Texto · Equilibrado'],
        'txt-grok-fable' => ['Claude Fable 5.2 (via Grok)', 'Texto · Avançado'],
        'txt-grok-gpt' => ['GPT-6.2 Sol (via Grok)', 'Texto · Analítico'],
        'txt-grok-gemini' => ['Gemini 4 Neon (via Grok)', 'Texto · Criativo'],
        'txt-grok-gemini-flash' => ['Gemini 3.8 Flash (via Grok)', 'Texto · Ágil'],
        'txt-grok-composer' => ['Composer 2.5 (via Grok)', 'Texto · Compositor'],
        'txt-grok-muse' => ['Muse Spark 1.3 (via Grok)', 'Texto · Musa'],
    ];

    public function up(): void
    {
        foreach (self::NOMES as $slug => [$real]) {
            DB::table('gen_models')->where('slug', $slug)->update(['display_name' => $real, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::NOMES as $slug => [, $neutro]) {
            DB::table('gen_models')->where('slug', $slug)->update(['display_name' => $neutro, 'updated_at' => now()]);
        }
    }
};
