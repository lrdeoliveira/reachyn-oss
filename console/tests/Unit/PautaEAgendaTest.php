<?php

namespace Tests\Unit;

use App\Support\AgendaEmLote;
use App\Support\CanalDoPerfil;
use App\Support\Pauta;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** 🗂️ Pauta sem repetição, 📺 arquivo do canal e 🗓️ agenda em lote — as três funções puras. */
class PautaEAgendaTest extends TestCase
{
    public function test_tema_parecido_conta_como_produzido_e_vizinho_diferente_nao(): void
    {
        $feitos = [['id' => 7, 'tema' => 'Por que o mar é salgado']];
        $this->assertSame(7, Pauta::jaProduzido('o mar é salgado por quê?', $feitos)['id']);
        $this->assertNull(Pauta::jaProduzido('mar morto', $feitos));
        $this->assertNull(Pauta::jaProduzido('', $feitos));
    }

    public function test_backlog_anotado_aponta_o_proximo_tema_livre(): void
    {
        $r = Pauta::anotar(['Por que o mar é salgado', 'Como nascem as nuvens'], [['id' => 1, 'tema' => 'mar salgado por que']]);
        $this->assertTrue($r['itens'][0]['produzido']);
        $this->assertFalse($r['itens'][1]['produzido']);
        $this->assertSame('Como nascem as nuvens', $r['proximo']);
    }

    public function test_canal_tem_padrao_e_descarta_valor_invalido(): void
    {
        $c = CanalDoPerfil::normalizar([]);
        $this->assertSame(['12:00', '19:00'], $c['horarios']);
        $this->assertSame(12, $c['tempo_max_fonte']);

        $c = CanalDoPerfil::normalizar([
            'link_padrao' => 'javascript:alert(1)',
            'horarios' => ['19:00', '9:5', '8:30', '25:00', '08:30'],
            'tempo_max_fonte' => 500,
            'backlog' => ['Tema A', 'tema a', '  ', 'Tema B'],
        ]);
        $this->assertSame('', $c['link_padrao']);
        $this->assertSame(['08:30', '19:00'], $c['horarios']);
        $this->assertSame(60, $c['tempo_max_fonte']);
        $this->assertSame(['Tema A', 'Tema B'], $c['backlog']);
        $this->assertSame('https://x.exemplo/c', CanalDoPerfil::normalizar(['link_padrao' => 'https://x.exemplo/c'])['link_padrao']);
    }

    public function test_lote_vai_para_12h_e_19h_uma_peca_por_horario(): void
    {
        $agora = CarbonImmutable::parse('2026-12-10 10:00', 'America/Sao_Paulo');
        $pecas = [['id' => 1, 'redes' => ['youtube']], ['id' => 2, 'redes' => ['youtube']], ['id' => 3, 'redes' => ['instagram']]];
        $r = AgendaEmLote::distribuir($pecas, ['12:00', '19:00'], $agora);
        $local = fn ($id) => $r[$id]->setTimezone('America/Sao_Paulo')->format('Y-m-d H:i');
        $this->assertSame('2026-12-10 12:00', $local(1));
        $this->assertSame('2026-12-10 19:00', $local(2));
        $this->assertSame('2026-12-11 12:00', $local(3));
        $this->assertSame('UTC', $r[1]->getTimezone()->getName());
    }

    public function test_lote_pula_horario_passado_e_horario_com_a_mesma_rede(): void
    {
        $agora = CarbonImmutable::parse('2026-12-10 11:55', 'America/Sao_Paulo'); // 12h está dentro da folga
        $ocupado = CarbonImmutable::parse('2026-12-10 19:00', 'America/Sao_Paulo');
        $r = AgendaEmLote::distribuir(
            [['id' => 1, 'redes' => ['youtube', 'tiktok']], ['id' => 2, 'redes' => ['linkedin']]],
            ['12:00', '19:00'], $agora,
            [['at' => $ocupado, 'redes' => ['tiktok']]],
        );
        // 19h já tem TikTok → a peça 1 (YouTube + TikTok) vai para amanhã 12h; a 2 pode ir às 19h.
        $this->assertSame('2026-12-11 12:00', $r[1]->setTimezone('America/Sao_Paulo')->format('Y-m-d H:i'));
        $this->assertSame('2026-12-10 19:00', $r[2]->setTimezone('America/Sao_Paulo')->format('Y-m-d H:i'));
    }

    public function test_lote_sem_vaga_no_prazo_devolve_null(): void
    {
        $agora = CarbonImmutable::parse('2026-12-10 10:00', 'America/Sao_Paulo');
        $r = AgendaEmLote::distribuir([['id' => 1, 'redes' => []], ['id' => 2, 'redes' => []]], ['12:00'], $agora, [], 0);
        $this->assertNotNull($r[1]);
        $this->assertNull($r[2]);
    }
}
