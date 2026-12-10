<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * pedido do dono (2026-12-10, "eu não vejo modelos do elevenlabs"): a narração volta a dizer
 * ElevenLabs no nome, como os modelos de texto (030000). O down() devolve os nomes neutros.
 */
return new class extends Migration
{
    /** slug => [nome real, nome anterior] */
    private const NOMES = [
        'audio-narracao' => ['ElevenLabs (Voz HD · Emoção)', 'Narração HD (Emoção)'],
        'audio-narracao-v3' => ['ElevenLabs v3 (Narração expressiva)', 'Narração expressiva (v3)'],
    ];

    public function up(): void
    {
        foreach (self::NOMES as $slug => [$real]) {
            DB::table('gen_models')->where('slug', $slug)->update(['display_name' => $real, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::NOMES as $slug => [, $antes]) {
            DB::table('gen_models')->where('slug', $slug)->update(['display_name' => $antes, 'updated_at' => now()]);
        }
    }
};
