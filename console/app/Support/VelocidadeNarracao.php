<?php

namespace App\Support;

use App\Models\Profile;

/**
 * VELOCIDADE DA NARRAÇÃO POR FORMATO (live do Antares, 2026-12-10): short mais rápido que vídeo
 * longo. Padrão em config/narracao.php (curto 1,15× · longo 1,0×), sobrescrito por perfil.
 *
 * O motor de voz aceita de 0,7 a 1,2 — fora disso o valor é preso ao limite, nunca recusado.
 * A duração da cena na montagem vem do áudio REAL gerado, então a velocidade já entra sozinha no
 * tempo do vídeo; para estimar antes de gerar, Locucao::segundos() recebe a mesma velocidade.
 */
class VelocidadeNarracao
{
    public const MIN = 0.7;

    public const MAX = 1.2;

    /** 'curto' para vertical/quadrado, 'longo' para horizontal. */
    public static function formato(?string $aspect): string
    {
        return trim((string) $aspect) === '16:9' ? 'longo' : 'curto';
    }

    public static function para(?string $aspect, ?Profile $perfil = null): float
    {
        $formato = self::formato($aspect);
        $doPerfil = $perfil?->getAttribute($formato === 'curto' ? 'narracao_vel_curto' : 'narracao_vel_longo');
        $v = $doPerfil !== null && $doPerfil !== '' ? (float) $doPerfil : (float) config("narracao.velocidade.{$formato}", $formato === 'curto' ? 1.15 : 1.0);

        return self::limitar($v);
    }

    public static function limitar(float $v): float
    {
        if (! is_finite($v) || $v <= 0) {
            return 1.0;
        }

        return round(min(max($v, self::MIN), self::MAX), 2);
    }
}
