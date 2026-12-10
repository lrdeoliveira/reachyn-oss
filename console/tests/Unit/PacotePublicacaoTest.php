<?php

namespace Tests\Unit;

use App\Support\PacotePublicacao;
use PHPUnit\Framework\TestCase;

/** 📦 Pacote de publicação: títulos, capítulos (regras do YouTube), tags e a limpeza da edição. */
class PacotePublicacaoTest extends TestCase
{
    private function cenas(array $duracoes): array
    {
        return array_map(fn ($d, $i) => ['indice' => $i + 1, 'titulo' => 'Parte '.chr(65 + $i), 'duracao' => (float) $d, 'fala' => 'x'], $duracoes, array_keys($duracoes));
    }

    public function test_dois_titulos_sem_repetir_e_melhor_nota_primeiro(): void
    {
        $t = PacotePublicacao::titulos(['Mar salgado', 'mar salgado', '', 'Por que o mar é salgado? 3 motivos'], 'por que o mar');
        $this->assertCount(2, $t);
        $this->assertSame('Por que o mar é salgado? 3 motivos', $t[0]);
    }

    public function test_um_titulo_so_ganha_variacao_com_a_palavra_chave_na_frente(): void
    {
        $t = PacotePublicacao::titulos(['Três motivos que ninguém conta'], 'mar salgado');
        $this->assertCount(2, $t);
        $this->assertContains('Mar salgado: Três motivos que ninguém conta', $t);
    }

    public function test_capitulos_so_no_longo_horizontal_com_regras_do_youtube(): void
    {
        $cenas = $this->cenas([12, 12, 12, 12, 12]);
        [$caps, $motivo] = PacotePublicacao::capitulos($cenas, ['horizontal' => true, 'duracao' => null]);
        $this->assertSame('', $motivo);
        $this->assertSame('0:00', $caps[0]['tempo']);
        $this->assertSame(['0:00', '0:12', '0:24', '0:36', '0:48'], array_column($caps, 'tempo'));

        $this->assertSame('vertical', PacotePublicacao::capitulos($cenas, ['horizontal' => false, 'duracao' => null])[1]);
        $this->assertSame('curto', PacotePublicacao::capitulos($this->cenas([10, 10, 10]), ['horizontal' => true, 'duracao' => null])[1]);
    }

    public function test_capitulos_agrupam_cenas_curtas_e_reescalam_pela_duracao_real(): void
    {
        // 12 cenas de 5 s = 60 s estimados; vídeo final mediu 120 s → cada cena vale 10 s.
        $cenas = $this->cenas(array_fill(0, 12, 5));
        [$caps] = PacotePublicacao::capitulos($cenas, ['horizontal' => true, 'duracao' => 120.0]);
        $this->assertSame(0, $caps[0]['segundos']);
        $this->assertSame(10, $caps[1]['segundos']);

        // sem reescala: 5 s por cena → capítulo a cada 2 cenas (10 s)
        [$caps] = PacotePublicacao::capitulos($cenas, ['horizontal' => true, 'duracao' => null]);
        $this->assertSame([0, 10, 20, 30, 40, 50], array_column($caps, 'segundos'));
        foreach (array_slice($caps, 1) as $i => $c) {
            $this->assertGreaterThanOrEqual(10, $c['segundos'] - $caps[$i]['segundos']);
        }
    }

    public function test_menos_de_tres_capitulos_nao_publica_capitulo(): void
    {
        [$caps, $motivo] = PacotePublicacao::capitulos($this->cenas([40, 30]), ['horizontal' => true, 'duracao' => null]);
        $this->assertSame([], $caps);
        $this->assertSame('poucas_cenas', $motivo);
    }

    public function test_descricao_junta_roteiro_link_capitulos_e_creditos(): void
    {
        $d = PacotePublicacao::descricao("Fala um.\n\nFala dois.", 'https://canal.exemplo', ['Música: trilha'], [['tempo' => '0:00', 'titulo' => 'Início']]);
        $this->assertSame("Fala um.\n\nFala dois.\n\nhttps://canal.exemplo\n\nCapítulos:\n0:00 Início\n\nCréditos:\nMúsica: trilha", $d);
    }

    public function test_tags_e_hashtags_vem_dos_textos_e_da_palavra_chave(): void
    {
        $texts = ['instagram' => 'post #MarSalgado #ciencia', 'youtube' => 'desc #ciencia'];
        $tags = PacotePublicacao::tags('Por que o mar é salgado', $texts);
        $this->assertSame('por que o mar é salgado', $tags[0]);
        $this->assertContains('marsalgado', $tags);
        $this->assertSame(['#MarSalgado', '#ciencia'], PacotePublicacao::hashtags('x', $texts));
        $this->assertSame(['#MarSalgado'], PacotePublicacao::hashtags('mar salgado', []));
    }

    public function test_limpar_corta_e_normaliza_a_edicao(): void
    {
        $p = PacotePublicacao::limpar([
            'titulos' => ['  Um  ', 'Dois', 'Três'],
            'titulo_escolhido' => '',
            'descricao' => str_repeat('a', 6000),
            'tags' => ['#ciencia', 'ciencia', ''],
            'hashtags' => ['mar salgado!', '#ok'],
        ]);
        $this->assertSame(['Um', 'Dois'], $p['titulos']);
        $this->assertSame('Um', $p['titulo_escolhido']);
        $this->assertSame(5000, mb_strlen($p['descricao']));
        $this->assertSame(['ciencia'], $p['tags']);
        $this->assertSame(['#marsalgado', '#ok'], $p['hashtags']);
    }

    public function test_tempo_formata_minutos_e_horas(): void
    {
        $this->assertSame('0:05', PacotePublicacao::tempo(5));
        $this->assertSame('12:30', PacotePublicacao::tempo(750));
        $this->assertSame('1:02:03', PacotePublicacao::tempo(3723));
    }
}
