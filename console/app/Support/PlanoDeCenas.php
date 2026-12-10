<?php

namespace App\Support;

use App\Models\Draft;

/**
 * 🎞️ PLANO DE CENAS — a lista de cenas de um vídeo num formato só, com tipo, fonte e duração.
 *
 * POR QUE EXISTE: o pacote de publicação (capítulos) e a checagem anti-estático precisam saber o
 * que entra na tela e por quanto tempo. Esse dado mora em dois lugares com formatos diferentes:
 * `draft.story.scenes` (vídeo narrado / Histórias, montado pelo /shortform) e `draft.film.beats`
 * (Movies, montado pelo /concat-clips). Aqui os dois viram a mesma coisa.
 *
 * DURAÇÃO: a montagem não devolve o tempo de cada cena, então a régua é, nesta ordem:
 *  1. a duração MEDIDA da narração da cena (item de áudio da galeria com `dur`) — é ela que
 *     decide o tamanho da cena no /shortform;
 *  2. sem narração medida, a estimativa da fala pela régua da Locução (12,2 caracteres/s);
 *  3. sem fala, a duração medida do clipe; sem medida, a duração pedida do clipe (5 s).
 * Cada cena diz se o tempo foi medido ou estimado (`medida`).
 *
 * MOVIMENTO: imagem parada no /shortform já ganha zoom lento (Ken Burns, zoompan até 1,12×) por
 * padrão — só não tem movimento quando a cena pede `still`. Clipe de vídeo e câmera programada
 * (camclip) já são movimento.
 */
class PlanoDeCenas
{
    public const CLIPE_PADRAO = 5.0;

    /**
     * @return array{origem:string,cenas:array<int,array{indice:int,titulo:string,fala:string,tipo:string,fonte:string,movimento:bool,duracao:float,medida:bool}>,formato:array{horizontal:bool|null,duracao:float|null,video_url:string}}
     */
    public static function doRascunho(Draft $d): array
    {
        $midia = self::midiaPorUrl($d);
        $story = is_array($d->story) ? $d->story : [];
        $film = is_array($d->film) ? $d->film : [];

        $cenas = self::daHistoria((array) ($story['scenes'] ?? []), $midia);
        $origem = 'story';
        if ($cenas === []) {
            $cenas = self::doFilme((array) ($film['beats'] ?? []), $midia, (float) ($film['clip_duration'] ?? 0));
            $origem = $cenas === [] ? '' : 'film';
        }

        return ['origem' => $origem, 'cenas' => $cenas, 'formato' => self::formato($d, $film)];
    }

    /**
     * @param  array<int,mixed>  $scenes
     * @param  array<string,array<string,mixed>>  $midia
     * @return array<int,array{indice:int,titulo:string,fala:string,tipo:string,fonte:string,movimento:bool,duracao:float,medida:bool}>
     */
    public static function daHistoria(array $scenes, array $midia = []): array
    {
        $out = [];
        foreach (array_values($scenes) as $i => $sc) {
            if (! is_array($sc)) {
                continue;
            }
            $video = trim((string) ($sc['video_url'] ?? ''));
            $imagem = trim((string) ($sc['image_url'] ?? ''));
            if ($video === '' && $imagem === '') {
                continue; // a montagem também pula cena sem mídia
            }
            $fala = trim((string) ($sc['voiceover'] ?? ''));
            $fonte = $video !== '' ? $video : $imagem;
            [$dur, $medida] = self::duracao($fala, (string) ($sc['audio_url'] ?? ''), $video, $midia, self::CLIPE_PADRAO);
            $out[] = [
                'indice' => $i + 1,
                'titulo' => trim((string) ($sc['title'] ?? '')),
                'fala' => $fala,
                'tipo' => $video !== '' ? 'animacao' : 'imagem',
                'fonte' => $fonte,
                'movimento' => $video !== '' || empty($sc['still']),
                'duracao' => $dur,
                'medida' => $medida,
            ];
        }

        return $out;
    }

    /**
     * @param  array<int,mixed>  $beats
     * @param  array<string,array<string,mixed>>  $midia
     * @return array<int,array{indice:int,titulo:string,fala:string,tipo:string,fonte:string,movimento:bool,duracao:float,medida:bool}>
     */
    public static function doFilme(array $beats, array $midia = [], float $clipeFilme = 0): array
    {
        $out = [];
        foreach (array_values($beats) as $i => $b) {
            if (! is_array($b)) {
                continue;
            }
            $clipe = trim((string) ($b['clip_url'] ?? ''));
            if ($clipe === '') {
                continue; // o /concat-clips só junta clipes prontos
            }
            $fala = trim((string) ($b['voiceover'] ?? ''));
            $base = $clipeFilme > 0 ? $clipeFilme : self::CLIPE_PADRAO;
            [$dur, $medida] = self::duracao('', '', $clipe, $midia, $base);
            $out[] = [
                'indice' => $i + 1,
                'titulo' => trim((string) ($b['title'] ?? '')),
                'fala' => $fala,
                'tipo' => ($b['clip_engine'] ?? '') === 'camera' ? 'camera' : 'animacao',
                'fonte' => $clipe,
                'movimento' => true,
                'duracao' => $dur,
                'medida' => $medida,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string,array<string,mixed>>  $midia
     * @return array{0:float,1:bool}
     */
    private static function duracao(string $fala, string $audio, string $video, array $midia, float $base): array
    {
        $audioDur = (float) ($midia[self::chave($audio)]['dur'] ?? 0);
        if ($audioDur > 0) {
            return [round($audioDur, 2), true];
        }
        if ($fala !== '') {
            return [round(max(1.0, Locucao::segundos($fala)), 2), false];
        }
        $videoDur = (float) ($midia[self::chave($video)]['dur'] ?? 0);
        if ($videoDur > 0) {
            return [round($videoDur, 2), true];
        }

        return [$base, false];
    }

    /** O vídeo final (último vídeo que não é de cena) diz a proporção e a duração real. */
    private static function formato(Draft $d, array $film): array
    {
        $final = null;
        foreach ((is_array($d->media) ? $d->media : []) as $m) {
            if (is_array($m) && ($m['kind'] ?? '') === 'video' && empty($m['scene']) && ! empty($m['url'])) {
                $final = $m; // o mais recente fica (a galeria anexa no fim)
            }
        }
        $w = (int) ($final['w'] ?? 0);
        $h = (int) ($final['h'] ?? 0);
        $horizontal = $w > 0 && $h > 0 ? $w > $h : null;
        if ($horizontal === null && isset($film['aspect'])) {
            $horizontal = $film['aspect'] === '16:9';
        }
        $dur = (float) ($final['dur'] ?? 0);

        return [
            'horizontal' => $horizontal,
            'duracao' => $dur > 0 ? round($dur, 2) : null,
            'video_url' => (string) ($final['url'] ?? ($d->video_url ?? '')),
        ];
    }

    /** Itens da galeria indexados pelo NOME do arquivo (o host gravado já mudou mais de uma vez). */
    private static function midiaPorUrl(Draft $d): array
    {
        $out = [];
        foreach ((is_array($d->media) ? $d->media : []) as $m) {
            if (is_array($m) && ! empty($m['url'])) {
                $out[self::chave((string) $m['url'])] = $m;
            }
        }

        return $out;
    }

    private static function chave(string $url): string
    {
        return basename((string) parse_url(trim($url), PHP_URL_PATH));
    }
}
