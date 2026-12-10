<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ElevenLabs direto só para o plano unlimited (a org do dono) — 2026-12-05. O Reachyn ainda é
 * pessoal, e a conta ElevenLabs cobra por caractere com saldo curto (10 mil caracteres); a
 * narração cobra 1 crédito fixo e o áudio é ilimitado nos planos, então cliente não pode usar.
 * Os demais planos ficam com o MiniMax (audio-mmx-tts). Já aplicado em produção por UPDATE.
 */
return new class extends Migration
{
    private const SLUGS = ['audio-narracao', 'audio-narracao-v3'];

    public function up(): void
    {
        DB::table('gen_models')->whereIn('slug', self::SLUGS)->update(['min_plan' => 'unlimited', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', self::SLUGS)->update(['min_plan' => null, 'updated_at' => now()]);
    }
};
