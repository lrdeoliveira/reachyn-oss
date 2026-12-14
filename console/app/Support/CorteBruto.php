<?php

namespace App\Support;

/**
 * ✂️ Corte bruto de uma gravação: decide, pela transcrição com o tempo de cada palavra, quais
 * trechos ficam. Tira pausas longas, sons de hesitação ("hã", "hum") e a tomada que a pessoa
 * recomeçou (quando o trecho seguinte começa com as mesmas palavras, vale o seguinte).
 *
 * Só planeja. O corte em si é do ffmpeg-service (`/keep-segments`), no LimparGravacaoJob.
 */
class CorteBruto
{
    /** Pausa entre palavras acima disso é cortada (segundos). */
    public const PAUSA_MAX = 0.6;

    /** Folga antes da primeira e depois da última palavra de cada trecho (segundos). */
    public const FOLGA_INICIO = 0.12;

    public const FOLGA_FIM = 0.18;

    /** Abaixo disso, não vale a pena gerar um vídeo novo (segundos tirados). */
    public const GANHO_MINIMO = 0.5;

    /** Palavras de quem recomeçou: comparar até este tanto do começo de cada trecho. */
    private const PALAVRAS_DA_RETOMADA = 3;

    private const HESITACOES = ['hã', 'hãã', 'ã', 'ãh', 'ahn', 'ah', 'hum', 'humm', 'hmm', 'uh', 'uhm', 'eh', 'ehh', 'erm'];

    /**
     * Devolve null quando não sobra fala nenhuma.
     *
     * @param  list<array{texto: string, inicio: float, fim: float}>  $palavras
     * @return array{trechos: list<array{0: float, 1: float}>, mantido: float, removido: float, retomadas: int}|null
     */
    public static function plano(array $palavras, float $duracao): ?array
    {
        usort($palavras, fn ($a, $b) => $a['inicio'] <=> $b['inicio']);
        $falas = array_values(array_filter($palavras, fn ($p) => ! in_array(self::normal($p['texto']), self::HESITACOES, true)));
        if ($falas === []) {
            return null;
        }

        // Trechos contínuos de fala: quebra onde a pausa passa do limite.
        $grupos = [];
        $atual = [];
        foreach ($falas as $p) {
            if ($atual !== [] && $p['inicio'] - end($atual)['fim'] > self::PAUSA_MAX) {
                $grupos[] = $atual;
                $atual = [];
            }
            $atual[] = $p;
        }
        $grupos[] = $atual;

        // Retomada: o trecho seguinte começa com as mesmas palavras, então este foi descartado.
        $retomadas = 0;
        $ficam = [];
        foreach ($grupos as $i => $g) {
            $prox = $grupos[$i + 1] ?? null;
            if ($prox !== null && self::recomecou($g, $prox)) {
                $retomadas++;

                continue;
            }
            $ficam[] = $g;
        }

        $trechos = [];
        foreach ($ficam as $g) {
            $a = max(0.0, $g[0]['inicio'] - self::FOLGA_INICIO);
            $b = end($g)['fim'] + self::FOLGA_FIM;
            if ($duracao > 0) {
                $b = min($b, $duracao);
            }
            if ($b - $a < 0.05) {
                continue;
            }
            $n = count($trechos);
            if ($n > 0 && $a <= $trechos[$n - 1][1] + 0.05) {
                $trechos[$n - 1][1] = max($trechos[$n - 1][1], $b);
            } else {
                $trechos[] = [$a, $b];
            }
        }
        if ($trechos === []) {
            return null;
        }

        $trechos = array_map(fn ($t) => [round($t[0], 3), round($t[1], 3)], $trechos);
        $mantido = array_sum(array_map(fn ($t) => $t[1] - $t[0], $trechos));
        $total = $duracao > 0 ? $duracao : end($trechos)[1];

        return [
            'trechos' => $trechos,
            'mantido' => round($mantido, 2),
            'removido' => round(max(0.0, $total - $mantido), 2),
            'retomadas' => $retomadas,
        ];
    }

    /**
     * @param  list<array{texto: string, inicio: float, fim: float}>  $antes
     * @param  list<array{texto: string, inicio: float, fim: float}>  $depois
     */
    private static function recomecou(array $antes, array $depois): bool
    {
        $n = min(self::PALAVRAS_DA_RETOMADA, count($antes));
        if ($n < 2 || count($depois) < $n) {
            return false;
        }
        for ($k = 0; $k < $n; $k++) {
            if (self::normal($antes[$k]['texto']) !== self::normal($depois[$k]['texto'])) {
                return false;
            }
        }

        return true;
    }

    private static function normal(string $t): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($t)));
    }
}
