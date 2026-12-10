<?php

namespace Tests\Unit;

use App\Support\TituloScore;
use PHPUnit\Framework\TestCase;

/**
 * 🎯 Régua do título. O que estes testes travam é a DETERMINAÇÃO: o mesmo título dá sempre a
 * mesma nota, e a soma dos critérios fecha em 100 — é o que deixa a nota servir de aceite.
 */
class TituloScoreTest extends TestCase
{
    public function test_a_soma_dos_criterios_fecha_em_cem(): void
    {
        $r = TituloScore::avaliar('qualquer', 'x');
        $this->assertSame(100, array_sum(array_column($r['itens'], 'max')));
    }

    public function test_titulo_que_cumpre_tudo_tira_cem(): void
    {
        // 47 caracteres, chave no começo, número, pergunta, sem grito, sem exclamação.
        $r = TituloScore::avaliar('Por que o mar é salgado? 3 motivos que ninguém conta', 'por que o mar');
        $this->assertSame(100, $r['pontos'], json_encode($r['itens'], JSON_UNESCAPED_UNICODE));
    }

    public function test_titulo_vazio_tira_zero_e_explica_cada_criterio(): void
    {
        $r = TituloScore::avaliar('', 'mar salgado');
        $this->assertSame(0, $r['pontos']);
        foreach ($r['itens'] as $i) {
            $this->assertNotSame('', $i['dica'], "critério sem dica: {$i['criterio']}");
        }
    }

    public function test_sem_palavra_chave_nao_inventa_ponto(): void
    {
        $r = TituloScore::avaliar('Por que o mar é salgado? 3 motivos que ninguém conta', '');
        $this->assertSame(60, $r['pontos']); // perde os 30 + 10 da palavra-chave
    }

    public function test_palavra_chave_tarde_perde_so_o_criterio_de_posicao(): void
    {
        $cedo = TituloScore::avaliar('Mar salgado: por que a água do oceano tem sal?', 'mar salgado');
        $tarde = TituloScore::avaliar('Você sabe por que existe tanto sal no mar salgado?', 'mar salgado');
        $this->assertSame(10, $cedo['pontos'] - $tarde['pontos']);
    }

    public function test_sigla_curta_nao_e_grito_mas_palavra_inteira_em_maiuscula_e(): void
    {
        $sigla = TituloScore::avaliar('Como a IA mudou o SEO em 2026', 'ia');
        $grito = TituloScore::avaliar('Como a IA MUDOU o SEO em 2026', 'ia');
        $this->assertSame(10, $sigla['pontos'] - $grito['pontos']);
    }

    public function test_termo_de_curiosidade_casa_palavra_inteira(): void
    {
        // "comodidade" contém "como", mas não é a palavra "como".
        $r = TituloScore::avaliar('A comodidade do aplicativo novo da empresa', '');
        $curiosidade = collect_item($r['itens'], 'Desperta curiosidade');
        $this->assertSame(0, $curiosidade['pontos']);
    }

    public function test_titulo_do_youtube_vazio_cai_na_palavra_chave_como_antes(): void
    {
        $this->assertSame('mar salgado', TituloScore::paraYoutube('  ', 'mar salgado'));
        $this->assertSame('Vídeo', TituloScore::paraYoutube('', ''));
        $this->assertSame(95, mb_strlen(TituloScore::paraYoutube('', str_repeat('a', 300))));
    }

    public function test_titulo_do_youtube_nunca_passa_do_limite_da_rede(): void
    {
        $longo = trim(str_repeat('palavra ', 40));
        $t = TituloScore::paraYoutube($longo, 'x');
        $this->assertLessThanOrEqual(TituloScore::MAX_YOUTUBE, mb_strlen($t));
        $this->assertStringEndsWith('…', $t);
        $this->assertSame('Título curto', TituloScore::paraYoutube('Título   curto', 'x'));
    }
}

/**
 * @param  array<int,array{criterio:string,pontos:int,max:int,dica:string}>  $itens
 * @return array{criterio:string,pontos:int,max:int,dica:string}
 */
function collect_item(array $itens, string $criterio): array
{
    foreach ($itens as $i) {
        if ($i['criterio'] === $criterio) {
            return $i;
        }
    }
    throw new \RuntimeException("critério ausente: {$criterio}");
}
