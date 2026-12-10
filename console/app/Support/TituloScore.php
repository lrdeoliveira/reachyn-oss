<?php

namespace App\Support;

/**
 * 🎯 Pontuação de TÍTULO (0 a 100) — régua fixa, sem IA e sem custo.
 *
 * POR QUE EXISTE: o título do YouTube era a palavra-chave do rascunho cortada em 95 caracteres.
 * Ninguém escolhia o título e ninguém o via antes de ir ao ar. Com a régua, o título passa a
 * ser um campo da publicação e a tela mostra o que falta nele antes do envio.
 *
 * A régua é DETERMINÍSTICA de propósito: o mesmo título dá sempre a mesma nota, então serve
 * de critério de aceite. É heurística de embalagem (palavra-chave cedo, tamanho, número,
 * curiosidade, sem grito) — não previsão de desempenho.
 *
 * Soma dos critérios = 100.
 */
class TituloScore
{
    /** Limite duro do título no YouTube. */
    public const MAX_YOUTUBE = 100;

    private const CURIOSIDADE = [
        'por que', 'porque', 'como', 'o que', 'qual', 'quais', 'quando', 'quem', 'onde',
        'segredo', 'verdade', 'ninguém', 'nunca', 'erro', 'erros', 'motivo', 'motivos',
        'descubra', 'entenda', 'jeito', 'antes de', 'realmente', 'de verdade',
        'why', 'how', 'what', 'secret', 'truth', 'never', 'mistake', 'mistakes', 'nobody',
    ];

    /**
     * @return array{pontos:int,tamanho:int,itens:array<int,array{criterio:string,pontos:int,max:int,dica:string}>}
     */
    public static function avaliar(string $titulo, string $palavraChave = ''): array
    {
        $titulo = trim((string) preg_replace('/\s+/u', ' ', $titulo));
        $chave = trim((string) preg_replace('/\s+/u', ' ', $palavraChave));
        $tam = mb_strlen($titulo);
        $baixo = mb_strtolower($titulo);

        $itens = [];
        $add = function (string $criterio, bool $ok, int $max, string $dica) use (&$itens) {
            $itens[] = ['criterio' => $criterio, 'pontos' => $ok ? $max : 0, 'max' => $max, 'dica' => $ok ? '' : $dica];
        };

        // Posição da palavra-chave. Sem palavra-chave informada, os dois critérios ficam em zero:
        // não dá pra pontuar o que não foi dito, e inventar a chave daria nota falsa.
        $pos = ($chave !== '' && $titulo !== '') ? mb_stripos($titulo, $chave) : false;
        $add('Tem a palavra-chave', $pos !== false, 30,
            $chave === '' ? 'Informe a palavra-chave da peça para medir.' : "Inclua \"{$chave}\" no título.");
        $add('Palavra-chave no começo', $pos !== false && $pos < 30, 10,
            'Traga a palavra-chave para os primeiros 30 caracteres.');

        $add('Entre 40 e 60 caracteres', $tam >= 40 && $tam <= 60, 20,
            $tam < 40 ? "Está com {$tam} caracteres; chegue a pelo menos 40." : "Está com {$tam} caracteres; corte para até 60.");

        $add('Tem um número', (bool) preg_match('/\d/u', $titulo), 10, 'Um número concreto ajuda (ex.: 3 motivos, em 2026).');

        $curioso = str_contains($titulo, '?');
        foreach (self::CURIOSIDADE as $termo) {
            if ($curioso) {
                break;
            }
            $curioso = (bool) preg_match('/(?<![\p{L}\p{N}])'.preg_quote($termo, '/').'(?![\p{L}\p{N}])/u', $baixo);
        }
        $add('Desperta curiosidade', $curioso, 15, 'Abra uma pergunta ou prometa uma resposta (por que, como, o que…).');

        // "Grito": palavra de 4+ letras toda em maiúsculas. Sigla curta (IA, SEO, EUA) não conta.
        $grito = (bool) preg_match('/(?<!\p{L})\p{Lu}{4,}(?!\p{L})/u', $titulo);
        $add('Sem caixa alta', $titulo !== '' && ! $grito, 10, 'Tire as palavras escritas inteiras em maiúsculas.');

        $add('No máximo uma exclamação', $titulo !== '' && substr_count($titulo, '!') <= 1, 5, 'Deixe no máximo uma exclamação.');

        return [
            'pontos' => array_sum(array_column($itens, 'pontos')),
            'tamanho' => $tam,
            'itens' => $itens,
        ];
    }

    /**
     * Título que vai para o YouTube: o escolhido pelo cliente, ou a palavra-chave como sempre foi.
     * Corta em fronteira de palavra para nunca passar do limite da rede.
     */
    public static function paraYoutube(string $escolhido, string $palavraChave): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', $escolhido));
        if ($t === '') {
            $t = trim($palavraChave) !== '' ? trim($palavraChave) : 'Vídeo';

            return mb_substr($t, 0, 95); // comportamento anterior, preservado para quem não escolhe título
        }
        if (mb_strlen($t) <= self::MAX_YOUTUBE) {
            return $t;
        }
        $cut = mb_substr($t, 0, self::MAX_YOUTUBE - 1);
        if (($sp = mb_strrpos($cut, ' ')) !== false && $sp > 50) {
            $cut = mb_substr($cut, 0, $sp);
        }

        return rtrim($cut, ' ,;:-–—').'…';
    }
}
