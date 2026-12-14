<?php

namespace Tests\Unit;

use App\Support\Piloto\Agenda;
use App\Support\Piloto\Estados;
use App\Support\Piloto\EstiloDaPeca;
use App\Support\Piloto\NotaDoTema;
use App\Support\Piloto\RegrasDoCanal;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class PilotoAgendaTest extends TestCase
{
    public function test_tres_por_semana_cai_em_segunda_quarta_e_sexta(): void
    {
        $this->assertSame([1, 3, 5], Agenda::dias(3));
        // 2026-12-12 é sábado: a primeira vaga é a segunda, dia 14.
        $agora = CarbonImmutable::parse('2026-12-12 15:00', 'America/Sao_Paulo');
        $v1 = Agenda::proximaVaga(3, '12:00', $agora);
        $this->assertSame('2026-12-14 12:00', $v1->format('Y-m-d H:i'));
        $v2 = Agenda::proximaVaga(3, '12:00', $agora, [$v1]);
        $this->assertSame('2026-12-16 12:00', $v2->format('Y-m-d H:i'));
        $v3 = Agenda::proximaVaga(3, '12:00', $agora, [$v1, $v2]);
        $this->assertSame('2026-12-18 12:00', $v3->format('Y-m-d H:i'));
    }

    public function test_respeita_a_antecedencia_no_mesmo_dia(): void
    {
        // Segunda 11:00 com 2 h de antecedência: 12:00 de hoje já não dá, vai para quarta.
        $agora = CarbonImmutable::parse('2026-12-14 11:00', 'America/Sao_Paulo');
        $this->assertSame('2026-12-16 12:00', Agenda::proximaVaga(3, '12:00', $agora)->format('Y-m-d H:i'));
        // Segunda 09:00: ainda cabe hoje.
        $cedo = CarbonImmutable::parse('2026-12-14 09:00', 'America/Sao_Paulo');
        $this->assertSame('2026-12-14 12:00', Agenda::proximaVaga(3, '12:00', $cedo)->format('Y-m-d H:i'));
    }

    public function test_hora_invalida_vira_meio_dia_e_cadencia_fica_entre_1_e_7(): void
    {
        $agora = CarbonImmutable::parse('2026-12-12 15:00', 'America/Sao_Paulo');
        $this->assertSame('12:00', Agenda::proximaVaga(7, 'xx', $agora)->format('H:i'));
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], Agenda::dias(99));
        $this->assertSame([3], Agenda::dias(0));
    }

    public function test_portoes_nao_sao_atravessados_por_passagem_automatica(): void
    {
        $this->assertTrue(Estados::pode(Estados::ROTEIRO, Estados::AGUARDANDO_ROTEIRO));
        $this->assertFalse(Estados::pode(Estados::ROTEIRO, Estados::PRODUCAO));
        $this->assertFalse(Estados::pode(Estados::VITRINE, Estados::ESTOQUE));
        $this->assertTrue(Estados::pode(Estados::AGUARDANDO_PACOTE, Estados::RECUSADA));
        $this->assertTrue(Estados::pode(Estados::PRODUCAO, Estados::FALHOU));
        $this->assertFalse(Estados::pode(Estados::AGUARDANDO_ROTEIRO, Estados::FALHOU));
        $this->assertFalse(Estados::pode(Estados::PUBLICADA, Estados::TEMA));
    }

    public function test_nota_do_tema_prefere_quem_aparece_em_mais_buscas_e_pula_repetido_e_proibido(): void
    {
        $listas = [
            ['inteligência artificial no trabalho', 'celulares dobráveis valem a pena', 'eleição e tecnologia hoje'],
            ['celulares dobráveis valem a pena', 'computação quântica explicada'],
            ['celulares dobráveis valem a pena'],
        ];
        $feitos = [['id' => 1, 'tema' => 'computação quântica explicada']];
        $ordem = NotaDoTema::classificar($listas, $feitos, ['eleição']);
        $this->assertSame('celulares dobráveis valem a pena', $ordem[0]['tema']);
        $this->assertSame(3, $ordem[0]['buscas']);
        $temas = array_column($ordem, 'tema');
        $this->assertNotContains('computação quântica explicada', $temas); // já feito
        $this->assertNotContains('eleição e tecnologia hoje', $temas);     // assunto proibido
        $this->assertGreaterThan($ordem[1]['nota'], $ordem[0]['nota']);
        $this->assertCount(5, NotaDoTema::buscas('tecnologia'));
    }

    public function test_regras_do_canal_mudam_com_e_sem_fontes_e_cabem_no_teto(): void
    {
        $com = RegrasDoCanal::roteiro('tecnologia', ['publico' => 'iniciantes', 'tom' => 'direto', 'evitar' => ['política']], true);
        $sem = RegrasDoCanal::roteiro('tecnologia', [], false);
        $this->assertStringContainsString('iniciantes', $com);
        $this->assertStringContainsString('Nunca aborde: política', $com);
        $this->assertStringContainsString('Use só fatos', $com);
        $this->assertStringContainsString('Sem material de pesquisa', $sem);
        $this->assertLessThanOrEqual(2000, mb_strlen($com));
    }

    public function test_tema_em_alta_passa_na_frente_de_tema_com_procura_parecida(): void
    {
        $ordem = [
            ['tema' => 'tema de sempre', 'nota' => 80, 'buscas' => 4, 'de' => 5],
            ['tema' => 'tema do momento', 'nota' => 70, 'buscas' => 3, 'de' => 5],
            ['tema' => 'tema sem medida', 'nota' => 60, 'buscas' => 2, 'de' => 5],
        ];
        $nova = NotaDoTema::comAlta($ordem, ['tema de sempre' => 0, 'tema do momento' => 15], ['tema de sempre' => 0.4, 'tema do momento' => 3.0]);
        $this->assertSame('tema do momento', $nova[0]['tema']);
        $this->assertSame(71, $nova[0]['nota']); // 0,5 x 70 + 35 x 3/5 + 15
        $this->assertSame(43, $nova[1]['nota']); // 0,5 x 80 + 35 x 0,4/5 + 0
        $this->assertSame(30, $nova[2]['nota']); // só a procura: 0,5 x 60
        $this->assertNull($nova[2]['multiplicador']);
        $this->assertNull($nova[2]['recentes']);
    }

    public function test_estilos_revezam_por_peca_e_id_desconhecido_vira_vox(): void
    {
        $lista = EstiloDaPeca::validos(['formato-vox', 'formato-quadro-branco', 'nao-existe', 'formato-vox']);
        $this->assertSame(['formato-vox', 'formato-quadro-branco'], $lista);
        $this->assertSame('formato-vox', EstiloDaPeca::daVez($lista, 0));
        $this->assertSame('formato-quadro-branco', EstiloDaPeca::daVez($lista, 1));
        $this->assertSame('formato-vox', EstiloDaPeca::daVez($lista, 2));
        $this->assertSame(['formato-vox'], EstiloDaPeca::validos([]));

        $vox = EstiloDaPeca::resolver(null);
        $this->assertTrue($vox['vox']);
        $this->assertSame('vox', $vox['style']);
        $qb = EstiloDaPeca::resolver('formato-quadro-branco');
        $this->assertFalse($qb['vox']);
        $this->assertSame('formato-quadro-branco', $qb['estilo_id']);
        $this->assertNotSame('vox', $qb['style']);
    }

    /** Revisão 2026-12-13: um horário só às 23h com dois formatos não pode jogar o 2º para as 02h. */
    public function test_formatos_cabem_no_mesmo_dia_puxando_para_tras(): void
    {
        $dia = CarbonImmutable::parse('2026-12-14 23:00', 'America/Sao_Paulo');
        $minimo = CarbonImmutable::parse('2026-12-14 08:00', 'America/Sao_Paulo');
        $t = Agenda::horariosNoDia($dia, ['23:00'], 2, 180, $minimo);
        $this->assertSame(['2026-12-14 20:59', '2026-12-14 23:59'], array_map(fn ($x) => $x->format('Y-m-d H:i'), $t));

        // Horários normais não mudam.
        $t = Agenda::horariosNoDia($dia->setTime(12, 0), ['12:00', '19:00'], 2, 180, $minimo);
        $this->assertSame(['12:00', '19:00'], array_map(fn ($x) => $x->format('H:i'), $t));
    }

    public function test_formatos_que_nao_cabem_no_dia_devolvem_null(): void
    {
        $dia = CarbonImmutable::parse('2026-12-14 23:00', 'America/Sao_Paulo');
        // A antecedência só deixa a partir das 22h: dois formatos com 3 h entre eles não cabem.
        $minimo = CarbonImmutable::parse('2026-12-14 22:00', 'America/Sao_Paulo');
        $this->assertNull(Agenda::horariosNoDia($dia, ['23:00'], 2, 180, $minimo));
        // Formato já agendado às 22h fixa o piso: o seguinte só a partir de 01h, fora do dia.
        $this->assertNull(Agenda::horariosNoDia($dia, ['23:00'], 1, 180, $dia->setTime(8, 0), $dia->setTime(22, 0)));
    }
}
