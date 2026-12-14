<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Volume da trilha de fundo de uma montagem: 0 a 100, com 50 = o nível padrão da mixagem.
 * Vai no payload de toda rota que monta vídeo com música (campo `musicVolume`); o engine o leva
 * até o serviço de montagem, que sobe ou desce a trilha em relação à voz (±12 dB nas pontas).
 * Ausente = null = nada muda.
 */
final class VolumeDaTrilha
{
    public const PADRAO = 50;

    public static function valor(Request $r): ?int
    {
        return self::limpar($r->input('musicVolume'));
    }

    public static function limpar(mixed $v): ?int
    {
        return is_numeric($v) ? max(0, min(100, (int) round((float) $v))) : null;
    }
}
