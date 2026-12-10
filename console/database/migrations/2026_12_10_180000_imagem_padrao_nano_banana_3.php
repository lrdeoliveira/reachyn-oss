<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 2026-12-10, decisão do dono: a imagem padrão é o Nano Banana 3. Sobe para o topo do seletor e troca os rótulos. */
return new class extends Migration
{
    /** slug => [[ordem nova, nome novo], [ordem antiga, nome antigo]] */
    private const MUDA = [
        'img-google-nb3' => [[0, 'Nano Banana 3 (Imagem padrão · aceita referência)'], [1, 'Nano Banana 3 (Google · aceita referência)']],
        'img-google-nano2' => [[1, 'Nano Banana (Econômico · aceita referência)'], [0, 'Nano Banana (Imagem padrão · aceita referência)']],
    ];

    public function up(): void
    {
        foreach (self::MUDA as $slug => [[$ordem, $nome]]) {
            DB::table('gen_models')->where('slug', $slug)->update(['sort_order' => $ordem, 'display_name' => $nome, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::MUDA as $slug => [, [$ordem, $nome]]) {
            DB::table('gen_models')->where('slug', $slug)->update(['sort_order' => $ordem, 'display_name' => $nome, 'updated_at' => now()]);
        }
    }
};
