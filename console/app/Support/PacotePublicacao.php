<?php

namespace App\Support;

use App\Models\Draft;

/**
 * 📦 PACOTE DE PUBLICAÇÃO — títulos, descrição, capítulos, créditos e tags de um vídeo.
 *
 * POR QUE EXISTE: o "pacote" da fábrica do Antares (live de 2026-12-10) é o que acompanha o vídeo
 * na rede: 2 títulos para escolher, descrição = roteiro falado + link do canal + créditos da
 * música + capítulos (só no vídeo longo), e as tags. No Reachyn o texto por rede já existia, mas
 * esse pacote era montado à mão, fora da ferramenta.
 *
 * SEM IA: tudo sai do que o rascunho já tem — roteiro das cenas, títulos já escritos, fontes da
 * pesquisa, itens da galeria. Os títulos candidatos são ordenados pela régua do TituloScore
 * (determinística). Montar o pacote não gasta crédito.
 *
 * CAPÍTULOS: só em vídeo LONGO e HORIZONTAL (YouTube; no Short não existem), com as regras do
 * YouTube — o primeiro em 0:00, pelo menos 3, cada um com 10 s ou mais. Os tempos vêm do plano
 * de cenas (ver PlanoDeCenas) e, quando a duração real do vídeo final é conhecida, são
 * reescalados para ela: o tempo de cada cena é estimado, o total montado não.
 */
class PacotePublicacao
{
    /** Vídeo a partir do qual há capítulos (s). */
    public const LONGO_MIN = 60;

    /** Regras do YouTube para capítulos. */
    public const CAPITULO_MIN = 10;

    public const CAPITULOS_MIN = 3;

    public const TAGS_MAX = 15;

    public const TAGS_CARACTERES = 500;

    public const HASHTAGS_MAX = 5;

    /**
     * @param  array{link_padrao?:string}  $canal
     * @return array{titulos:array<int,string>,titulo_escolhido:string,descricao:string,capitulos:array<int,array{tempo:string,segundos:int,titulo:string}>,capitulos_motivo:string,creditos:array<int,string>,tags:array<int,string>,hashtags:array<int,string>,longo_horizontal:bool}
     */
    public static function montar(Draft $d, array $canal = []): array
    {
        $plano = PlanoDeCenas::doRascunho($d);
        $story = is_array($d->story) ? $d->story : [];
        $film = is_array($d->film) ? $d->film : [];
        $texts = is_array($d->texts) ? $d->texts : [];
        $chave = trim((string) ($story['theme'] ?? '')) ?: trim((string) $d->keyword);

        $titulos = self::titulos([
            (string) ($story['title'] ?? ''),
            (string) ($film['title'] ?? ''),
            self::primeiraLinha((string) ($texts['youtube'] ?? '')),
            (string) $d->keyword,
            (string) ($story['theme'] ?? ''),
        ], $chave);

        $roteiro = self::roteiro($plano['cenas'], $story);
        [$capitulos, $motivo] = self::capitulos($plano['cenas'], $plano['formato']);
        $creditos = self::creditos($d);

        return [
            'titulos' => $titulos,
            'titulo_escolhido' => $titulos[0] ?? '',
            'descricao' => self::descricao($roteiro, (string) ($canal['link_padrao'] ?? ''), $creditos, $capitulos),
            'capitulos' => $capitulos,
            'capitulos_motivo' => $motivo,
            'creditos' => $creditos,
            'tags' => self::tags($chave, $texts),
            'hashtags' => self::hashtags($chave, $texts),
            'longo_horizontal' => $capitulos !== [] || $motivo === 'poucas_cenas',
        ];
    }

    /**
     * Dois títulos candidatos, melhor nota primeiro. Havendo um só, o segundo é uma variação com a
     * palavra-chave no começo — o critério que mais pesa na régua.
     *
     * @param  array<int,string>  $candidatos
     * @return array<int,string>
     */
    public static function titulos(array $candidatos, string $chave): array
    {
        $vistos = [];
        foreach ($candidatos as $c) {
            $c = trim((string) preg_replace('/\s+/u', ' ', strip_tags($c)));
            $c = trim((string) preg_replace('/(^|\s)#\S+/u', '', $c));
            if ($c === '' || isset($vistos[mb_strtolower($c)])) {
                continue;
            }
            $vistos[mb_strtolower($c)] = mb_substr($c, 0, TituloScore::MAX_YOUTUBE);
        }
        $lista = array_values($vistos);
        $chave = trim($chave);
        if (count($lista) === 1 && $chave !== '' && mb_stripos($lista[0], $chave) !== 0) {
            $lista[] = mb_substr(self::maiuscula($chave).': '.$lista[0], 0, TituloScore::MAX_YOUTUBE);
        }
        usort($lista, fn ($a, $b) => TituloScore::avaliar($b, $chave)['pontos'] <=> TituloScore::avaliar($a, $chave)['pontos']);

        return array_slice($lista, 0, 2);
    }

    /**
     * Roteiro falado: as falas das cenas, na ordem. Sem cena com fala, o roteiro do filme.
     *
     * @param  array<int,array{fala:string}>  $cenas
     */
    public static function roteiro(array $cenas, array $story = []): string
    {
        $falas = array_values(array_filter(array_map(fn ($c) => trim($c['fala']), $cenas)));
        if ($falas === []) {
            foreach ((array) ($story['scenes'] ?? []) as $sc) {
                if (is_array($sc) && trim((string) ($sc['voiceover'] ?? '')) !== '') {
                    $falas[] = trim((string) $sc['voiceover']);
                }
            }
        }

        return implode("\n\n", $falas);
    }

    /**
     * Capítulos do YouTube. Devolve [capítulos, motivo] — motivo '' quando há capítulos, ou por
     * que não há: 'curto' (menos de 1 min), 'vertical' (Short), 'poucas_cenas' (não fecha 3
     * capítulos de 10 s) ou 'sem_cenas'.
     *
     * @param  array<int,array{indice:int,titulo:string,duracao:float}>  $cenas
     * @param  array{horizontal:bool|null,duracao:float|null}  $formato
     * @return array{0:array<int,array{tempo:string,segundos:int,titulo:string}>,1:string}
     */
    public static function capitulos(array $cenas, array $formato): array
    {
        if ($cenas === []) {
            return [[], 'sem_cenas'];
        }
        $soma = array_sum(array_map(fn ($c) => (float) $c['duracao'], $cenas));
        $total = (float) ($formato['duracao'] ?? 0) > 0 ? (float) $formato['duracao'] : $soma;
        if ($formato['horizontal'] === false || $formato['horizontal'] === null) {
            return [[], 'vertical'];
        }
        if ($total < self::LONGO_MIN) {
            return [[], 'curto'];
        }
        $escala = $soma > 0 ? $total / $soma : 1.0;

        // Agrupa cenas seguidas até o capítulo ter 10 s; o título é o da 1ª cena do grupo.
        $grupos = [];
        $inicio = 0.0;
        $t = 0.0;
        foreach ($cenas as $c) {
            $n = count($grupos);
            if ($n === 0 || ($t - $grupos[$n - 1]['inicio']) >= self::CAPITULO_MIN) {
                $grupos[] = ['inicio' => $t, 'titulo' => $c['titulo'] !== '' ? $c['titulo'] : 'Parte '.($n + 1)];
            }
            $t += $c['duracao'] * $escala;
        }
        // O último grupo também precisa de 10 s; se não tiver, junta ao anterior.
        if (count($grupos) > 1 && ($t - $grupos[count($grupos) - 1]['inicio']) < self::CAPITULO_MIN) {
            array_pop($grupos);
        }
        if (count($grupos) < self::CAPITULOS_MIN) {
            return [[], 'poucas_cenas'];
        }

        $out = [];
        foreach ($grupos as $i => $g) {
            $s = $i === 0 ? 0 : (int) floor($g['inicio']);
            $out[] = ['tempo' => self::tempo($s), 'segundos' => $s, 'titulo' => mb_substr($g['titulo'], 0, 80)];
        }

        return [$out, ''];
    }

    /**
     * Créditos que o rascunho permite afirmar: trilha da galeria e fontes da pesquisa.
     * Não inventa autor: música enviada pelo usuário pede o crédito a ele.
     *
     * @return array<int,string>
     */
    public static function creditos(Draft $d): array
    {
        $out = [];
        $musicas = array_filter((array) $d->media, fn ($m) => is_array($m) && ($m['kind'] ?? '') === 'audio' && ($m['style'] ?? '') === 'music');
        if ($musicas !== []) {
            $enviada = array_filter($musicas, fn ($m) => ($m['origin'] ?? '') === 'upload') !== [];
            $out[] = $enviada
                ? 'Música: [escreva aqui o autor e a licença da trilha enviada]'
                : 'Música: trilha original gerada por IA para este vídeo.';
        }
        $research = is_array($d->research) ? $d->research : [];
        $fontes = [];
        foreach ((array) ($research['results'] ?? []) as $r) {
            $url = is_array($r) ? trim((string) ($r['url'] ?? '')) : '';
            if ($url !== '' && preg_match('#^https?://#i', $url) && ! in_array($url, array_column($fontes, 'url'), true)) {
                $fontes[] = ['url' => $url, 'titulo' => trim((string) ($r['title'] ?? ''))];
            }
            if (count($fontes) >= 5) {
                break;
            }
        }
        foreach ($fontes as $f) {
            $out[] = 'Fonte: '.($f['titulo'] !== '' ? mb_substr($f['titulo'], 0, 90).' — ' : '').$f['url'];
        }

        return $out;
    }

    /**
     * @param  array<int,string>  $creditos
     * @param  array<int,array{tempo:string,titulo:string}>  $capitulos
     */
    public static function descricao(string $roteiro, string $link, array $creditos, array $capitulos): string
    {
        $blocos = [];
        if (trim($roteiro) !== '') {
            $blocos[] = trim($roteiro);
        }
        if (trim($link) !== '') {
            $blocos[] = trim($link);
        }
        if ($capitulos !== []) {
            $blocos[] = "Capítulos:\n".implode("\n", array_map(fn ($c) => $c['tempo'].' '.$c['titulo'], $capitulos));
        }
        if ($creditos !== []) {
            $blocos[] = "Créditos:\n".implode("\n", $creditos);
        }

        return mb_substr(implode("\n\n", $blocos), 0, 5000); // limite da descrição do YouTube
    }

    /**
     * Tags (sem #): a palavra-chave inteira, as palavras dela e as hashtags já escritas nos textos.
     *
     * @param  array<string,mixed>  $texts
     * @return array<int,string>
     */
    public static function tags(string $chave, array $texts): array
    {
        $cands = [];
        if (trim($chave) !== '') {
            $cands[] = mb_strtolower(trim($chave));
        }
        foreach (self::hashtagsDosTextos($texts) as $h) {
            $cands[] = mb_strtolower(ltrim($h, '#'));
        }
        foreach (Pauta::palavras($chave) as $p) {
            if (mb_strlen($p) > 3) {
                $cands[] = $p;
            }
        }
        $out = [];
        $tam = 0;
        foreach (array_unique($cands) as $c) {
            $c = mb_substr(trim((string) preg_replace('/[<>,]/u', ' ', $c)), 0, 100);
            if ($c === '' || $tam + mb_strlen($c) > self::TAGS_CARACTERES) {
                continue;
            }
            $out[] = $c;
            $tam += mb_strlen($c);
            if (count($out) >= self::TAGS_MAX) {
                break;
            }
        }

        return $out;
    }

    /**
     * Até 5 hashtags: as que os textos já trazem; sem elas, a palavra-chave colada.
     *
     * @param  array<string,mixed>  $texts
     * @return array<int,string>
     */
    public static function hashtags(string $chave, array $texts): array
    {
        $out = self::hashtagsDosTextos($texts);
        if ($out === [] && Pauta::palavras($chave) !== []) {
            $out[] = '#'.implode('', array_map(fn ($p) => ucfirst($p), Pauta::palavras($chave)));
        }

        return array_slice($out, 0, self::HASHTAGS_MAX);
    }

    /**
     * @param  array<string,mixed>  $texts
     * @return array<int,string>
     */
    private static function hashtagsDosTextos(array $texts): array
    {
        $vistas = [];
        foreach ($texts as $txt) {
            if (! is_string($txt)) {
                continue;
            }
            preg_match_all('/#([\p{L}\p{N}_]{2,40})/u', $txt, $m);
            foreach ($m[1] as $h) {
                $vistas[mb_strtolower($h)] ??= '#'.$h;
            }
        }

        return array_values($vistas);
    }

    /** "1:05", "12:30", "1:02:03". */
    public static function tempo(int $s): string
    {
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        $ss = $s % 60;

        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $ss) : sprintf('%d:%02d', $m, $ss);
    }

    private static function primeiraLinha(string $txt): string
    {
        foreach (preg_split('/\R/u', $txt) ?: [] as $l) {
            if (trim($l) !== '') {
                return mb_substr(trim($l), 0, TituloScore::MAX_YOUTUBE);
            }
        }

        return '';
    }

    private static function maiuscula(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)).mb_substr($s, 1);
    }

    /**
     * Limpa um pacote editado na tela. Só os campos que o usuário edita; o resto o servidor monta.
     *
     * @param  array<string,mixed>  $in
     * @return array{titulos:array<int,string>,titulo_escolhido:string,descricao:string,tags:array<int,string>,hashtags:array<int,string>}
     */
    public static function limpar(array $in): array
    {
        $txt = fn ($v, int $max) => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $titulos = array_values(array_filter(array_map(fn ($t) => $txt($t, TituloScore::MAX_YOUTUBE), array_slice((array) ($in['titulos'] ?? []), 0, 2))));
        $escolhido = $txt($in['titulo_escolhido'] ?? '', TituloScore::MAX_YOUTUBE);
        if ($escolhido === '' && $titulos !== []) {
            $escolhido = $titulos[0];
        }
        $tags = [];
        foreach (array_slice((array) ($in['tags'] ?? []), 0, self::TAGS_MAX) as $t) {
            $t = trim(ltrim($txt($t, 100), '#'));
            if ($t !== '' && ! in_array($t, $tags, true)) {
                $tags[] = $t;
            }
        }
        $hashtags = [];
        foreach (array_slice((array) ($in['hashtags'] ?? []), 0, self::HASHTAGS_MAX) as $h) {
            $h = preg_replace('/[^\p{L}\p{N}_]/u', '', $txt($h, 41));
            if ($h !== '' && $h !== null) {
                $hashtags[] = '#'.$h;
            }
        }

        return [
            'titulos' => $titulos,
            'titulo_escolhido' => $escolhido,
            'descricao' => $txt($in['descricao'] ?? '', 5000),
            'tags' => $tags,
            'hashtags' => array_values(array_unique($hashtags)),
        ];
    }
}
