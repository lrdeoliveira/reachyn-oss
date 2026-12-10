<?php

namespace App\Support;

/**
 * TEXTO FALADO — prepara o texto que vai para a VOZ, sem tocar no texto que vai para a TELA.
 *
 * POR QUE EXISTE (live do Antares, 2026-12-10, seção "Pronúncia"): a voz erra o que é óbvio para
 * quem lê — dígitos, cifrão, porcentagem, sigla, palavra estrangeira — e uma frase curta demais
 * faz o motor nem reconhecer que é português. A saída é mandar para a voz uma grafia "para falar"
 * e manter a legenda e o post com a grafia original.
 *
 * O resultado traz:
 *   - `texto`: o que a voz recebe;
 *   - `segmentos`: pares [exibido, falado] que cobrem o texto inteiro, sempre cortados em espaço.
 *     O serviço de mídia usa os pares para devolver à legenda a grafia original no MESMO tempo em
 *     que a voz falou o trecho (a sincronia vem do alinhamento por palavra da própria voz);
 *   - `avisos`: o que a pessoa deve conferir antes de gerar.
 *
 * Regra que nunca se quebra: artigo e preposição não ganham acento. O dicionário não aceita essas
 * palavras e o normalizador tira o acento de "á"/"ás" soltos (erro clássico de quem tenta forçar
 * a tônica), deixando a crase ("à") intacta.
 *
 * Função pura: sem banco, sem rede. Quem chama busca o dicionário (Pronuncia::dicionario).
 */
class TextoFalado
{
    /** Abaixo disto a voz costuma não reconhecer o idioma (medido na live: "Oi.", "Sim, claro."). */
    public const MIN_PALAVRAS = 4;

    public const MIN_CARACTERES = 20;

    /** Teto de avisos repetidos por tipo — texto longo cheio de siglas não vira uma lista de 40. */
    private const MAX_AVISOS_POR_TIPO = 5;

    /**
     * Artigos, preposições e contrações. Não entram no dicionário e nunca são acentuados.
     * (A crase "à"/"às" é grafia correta e fica fora desta lista de propósito.)
     */
    public const PALAVRAS_PROTEGIDAS = [
        'a', 'o', 'as', 'os', 'um', 'uma', 'uns', 'umas',
        'de', 'do', 'da', 'dos', 'das', 'em', 'no', 'na', 'nos', 'nas', 'num', 'numa',
        'por', 'pelo', 'pela', 'pelos', 'pelas', 'para', 'pra', 'pro', 'com', 'sem', 'sob', 'sobre',
        'ante', 'após', 'até', 'contra', 'desde', 'entre', 'perante', 'trás', 'ao', 'aos',
        'dum', 'duma', 'neste', 'nesta', 'deste', 'desta', 'e', 'ou',
    ];

    /** Palavras terminadas em "a" que são masculinas (não puxam "duas"/"duzentas"). */
    private const MASCULINAS_EM_A = ['dia', 'dias', 'mapa', 'mapas', 'problema', 'problemas', 'sistema', 'sistemas',
        'programa', 'programas', 'tema', 'temas', 'planeta', 'planetas', 'clima', 'climas', 'idioma', 'idiomas',
        'cinema', 'cinemas', 'poema', 'poemas', 'telefonema', 'telefonemas', 'esquema', 'esquemas', 'dilema',
        'dilemas', 'diploma', 'diplomas', 'drama', 'dramas', 'pijama', 'pijamas', 'sofá', 'sofás', 'guarda', 'guardas'];

    /**
     * @param  array<string,string>  $dicionario  [palavra escrita => como falar]
     * @return array{texto:string, segmentos:list<array{0:string,1:string}>, avisos:list<array{tipo:string,trecho:string,mensagem:string}>}
     */
    public static function preparar(string $texto, array $dicionario = [], string $lang = 'pt-BR'): array
    {
        $texto = trim(preg_replace('/\s+/u', ' ', $texto) ?? '');
        $avisos = [];
        if ($texto === '') {
            return ['texto' => '', 'segmentos' => [], 'avisos' => []];
        }
        $pt = str_starts_with(strtolower($lang), 'pt');

        // 1) Coleta as trocas (offset em bytes no original, tamanho, troca). A ordem das regras é a
        //    prioridade: o dicionário do canal vence tudo; moeda vence número solto, etc.
        $trocas = [];
        $aceitar = static function (string $rx, callable $troca) use ($texto, &$trocas): void {
            $trocas = self::aceitar($texto, $trocas, $rx, $troca);
        };

        // Dicionário do canal: palavra inteira, sem diferenciar maiúscula, a mais longa primeiro
        // ("Sandeco Channel" antes de "Sandeco").
        $dic = self::dicionarioValido($dicionario);
        uksort($dic, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($dic as $escrita => $fala) {
            $aceitar('/(?<![\p{L}\p{N}])'.preg_quote($escrita, '/').'(?![\p{L}\p{N}])/iu', fn () => $fala);
        }

        if ($pt) {
            self::regrasPtBr($texto, $aceitar, $avisos);
        }

        // 2) Monta os segmentos: cada troca é expandida até os espaços vizinhos (o alinhamento da
        //    voz é por palavra separada por espaço — "50%," vira um trecho só com a vírgula junto).
        usort($trocas, fn ($a, $b) => $a[0] <=> $b[0]);
        $segmentos = [];
        $pos = 0;
        $n = strlen($texto);
        $k = 0;
        while ($pos < $n) {
            // Próxima troca que começa dentro do "token" atual?
            $fimToken = strpos($texto, ' ', $pos);
            $fimToken = $fimToken === false ? $n : $fimToken;
            if ($k < count($trocas) && $trocas[$k][0] < $fimToken) {
                // Agrupa: do início do token até o fim do token que contém o fim da(s) troca(s).
                $ini = $pos;
                $fim = $fimToken;
                $falado = '';
                $cursor = $ini;
                while ($k < count($trocas) && $trocas[$k][0] < $fim) {
                    [$ti, $tl, $tn] = $trocas[$k];
                    $falado .= substr($texto, $cursor, $ti - $cursor).$tn;
                    $cursor = $ti + $tl;
                    if ($cursor > $fim) {
                        $f2 = strpos($texto, ' ', $cursor);
                        $fim = $f2 === false ? $n : $f2;
                    }
                    $k++;
                }
                $falado .= substr($texto, $cursor, $fim - $cursor);
                $segmentos[] = [substr($texto, $ini, $fim - $ini), $falado];
                $pos = $fim + 1;
            } else {
                $tok = substr($texto, $pos, $fimToken - $pos);
                // Tokens sem troca vizinhos viram um segmento só (payload menor).
                $ult = count($segmentos) - 1;
                if ($ult >= 0 && $segmentos[$ult][0] === $segmentos[$ult][1] && ($segmentos[$ult][2] ?? false)) {
                    $segmentos[$ult][0] .= ' '.$tok;
                    $segmentos[$ult][1] .= ' '.$tok;
                } else {
                    $segmentos[] = [$tok, $tok, true];
                }
                $pos = $fimToken + 1;
            }
        }
        $segmentos = array_map(fn ($s) => [$s[0], trim($s[1])], $segmentos);
        $falado = trim(implode(' ', array_filter(array_column($segmentos, 1), fn ($s) => $s !== '')));

        // 3) Avisos que não dependem de troca.
        if ($pt) {
            self::avisarSiglas($texto, $dic, $avisos);
            self::avisarEstrangeirismos($texto, $dic, $avisos);
        }
        $palavras = count(preg_split('/\s+/u', $falado, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($palavras < self::MIN_PALAVRAS || mb_strlen($falado) < self::MIN_CARACTERES) {
            $avisos[] = [
                'tipo' => 'curta',
                'trecho' => $texto,
                'mensagem' => "Frase curta demais (\"{$texto}\"): a voz pode não reconhecer o idioma e ler com sotaque. Junte com a frase vizinha ou escreva pelo menos ".self::MIN_PALAVRAS.' palavras.',
            ];
        }

        return ['texto' => $falado, 'segmentos' => $segmentos, 'avisos' => self::limitarAvisos($avisos)];
    }

    /**
     * Só o texto para a voz (atalho para quem não precisa dos segmentos).
     *
     * @param  array<string,string>  $dicionario
     */
    public static function falado(string $texto, array $dicionario = [], string $lang = 'pt-BR'): string
    {
        return self::preparar($texto, $dicionario, $lang)['texto'];
    }

    /**
     * Devolve a GRAFIA ORIGINAL às palavras com tempo que a voz devolveu. Mesma regra do serviço
     * de mídia (pronuncia.py): cada segmento ocupa as N palavras faladas dele; trecho trocado
     * espalha as palavras exibidas por igual no intervalo real em que foi falado. Se a contagem
     * não bate (a voz juntou/partiu palavras), espalha o texto exibido no tempo total — a legenda
     * nunca mostra a grafia "de falar".
     *
     * @param  list<array{word:string,start:float|int,end:float|int}>  $palavras
     * @param  list<array{0:string,1:string}>  $segmentos
     * @return list<array{word:string,start:float,end:float}>
     */
    public static function realinhar(array $palavras, array $segmentos): array
    {
        if ($palavras === [] || $segmentos === []) {
            return array_map(fn ($w) => ['word' => (string) $w['word'], 'start' => (float) $w['start'], 'end' => (float) $w['end']], $palavras);
        }
        $conta = fn (string $s) => count(preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $total = array_sum(array_map(fn ($s) => $conta($s[1]), $segmentos));
        $espalhar = function (array $exibidas, float $ini, float $fim): array {
            $n = count($exibidas);
            $passo = $n > 0 ? max(0.0, $fim - $ini) / $n : 0.0;
            $out = [];
            foreach ($exibidas as $k => $w) {
                $out[] = ['word' => $w, 'start' => round($ini + $k * $passo, 3), 'end' => round($ini + ($k + 1) * $passo, 3)];
            }

            return $out;
        };
        $exibidasDe = fn (string $s) => preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($total !== count($palavras)) {
            $todas = array_merge(...array_map(fn ($s) => $exibidasDe($s[0]), $segmentos));

            return $espalhar($todas, (float) $palavras[0]['start'], (float) $palavras[count($palavras) - 1]['end']);
        }
        $out = [];
        $pos = 0;
        foreach ($segmentos as [$exibido, $falado]) {
            $n = $conta($falado);
            $exibidas = $exibidasDe($exibido);
            if ($n === 0) {
                $t = $pos > 0 ? (float) $palavras[$pos - 1]['end'] : (float) $palavras[0]['start'];
                $out = array_merge($out, $espalhar($exibidas, $t, $t));

                continue;
            }
            $trecho = array_slice($palavras, $pos, $n);
            $pos += $n;
            if ($exibido === $falado) {
                foreach ($trecho as $k => $w) {
                    $out[] = ['word' => $exibidas[$k] ?? (string) $w['word'], 'start' => (float) $w['start'], 'end' => (float) $w['end']];
                }

                continue;
            }
            $out = array_merge($out, $espalhar($exibidas, (float) $trecho[0]['start'], (float) $trecho[count($trecho) - 1]['end']));
        }

        return $out;
    }

    /**
     * Aplica o texto falado em cada beat da montagem (`script` = legenda/post). Só grava `say`
     * (o que a voz fala) e `say_map` (pares [exibido, falado]) quando o falado DIFERE do script —
     * beat sem troca segue exatamente o caminho histórico.
     *
     * @param  list<array<string,mixed>>  $beats
     * @param  array<string,string>  $dicionario
     * @return array{0: list<array<string,mixed>>, 1: list<array{cena:int,tipo:string,trecho:string,mensagem:string}>}
     */
    public static function nosBeats(array $beats, array $dicionario, string $lang): array
    {
        $avisos = [];
        foreach ($beats as $i => $b) {
            $script = trim(preg_replace('/\s+/u', ' ', (string) ($b['script'] ?? '')) ?? '');
            if ($script === '') {
                continue;
            }
            $prep = self::preparar($script, $dicionario, $lang);
            foreach ($prep['avisos'] as $a) {
                $avisos[] = ['cena' => $i + 1] + $a;
            }
            if ($prep['texto'] !== '' && $prep['texto'] !== $script) {
                $beats[$i]['say'] = $prep['texto'];
                $beats[$i]['say_map'] = $prep['segmentos'];
            }
        }

        return [$beats, $avisos];
    }

    /**
     * Motivo para recusar uma entrada do dicionário, ou null se ela é válida.
     * Recusa artigo/preposição (nunca se acentua) e fala que acentua um deles.
     */
    public static function motivoInvalido(string $palavra, string $fala): ?string
    {
        $p = mb_strtolower(trim($palavra));
        $f = trim($fala);
        if ($p === '' || $f === '') {
            return 'Preencha a palavra e como falar.';
        }
        if (in_array($p, self::PALAVRAS_PROTEGIDAS, true)) {
            return "\"{$palavra}\" é artigo ou preposição: a voz já lê certo e acento nela muda o sentido.";
        }
        foreach (preg_split('/\s+/u', mb_strtolower($f), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            $w = trim($w, '.,;:!?"\'()');
            if (in_array($w, ['á', 'ás', 'ó', 'ós'], true)) {
                return "Não acentue artigo ou preposição (\"{$w}\") no jeito de falar.";
            }
        }

        return null;
    }

    /**
     * Acrescenta as trocas de uma regra que não colidem com as já aceitas (prioridade = ordem).
     *
     * @param  list<array{0:int,1:int,2:string}>  $trocas  [offset em bytes, tamanho, troca]
     * @return list<array{0:int,1:int,2:string}>
     */
    private static function aceitar(string $texto, array $trocas, string $rx, callable $troca): array
    {
        if (! preg_match_all($rx, $texto, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $trocas;
        }
        foreach ($mm as $m) {
            [$achado, $ini] = $m[0];
            $fim = $ini + strlen($achado);
            if ($achado === '') {
                continue;
            }
            foreach ($trocas as [$i, $len]) {
                if ($ini < $i + $len && $fim > $i) {
                    continue 2;
                }
            }
            $novo = $troca(array_map(fn ($g) => $g[0], $m));
            if (! is_string($novo) || $novo === $achado) {
                continue;
            }
            $trocas[] = [$ini, strlen($achado), $novo];
        }

        return $trocas;
    }

    /**
     * @param  array<string,string>  $dicionario
     * @return array<string,string>
     */
    private static function dicionarioValido(array $dicionario): array
    {
        $out = [];
        foreach ($dicionario as $escrita => $fala) {
            $escrita = trim((string) $escrita);
            $fala = trim((string) $fala);
            if (self::motivoInvalido($escrita, $fala) === null) {
                $out[$escrita] = $fala;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{tipo:string,trecho:string,mensagem:string}>  $avisos
     */
    private static function regrasPtBr(string $texto, callable $aceitar, array &$avisos): void
    {
        $num = '(\d{1,3}(?:\.\d{3})+|\d+)';

        // Moeda: R$, US$, € — com centavos e escala ("R$ 2 milhões").
        $escalas = '(?:\s?(mil|milh(?:ão|ões)|bilh(?:ão|ões)))?';
        $aceitar('/(R\$|US\$|€)\s?'.$num.'(?:,(\d{1,2}))?'.$escalas.'(?![\d\p{L}])/u', function ($m) {
            $nomes = match ($m[1]) {
                'US$' => ['dólar', 'dólares'],
                '€' => ['euro', 'euros'],
                default => ['real', 'reais'],
            };

            return NumeroExtenso::moeda($m[2], $m[3] ?? '', $nomes, $m[4] ?? '');
        });

        // Porcentagem: 12% · 12,5% · 12 %
        $aceitar('/(?<![\d,.])'.$num.'(?:,(\d+))?\s?%/u', function ($m) {
            $base = ($m[2] ?? '') !== '' ? NumeroExtenso::decimal($m[1], $m[2]) : NumeroExtenso::cardinal(self::inteiro($m[1]));

            return $base.' por cento';
        });

        // Data: 10/12/2026 e 10/12.
        $aceitar('/(?<![\d\/])(\d{1,2})\/(\d{1,2})(?:\/(\d{4}))?(?![\d\/])/u', function ($m) {
            $dia = (int) $m[1];
            $mes = (int) $m[2];
            if ($dia < 1 || $dia > 31 || $mes < 1 || $mes > 12) {
                return null;
            }

            return NumeroExtenso::data($dia, $mes, ($m[3] ?? '') !== '' ? (int) $m[3] : null);
        });

        // Hora: 14h30 · 14:30 · 14h · 9 h
        $aceitar('/(?<![\d:,.])([01]?\d|2[0-3])(?:h([0-5]\d)?|:([0-5]\d))(?![\d\p{L}])/u', function ($m) {
            $min = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');

            return NumeroExtenso::hora((int) $m[1], (int) ($min === '' ? 0 : $min));
        });
        $aceitar('/(?<![\d:,.])([01]?\d|2[0-3])\s(h)(?![\p{L}\d])/u', fn ($m) => NumeroExtenso::hora((int) $m[1]));

        // Ordinal: 1º · 2ª · 3°
        $aceitar('/(?<![\d,.])(\d{1,4})\s?(º|ª|°)/u', function ($m) {
            $n = (int) $m[1];

            return $n > 1000 ? null : NumeroExtenso::ordinal($n, $m[2] === 'ª' ? 'f' : 'm');
        });

        // Decimal com vírgula: 3,5
        $aceitar('/(?<![\d,.])'.$num.',(\d+)(?![\d,])/u', fn ($m) => NumeroExtenso::decimal($m[1], $m[2]));

        // "á"/"ás" soltos não existem em PT-BR: é artigo/preposição acentuado à força. Tira o acento.
        $aceitar('/(?<![\p{L}])(á|Á|ás|Ás)(?![\p{L}])/u', function ($m) use (&$avisos) {
            $avisos[] = ['tipo' => 'acento', 'trecho' => $m[1], 'mensagem' => "\"{$m[1]}\" não leva acento (artigo/preposição). A voz recebe sem acento; se era crase, use \"à\"."];

            return str_replace(['á', 'Á'], ['a', 'A'], $m[1]);
        });

        // Número solto (inclui anos: 2026 → "dois mil e vinte e seis"). O gênero vem da palavra seguinte.
        $aceitar('/(?<![\d,.\p{L}])'.$num.'(?![\d\p{L}])(\s+([\p{L}]+))?/u', function ($m) use (&$avisos) {
            $n = self::inteiro($m[1]);
            if ($n > NumeroExtenso::MAXIMO || strlen(preg_replace('/\D/', '', $m[1]) ?? '') > 12) {
                $avisos[] = ['tipo' => 'numero', 'trecho' => $m[1], 'mensagem' => "Número grande demais para ler por extenso ({$m[1]}): escreva como deve ser falado."];

                return null;
            }
            $seguinte = $m[3] ?? '';
            $genero = self::generoDe($seguinte);

            return NumeroExtenso::cardinal($n, $genero).(($m[2] ?? '') !== '' ? $m[2] : '');
        });

    }

    /**
     * @param  array<string,string>  $dic
     * @param  list<array{tipo:string,trecho:string,mensagem:string}>  $avisos
     */
    private static function avisarSiglas(string $texto, array $dic, array &$avisos): void
    {
        $letras = preg_replace('/[^\p{L}]/u', '', $texto) ?? '';
        $maiusculas = preg_replace('/[^\p{Lu}]/u', '', $letras) ?? '';
        // Texto todo em caixa alta (grito, título) não é sigla: não vale avisar palavra por palavra.
        if ($letras === '' || mb_strlen($maiusculas) / mb_strlen($letras) > 0.6) {
            return;
        }
        $conhecidas = array_map('mb_strtolower', array_keys($dic));
        preg_match_all('/(?<![\p{L}\p{N}])(\p{Lu}{2,6}\d{0,2})(?![\p{L}\p{N}])/u', $texto, $mm);
        foreach (array_unique($mm[1]) as $sigla) {
            if (in_array(mb_strtolower($sigla), $conhecidas, true)) {
                continue;
            }
            $avisos[] = ['tipo' => 'sigla', 'trecho' => $sigla, 'mensagem' => "Sigla \"{$sigla}\" sem pronúncia no dicionário: a voz pode ler como palavra ou soletrar errado. Cadastre como falar."];
        }
    }

    /**
     * Palavra com cara de inglês (dígrafo ou final que o português não tem). Heurística: só avisa.
     *
     * @param  array<string,string>  $dic
     * @param  list<array{tipo:string,trecho:string,mensagem:string}>  $avisos
     */
    private static function avisarEstrangeirismos(string $texto, array $dic, array &$avisos): void
    {
        $conhecidas = array_map('mb_strtolower', array_keys($dic));
        preg_match_all('/(?<![\p{L}])([\p{L}]{3,})(?![\p{L}])/u', $texto, $mm);
        $vistos = [];
        foreach ($mm[1] as $w) {
            $low = mb_strtolower($w);
            if (isset($vistos[$low]) || in_array($low, $conhecidas, true) || preg_match('/^\p{Lu}{2,}$/u', $w)) {
                continue;
            }
            if (preg_match('/(ing|tion|ness|ship|ware|ight|ough)$|th|sh|w|y|k/u', $low)) {
                $vistos[$low] = true;
                $avisos[] = ['tipo' => 'estrangeirismo', 'trecho' => $w, 'mensagem' => "\"{$w}\" parece estrangeira: a voz em português pode ler letra a letra. Cadastre a pronúncia aportuguesada no dicionário."];
            }
        }
    }

    /**
     * @param  list<array{tipo:string,trecho:string,mensagem:string}>  $avisos
     * @return list<array{tipo:string,trecho:string,mensagem:string}>
     */
    private static function limitarAvisos(array $avisos): array
    {
        $porTipo = [];
        $out = [];
        foreach ($avisos as $a) {
            $porTipo[$a['tipo']] = ($porTipo[$a['tipo']] ?? 0) + 1;
            if ($porTipo[$a['tipo']] <= self::MAX_AVISOS_POR_TIPO) {
                $out[] = $a;
            }
        }

        return $out;
    }

    private static function generoDe(string $palavra): string
    {
        $w = mb_strtolower($palavra);
        if ($w === '' || in_array($w, self::MASCULINAS_EM_A, true) || in_array($w, self::PALAVRAS_PROTEGIDAS, true)) {
            return 'm';
        }

        return preg_match('/(a|as|ã|ãs|ção|ções|dade|dades|gem|gens)$/u', $w) ? 'f' : 'm';
    }

    private static function inteiro(string $s): int
    {
        return (int) (preg_replace('/\D/', '', $s) ?: '0');
    }
}
