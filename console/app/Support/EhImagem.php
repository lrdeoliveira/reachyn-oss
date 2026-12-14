<?php

namespace App\Support;

/**
 * Confere pelo conteúdo (finfo) se os bytes são uma imagem que o GD sabe abrir, sem disparar o
 * warning que o imagecreatefromstring emite com dado inválido (o @ não impede o PHPUnit de contar).
 */
final class EhImagem
{
    private const TIPOS = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp', 'image/avif'];

    public static function bytes(string $bytes): bool
    {
        if ($bytes === '' || ! class_exists(\finfo::class)) {
            return $bytes !== '';
        }
        $tipo = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return is_string($tipo) && in_array($tipo, self::TIPOS, true);
    }
}
