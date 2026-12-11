<?php

namespace Tests\Unit;

use App\Support\FundoTransparente;
use PHPUnit\Framework\TestCase;

/**
 * "Remover fundo" entregava o assunto sobre cinza, sem alfa, e o logo saía JPEG com fundo
 * (geral de 2026-12-11). O fundo liso tem de virar transparência; o assunto, não.
 */
class FundoTransparenteTest extends TestCase
{
    private function png(callable $desenha, int $w = 120, int $h = 100): string
    {
        $im = imagecreatetruecolor($w, $h);
        $desenha($im);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function alfa(string $png, int $x, int $y): int
    {
        $im = imagecreatefromstring($png);

        return (imagecolorat($im, $x, $y) >> 24) & 0x7F;
    }

    public function test_fundo_liso_vira_transparente_e_o_assunto_fica(): void
    {
        $origem = $this->png(function ($im) {
            imagefill($im, 0, 0, imagecolorallocate($im, 214, 214, 216)); // cinza de estúdio
            imagefilledellipse($im, 60, 50, 50, 50, imagecolorallocate($im, 200, 40, 40));
        });

        $saida = FundoTransparente::aplicar($origem);

        $this->assertNotNull($saida);
        $this->assertSame(127, $this->alfa($saida, 2, 2), 'o canto (fundo) fica transparente');
        $this->assertSame(0, $this->alfa($saida, 60, 50), 'o centro do assunto fica opaco');
    }

    public function test_imagem_sem_fundo_liso_nao_e_tocada(): void
    {
        $origem = $this->png(function ($im) {
            for ($x = 0; $x < 120; $x++) {
                imageline($im, $x, 0, $x, 99, imagecolorallocate($im, ($x * 7) % 256, ($x * 13) % 256, ($x * 29) % 256));
            }
        });

        $this->assertNull(FundoTransparente::aplicar($origem));
    }

    public function test_bytes_que_nao_sao_imagem_devolvem_null(): void
    {
        $this->assertNull(FundoTransparente::aplicar('não é imagem'));
    }

    public function test_fundo_verde_aplica_despill_na_borda_e_pixel_art_mantem_recorte_seco(): void
    {
        $origem = $this->png(function ($im) {
            imagefill($im, 0, 0, imagecolorallocate($im, 0, 255, 0)); // chroma verde puro
            // Borda com halo verde (R=80, G=200, B=80) envolvendo quadrado opaco
            imagefilledrectangle($im, 39, 29, 81, 71, imagecolorallocate($im, 80, 200, 80));
            imagefilledrectangle($im, 40, 30, 80, 70, imagecolorallocate($im, 200, 50, 50));
        });

        $saida = FundoTransparente::aplicar($origem, pixelArt: true, despill: true);
        $this->assertNotNull($saida);
        $this->assertSame(127, $this->alfa($saida, 2, 2), 'fundo verde fica transparente');
        $this->assertSame(0, $this->alfa($saida, 39, 50), 'modo pixel art mantém borda 100% opaca');

        $im = imagecreatefromstring($saida);
        $c = imagecolorat($im, 39, 50);
        $r = ($c >> 16) & 0xFF;
        $g = ($c >> 8) & 0xFF;
        $b = $c & 0xFF;
        $this->assertLessThanOrEqual(max($r, $b), $g, 'despill elimina excesso de verde na borda');
    }
}
