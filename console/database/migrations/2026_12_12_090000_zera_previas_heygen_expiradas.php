<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 🔇 Prévias de voz da HeyGen Voice que EXPIRAM: 3 vozes de design trouxeram preview_url em
 * files2.heygen.ai com URL assinada (Expires=1797465600, 16/12/2026). Depois disso o botão
 * "Amostra" tocaria um 403. Zera só essas (a tela já trata preview_url nulo: desabilita o botão
 * "Esta voz não tem amostra pronta"). As de resource2.heygen.ai/voice_preview não expiram.
 *
 * As vozes vivem em gen_models.capabilities -> heygen.voices dos modelos audio-heygen-voice-1(-turbo).
 * Só dados; rodar de novo não muda nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('gen_models')->whereIn('slug', ['audio-heygen-voice-1', 'audio-heygen-voice-1-turbo'])->get() as $m) {
            $caps = json_decode((string) $m->capabilities, true);
            $vozes = $caps['heygen']['voices'] ?? null;
            if (! is_array($vozes)) {
                continue;
            }
            $mudou = false;
            foreach ($vozes as $i => $v) {
                $url = is_array($v) ? (string) ($v['preview_url'] ?? '') : '';
                if ($url !== '' && strtolower((string) parse_url($url, PHP_URL_HOST)) === 'files2.heygen.ai') {
                    $vozes[$i]['preview_url'] = null;
                    $mudou = true;
                }
            }
            if ($mudou) {
                $caps['heygen']['voices'] = $vozes;
                DB::table('gen_models')->where('id', $m->id)->update([
                    'capabilities' => json_encode($caps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Sem volta: as URLs assinadas expirariam de qualquer jeito.
    }
};
