<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MiniMax SÓ PELO MMX (o dono, 2026-12-05: "o minimax estamos usando o mmx").
 *
 * Imagem e vídeo MiniMax saem pela CLI mmx (assinatura, via reachyn-cli-bridge): img-cli-mmx,
 * img-referencia e vid-mmx-cli. As entradas da API direta (img-padrao = image-01 e vid-simples =
 * Hailuo 2.3) tinham voltado a ficar ativas em 2026-10-08 como "Contingência" e apareciam nos
 * seletores ao lado das do mmx — o mesmo modelo duas vezes, uma delas cobrando pela API.
 *
 * Ficam no catálogo, INATIVAS, como contingência de verdade: se o bridge cair, reativar no Filament.
 */
return new class extends Migration
{
    private const API = ['img-padrao', 'vid-simples'];

    public function up(): void
    {
        DB::table('gen_models')->whereIn('slug', self::API)->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', self::API)->update(['is_active' => true, 'updated_at' => now()]);
    }
};
