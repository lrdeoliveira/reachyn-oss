<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tira o nome da fonte ("BUDO") do título das personas de direção de fotografia, que o cliente vê
 * no seletor de Estilo. pedido do dono em 2026-12-07. Só o título muda; o conteúdo fica.
 */
return new class extends Migration
{
    private const TROCAS = [
        '🎬 Diretor de Fotografia (BUDO)' => '🎬 Diretor de Fotografia',
        '🎬 Diretor de Fotografia (BUDO — Vídeo)' => '🎬 Diretor de Fotografia (Vídeo)',
    ];

    public function up(): void
    {
        foreach (self::TROCAS as $antes => $depois) {
            DB::table('prompts')->where('title', $antes)->update(['title' => $depois]);
        }
    }

    public function down(): void
    {
        foreach (self::TROCAS as $antes => $depois) {
            DB::table('prompts')->where('title', $depois)->update(['title' => $antes]);
        }
    }
};
