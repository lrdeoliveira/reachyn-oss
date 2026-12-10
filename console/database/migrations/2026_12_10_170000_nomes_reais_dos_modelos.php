<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-10, decisão do dono: "preciso saber quem gerou o vídeo, é para usar os modelos reais,
 * os nomes". O Reachyn é de uso interno (cadastro fechado), então o seletor e a etiqueta da galeria
 * mostram o modelo de verdade. Desfaz a 2026_12_10_020000 (nomes neutros) e corrige a etiqueta
 * das mídias geradas enquanto o nome neutro valeu. O down() devolve os neutros.
 */
return new class extends Migration
{
    /** slug => [nome real, nome neutro] */
    private const NOMES = [
        'audio-narracao' => ['ElevenLabs (Voz HD · Emoção)', 'Narração HD (Emoção)'],
        'audio-local-kokoro' => ['Kokoro 82M PT-BR (Estúdio Mac · Rápido)', 'Narração rápida (PT-BR)'],

        'img-google-nano2' => ['Nano Banana (Imagem padrão · aceita referência)', 'Imagem padrão (aceita referência)'],
        'img-referencia' => ['Nano Banana (Âncora de personagem · Referência i2i)', 'Âncora de personagem (Referência i2i)'],
        'img-google-nb3' => ['Nano Banana 3 (Google · aceita referência)', 'Imagem 3 (aceita referência)'],
        'img-google-nb21' => ['Nano Banana 2.1 (Google · aceita referência)', 'Imagem 2.1 (aceita referência)'],
        'img-google-nb2' => ['Nano Banana 2 (Google · aceita referência)', 'Imagem 2 (aceita referência)'],
        'img-google-nb2-lite' => ['Nano Banana 2 Lite (Google · aceita referência)', 'Imagem 2 Lite (aceita referência)'],
        'img-google-nbpro' => ['Nano Banana Pro (Google · aceita referência)', 'Imagem Pro (aceita referência)'],
        'img-grok' => ['Grok Imagine (Rápido · Assinatura)', 'Imagem rápida (Assinatura)'],
        'img-agy' => ['Antigravity Imagine (Nano Banana · Assinatura)', 'Imagem Estúdio B (Assinatura)'],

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

        'vid-grok' => ['Grok Imagine Vídeo (Com Som · 6 ou 10 s)', 'Vídeo com som (6 ou 10 s)'],
    ];

    public function up(): void
    {
        $troca = [];
        foreach (self::NOMES as $slug => [$real, $neutro]) {
            DB::table('gen_models')->where('slug', $slug)->update(['display_name' => $real, 'updated_at' => now()]);
            $troca[$neutro] = $real;
        }

        // A etiqueta "quem gerou" fica gravada em cada mídia (drafts.media[].model) na hora da
        // geração: corrige as que saíram com o nome neutro (ele só valeu em 2026-12-10).
        DB::table('drafts')->where('updated_at', '>=', '2026-12-10 00:00:00')->whereNotNull('media')
            ->orderBy('id')->select(['id', 'media'])->chunkById(200, function ($drafts) use ($troca) {
                foreach ($drafts as $d) {
                    $midia = json_decode((string) $d->media, true);
                    if (! is_array($midia)) {
                        continue;
                    }
                    $mudou = false;
                    foreach ($midia as &$item) {
                        foreach (['model', 'image_model'] as $campo) {
                            if (is_array($item) && is_string($item[$campo] ?? null) && isset($troca[$item[$campo]])) {
                                $item[$campo] = $troca[$item[$campo]];
                                $mudou = true;
                            }
                        }
                    }
                    unset($item);
                    if ($mudou) {
                        DB::table('drafts')->where('id', $d->id)->update(['media' => json_encode($midia)]);
                    }
                }
            });
    }

    public function down(): void
    {
        foreach (self::NOMES as $slug => [, $neutro]) {
            DB::table('gen_models')->where('slug', $slug)->update(['display_name' => $neutro, 'updated_at' => now()]);
        }
    }
};
