<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Desliga o Gemini de texto (txt-google-flash) a pedido do dono — 2026-12-05. Estava marcado
 * instável; o default de texto (ResolvesTextModel) já degradava para o MiniMax (txt-rapido) e
 * continua caindo nele. Já aplicado em produção por UPDATE.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('gen_models')->where('slug', 'txt-google-flash')->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('gen_models')->where('slug', 'txt-google-flash')->update(['is_active' => true, 'updated_at' => now()]);
    }
};
