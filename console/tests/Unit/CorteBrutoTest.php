<?php

namespace Tests\Unit;

use App\Support\CorteBruto;
use PHPUnit\Framework\TestCase;

class CorteBrutoTest extends TestCase
{
    /** @return array{texto: string, inicio: float, fim: float} */
    private static function p(string $t, float $a, float $b): array
    {
        return ['texto' => $t, 'inicio' => $a, 'fim' => $b];
    }

    public function test_pausa_longa_sai_e_a_curta_fica(): void
    {
        $plano = CorteBruto::plano([
            self::p('Oi', 1.0, 1.3), self::p('gente,', 1.5, 1.9),   // pausa de 0,2 s: fica
            self::p('hoje', 4.0, 4.3), self::p('tem', 4.4, 4.6),     // pausa de 2,1 s: sai
        ], 6.0);

        $this->assertSame([[0.88, 2.08], [3.88, 4.78]], $plano['trechos']);
        $this->assertSame(0, $plano['retomadas']);
        $this->assertEqualsWithDelta(6.0 - 1.2 - 0.9, $plano['removido'], 0.01);
    }

    public function test_tomada_recomecada_fica_so_a_ultima(): void
    {
        $plano = CorteBruto::plano([
            self::p('Hoje', 0.5, 0.8), self::p('eu', 0.9, 1.0), self::p('vou', 1.1, 1.3), self::p('falar...', 1.4, 1.8),
            self::p('Hoje', 3.0, 3.3), self::p('eu', 3.4, 3.5), self::p('vou', 3.6, 3.8), self::p('mostrar', 3.9, 4.4),
        ], 5.0);

        $this->assertSame(1, $plano['retomadas']);
        $this->assertSame([[2.88, 4.58]], $plano['trechos']);
    }

    public function test_hesitacao_vira_silencio(): void
    {
        $plano = CorteBruto::plano([
            self::p('Então', 0.2, 0.6), self::p('hã', 0.9, 1.6), self::p('hum', 1.8, 2.5), self::p('vamos', 2.9, 3.2),
        ], 4.0);

        $this->assertCount(2, $plano['trechos']);
    }

    public function test_sem_fala_devolve_null_e_trechos_proximos_se_juntam(): void
    {
        $this->assertNull(CorteBruto::plano([self::p('hum', 0.2, 0.5)], 2.0));

        // "um" é palavra em português ("um vídeo"), não hesitação: não pode sumir da fala.
        $plano = CorteBruto::plano([self::p('um', 0.0, 0.2), self::p('vídeo', 0.5, 0.7), self::p('novo', 1.4, 1.6)], 0.0);
        $this->assertSame([[0.0, 0.88], [1.28, 1.78]], $plano['trechos']);
    }
}
