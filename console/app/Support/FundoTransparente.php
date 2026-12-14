<?php

namespace App\Support;

use SplFixedArray;

/**
 * Tira o FUNDO LISO de uma imagem e devolve PNG com transparência.
 *
 * Por que existe (geral de 2026-12-11): "✂️ Remover fundo" trocava o fundo por um cinza liso e
 * entregava JPEG, e o logo saía JPEG com fundo branco. Nos dois casos quem baixava não conseguia
 * pôr a peça sobre outra cor. O modelo de imagem não devolve alfa; então pedimos fundo liso e o
 * fundo é recortado aqui.
 *
 * Como: a cor do fundo é a mediana da borda. Se a borda não for uniforme (a imagem não tem fundo
 * liso), nada é feito e quem chamou mantém a original. Senão, um preenchimento a partir da borda
 * marca como fundo tudo o que for contínuo e parecido com essa cor; um buraco fechado dentro do
 * assunto (o miolo de um "O") também sai quando tem a mesma cor e toca o fundo pela borda dele.
 * A borda do assunto recebe transparência parcial, para não ficar serrilhada.
 */
final class FundoTransparente
{
    /** Distância de cor (RGB) até onde um pixel ainda é fundo. */
    private const TOLERANCIA = 34;

    /** Faixa de transição (borda do assunto meio transparente). */
    private const SUAVE = 30;

    /** Fração mínima da borda que precisa ter a cor do fundo para a imagem contar como fundo liso. */
    private const BORDA_UNIFORME = 0.7;

    /**
     * Bytes PNG com o fundo transparente, ou null quando a imagem não tem fundo liso.
     *
     * @param  bool  $pixelArt  recorte seco (sem semitransparência na borda, ideal para sprites pixel art)
     * @param  bool  $despill  remove halo verde na borda quando o fundo detectado é verde chroma
     */
    public static function aplicar(string $bytes, bool $pixelArt = false, bool $despill = true): ?string
    {
        // Bytes que não são imagem: o GD avisa (warning) mesmo com @; sai antes, sem chamar o GD.
        if (! EhImagem::bytes($bytes)) {
            return null;
        }
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 8 || $h < 8 || $w * $h > 4_200_000) {
            return null;
        }

        $rgb = static function (int $c): array {
            return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
        };

        // Cor do fundo = mediana por canal dos pixels da borda.
        $borda = [];
        for ($x = 0; $x < $w; $x += 2) {
            $borda[] = $rgb(imagecolorat($img, $x, 0));
            $borda[] = $rgb(imagecolorat($img, $x, $h - 1));
        }
        for ($y = 0; $y < $h; $y += 2) {
            $borda[] = $rgb(imagecolorat($img, 0, $y));
            $borda[] = $rgb(imagecolorat($img, $w - 1, $y));
        }
        $fundo = [];
        foreach ([0, 1, 2] as $k) {
            $canal = array_column($borda, $k);
            sort($canal);
            $fundo[$k] = $canal[intdiv(count($canal), 2)];
        }
        $dist = static function (array $p) use ($fundo): float {
            return sqrt(($p[0] - $fundo[0]) ** 2 + ($p[1] - $fundo[1]) ** 2 + ($p[2] - $fundo[2]) ** 2);
        };
        $iguais = 0;
        foreach ($borda as $p) {
            if ($dist($p) <= self::TOLERANCIA) {
                $iguais++;
            }
        }
        if ($iguais / max(1, count($borda)) < self::BORDA_UNIFORME) {
            return null;
        }

        // Distância de cada pixel até o fundo (0..255, saturada), uma vez só.
        $n = $w * $h;
        $d = new SplFixedArray($n);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $d[$y * $w + $x] = (int) min(255, $dist($rgb(imagecolorat($img, $x, $y))));
            }
        }

        // Preenchimento a partir da borda.
        $eFundo = new SplFixedArray($n);
        $fila = new \SplQueue;
        $semente = static function (int $i) use ($d, $eFundo, $fila): void {
            if (! $eFundo[$i] && $d[$i] <= self::TOLERANCIA) {
                $eFundo[$i] = true;
                $fila->enqueue($i);
            }
        };
        for ($x = 0; $x < $w; $x++) {
            $semente($x);
            $semente(($h - 1) * $w + $x);
        }
        for ($y = 0; $y < $h; $y++) {
            $semente($y * $w);
            $semente($y * $w + $w - 1);
        }
        while (! $fila->isEmpty()) {
            $i = $fila->dequeue();
            $x = $i % $w;
            if ($x > 0) {
                $semente($i - 1);
            }
            if ($x < $w - 1) {
                $semente($i + 1);
            }
            if ($i >= $w) {
                $semente($i - $w);
            }
            if ($i < $n - $w) {
                $semente($i + $w);
            }
        }

        $fundoVerde = $fundo[1] >= 120 && $fundo[1] > ($fundo[0] + 35) && $fundo[1] > ($fundo[2] + 35);

        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        $transparente = imagecolorallocatealpha($out, 0, 0, 0, 127);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $i = $y * $w + $x;
                if ($eFundo[$i]) {
                    imagesetpixel($out, $x, $y, $transparente);

                    continue;
                }
                $c = imagecolorat($img, $x, $y);
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                $alfa = 0; // 0 = opaco, 127 = transparente (GD)
                $vizinhoFundo = ($x > 0 && $eFundo[$i - 1]) || ($x < $w - 1 && $eFundo[$i + 1])
                    || ($y > 0 && $eFundo[$i - $w]) || ($y < $h - 1 && $eFundo[$i + $w]);
                if (! $pixelArt && $vizinhoFundo && $d[$i] < self::TOLERANCIA + self::SUAVE) {
                    $alfa = (int) round(127 * (1 - ($d[$i] - self::TOLERANCIA) / self::SUAVE) * 0.85);
                }
                if ($despill && $fundoVerde && $vizinhoFundo && $g > max($r, $b)) {
                    $g = max($r, $b);
                }
                imagesetpixel($out, $x, $y, ($alfa << 24) | ($r << 16) | ($g << 8) | $b);
            }
        }

        ob_start();
        imagepng($out, null, 6);

        return (string) ob_get_clean();
    }
}
