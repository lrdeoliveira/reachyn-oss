<?php

namespace App\Support\Piloto;

use App\Support\Pauta;

/**
 * Dá nota aos temas candidatos do piloto. Função pura.
 *
 * Entra o que o público digita na busca, em várias formas da mesma pergunta ("como…",
 * "por que…", "o que é…"). Tema que aparece em mais de uma busca é sinal forte de procura; quem
 * aparece no topo vale mais; e quanto mais longe do que a marca já fez, melhor.
 */
final class NotaDoTema
{
    /** Formas de busca feitas a partir do assunto do canal. @return array<int,string> */
    public static function buscas(string $assunto, bool $literal = false): array
    {
        $a = trim($assunto);
        // Semente automática já é um tema ou uma frase da marca: vai como está, sem "como…", "por que…".
        if ($literal) {
            return [$a];
        }

        return [$a, "como {$a}", "por que {$a}", "o que é {$a}", "melhores {$a}"];
    }

    /**
     * @param  array<int,array<int,string>>  $listas  uma lista de sugestões por busca feita
     * @param  array<int,array{id:int|string,tema:string}>  $produzidos
     * @param  array<int,string>  $evitar  palavras ou expressões que o canal não aborda
     * @return array<int,array{tema:string,nota:int,buscas:int,de:int}> do melhor para o pior
     */
    public static function classificar(array $listas, array $produzidos, array $evitar = []): array
    {
        $total = max(1, count($listas));
        $visto = [];
        foreach ($listas as $lista) {
            $n = max(1, count($lista));
            $nesta = [];
            foreach (array_values($lista) as $pos => $tema) {
                $tema = trim((string) $tema);
                $chave = mb_strtolower($tema);
                // Tema de uma ou duas palavras é o próprio assunto, não um vídeo ("tecnologia", "o que é").
                if (mb_strlen($tema) < 8 || count(preg_split('/\s+/u', $tema)) < 3 || isset($nesta[$chave])) {
                    continue;
                }
                $nesta[$chave] = true;
                $visto[$chave] ??= ['tema' => $tema, 'buscas' => 0, 'topo' => 0.0];
                $visto[$chave]['buscas']++;
                $visto[$chave]['topo'] = max($visto[$chave]['topo'], 1 - $pos / $n);
            }
        }

        $evitar = array_values(array_filter(array_map(fn ($e) => mb_strtolower(trim((string) $e)), $evitar), fn ($e) => mb_strlen($e) >= 3));
        $out = [];
        foreach ($visto as $chave => $v) {
            foreach ($evitar as $e) {
                if (str_contains($chave, $e)) {
                    continue 2;
                }
            }
            if (Pauta::jaProduzido($v['tema'], $produzidos) !== null) {
                continue;
            }
            $perto = 0.0;
            foreach ($produzidos as $p) {
                $perto = max($perto, Pauta::semelhanca($v['tema'], (string) $p['tema']));
            }
            $nota = 50 * ($v['buscas'] / $total) + 30 * $v['topo'] + 20 * (1 - $perto);
            $out[] = ['tema' => $v['tema'], 'nota' => (int) round($nota), 'buscas' => $v['buscas'], 'de' => $total];
        }
        usort($out, fn ($a, $b) => [$b['nota'], $b['buscas']] <=> [$a['nota'], $a['buscas']] ?: strcmp($a['tema'], $b['tema']));

        return $out;
    }

    /**
     * Soma à nota de procura os dois sinais medidos fora da busca:
     *
     *   50 = a nota de procura (o que o público digita)
     *   35 = vídeo fora da curva: o melhor multiplicador (views / inscritos do canal) entre os
     *        vídeos do tema nos últimos 90 dias; 5 vezes o canal ou mais = nota cheia
     *   15 = em alta: notícias do último mês; 10 ou mais = nota cheia
     *
     * Sinal não medido (sem chave, busca fora do ar) soma zero e volta nulo.
     *
     * @param  array<int,array{tema:string,nota:int,buscas:int,de:int}>  $ordem
     * @param  array<string,int>  $recentes  tema em minúsculas => notícias do último mês
     * @param  array<string,float>  $multiplicadores  tema em minúsculas => melhor multiplicador (0 = nenhum vídeo)
     * @return array<int,array{tema:string,nota:int,buscas:int,de:int,recentes:?int,multiplicador:?float}>
     */
    public static function comAlta(array $ordem, array $recentes, array $multiplicadores = []): array
    {
        $out = [];
        foreach ($ordem as $o) {
            $chave = mb_strtolower($o['tema']);
            $n = $recentes[$chave] ?? null;
            $m = $multiplicadores[$chave] ?? null;
            $o['nota'] = (int) round(0.5 * $o['nota']
                + ($m === null ? 0 : 35 * min((float) $m, 5) / 5)
                + ($n === null ? 0 : 15 * min($n, 10) / 10));
            $o['recentes'] = $n;
            $o['multiplicador'] = $m === null ? null : round((float) $m, 1);
            $out[] = $o;
        }
        usort($out, fn ($a, $b) => [$b['nota'], $b['buscas']] <=> [$a['nota'], $a['buscas']] ?: strcmp($a['tema'], $b['tema']));

        return $out;
    }
}
