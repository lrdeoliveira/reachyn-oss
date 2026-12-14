<?php

namespace App\Support;

/**
 * Tamanho do filme final → número de cenas. O dono escolhe quanto o vídeo dura (15 a 90 s) e o
 * número de cenas sai da divisão pela duração de cada cena, dentro do limite do roteiro (2 a 12).
 * Quando o limite corta (ex.: 90 s com cenas de 5 s), o filme sai com o máximo que cabe;
 * `real()` diz quanto ele vai durar de fato. Espelho no web: web/lib/tamanho-do-filme.ts.
 */
final class TamanhoDoFilme
{
    public const TAMANHOS = [15, 30, 45, 60, 90];

    public const CENAS_MIN = 2;

    public const CENAS_MAX = 12;

    /** Segundos escolhidos, ou 0 quando o valor não é um dos tamanhos (= número de cenas manual). */
    public static function limpar(mixed $segundos): int
    {
        $s = (int) $segundos;

        return in_array($s, self::TAMANHOS, true) ? $s : 0;
    }

    public static function cenas(int $segundos, float $duracaoDaCena): int
    {
        $dur = $duracaoDaCena > 0 ? $duracaoDaCena : 6.0;

        return max(self::CENAS_MIN, min(self::CENAS_MAX, (int) round($segundos / $dur)));
    }

    /** Quanto o filme dura de fato com N cenas. */
    public static function real(int $cenas, float $duracaoDaCena): int
    {
        return (int) round($cenas * $duracaoDaCena);
    }
}
