<?php

namespace Tests\Unit;

use App\Support\NumeroExtenso;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** 🔢 Números por extenso em PT-BR (o que a voz lê no lugar dos dígitos). */
class NumeroExtensoTest extends TestCase
{
    /** @return array<string,array{0:int,1:string,2?:string}> */
    public static function cardinais(): array
    {
        return [
            'zero' => [0, 'zero'],
            'um' => [1, 'um'],
            'uma (feminino)' => [1, 'uma', 'f'],
            'duas (feminino)' => [2, 'duas', 'f'],
            'dezesseis' => [16, 'dezesseis'],
            'vinte e um' => [21, 'vinte e um'],
            'vinte e uma (feminino)' => [21, 'vinte e uma', 'f'],
            'cem' => [100, 'cem'],
            'cento e um' => [101, 'cento e um'],
            'duzentas (feminino)' => [200, 'duzentas', 'f'],
            'novecentos e noventa e nove' => [999, 'novecentos e noventa e nove'],
            'mil (sem "um")' => [1000, 'mil'],
            'mil e duzentos' => [1200, 'mil e duzentos'],
            'mil duzentos e cinquenta' => [1250, 'mil duzentos e cinquenta'],
            'ano 1999' => [1999, 'mil novecentos e noventa e nove'],
            'ano 2026' => [2026, 'dois mil e vinte e seis'],
            'duzentas mil (feminino)' => [200000, 'duzentas mil', 'f'],
            'um milhão' => [1_000_000, 'um milhão'],
            'dois milhões e quinhentos mil' => [2_500_000, 'dois milhões e quinhentos mil'],
            'um milhão duzentos e trinta e quatro mil' => [1_234_000, 'um milhão duzentos e trinta e quatro mil'],
            'um bilhão e um' => [1_000_000_001, 'um bilhão e um'],
            'milhão continua masculino no feminino' => [2_000_000, 'dois milhões', 'f'],
        ];
    }

    #[DataProvider('cardinais')]
    public function test_cardinal(int $n, string $esperado, string $genero = 'm'): void
    {
        $this->assertSame($esperado, NumeroExtenso::cardinal($n, $genero));
    }

    public function test_ordinais(): void
    {
        $this->assertSame('primeiro', NumeroExtenso::ordinal(1));
        $this->assertSame('terceira', NumeroExtenso::ordinal(3, 'f'));
        $this->assertSame('vigésimo primeiro', NumeroExtenso::ordinal(21));
        $this->assertSame('centésima décima segunda', NumeroExtenso::ordinal(112, 'f'));
        $this->assertSame('milésimo', NumeroExtenso::ordinal(1000));
    }

    public function test_moeda(): void
    {
        $this->assertSame('cinquenta reais', NumeroExtenso::moeda('50'));
        $this->assertSame('um real', NumeroExtenso::moeda('1'));
        $this->assertSame('mil duzentos e trinta e quatro reais e cinquenta e seis centavos', NumeroExtenso::moeda('1.234', '56'));
        $this->assertSame('cinquenta centavos', NumeroExtenso::moeda('0', '50'));
        $this->assertSame('dez reais', NumeroExtenso::moeda('10', '00'));
        $this->assertSame('dez reais e cinquenta centavos', NumeroExtenso::moeda('10', '5'));
        $this->assertSame('um milhão de reais', NumeroExtenso::moeda('1.000.000'));
        $this->assertSame('dois milhões de reais', NumeroExtenso::moeda('2', '', ['real', 'reais'], 'milhões'));
        $this->assertSame('um vírgula cinco bilhão de reais', NumeroExtenso::moeda('1', '5', ['real', 'reais'], 'bilhão'));
        $this->assertSame('um dólar', NumeroExtenso::moeda('1', '', ['dólar', 'dólares']));
    }

    public function test_decimal_hora_e_data(): void
    {
        $this->assertSame('três vírgula cinco', NumeroExtenso::decimal('3', '5'));
        $this->assertSame('zero vírgula zero cinco', NumeroExtenso::decimal('0', '05'));
        $this->assertSame('uma hora', NumeroExtenso::hora(1));
        $this->assertSame('quatorze horas e trinta minutos', NumeroExtenso::hora(14, 30));
        $this->assertSame('vinte e duas horas e um minuto', NumeroExtenso::hora(22, 1));
        $this->assertSame('primeiro de janeiro', NumeroExtenso::data(1, 1));
        $this->assertSame('dez de dezembro de dois mil e vinte e seis', NumeroExtenso::data(10, 12, 2026));
    }
}
