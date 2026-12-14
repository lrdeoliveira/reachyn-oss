<?php

namespace App\Support;

use App\Models\Draft;

/**
 * Validação automática antes de publicar (seção 7, item 6). Pega, sem chamar a rede, o que ela
 * recusaria de qualquer jeito: texto acima do limite e rede que exige mídia sem a mídia certa.
 *
 * Roda em dois pontos: no envio/agendamento (StudioController::publishTarget devolve 422 com a
 * lista, também para o piloto) e na hora de publicar (PublishService marca só a rede com problema
 * como falha, com o motivo, porque o rascunho pode ter mudado depois de agendado).
 *
 * Limites = os da tela (web/components/NetworkPreview.tsx, NET). Mudou um, muda os dois.
 */
final class ValidaPublicacao
{
    /** Limite de caracteres do texto por rede (0 ou ausente = sem limite). */
    public const LIMITES = [
        'linkedin' => 3000, 'instagram' => 2200, 'facebook' => 63206, 'tiktok' => 2200,
        'youtube' => 5000, 'twitter' => 280, 'threads' => 500, 'pinterest' => 500,
        'reddit' => 40000, 'bluesky' => 300, 'googlebusiness' => 1500,
    ];

    /** O X conta todo link como 23 caracteres, seja qual for o tamanho dele. */
    private const LINK_NO_X = 23;

    /**
     * Mídia que vai para esta rede: itens marcados para ela ou sem marcação. Só o vídeo FINAL
     * conta (clipe de cena tem `scene` e é intermediário).
     *
     * @return array{videos: list<array<string,mixed>>, imagens: list<array<string,mixed>>}
     */
    public static function midia(Draft $d, string $rede): array
    {
        $daRede = array_values(array_filter((array) ($d->media ?? []), function ($m) use ($rede) {
            $ps = is_array($m) ? ($m['platforms'] ?? []) : [];

            return is_array($m) && (! is_array($ps) || $ps === [] || in_array($rede, $ps, true));
        }));
        $comUrl = fn ($m) => trim((string) ($m['url'] ?? '')) !== '';

        return [
            'videos' => array_values(array_filter($daRede, fn ($m) => ($m['kind'] ?? '') === 'video' && empty($m['scene']) && $comUrl($m))),
            'imagens' => array_values(array_filter($daRede, fn ($m) => ($m['kind'] ?? '') === 'image' && $comUrl($m))),
        ];
    }

    public static function tamanho(string $rede, string $texto): int
    {
        if ($rede === 'twitter') {
            $texto = (string) preg_replace('~https?://\S+~u', str_repeat('x', self::LINK_NO_X), $texto);
        }

        return mb_strlen(trim($texto));
    }

    /** O motivo pelo qual esta rede recusaria a peça, ou null se está tudo certo. */
    public static function daRede(Draft $d, string $rede): ?string
    {
        $texto = (string) (($d->texts ?? [])[$rede] ?? '');
        ['videos' => $videos, 'imagens' => $imagens] = self::midia($d, $rede);
        $temMidia = $videos !== [] || $imagens !== [];

        if (trim($texto) === '') {
            return 'o texto para esta rede está vazio';
        }
        if ($rede === 'youtube' && $videos === []) {
            return 'o YouTube só aceita vídeo, e a peça não tem o vídeo final';
        }
        if (in_array($rede, ['instagram', 'tiktok', 'pinterest'], true) && ! $temMidia) {
            return 'esta rede exige imagem ou vídeo, e a peça não tem nenhum';
        }
        // TikTok de fotos publica só a 1ª linha como título (PublishService::tiktokPhotoTitle).
        $limite = ($rede === 'tiktok' && $videos === []) ? 0 : (self::LIMITES[$rede] ?? 0);
        $n = self::tamanho($rede, $texto);
        if ($limite > 0 && $n > $limite) {
            return "o texto tem {$n} caracteres e o limite da rede é {$limite}";
        }

        return null;
    }

    /**
     * Problemas das redes escolhidas, rede ⇒ motivo (vazio = pode publicar).
     *
     * @param  list<string>  $redes
     * @return array<string,string>
     */
    public static function doEnvio(Draft $d, array $redes): array
    {
        $problemas = [];
        foreach ($redes as $rede) {
            if (($motivo = self::daRede($d, $rede)) !== null) {
                $problemas[$rede] = $motivo;
            }
        }

        return $problemas;
    }

    /** "Instagram: motivo; X / Twitter: motivo". */
    public static function frase(array $problemas): string
    {
        $nomes = array_column(Networks::ALL, 'label', 'key');

        return implode('; ', array_map(fn ($rede, $motivo) => ($nomes[$rede] ?? $rede).': '.$motivo, array_keys($problemas), $problemas));
    }
}
