<?php

namespace App\Support\Piloto;

use App\Support\EstiloCatalogo;

/**
 * Estilo de vídeo de cada peça do piloto. O dono escolhe um ou mais estilos do catálogo
 * (Vox, cartoon, quadro branco…) e o piloto reveza entre eles, um por peça.
 */
final class EstiloDaPeca
{
    public const VOX = 'formato-vox';

    /** Mantém só ids do catálogo que existem para vídeo; lista vazia vira [Vox]. @return array<int,string> */
    public static function validos(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id !== '' && ! in_array($id, $out, true) && EstiloCatalogo::direcao($id, 'video') !== null) {
                $out[] = $id;
            }
        }

        return array_slice($out, 0, 8) ?: [self::VOX];
    }

    /** O estilo da vez: a peça de número $n (0, 1, 2…) pega o próximo da lista, em roda. */
    public static function daVez(array $estilos, int $n): string
    {
        $estilos = self::validos($estilos);

        return $estilos[max(0, $n) % count($estilos)];
    }

    /**
     * O que as rotas do estúdio esperam para este estilo.
     *
     * @return array{id:string,nome:string,vox:bool,style:string,estilo_id:?string}
     */
    public static function resolver(?string $id): array
    {
        $e = EstiloCatalogo::achar($id) ?? EstiloCatalogo::achar(self::VOX);
        $vox = ($e['id'] ?? self::VOX) === self::VOX || EstiloCatalogo::direcao((string) ($e['id'] ?? ''), 'video') === null;
        $nome = trim((string) preg_replace('/^[^\p{L}\p{N}]+/u', '', (string) ($e['titulo'] ?? 'Vox')));

        return $vox
            ? ['id' => self::VOX, 'nome' => $nome ?: 'Vox', 'vox' => true, 'style' => 'vox', 'estilo_id' => null]
            : ['id' => (string) $e['id'], 'nome' => $nome, 'vox' => false, 'style' => (string) ($e['video_style'] ?? '') ?: 'cinematografico', 'estilo_id' => (string) $e['id']];
    }
}
