<?php

namespace App\Support;

/**
 * 🚫🖼️ CHECAGEM ANTI-ESTÁTICO — o que deixa o vídeo "parado" antes de montar ou publicar.
 *
 * POR QUE EXISTE: a regra de retenção da fábrica do Antares (live de 2026-12-10) é "nunca tela
 * parada, nunca silêncio, quebrar a dinâmica alternando animação, foto e vídeo". Ninguém via isso
 * antes do vídeo pronto — e aí cada correção já custou uma montagem.
 *
 * FUNÇÃO PURA sobre o plano de cenas (App\Support\PlanoDeCenas): não lê banco, não chama nada,
 * não bloqueia nada. Devolve AVISOS, cada um com as cenas envolvidas e a sugestão. Quem decide é
 * o usuário.
 *
 * As quatro regras:
 *  (a) `estatico`  — imagem sem movimento previsto (sem zoom nem pan) por mais de N s;
 *  (b) `silencio`  — trecho seguido sem fala e sem música acima de N s;
 *  (c) `mesmo_tipo`— mais de X cenas seguidas do mesmo tipo de plano, sem quebra;
 *  (d) `fonte`     — a mesma fonte de imagem na tela por mais que o tempo máximo (12 s).
 */
class AntiEstatico
{
    private const TIPO = [
        'animacao' => 'animação',
        'imagem' => 'imagem',
        'camera' => 'câmera programada',
    ];

    /**
     * @param  array<int,array{indice:int,tipo:string,fonte:string,movimento:bool,duracao:float,fala:string}>  $cenas
     * @param  array{estatico_max?:int|float,silencio_max?:int|float,mesmo_tipo_max?:int,tempo_max_fonte?:int|float}  $regras
     * @param  bool  $musica  a montagem leva trilha (música cobre o trecho sem fala)
     * @return array<int,array{regra:string,cenas:array<int,int>,mensagem:string,sugestao:string}>
     */
    public static function checar(array $cenas, array $regras = [], bool $musica = false): array
    {
        $estaticoMax = (float) ($regras['estatico_max'] ?? CanalDoPerfil::ESTATICO_MAX);
        $silencioMax = (float) ($regras['silencio_max'] ?? CanalDoPerfil::SILENCIO_MAX);
        $mesmoTipoMax = (int) ($regras['mesmo_tipo_max'] ?? CanalDoPerfil::MESMO_TIPO_MAX);
        $fonteMax = (float) ($regras['tempo_max_fonte'] ?? CanalDoPerfil::TEMPO_MAX_FONTE);

        $avisos = [];

        // (a) imagem parada
        foreach ($cenas as $c) {
            if ($c['tipo'] === 'imagem' && ! $c['movimento'] && $c['duracao'] > $estaticoMax) {
                $avisos[] = [
                    'regra' => 'estatico',
                    'cenas' => [$c['indice']],
                    'mensagem' => sprintf('Cena %d: imagem parada por %s s, sem zoom nem movimento.', $c['indice'], self::seg($c['duracao'])),
                    'sugestao' => 'Deixe o zoom lento ligado nessa cena, troque por um clipe animado ou divida a fala em duas imagens.',
                ];
            }
        }

        // (b) silêncio: soma trechos seguidos sem fala; música cobre tudo.
        if (! $musica) {
            $trecho = [];
            $soma = 0.0;
            $fechar = function () use (&$trecho, &$soma, &$avisos, $silencioMax) {
                if ($trecho !== [] && $soma > $silencioMax) {
                    $avisos[] = [
                        'regra' => 'silencio',
                        'cenas' => $trecho,
                        'mensagem' => sprintf('%s: %s s sem narração e sem música.', self::rotuloCenas($trecho), self::seg($soma)),
                        'sugestao' => 'Ligue a trilha de fundo ou escreva uma fala curta para esse trecho.',
                    ];
                }
                $trecho = [];
                $soma = 0.0;
            };
            foreach ($cenas as $c) {
                if (trim($c['fala']) === '') {
                    $trecho[] = $c['indice'];
                    $soma += $c['duracao'];
                } else {
                    $fechar();
                }
            }
            $fechar();
        }

        // (c) mesmo tipo de plano em sequência
        $seq = [];
        $tipo = '';
        $fecharSeq = function () use (&$seq, &$tipo, &$avisos, $mesmoTipoMax) {
            if (count($seq) > $mesmoTipoMax) {
                $avisos[] = [
                    'regra' => 'mesmo_tipo',
                    'cenas' => $seq,
                    'mensagem' => sprintf('%s: %d cenas seguidas só de %s.', self::rotuloCenas($seq), count($seq), self::TIPO[$tipo] ?? $tipo),
                    'sugestao' => 'Quebre a sequência com outro tipo de plano: uma foto real, um clipe, uma cartela ou um B-roll.',
                ];
            }
            $seq = [];
        };
        foreach ($cenas as $c) {
            if ($c['tipo'] !== $tipo) {
                $fecharSeq();
                $tipo = $c['tipo'];
            }
            $seq[] = $c['indice'];
        }
        $fecharSeq();

        // (d) mesma fonte além do tempo máximo (soma de todas as cenas que a usam)
        $porFonte = [];
        foreach ($cenas as $c) {
            $f = trim($c['fonte']);
            if ($f === '') {
                continue;
            }
            $porFonte[$f]['cenas'][] = $c['indice'];
            $porFonte[$f]['tempo'] = ($porFonte[$f]['tempo'] ?? 0.0) + $c['duracao'];
        }
        foreach ($porFonte as $f) {
            if ($f['tempo'] > $fonteMax) {
                $avisos[] = [
                    'regra' => 'fonte',
                    'cenas' => $f['cenas'],
                    'mensagem' => sprintf('%s: a mesma imagem fica %s s na tela (máximo %s s por fonte).', self::rotuloCenas($f['cenas']), self::seg($f['tempo']), self::seg($fonteMax)),
                    'sugestao' => 'Troque a imagem de parte da fala ou divida a cena em duas com fontes diferentes.',
                ];
            }
        }

        return $avisos;
    }

    /** @param array<int,int> $cenas */
    private static function rotuloCenas(array $cenas): string
    {
        if (count($cenas) === 1) {
            return 'Cena '.$cenas[0];
        }
        $seguidas = $cenas === range($cenas[0], $cenas[0] + count($cenas) - 1);

        return $seguidas
            ? sprintf('Cenas %d a %d', $cenas[0], end($cenas))
            : 'Cenas '.implode(', ', $cenas);
    }

    private static function seg(float $s): string
    {
        return rtrim(rtrim(number_format($s, 1, ',', ''), '0'), ',');
    }
}
