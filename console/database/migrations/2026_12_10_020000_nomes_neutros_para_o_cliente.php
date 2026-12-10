<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * White-label (#6), 2026-12-10: o display_name é o que o CLIENTE lê no seletor (o operador vê o
 * rótulo descritivo pelo real_name, em web/lib/motor.ts). Os modelos visíveis ao cliente citavam
 * provedores e máquinas no nome; aqui todos passam a nomes neutros. O down() devolve os nomes antigos.
 */
return new class extends Migration
{
    /** slug => [nome neutro, nome antigo] */
    private const NOMES = [
        'audio-narracao' => ['Narração HD (Emoção)', 'ElevenLabs (Voz HD · Emoção)'],
        'audio-local-kokoro' => ['Narração rápida (PT-BR)', 'Kokoro 82M PT-BR (Estúdio Mac · Rápido)'],

        'img-google-nano2' => ['Imagem padrão (aceita referência)', 'Nano Banana (Imagem padrão · aceita referência)'],
        'img-google-nb3' => ['Imagem 3 (aceita referência)', 'Nano Banana 3 (Google · aceita referência)'],
        'img-google-nb21' => ['Imagem 2.1 (aceita referência)', 'Nano Banana 2.1 (Google · aceita referência)'],
        'img-google-nb2' => ['Imagem 2 (aceita referência)', 'Nano Banana 2 (Google · aceita referência)'],
        'img-google-nb2-lite' => ['Imagem 2 Lite (aceita referência)', 'Nano Banana 2 Lite (Google · aceita referência)'],
        'img-google-nbpro' => ['Imagem Pro (aceita referência)', 'Nano Banana Pro (Google · aceita referência)'],
        'img-grok' => ['Imagem rápida (Assinatura)', 'Grok Imagine (Rápido · Assinatura)'],
        'img-agy' => ['Imagem Estúdio B (Assinatura)', 'Antigravity Imagine (Nano Banana · Assinatura)'],

        'txt-claude' => ['Texto · Principal', 'Claude (Assinatura)'],
        'txt-topo' => ['Texto · Técnico', 'Codex (Assinatura)'],
        'txt-agy' => ['Texto · Estúdio B', 'Antigravity (Assinatura)'],
        'txt-grok' => ['Texto · Rápido', 'Grok 4.7 (Assinatura)'],
        'txt-grok-sonnet' => ['Texto · Equilibrado', 'Claude Sonnet 5.5 (via Grok)'],
        'txt-grok-fable' => ['Texto · Avançado', 'Claude Fable 5.2 (via Grok)'],
        'txt-grok-gpt' => ['Texto · Analítico', 'GPT-6.2 Sol (via Grok)'],
        'txt-grok-gemini' => ['Texto · Criativo', 'Gemini 4 Neon (via Grok)'],
        'txt-grok-gemini-flash' => ['Texto · Ágil', 'Gemini 3.8 Flash (via Grok)'],
        'txt-grok-composer' => ['Texto · Compositor', 'Composer 2.5 (via Grok)'],
        'txt-grok-muse' => ['Texto · Musa', 'Muse Spark 1.3 (via Grok)'],

        'vid-grok' => ['Vídeo com som (6 ou 10 s)', 'Grok Imagine Vídeo (Com Som · 6 ou 10 s)'],
    ];

    public function up(): void
    {
        foreach (self::NOMES as $slug => [$neutro]) {
            DB::table('gen_models')->where('slug', $slug)->update(['display_name' => $neutro, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::NOMES as $slug => [, $antigo]) {
            DB::table('gen_models')->where('slug', $slug)->update(['display_name' => $antigo, 'updated_at' => now()]);
        }
    }
};
