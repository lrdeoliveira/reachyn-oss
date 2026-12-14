<?php

namespace App\Support;

/**
 * Qual vista do personagem uma cena pede, lida da descrição da cena.
 *
 * O turnaround do model sheet gera 10 vistas soltas (ver ModelSheetService::ANGLE_VIEWS). A cena
 * leva a imagem-base (frente) e, quando o texto pede outro ângulo, também a vista desse ângulo:
 * sem ela o gerador só tinha a frente e inventava as costas e o perfil.
 *
 * Lê frases inteiras, nunca a palavra solta: "back" sozinho casa com "hair tied back" e "lado"
 * com "ao lado da mesa". Na dúvida não escolhe nada (a cena segue só com a base, como antes).
 */
final class VistaDaCena
{
    /** Pedido → vistas que servem, em ordem de preferência. */
    private const PREFERENCIA = [
        'costas_34' => ['back_left', 'back_right', 'back'],
        'costas' => ['back', 'back_left', 'back_right'],
        'perfil' => ['left', 'right'],
        'tres_quartos' => ['front_left', 'front_right'],
    ];

    /** Frases por pedido. A ordem importa: "3/4 de costas" tem que vencer "de costas". */
    private const FRASES = [
        'costas_34' => [
            'três quartos de costas', 'tres quartos de costas', '3/4 de costas', '3/4 traseir',
            'rear three-quarter', 'rear 3/4', 'three-quarter rear', 'three-quarter back view', 'over-the-shoulder', 'over the shoulder',
            'por cima do ombro',
        ],
        'costas' => [
            'de costas', 'visto de trás', 'vista de trás', 'visto por trás', 'por trás dele', 'por trás dela',
            'vista traseira', 'costas para a câmera', 'costas para a camera',
            'from behind', 'back view', 'rear view', 'seen from behind', 'back to the camera', 'back turned',
            'facing away', 'walks away from the camera', 'walking away from the camera',
        ],
        'perfil' => [
            'de perfil', 'em perfil', 'vista lateral', 'visto de lado', 'plano lateral',
            'side view', 'profile view', 'in profile', 'side profile', 'from the side', 'seen from the side',
        ],
        'tres_quartos' => [
            'três quartos', 'tres quartos', 'three-quarter', 'three quarter', '3/4 view', 'vista 3/4', 'plano 3/4',
        ],
    ];

    /** Pedido de ângulo no texto ('costas_34'|'costas'|'perfil'|'tres_quartos') ou null. */
    public static function pedido(string $texto): ?string
    {
        $t = mb_strtolower($texto);
        if (trim($t) === '') {
            return null;
        }
        foreach (self::FRASES as $pedido => $frases) {
            foreach ($frases as $f) {
                if (str_contains($t, $f)) {
                    return $pedido;
                }
            }
        }

        return null;
    }

    /**
     * URL da vista que a cena pede, entre as vistas guardadas do personagem ($views = [chave => url]).
     * Null quando a cena não pede ângulo, ou pede só a frente (a base já cobre), ou a vista não existe.
     *
     * @param  array<string,string>|null  $views
     */
    public static function url(?array $views, string $texto): ?string
    {
        $pedido = self::pedido($texto);
        if ($pedido === null || ! $views) {
            return null;
        }
        foreach (self::PREFERENCIA[$pedido] as $chave) {
            $u = trim((string) ($views[$chave] ?? ''));
            if ($u !== '') {
                return $u;
            }
        }

        return null;
    }

    /** Frase que diz ao gerador o papel da imagem extra (sem isso ele cola as duas). */
    public static function papel(string $nome): string
    {
        return ' The extra reference image of '.$nome.' shows the SAME character from the angle this shot needs: '
            .'use it ONLY for how the body, hair and clothing look from that side — never as a second person, never as a collage.';
    }
}
