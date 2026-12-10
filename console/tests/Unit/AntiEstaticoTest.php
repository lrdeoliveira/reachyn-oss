<?php

namespace Tests\Unit;

use App\Support\AntiEstatico;
use PHPUnit\Framework\TestCase;

/**
 * 🚫🖼️ Checagem anti-estático: função pura, só avisa. Cada regra tem um caso que acusa e um
 * vizinho que não acusa — é o que impede a régua de virar ruído.
 */
class AntiEstaticoTest extends TestCase
{
    private function cena(int $i, string $tipo = 'animacao', float $dur = 4, string $fala = 'fala', ?string $fonte = null, bool $mov = true): array
    {
        return ['indice' => $i, 'titulo' => '', 'tipo' => $tipo, 'fonte' => $fonte ?? "https://s3/c$i.mp4", 'movimento' => $mov, 'duracao' => $dur, 'fala' => $fala, 'medida' => true];
    }

    private function regras(array $avisos): array
    {
        return array_column($avisos, 'regra');
    }

    public function test_plano_variado_e_narrado_nao_gera_aviso(): void
    {
        $cenas = [$this->cena(1), $this->cena(2, 'imagem'), $this->cena(3), $this->cena(4, 'camera')];
        $this->assertSame([], AntiEstatico::checar($cenas));
    }

    public function test_imagem_parada_alem_do_limite_acusa_e_com_zoom_nao(): void
    {
        $parada = [$this->cena(1, 'imagem', 6, 'fala', null, false)];
        $a = AntiEstatico::checar($parada, ['estatico_max' => 4]);
        $this->assertSame(['estatico'], $this->regras($a));
        $this->assertSame([1], $a[0]['cenas']);
        $this->assertStringContainsString('zoom', $a[0]['sugestao']);

        $comZoom = [$this->cena(1, 'imagem', 6, 'fala', null, true)];
        $this->assertSame([], AntiEstatico::checar($comZoom, ['estatico_max' => 4]));
        $curta = [$this->cena(1, 'imagem', 3, 'fala', null, false)];
        $this->assertSame([], AntiEstatico::checar($curta, ['estatico_max' => 4]));
    }

    public function test_silencio_soma_cenas_seguidas_e_musica_cobre(): void
    {
        $cenas = [$this->cena(1), $this->cena(2, 'animacao', 1.5, ''), $this->cena(3, 'animacao', 1.5, ''), $this->cena(4)];
        $a = AntiEstatico::checar($cenas, ['silencio_max' => 2]);
        $this->assertSame(['silencio'], $this->regras($a));
        $this->assertSame([2, 3], $a[0]['cenas']);
        $this->assertStringStartsWith('Cenas 2 a 3', $a[0]['mensagem']);

        $this->assertSame([], AntiEstatico::checar($cenas, ['silencio_max' => 2], musica: true));
        $this->assertSame([], AntiEstatico::checar($cenas, ['silencio_max' => 4]));
    }

    public function test_sequencia_longa_do_mesmo_tipo_pede_quebra(): void
    {
        $sete = array_map(fn ($i) => $this->cena($i), range(1, 7));
        $a = AntiEstatico::checar($sete, ['mesmo_tipo_max' => 6]);
        $this->assertSame(['mesmo_tipo'], $this->regras($a));
        $this->assertSame(range(1, 7), $a[0]['cenas']);

        $quebrada = $sete;
        $quebrada[3] = $this->cena(4, 'imagem');
        $this->assertSame([], AntiEstatico::checar($quebrada, ['mesmo_tipo_max' => 6]));
    }

    public function test_mesma_fonte_alem_do_tempo_maximo_soma_as_cenas(): void
    {
        $f = 'https://s3/mesma.jpg';
        $cenas = [$this->cena(1, 'imagem', 7, 'a', $f), $this->cena(2), $this->cena(3, 'imagem', 7, 'b', $f)];
        $a = AntiEstatico::checar($cenas, ['tempo_max_fonte' => 12]);
        $this->assertSame(['fonte'], $this->regras($a));
        $this->assertSame([1, 3], $a[0]['cenas']);
        $this->assertStringContainsString('14 s', $a[0]['mensagem']);
        $this->assertSame([], AntiEstatico::checar($cenas, ['tempo_max_fonte' => 15]));
    }
}
