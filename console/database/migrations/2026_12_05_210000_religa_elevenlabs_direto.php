<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Religa o ElevenLabs DIRETO (chave da conta, provider=elevenlabs) — 2026-12-05, à tarde.
 * De manhã a chave dava 401 e 72bb1af desligou as duas narrações; o .env foi atualizado e o
 * teste das 2 (v2 e v3, /v1/tts do engine) voltou 200 com áudio real. Os do KIE
 * (kie-elevenlabs-*) continuam desligados: KIE sem chave.
 * Já aplicado em produção por UPDATE; aqui para o repo refletir o estado.
 */
return new class extends Migration
{
    private const SLUGS = ['audio-narracao', 'audio-narracao-v3'];

    public function up(): void
    {
        DB::table('gen_models')->whereIn('slug', self::SLUGS)->update([
            'is_active' => true,
            'is_unstable' => false,
            'unstable_reason' => null,
            'health_checked_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', self::SLUGS)->update([
            'is_active' => false,
            'is_unstable' => true,
            'unstable_reason' => 'Teste de 2026-12-05: elevenlabs: chave inválida (401)',
            'updated_at' => now(),
        ]);
    }
};
