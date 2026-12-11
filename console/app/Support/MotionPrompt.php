<?php

namespace App\Support;

/**
 * 🎞️ MOTION — montagem do prompt de animação a partir de uma TELA ESTÁTICA aprovada.
 *
 * Por que o prompt nasce AQUI e não no navegador: cada estrutura é um template com marcação de
 * tempo e duas regras inegociáveis. Se o usuário escrevesse o prompt, voltaria o problema que o
 * card resolve — motion genérico. O usuário escolhe a INTENÇÃO (estrutura); o texto é nosso.
 *
 * A regra que sustenta o card: NÃO SE ANIMA DO NADA. O clipe parte de um quadro que já contém
 * todos os elementos; a animação só os revela, move e remove. Animar de texto puro devolve
 * movimento genérico; animar de um quadro aprovado devolve a PEÇA se mexendo.
 *
 * ⚠️ A allowlist de técnicas espelha `web/lib/imageStyles.ts` (que por sua vez espelha
 * `engine/internal/provider/image/styles.go`). Slug fora da lista não vira texto no prompt —
 * cai no default `colagem`, que é a técnica de motion graphics editorial (web-doc).
 */
final class MotionPrompt
{
    /** Estruturas da primeira versão. As outras duas do plano (imagem+texto, câmera) ficam pra Fatia 3. */
    public const ESTRUTURAS = ['camadas', 'cartelas'];

    /** Técnicas aceitas (allowlist fechada — viram texto no prompt, então nada de campo livre). */
    public const TECNICAS = [
        'realista', '3d', 'anime', 'comic', 'aquarela', 'cyberpunk', 'minimalista', 'produto',
        'pintura', 'pixel', 'epico', 'macro', 'livro', 'arquitetura', 'editorial', 'claymation',
        'colagem', 'ilustracao',
    ];

    /** Duração pedida pelo usuário (o teto real do modelo de vídeo é 15s; abaixo de 4s não há peça). */
    public const DUR_MIN = 4;

    public const DUR_MAX = 15;

    /** Máximo de cartelas — mais que isso não cabe em 15s sem virar texto piscando. */
    public const MAX_FRASES = 6;

    /**
     * REGRA 1 (fixa em todo prompt). Sem ela o modelo REDESENHA os elementos a cada quadro e a
     * identidade da peça — produto, logo, personagem — se perde entre o segundo 1 e o 3.
     */
    public const REGRA_ELEMENTOS = 'Never redraw, change or reinterpret the elements — only reveal, move and remove them in stages. Every element must stay pixel-identical to the attached still frame.';

    /** REGRA 2 (fixa). Motion não tem locução: narração é outro produto, com montagem própria. */
    public const REGRA_SEM_VOZ = 'no voiceover, no dialogue, no lyrics, no singing, no readable new text beyond what is already in the frame.';

    /** Trava do ESTILO, no fim do prompt: o negativo da técnica escolhida. Mesmo mecanismo do
     *  negativo que a geração de imagem já usa — é o que impede o clipe de derivar pra outro look
     *  no meio da animação. Técnica sem entrada aqui usa a trava genérica. */
    private const TRAVA_ESTILO = [
        'colagem' => 'no realistic shadows, no 3D render, no photographic texture, no live-action footage, no camera depth of field — flat cut-paper collage only.',
        'minimalista' => 'no texture, no gradients, no realistic lighting, no 3D render — flat geometric shapes only.',
        'comic' => 'no photorealism, no 3D render, no soft airbrush — inked comic linework only.',
        'anime' => 'no photorealism, no 3D render, no western cartoon proportions — cel-shaded anime only.',
        'aquarela' => 'no vector flatness, no 3D render, no photographic texture — watercolor paper and pigment only.',
        'pixel' => 'no anti-aliasing, no smooth gradients, no 3D render — hard pixel grid only.',
        'claymation' => 'no smooth CGI, no photorealism, no vector flatness — sculpted clay surface only.',
        'ilustracao' => 'no photorealistic people, no live-action footage — drawn characters stay hand-drawn 2D.',
        '3d' => 'no flat vector look, no hand-drawn linework, no live-action footage — rendered 3D only.',
        'realista' => 'no cartoon linework, no flat vector shapes, no illustrated look — photographic rendering only.',
    ];

    private const TRAVA_GENERICA = 'no style drift, no re-rendering, no change of medium or palette between frames.';

    public static function estrutura(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';

        return in_array($v, self::ESTRUTURAS, true) ? $v : 'camadas';
    }

    public static function tecnica(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';

        return in_array($v, self::TECNICAS, true) ? $v : 'colagem';
    }

    /** Duração pedida, em segundos, presa na faixa que o modelo aceita. */
    public static function duracao(mixed $v): int
    {
        return max(self::DUR_MIN, min(self::DUR_MAX, (int) $v ?: 8));
    }

    /**
     * Duração REAL do clipe. O /v1/video só produz clipe de 6s ou 10s (ver `validDuration` no
     * engine) — a faixa de 4 a 15s do seletor é a do modelo, não a do caminho que roteia hoje.
     * Em vez de mentir pro usuário, escolhemos o clipe mais próximo e devolvemos qual foi, e a
     * coreografia do prompt é marcada NESSA duração (senão as entradas cairiam fora do clipe).
     *
     * @return array{0: string, 1: int} [valor mandado ao engine, segundos efetivos]
     */
    public static function clipe(int $segundos): array
    {
        return $segundos >= 8 ? ['10', 10] : ['5', 6];
    }

    /** Frases das cartelas: até MAX_FRASES, curtas, sem vazio. */
    public static function frases(mixed $v): array
    {
        $out = [];
        foreach ((array) $v as $f) {
            $f = trim((string) $f);
            if ($f !== '') {
                $out[] = mb_substr($f, 0, 120);
            }
        }

        return array_slice($out, 0, self::MAX_FRASES);
    }

    /**
     * Monta o prompt de animação.
     *
     * @param  string  $descricao  o que é a peça (texto do usuário — entra como contexto, não como direção)
     * @param  int  $segundos  duração EFETIVA do clipe (a de `clipe()`), que marca os tempos
     * @param  string[]  $frases  cartelas, quando a estrutura é `cartelas`
     * @param  bool  $propria  a tela é uma imagem TRAZIDA pelo usuário (foto, slide pronto), não uma tela desenhada para o motion
     */
    public static function build(string $descricao, string $estrutura, int $segundos, array $frases, string $tecnica, bool $propria = false): string
    {
        $descricao = trim(mb_substr($descricao, 0, 600));
        $meio = round($segundos / 2, 1);
        $outro = round($segundos * 0.87, 1);
        $s = fn (float|int $n) => rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.');

        $linhas = [
            'Motion-graphics animation built FROM the attached still frame. The still already contains every element of the piece; the animation only stages them in time.',
        ];
        if ($descricao !== '') {
            $linhas[] = 'The piece is about: '.$descricao;
        }
        $linhas[] = 'Total duration: '.$segundos.' seconds. Timeline:';

        if ($estrutura === 'cartelas') {
            // CARTELAS — cada frase é um quadro cheio de texto que entra palavra a palavra e sai
            // como bloco. O tempo é dividido igualmente; a última cartela segura o quadro limpo.
            $n = max(1, count($frases));
            $fatia = $segundos / $n;
            foreach ($frases as $i => $frase) {
                $a = $s(round($i * $fatia, 1));
                $b = $s(round(($i + 1) * $fatia, 1));
                $linhas[] = sprintf(
                    '%ss–%ss · CARD %d: the line "%s" enters one word at a time from the bottom, each word with a short overshoot as it lands; the finished line holds still, then the whole line leaves as a single block before the next card.',
                    $a, $b, $i + 1, str_replace('"', "'", $frase)
                );
            }
            $linhas[] = sprintf('%ss–%ss · OUTRO: the last card stays on screen and holds still to the end.', $s($outro), $s($segundos));
        } elseif ($propria) {
            // IMAGEM TRAZIDA (foto, slide pronto). Ela não foi desenhada em camadas: mandar
            // "montar elemento a elemento" fazia o modelo trocar a foto por uma colagem nova e
            // redesenhar o título (visto em produção em 2026-12-11). Aqui a imagem GANHA VIDA
            // no lugar, e o quadro final volta a ser a própria imagem.
            $linhas[] = sprintf('0s–%ss · The attached image is on screen from the very first frame, exactly as it is. What is already in it comes alive in place with natural, subtle motion: hair, fabric, hands, light, steam, reflections, background depth. A very slow, gentle push-in (no more than 5%%).', $s($outro));
            $linhas[] = sprintf('%ss–%ss · The motion settles and the frame holds still, matching the attached image.', $s($outro), $s($segundos));
            $linhas[] = 'Any text, logo, caption or graphic already in the image stays perfectly static, sharp and unchanged for the whole clip: never redraw, move, warp or restyle lettering. Do not add any element, person or object that is not in the image. Do not crop or reframe.';
        } else {
            // CAMADAS — a peça ganha vida EM CAMADAS, sem sair do quadro aprovado. O modelo de
            // imagem-para-vídeo começa NO quadro que recebe: pedir "abra no fundo vazio" e uma
            // "cena 2" que não existe fazia ele inventar elementos (um entregador, uma estante) e
            // terminar num quadro vazio, ruim de juntar (2026-12-11). Uma cena só; termina no still.
            $terco = round($segundos / 3, 1);
            $linhas[] = sprintf('0s–%ss · The attached still is on screen from the very first frame. Its elements wake up one at a time, in reading order: each figure gives a short pop in place (a small scale-up with overshoot, then rest), the background layer first, the detail layer (marks, arrows, underlines, textures) last.', $s($terco));
            $linhas[] = sprintf('%ss–%ss · The composition is alive: figures drift, tilt or bob a few pixels in place, detail marks draw themselves on, small parts loop. Nothing leaves the frame and nothing new appears.', $s($terco), $s($outro));
            $linhas[] = sprintf('%ss–%ss · Everything settles back and the frame holds still, matching the attached still exactly.', $s($outro), $s($segundos));
            $linhas[] = 'Text and lettering never move, warp or get redrawn: they stay static and sharp while the figures around them move.';
        }

        $linhas[] = ($propria
            ? 'SOUND: soft, natural ambience that fits the scene — '
            : 'SOUND: a soft foley tick for each element moving, a low thump when a layer lands — ').self::REGRA_SEM_VOZ;
        $linhas[] = self::REGRA_ELEMENTOS;
        if (! $propria) {
            $linhas[] = 'Camera is locked: no pan, no zoom, no parallax drift — only the elements move.';
        }
        // Imagem trazida: a técnica do seletor NÃO vale (ela descreve como DESENHAR a tela). Travar
        // "colagem" sobre uma foto era o que a transformava em recorte de papel.
        $linhas[] = 'STYLE LOCK: keep the exact visual technique of the attached still — '
            .($propria ? self::TRAVA_GENERICA : (self::TRAVA_ESTILO[$tecnica] ?? self::TRAVA_GENERICA));

        return implode("\n", $linhas);
    }
}
