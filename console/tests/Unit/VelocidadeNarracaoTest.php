<?php

namespace Tests\Unit;

use App\Models\Profile;
use App\Support\Locucao;
use App\Support\VelocidadeNarracao;
use Tests\TestCase;

/** ⏩ Velocidade da narração por formato (short mais rápido que o longo) e a régua de locução. */
class VelocidadeNarracaoTest extends TestCase
{
    public function test_padrao_conservador_por_formato(): void
    {
        $this->assertSame(1.15, VelocidadeNarracao::para('9:16'));
        $this->assertSame(1.15, VelocidadeNarracao::para('1:1'));
        $this->assertSame(1.15, VelocidadeNarracao::para(null));
        $this->assertSame(1.0, VelocidadeNarracao::para('16:9'));
    }

    public function test_config_e_perfil_sobrescrevem_e_ficam_no_limite_do_motor(): void
    {
        config(['narracao.velocidade.curto' => 1.3]);
        $this->assertSame(1.2, VelocidadeNarracao::para('9:16')); // o motor só vai até 1,2
        $p = new Profile;
        $p->setAttribute('narracao_vel_curto', '1.10');
        $p->setAttribute('narracao_vel_longo', null);
        $this->assertSame(1.1, VelocidadeNarracao::para('9:16', $p));
        $this->assertSame(1.0, VelocidadeNarracao::para('16:9', $p)); // perfil sem valor = padrão
        $this->assertSame(0.7, VelocidadeNarracao::limitar(0.2));
        $this->assertSame(1.0, VelocidadeNarracao::limitar(0));
    }

    public function test_locucao_a_velocidade_encurta_a_fala_sem_mudar_a_conta_historica(): void
    {
        $t = str_repeat('palavra ', 24); // 24 palavras, 192 caracteres
        $base = Locucao::segundos($t);
        $this->assertSame($base, Locucao::segundos($t, 1.0));
        $this->assertEqualsWithDelta($base / 1.15, Locucao::segundos($t, 1.15), 1e-9);
        // ~15,7s a 1,0× não cabe em 15s; a 1,15× (~13,7s) cabe.
        $this->assertFalse(Locucao::cabe($t, 15));
        $this->assertTrue(Locucao::cabe($t, 15, 1.15));
        $this->assertSame('', Locucao::aviso($t, 15, [5, 10, 15], 1.15));
    }
}
