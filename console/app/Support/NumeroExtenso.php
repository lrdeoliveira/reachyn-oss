<?php

namespace App\Support;

/**
 * Números por extenso em PT-BR — o que a voz precisa ler em vez de dígitos.
 *
 * POR QUE EXISTE: o motor de voz lê "R$ 1.500" como "erre cifrão um ponto quinhentos" ou, pior,
 * troca para o inglês no meio da frase. A live do Antares (2026-12-10) recomenda mandar para a voz
 * o número já escrito por extenso; a legenda continua com os dígitos.
 *
 * Função pura, sem estado. Vai até 999 bilhões; acima disso quem chama deixa os dígitos e avisa.
 */
class NumeroExtenso
{
    public const MAXIMO = 999_999_999_999;

    private const UNIDADES = ['zero', 'um', 'dois', 'três', 'quatro', 'cinco', 'seis', 'sete', 'oito', 'nove',
        'dez', 'onze', 'doze', 'treze', 'quatorze', 'quinze', 'dezesseis', 'dezessete', 'dezoito', 'dezenove'];

    private const DEZENAS = [2 => 'vinte', 'trinta', 'quarenta', 'cinquenta', 'sessenta', 'setenta', 'oitenta', 'noventa'];

    private const CENTENAS = [1 => 'cento', 'duzentos', 'trezentos', 'quatrocentos', 'quinhentos', 'seiscentos',
        'setecentos', 'oitocentos', 'novecentos'];

    private const ORD_UNIDADES = [1 => 'primeiro', 'segundo', 'terceiro', 'quarto', 'quinto', 'sexto', 'sétimo', 'oitavo', 'nono'];

    private const ORD_DEZENAS = [1 => 'décimo', 'vigésimo', 'trigésimo', 'quadragésimo', 'quinquagésimo', 'sexagésimo',
        'septuagésimo', 'octogésimo', 'nonagésimo'];

    private const ORD_CENTENAS = [1 => 'centésimo', 'ducentésimo', 'trecentésimo', 'quadringentésimo', 'quingentésimo',
        'sexcentésimo', 'septingentésimo', 'octingentésimo', 'noningentésimo'];

    public const MESES = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto',
        'setembro', 'outubro', 'novembro', 'dezembro'];

    /**
     * Cardinal por extenso. `$genero` = 'f' para concordar com substantivo feminino
     * ("duas pessoas", "duzentas mil vagas"). O multiplicador de milhão/bilhão é sempre masculino.
     */
    public static function cardinal(int $n, string $genero = 'm'): string
    {
        if ($n < 0) {
            return 'menos '.self::cardinal(-$n, $genero);
        }
        if ($n === 0) {
            return 'zero';
        }
        $grupos = [];
        foreach ([[1_000_000_000, 'bilhão', 'bilhões'], [1_000_000, 'milhão', 'milhões'], [1_000, 'mil', 'mil'], [1, '', '']] as [$base, $sing, $plur]) {
            $q = intdiv($n, $base);
            $n %= $base;
            if ($q === 0) {
                continue;
            }
            if ($base === 1_000) {
                $grupos[] = [$q, $q === 1 ? 'mil' : self::ate999($q, $genero).' mil'];
            } elseif ($base === 1) {
                $grupos[] = [$q, self::ate999($q, $genero)];
            } else {
                $grupos[] = [$q, self::ate999($q, 'm').' '.($q === 1 ? $sing : $plur)];
            }
        }
        // O "e" entre grupos só entra antes do último, e só quando ele é < 100 ou centena redonda:
        // 1.200 = "mil e duzentos", 1.250 = "mil duzentos e cinquenta", 2026 = "dois mil e vinte e seis".
        $out = '';
        $ultimo = count($grupos) - 1;
        foreach ($grupos as $i => [$q, $txt]) {
            if ($i === 0) {
                $out = $txt;
            } elseif ($i === $ultimo && ($q < 100 || $q % 100 === 0)) {
                $out .= ' e '.$txt;
            } else {
                $out .= ' '.$txt;
            }
        }

        return $out;
    }

    /** Ordinal simples (1º..999º e 1000º). Feminino troca o "o" final de cada palavra por "a". */
    public static function ordinal(int $n, string $genero = 'm'): string
    {
        if ($n <= 0 || $n > 1000) {
            return self::cardinal($n, $genero);
        }
        if ($n === 1000) {
            $partes = ['milésimo'];
        } else {
            $partes = [];
            $c = intdiv($n, 100);
            $d = intdiv($n % 100, 10);
            $u = $n % 10;
            if ($c > 0) {
                $partes[] = self::ORD_CENTENAS[$c];
            }
            if ($d > 0) {
                $partes[] = self::ORD_DEZENAS[$d];
            }
            if ($u > 0) {
                $partes[] = self::ORD_UNIDADES[$u];
            }
        }
        if ($genero === 'f') {
            $partes = array_map(fn ($p) => preg_replace('/o$/u', 'a', $p), $partes);
        }

        return implode(' ', $partes);
    }

    /**
     * Decimal escrito com vírgula ("3,5" → "três vírgula cinco"; "0,05" → "zero vírgula zero cinco").
     * A parte decimal é lida como número, com os zeros à esquerda falados um a um.
     */
    public static function decimal(string $inteiro, string $fracao, string $genero = 'm'): string
    {
        $txt = self::cardinal((int) self::soDigitos($inteiro), $genero).' vírgula';
        $zeros = strlen($fracao) - strlen(ltrim($fracao, '0'));
        $txt .= str_repeat(' zero', $zeros);
        $resto = ltrim($fracao, '0');
        if ($resto !== '') {
            $txt .= ' '.self::cardinal((int) $resto);
        }

        return $txt;
    }

    /**
     * Valor em moeda: "R$ 1.234,56" → "mil duzentos e trinta e quatro reais e cinquenta e seis centavos".
     * `$escala` ("mil", "milhão"…) cobre "R$ 2 milhões" e "R$ 1,5 bilhão".
     *
     * @param  array{0:string,1:string}  $nomes  [singular, plural] da moeda
     */
    public static function moeda(string $inteiro, string $centavos = '', array $nomes = ['real', 'reais'], string $escala = ''): string
    {
        $int = (int) self::soDigitos($inteiro);
        $cent = $centavos === '' ? 0 : (int) str_pad(substr($centavos, 0, 2), 2, '0');
        if ($escala !== '') {
            // "R$ 1,5 milhão" → "um vírgula cinco milhão de reais"
            $num = $centavos !== '' ? self::decimal($inteiro, $centavos) : self::cardinal($int);

            return $num.' '.$escala.' de '.$nomes[1];
        }
        $partes = [];
        if ($int > 0 || $cent === 0) {
            // "de reais" quando o valor termina em milhão/bilhão redondo: "um milhão de reais".
            $de = $int >= 1_000_000 && $int % 1_000_000 === 0 ? ' de ' : ' ';
            $partes[] = self::cardinal($int).$de.($int === 1 ? $nomes[0] : $nomes[1]);
        }
        if ($cent > 0) {
            $partes[] = self::cardinal($cent).' '.($cent === 1 ? 'centavo' : 'centavos');
        }

        return implode(' e ', $partes);
    }

    /** Hora do relógio: 14h30 → "quatorze horas e trinta minutos"; 1h → "uma hora". */
    public static function hora(int $h, int $m = 0): string
    {
        $txt = self::cardinal($h, 'f').' '.($h === 1 ? 'hora' : 'horas');
        if ($m > 0) {
            $txt .= ' e '.self::cardinal($m).' '.($m === 1 ? 'minuto' : 'minutos');
        }

        return $txt;
    }

    /** Data: 10/12/2026 → "dez de dezembro de dois mil e vinte e seis"; dia 1 = "primeiro". */
    public static function data(int $dia, int $mes, ?int $ano = null): string
    {
        $txt = ($dia === 1 ? 'primeiro' : self::cardinal($dia)).' de '.self::MESES[$mes];

        return $ano !== null ? $txt.' de '.self::cardinal($ano) : $txt;
    }

    private static function ate999(int $n, string $genero): string
    {
        if ($n === 100) {
            return 'cem';
        }
        $partes = [];
        $c = intdiv($n, 100);
        $r = $n % 100;
        if ($c > 0) {
            $cent = self::CENTENAS[$c];
            $partes[] = $genero === 'f' && $c > 1 ? preg_replace('/os$/u', 'as', $cent) : $cent;
        }
        if ($r > 0) {
            if ($r < 20) {
                $partes[] = self::unidade($r, $genero);
            } else {
                $d = self::DEZENAS[intdiv($r, 10)];
                $partes[] = $r % 10 === 0 ? $d : $d.' e '.self::unidade($r % 10, $genero);
            }
        }

        return implode(' e ', $partes);
    }

    private static function unidade(int $n, string $genero): string
    {
        if ($genero === 'f' && $n === 1) {
            return 'uma';
        }
        if ($genero === 'f' && $n === 2) {
            return 'duas';
        }

        return self::UNIDADES[$n];
    }

    private static function soDigitos(string $s): string
    {
        $d = preg_replace('/\D/', '', $s) ?? '';

        return $d === '' ? '0' : $d;
    }
}
