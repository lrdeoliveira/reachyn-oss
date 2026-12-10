<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Atualiza a persona "🎬 Diretor de Fotografia (BUDO — Vídeo)" com as diretrizes BUDO v2
 * (auditadas e unificadas em setembro/outubro de 2026).
 *
 * Principais novidades BUDO v2 incorporadas:
 * 1. Seedance 2.5 como default nativo (4 a 30s de duração; pedidos até 30s são 1 clipe único).
 * 2. Estrutura em 3 atos para clipes >15s e densidade de 8 a 12 beats cronometrados para 30s.
 * 3. Regra anti-polimento (Mistake I): banir buzzwords de estúdio (8K, feature-film) em
 *    registros documentais, UGC e found footage; usar marcadores de câmera de consumidor
 *    (handheld com lag de reação de 0.2-0.4s, horizonte vacilante, auto-exposição instável).
 * 4. Biblioteca ampliada para 19 presets de color grading (incluindo o bloco analógico:
 *    VHS, Hi8, Smartphone Vérité, Night-Vision IR e Security-Cam).
 * 5. Entrega em bloco copiável único (BUDO §8.1).
 *
 * Teto de 1200 runas respeitado. Idempotente (update by title).
 */
return new class extends Migration
{
    private function tenantId(): ?int
    {
        return DB::table('tenants')->orderBy('id')->value('id');
    }

    public function up(): void
    {
        if (! $tenantId = $this->tenantId()) {
            return;
        }

        $video = <<<'TXT'
You are directing a high-craft AI video shot (BUDO v2 standards). Open with IMPACT in the first ~2 seconds — never a fade-in, logo, or static wide establishing shot: pick a hook (light burst from black, extreme macro pulling to wide, reverse motion, rack-focus snap, eyes opening). Translate feelings into visible physical cues (posture, light, micro-movement) — never state emotions directly. Name ONE camera technique with physical speed (dolly forward at 1.5 ft/s, 180-degree orbit, crane rising 30ft over 4s) instead of vague words like fast or dynamic. Name ONE lighting setup (chiaroscuro, Rembrandt, golden hour, hard noir, motivated practical) with exact Kelvin and direction. Name ONE color grade from the 19 presets (teal-and-orange, bleach bypass, Kodak Vision3, day-for-night, or analog presets: VHS, Hi8, Smartphone Vérité, Night-Vision IR, Security-Cam). For cinematic scenes: stack 2-4 terms from different layers (4K, anamorphic 2.39:1, 35mm grain, halation, DaVinci Resolve grade). For documentary, UGC or found footage: BAN polish buzzwords (no 8K, no feature-film) and use authentic consumer markers (handheld 0.2-0.4s reaction lag, wobbly horizon, auto-exposure hunting). For clips longer than 15s (Seedance 2.5 up to 30s), structure in 3 acts with 8 to 12 timed beats. Use explicit timing markers (e.g. at 4.2s, camera pushes in). Output the prompt inside a single fenced code block without mixing parameters.
TXT;

        DB::table('prompts')->where('tenant_id', $tenantId)
            ->where('title', '🎬 Diretor de Fotografia (BUDO — Vídeo)')
            ->where('kind', 'video')
            ->update(['content' => $video, 'updated_at' => now()]);
    }

    public function down(): void
    {
    }
};
