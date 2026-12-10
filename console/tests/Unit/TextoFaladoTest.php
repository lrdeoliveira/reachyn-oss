<?php

namespace Tests\Unit;

use App\Support\TextoFalado;
use PHPUnit\Framework\TestCase;

/**
 * 🗣️ Texto que vai para a VOZ (live do Antares, 2026-12-10): números por extenso, dicionário do
 * canal, avisos — e a legenda continua com a grafia original (segmentos + realinhar).
 */
class TextoFaladoTest extends TestCase
{
    private function falado(string $t, array $dic = []): string
    {
        return TextoFalado::preparar($t, $dic)['texto'];
    }

    /** @return list<string> */
    private function tipos(string $t, array $dic = []): array
    {
        return array_column(TextoFalado::preparar($t, $dic)['avisos'], 'tipo');
    }

    public function test_moeda_e_porcentagem(): void
    {
        $this->assertSame(
            'O plano custa mil duzentos e trinta e quatro reais e cinquenta e seis centavos por mês, ou doze vírgula cinco por cento menos.',
            $this->falado('O plano custa R$ 1.234,56 por mês, ou 12,5% menos.')
        );
        $this->assertSame('A meta é bater dois milhões de reais em vendas.', $this->falado('A meta é bater R$ 2 milhões em vendas.'));
        $this->assertSame('O dólar fechou a cinco dólares e quarenta centavos hoje.', $this->falado('O dólar fechou a US$ 5,40 hoje.'));
        $this->assertSame('Cresceu trinta por cento em apenas um ano.', $this->falado('Cresceu 30% em apenas um ano.'));
    }

    public function test_anos_ordinais_horas_e_datas(): void
    {
        $this->assertSame('Em dois mil e vinte e seis o Brasil ficou em primeiro lugar na terceira fase.', $this->falado('Em 2026 o Brasil ficou em 1º lugar na 3ª fase.'));
        $this->assertSame('A live começa às quatorze horas e trinta minutos do dia dez de dezembro de dois mil e vinte e seis.', $this->falado('A live começa às 14h30 do dia 10/12/2026.'));
        $this->assertSame('Publicamos sempre às vinte e uma horas e às doze horas.', $this->falado('Publicamos sempre às 21h e às 12:00.'));
        $this->assertSame('O império caiu em mil quatrocentos e cinquenta e três depois de séculos.', $this->falado('O império caiu em 1453 depois de séculos.'));
    }

    public function test_numero_concorda_com_substantivo_feminino(): void
    {
        $this->assertSame('Foram vinte e uma pessoas e duzentas vagas abertas.', $this->falado('Foram 21 pessoas e 200 vagas abertas.'));
        $this->assertSame('Choveu dois dias seguidos na capital paulista.', $this->falado('Choveu 2 dias seguidos na capital paulista.'));
    }

    public function test_dicionario_troca_so_palavra_inteira_e_vence_o_resto(): void
    {
        $dic = ['Acme' => 'Ácmi', 'IA' => 'i a', 'Sandeco Channel' => 'Sandéco Tchénou'];
        $this->assertSame('O Ácmi usa i a para lembrar de tudo.', $this->falado('O Acme usa IA para lembrar de tudo.', $dic));
        // Sem diferenciar maiúscula; não troca dentro de outra palavra ("IAs" ≠ "IA", "Acmex").
        $this->assertSame('A Ácmi ganhou IAs novas e o Acmex não.', $this->falado('A acme ganhou IAs novas e o Acmex não.', $dic));
        // A entrada mais longa vence.
        $this->assertSame('Assista ao Sandéco Tchénou toda quarta-feira.', $this->falado('Assista ao Sandeco Channel toda quarta-feira.', $dic));
    }

    public function test_nunca_acentua_artigo_ou_preposicao(): void
    {
        // Entrada do dicionário com artigo/preposição é ignorada (e recusada pela API).
        $this->assertSame('Vamos para a praia amanhã cedo.', $this->falado('Vamos para a praia amanhã cedo.', ['para' => 'pára', 'a' => 'á']));
        $this->assertNotNull(TextoFalado::motivoInvalido('para', 'pára'));
        $this->assertNotNull(TextoFalado::motivoInvalido('de', 'dê'));
        $this->assertNotNull(TextoFalado::motivoInvalido('Acme', 'á ácmi'));
        $this->assertNull(TextoFalado::motivoInvalido('Acme', 'Ácmi'));
        // "á" solto é sempre erro: sai sem acento e avisa. A crase "à" fica.
        $r = TextoFalado::preparar('Fomos á praia e depois à feira.');
        $this->assertSame('Fomos a praia e depois à feira.', $r['texto']);
        $this->assertContains('acento', array_column($r['avisos'], 'tipo'));
    }

    public function test_avisos_de_sigla_estrangeirismo_e_frase_curta(): void
    {
        $this->assertContains('sigla', $this->tipos('Segundo o IBGE a população cresceu bastante.'));
        $this->assertNotContains('sigla', $this->tipos('Segundo o IBGE a população cresceu bastante.', ['IBGE' => 'i bê gê é']));
        $this->assertContains('estrangeirismo', $this->tipos('O meeting de marketing foi ótimo para todos.'));
        $this->assertContains('curta', $this->tipos('Oi.'));
        $this->assertContains('curta', $this->tipos('Sim, claro.'));
        $this->assertNotContains('curta', $this->tipos('O mar é salgado por causa dos rios.'));
        // Texto todo em caixa alta (título) não vira lista de siglas.
        $this->assertNotContains('sigla', $this->tipos('NUNCA DESISTA DOS SEUS SONHOS AGORA'));
    }

    public function test_texto_sem_troca_devolve_o_mesmo_texto(): void
    {
        $t = 'O mar é salgado por causa dos minerais dos rios.';
        $r = TextoFalado::preparar($t);
        $this->assertSame($t, $r['texto']);
        $this->assertSame([[$t, $t]], $r['segmentos']);
    }

    public function test_segmentos_cortam_em_espaco_e_cobrem_o_texto(): void
    {
        $t = 'Subiu 50%, e o preço chegou a R$ 10.';
        $r = TextoFalado::preparar($t);
        $this->assertSame($t, implode(' ', array_column($r['segmentos'], 0)));
        $this->assertSame($r['texto'], implode(' ', array_column($r['segmentos'], 1)));
        $this->assertContains(['50%,', 'cinquenta por cento,'], $r['segmentos']);
        $this->assertContains(['R$ 10.', 'dez reais.'], $r['segmentos']);
    }

    public function test_realinhar_devolve_a_grafia_original_no_tempo_da_fala(): void
    {
        $seg = TextoFalado::preparar('Custa R$ 50 hoje.')['segmentos'];
        $palavras = [
            ['word' => 'Custa', 'start' => 0.0, 'end' => 0.4],
            ['word' => 'cinquenta', 'start' => 0.5, 'end' => 1.0],
            ['word' => 'reais', 'start' => 1.0, 'end' => 1.4],
            ['word' => 'hoje.', 'start' => 1.5, 'end' => 1.9],
        ];
        $out = TextoFalado::realinhar($palavras, $seg);
        $this->assertSame(['Custa', 'R$', '50', 'hoje.'], array_column($out, 'word'));
        $this->assertSame([0.5, 0.95], [$out[1]['start'], $out[1]['end']]);
        $this->assertSame([0.95, 1.4], [$out[2]['start'], $out[2]['end']]);
        $this->assertSame([1.5, 1.9], [$out[3]['start'], $out[3]['end']]);
        // Contagem que não bate: espalha o texto exibido no tempo total (nunca mostra a grafia falada).
        $out = TextoFalado::realinhar([['word' => 'x', 'start' => 0, 'end' => 1]], $seg);
        $this->assertSame(['Custa', 'R$', '50', 'hoje.'], array_column($out, 'word'));
        $this->assertSame(1.0, $out[3]['end']);
    }

    public function test_nos_beats_so_marca_beat_com_troca(): void
    {
        [$beats, $avisos] = TextoFalado::nosBeats([
            ['image_url' => 'a', 'script' => 'Custa R$ 50 na promoção de hoje.'],
            ['image_url' => 'b', 'script' => 'O mar é salgado por causa dos rios.'],
            ['image_url' => 'c', 'script' => ''],
        ], [], 'pt-BR');
        $this->assertSame('Custa cinquenta reais na promoção de hoje.', $beats[0]['say']);
        $this->assertSame('Custa R$ 50 na promoção de hoje.', $beats[0]['script']);
        $this->assertArrayHasKey('say_map', $beats[0]);
        $this->assertArrayNotHasKey('say', $beats[1]);
        $this->assertArrayNotHasKey('say', $beats[2]);
        $this->assertSame([], $avisos);
    }

    public function test_ingles_so_aplica_o_dicionario(): void
    {
        $this->assertSame('It costs 50 dollars at Acmi.', TextoFalado::falado('It costs 50 dollars at Acme.', ['Acme' => 'Acmi'], 'en-US'));
    }
}
