<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo ajustado pelo TESTE REAL de todos os modelos ativos (2026-12-05, pedido do dono:
 * "temos que ajustar os modelos disponíveis, testa tudo que temos disponível"). Cada um rodou uma
 * geração mínima em produção; sai do ar quem falhou por motivo que não se resolve sozinho.
 *
 * Ficam no catálogo, inativos e marcados com o motivo: quando a causa for resolvida (chave nova,
 * login da CLI), reativar no Filament.
 *
 * Ficou ATIVO o txt-google-flash: falhou com 503 "high demand" (passageiro) e tem reserva.
 */
return new class extends Migration
{
    private const MOTIVOS = [
        // Agregador sem chave (painel de chaves: kie não configurado; /v1/saldo = 0).
        'img-kie-ideogram-2' => 'kie: sem chave',
        'img-kie-flux-pro' => 'kie: sem chave',
        'img-kie-imagen-3' => 'kie: sem chave',
        'edit-kie-upscale' => 'kie: sem chave',
        'edit-kie-remove-bg' => 'kie: sem chave',
        'vid-kie-kling-3-pro' => 'kie: sem chave',
        'vid-kie-kling-26' => 'kie: sem chave',
        'vid-kie-seedance-2' => 'kie: sem chave',
        'vid-kie-seedance-pro' => 'kie: sem chave',
        'vid-kie-wan-27' => 'kie: sem chave',
        'vid-kie-omnihuman' => 'kie: sem chave',
        'vid-kie-hailuo-turbo' => 'kie: sem chave',
        // Google: a chave atual não tem Veo e a de imagem estourou a cota do nível gratuito.
        'vid-premium' => 'veo: modelo não disponível para a chave (404)',
        'img-google-nano2' => 'google image: cota esgotada (429)',
        // CLI do Cursor deslogada no host (precisa de `agent login`).
        'img-cli-cursor' => 'cursor: login da CLI expirado',
        'txt-cursor' => 'cursor: login da CLI expirado',
        // ElevenLabs com chave inválida (401). A reserva respondia com OUTRA voz e escondia a falha.
        'audio-narracao' => 'elevenlabs: chave inválida (401)',
        'audio-narracao-v3' => 'elevenlabs: chave inválida (401)',
    ];

    public function up(): void
    {
        foreach (self::MOTIVOS as $slug => $motivo) {
            DB::table('gen_models')->where('slug', $slug)->update([
                'is_active' => false,
                'is_unstable' => true,
                'unstable_reason' => 'Teste de 2026-12-05: '.$motivo,
                'health_checked_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', array_keys(self::MOTIVOS))->update([
            'is_active' => true,
            'is_unstable' => false,
            'unstable_reason' => null,
            'updated_at' => now(),
        ]);
    }
};
