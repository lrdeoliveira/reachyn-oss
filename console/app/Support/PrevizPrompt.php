<?php

namespace App\Support;

/**
 * Prévia em blocos → prompt do vídeo (2026-12-11, estudo dos estúdios que usam Blender como guia).
 *
 * O render cinza da receita `previz` vai para o modelo de vídeo como VÍDEO DE REFERÊNCIA (não como
 * quadro inicial: o quadro inicial só fixa a primeira imagem; o vídeo fixa câmera, movimento,
 * tempo e posição). O prompt tem 7 partes fixas, nesta ordem:
 *   1. frase de abertura ("follow video 1 exactly"; nunca "edit/change/remake", que vira restyle do cinza);
 *   2. mapa do elenco: cada bloco → quem é (tampa colorida, cor do objeto, veículo);
 *   3. escala em metros;
 *   4. UMA linha de câmera (o vídeo já carrega o movimento; descrição longa briga com ele);
 *   5. linha do tempo em segundos inteiros, os mesmos da prévia;
 *   6. visual e som (texto do usuário);
 *   7. linha de fechamento: braços e mãos naturais, rostos reais, nada é caixa.
 * Nomes e textos livres do usuário vivem SÓ aqui (no prompt); o Blender recebe só o plano numérico.
 */
final class PrevizPrompt
{
    public const CAMERA = [
        'static' => 'The camera holds still, following video 1 exactly.',
        'dolly_in' => 'The camera pushes in slowly, following video 1 exactly.',
        'dolly_out' => 'The camera pulls back slowly, following video 1 exactly.',
        'pan' => 'The camera pans across the scene, following video 1 exactly.',
        'orbit' => 'The camera arcs around the subjects, following video 1 exactly.',
        'tracking' => 'The camera tracks alongside the subject, following video 1 exactly.',
        'crane_up' => 'The camera cranes up and rises above the scene, following video 1 exactly.',
        'crane_down' => 'The camera cranes down toward the subjects, following video 1 exactly.',
    ];

    private const COR_EN = [
        'laranja' => 'orange', 'branco' => 'white', 'azul' => 'blue', 'rosa' => 'pink', 'amarelo' => 'yellow',
        'roxo' => 'purple', 'magenta' => 'magenta', 'ciano' => 'cyan', 'verde' => 'green',
    ];

    private const FORMA_EN = ['caixa' => 'box', 'cilindro' => 'cylinder', 'esfera' => 'sphere'];

    private const ACAO_EN = [
        'anda' => 'walks', 'corre' => 'runs', 'atravessa' => 'crosses the frame',
        'aproxima' => 'moves toward the camera', 'afasta' => 'moves away from the camera',
    ];

    private const VEICULO_EN = ['carro' => 'car', 'moto' => 'motorbike', 'caminhao' => 'truck', 'aviao' => 'plane'];

    /** Velocidade máxima plausível (m/s) por ação: bloco rápido demais volta como pessoa borrada. */
    private const VELOCIDADE_MAX = ['anda' => 2.2, 'corre' => 8.0, 'atravessa' => 8.0, 'aproxima' => 8.0, 'afasta' => 8.0];

    private const CORES_TAMPA = ['laranja', 'branco', 'azul', 'rosa', 'amarelo', 'roxo'];

    /**
     * @param  array<string,mixed>  $plano  plano da prévia (o mesmo enviado ao Blender)
     * @param  array<string,mixed>  $nomes  ['atores' => [..], 'objetos' => [..], 'veiculos' => [..]]
     * @param  list<array{segundo:int,texto:string}>  $eventos
     * @return array{prompt:string, avisos:list<string>}
     */
    public static function montar(array $plano, array $nomes, array $eventos, string $visual): array
    {
        $avisos = [];
        $dur = max(5, min(12, (int) ($plano['duracao'] ?? 5)));
        $atores = array_values(array_slice((array) ($plano['atores'] ?? []), 0, 6));
        $objetos = array_values(array_slice((array) ($plano['objetos'] ?? []), 0, 8));
        $veiculos = array_values(array_slice((array) ($plano['veiculos'] ?? []), 0, 3));
        $img = 0;

        $elenco = [];
        $escala = [];
        $tempo = [];
        foreach ($atores as $k => $a) {
            $cor = self::COR_EN[(string) ($a['cor'] ?? '')] ?? self::COR_EN[self::CORES_TAMPA[$k]];
            $nome = self::nome($nomes['atores'][$k] ?? null, 'character '.($k + 1));
            $img++;
            $elenco[] = "The block with the {$cor}-topped head is {$nome}, as in image {$img}.";
            $alt = round((float) ($a['altura'] ?? 1.75), 2);
            $escala[] = "{$nome} is {$alt} m tall.";
            $acao = (string) ($a['acao'] ?? 'parado');
            if ($acao !== 'parado') {
                $t0 = (int) ($a['inicio'] ?? 0);
                $t1 = (int) ($a['fim'] ?? $dur);
                $tempo[] = "{$t0}-{$t1}s: {$nome} ".(self::ACAO_EN[$acao] ?? 'moves').'.';
                $v = self::velocidade($a, $t0, $t1);
                if ($v !== null && $v > (self::VELOCIDADE_MAX[$acao] ?? 8.0)) {
                    $avisos[] = sprintf('%s se move a %.1f m/s: rápido demais para "%s" (bloco rápido volta como pessoa borrada). Aumente o tempo ou encurte o trajeto.', self::nome($nomes['atores'][$k] ?? null, 'Ator '.($k + 1)), $v, $acao);
                }
            }
        }
        if ($atores !== []) {
            $elenco[] = 'Bodies are color-coded only to show facing: red is the front, green the sides, black the back.';
        }
        foreach ($objetos as $k => $o) {
            $cor = self::COR_EN[(string) ($o['cor'] ?? '')] ?? 'yellow';
            $forma = self::FORMA_EN[(string) ($o['forma'] ?? 'caixa')] ?? 'box';
            $nome = self::nome($nomes['objetos'][$k] ?? null, 'a prop');
            $elenco[] = "The flat {$cor} {$forma} is {$nome}.";
        }
        foreach ($veiculos as $k => $v) {
            $tipo = self::VEICULO_EN[(string) ($v['tipo'] ?? 'carro')] ?? 'car';
            $nome = self::nome($nomes['veiculos'][$k] ?? null, 'a '.$tipo);
            $img++;
            $elenco[] = "The gray {$tipo} block is {$nome}, as in image {$img}; its yellow end is the front and its red end the back.";
            $t0 = (int) ($v['inicio'] ?? 0);
            $t1 = (int) ($v['fim'] ?? $dur);
            $tempo[] = "{$t0}-{$t1}s: {$nome} drives through the shot.";
            $vel = self::velocidade($v, $t0, $t1);
            if ($vel !== null && $vel > 45) {
                $avisos[] = sprintf('O veículo %d anda a %.0f m/s (%.0f km/h): acima do plausível.', $k + 1, $vel, $vel * 3.6);
            }
        }
        $cen = (string) ($plano['cenario'] ?? 'vazio');
        if ($cen !== 'vazio') {
            $img++;
            $elenco[] = "The plain gray slabs are the location, as in image {$img}.";
        }
        foreach (array_slice($eventos, 0, 8) as $e) {
            $s = max(0, min($dur, (int) ($e['segundo'] ?? 0)));
            $t = trim(mb_substr((string) ($e['texto'] ?? ''), 0, 200));
            if ($t !== '') {
                $tempo[] = "At {$s}s: {$t}";
            }
        }
        $mov = (string) ($plano['camera']['movimento'] ?? 'static');

        $partes = [
            'Generate a new film whose camera and motion follow video 1 exactly.',
            implode(' ', $elenco) ?: 'Follow the layout of video 1.',
            $escala === [] ? '' : 'Scale: '.implode(' ', $escala),
            self::CAMERA[$mov] ?? self::CAMERA['static'],
            $tempo === [] ? '' : 'Timeline ('.$dur.' s): '.implode(' ', $tempo),
            trim(mb_substr($visual, 0, 600)),
            'Natural arms and hands, real faces, real materials; nothing in the shot is a box, and no color-coding is visible.',
        ];

        return ['prompt' => implode("\n\n", array_values(array_filter($partes, fn ($p) => $p !== ''))), 'avisos' => $avisos];
    }

    private static function nome(mixed $n, string $padrao): string
    {
        $n = trim(preg_replace('/\s+/', ' ', (string) $n) ?? '');

        return $n === '' ? $padrao : mb_substr($n, 0, 60);
    }

    /** m/s entre `de` e `para` no intervalo; null se não anda ou intervalo vazio. */
    private static function velocidade(array $x, int $t0, int $t1): ?float
    {
        $de = (array) ($x['de'] ?? [0, 0]);
        $para = (array) ($x['para'] ?? $de);
        $d = hypot((float) ($para[0] ?? 0) - (float) ($de[0] ?? 0), (float) ($para[1] ?? 0) - (float) ($de[1] ?? 0));
        if ($d < 0.01) {
            return null;
        }

        return $d / max(1, $t1 - $t0);
    }
}
