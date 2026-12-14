<?php

namespace App\Support;

use App\Models\Profile;
use App\Support\Piloto\Aprendizados;
use Illuminate\Support\Facades\DB;

/**
 * 📺 ARQUIVO DO CANAL — as regras fixas de um perfil de publicação.
 *
 * POR QUE EXISTE: a fábrica de vídeos do Antares (live de 2026-12-10) guarda num arquivo do canal
 * o que se repete em todo vídeo: o link que vai na descrição, os horários de publicação (12h e
 * 19h), o tempo máximo que uma mesma fonte de imagem fica na tela (12 s) e a lista de temas
 * para não repetir assunto. No Reachyn isso vive em `profiles.canal` (json), um por perfil.
 *
 * Tudo aqui tem padrão: perfil sem nada salvo funciona igual a um perfil configurado com os
 * valores da live. `normalizar()` é a única porta de entrada — o que vem da tela passa por ela.
 */
class CanalDoPerfil
{
    public const HORARIOS_PADRAO = ['12:00', '19:00'];

    /** Tempo máximo (s) de uma mesma fonte de imagem na tela — a regra dos 12 s da live. */
    public const TEMPO_MAX_FONTE = 12;

    /** Segundos de imagem PARADA (sem zoom nem pan) que já contam como tela estática. */
    public const ESTATICO_MAX = 4;

    /** Segundos de silêncio (sem fala e sem música) que já contam como buraco. */
    public const SILENCIO_MAX = 2;

    /** Quantas cenas seguidas do MESMO tipo de plano antes de pedir uma quebra. */
    public const MESMO_TIPO_MAX = 6;

    public const BACKLOG_MAX = 100;

    /**
     * @return array{link_padrao:string,horarios:array<int,string>,tempo_max_fonte:int,estatico_max:int,silencio_max:int,mesmo_tipo_max:int,backlog:array<int,string>,style_spec:array<string,mixed>|null}
     */
    public static function padrao(): array
    {
        return [
            'link_padrao' => '',
            'horarios' => self::HORARIOS_PADRAO,
            'tempo_max_fonte' => self::TEMPO_MAX_FONTE,
            'estatico_max' => self::ESTATICO_MAX,
            'silencio_max' => self::SILENCIO_MAX,
            'mesmo_tipo_max' => self::MESMO_TIPO_MAX,
            'backlog' => [],
            'style_spec' => null,
        ];
    }

    /** Canal de um perfil (ou os padrões, sem perfil). */
    public static function de(?Profile $p): array
    {
        return self::normalizar(is_array($p?->canal) ? $p->canal : []);
    }

    /** Perfil-alvo: o pedido (se for da marca) ou o padrão da marca. */
    /**
     * Muda o canal do perfil com a linha TRAVADA: relê o canal agora, aplica $fn e grava
     * normalizado. Toda gravação do canal passa por aqui, porque ele guarda também as notas do
     * que o piloto aprendeu, e salvar uma cópia lida antes apagaria uma nota anotada no meio.
     *
     * @param  callable(array<string,mixed>): array<string,mixed>  $fn
     * @return array<string,mixed> o canal como ficou
     */
    public static function mudar(Profile $p, callable $fn): array
    {
        return DB::transaction(function () use ($p, $fn) {
            $l = Profile::withoutGlobalScopes()->lockForUpdate()->findOrFail($p->id);
            $canal = self::normalizar($fn(self::de($l)));
            $l->forceFill(['canal' => $canal])->save();
            $p->setRawAttributes($l->getAttributes(), true);

            return $canal;
        });
    }

    public static function perfil(int $tenantId, mixed $profileId = null): ?Profile
    {
        $q = Profile::withoutGlobalScopes()->where('tenant_id', $tenantId);
        if (is_numeric($profileId)) {
            $p = (clone $q)->where('id', (int) $profileId)->first();
            if ($p) {
                return $p;
            }
        }

        return $q->orderByDesc('is_default')->orderBy('id')->first();
    }

    /**
     * Limpa e completa o que vier (tela, banco antigo, API). Valor inválido cai no padrão em vez
     * de derrubar o pedido: é configuração, não dado de cliente.
     *
     * @param  array<string,mixed>  $in
     */
    public static function normalizar(array $in): array
    {
        $out = self::padrao();

        $link = trim((string) ($in['link_padrao'] ?? ''));
        if ($link !== '' && preg_match('#^https?://[^\s<>"]{3,}$#i', $link) && mb_strlen($link) <= 300) {
            $out['link_padrao'] = $link;
        }

        $horarios = self::horarios($in['horarios'] ?? null);
        if ($horarios !== []) {
            $out['horarios'] = $horarios;
        }

        foreach (['tempo_max_fonte' => [4, 60], 'estatico_max' => [1, 30], 'silencio_max' => [1, 30], 'mesmo_tipo_max' => [2, 30]] as $k => [$min, $max]) {
            if (isset($in[$k]) && is_numeric($in[$k])) {
                $out[$k] = max($min, min($max, (int) $in[$k]));
            }
        }

        $backlog = [];
        foreach ((array) ($in['backlog'] ?? []) as $tema) {
            $tema = mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($tema) ? (string) $tema : '')), 0, 160);
            if ($tema !== '' && ! in_array(mb_strtolower($tema), array_map('mb_strtolower', $backlog), true)) {
                $backlog[] = $tema;
            }
            if (count($backlog) >= self::BACKLOG_MAX) {
                break;
            }
        }
        $out['backlog'] = $backlog;
        $out['style_spec'] = self::normalizarStyleSpec($in['style_spec'] ?? null);
        // Notas e regras do canal (App\Support\Piloto\Aprendizados): passam limpas, nunca somem ao salvar o canal.
        $out['aprendizados'] = Aprendizados::lista($in['aprendizados'] ?? []);

        return $out;
    }

    /**
     * Sanitiza uma StyleSpec extraída pelo /v1/style/extract para persistência em `profiles.canal`.
     *
     * @return array<string, mixed>|null
     */
    public static function normalizarStyleSpec(mixed $in): ?array
    {
        if (! is_array($in) || $in === []) {
            return null;
        }
        $hex = static function (mixed $v, string $fb): string {
            $s = trim((string) (is_scalar($v) ? $v : ''));

            return preg_match('/^#[0-9A-Fa-f]{6}$/', $s) ? strtoupper($s) : $fb;
        };
        $str = static function (mixed $v, int $max = 500): string {
            return mb_substr(trim((string) (is_scalar($v) ? $v : '')), 0, $max);
        };
        $pal = is_array($in['paleta'] ?? null) ? $in['paleta'] : [];
        $nao = [];
        foreach ((array) ($in['nao_copiar'] ?? []) as $item) {
            $t = $str($item, 120);
            if ($t !== '') {
                $nao[] = $t;
            }
            if (count($nao) >= 12) {
                break;
            }
        }

        return [
            'nome' => $str($in['nome'] ?? '', 120) ?: 'Estilo do Canal',
            'paleta' => [
                'bg' => $hex($pal['bg'] ?? null, '#0B0F19'),
                'primary' => $hex($pal['primary'] ?? null, '#1E293B'),
                'accent' => $hex($pal['accent'] ?? null, '#F97316'),
                'text' => $hex($pal['text'] ?? null, '#F8FAFC'),
            ],
            'iluminacao_textura' => $str($in['iluminacao_textura'] ?? ''),
            'tipografia' => $str($in['tipografia'] ?? '', 300),
            'ritmo_corte' => $str($in['ritmo_corte'] ?? '', 300),
            'camera' => $str($in['camera'] ?? '', 300),
            'transicoes' => $str($in['transicoes'] ?? '', 300),
            'sfx' => $str($in['sfx'] ?? '', 300),
            'diretriz_imagem' => $str($in['diretriz_imagem'] ?? '', 600),
            'diretriz_video' => $str($in['diretriz_video'] ?? '', 600),
            'assinatura_visual' => in_array(
                strtolower(trim((string) ($in['assinatura_visual'] ?? 'nenhuma'))),
                ['nenhuma', 'faixa_diagonal', 'barra_topo', 'moldura_editorial'],
                true
            ) ? strtolower(trim((string) ($in['assinatura_visual'] ?? 'nenhuma'))) : 'nenhuma',
            'nao_copiar' => $nao,
        ];
    }

    /** Bloco pronto de diretrizes visuais/câmera/paleta para injetar em prompts de imagem/vídeo. */
    /**
     * `$movimento` = false para imagem parada (carrossel, cena de história): sai a parte de
     * câmera e movimento, que só confunde o gerador de imagem.
     */
    public static function promptDoEstilo(?Profile $p, bool $movimento = true): string
    {
        $spec = self::de($p)['style_spec'] ?? null;
        if (! is_array($spec)) {
            return '';
        }
        $partes = [];
        if (($spec['diretriz_imagem'] ?? '') !== '') {
            $partes[] = 'Visual style: '.$spec['diretriz_imagem'];
        } elseif (($spec['iluminacao_textura'] ?? '') !== '') {
            $partes[] = 'Lighting & texture: '.$spec['iluminacao_textura'];
        }
        if (! $movimento) {
            // imagem parada: sem câmera nem movimento
        } elseif (($spec['diretriz_video'] ?? '') !== '') {
            $partes[] = 'Motion & camera: '.$spec['diretriz_video'];
        } elseif (($spec['camera'] ?? '') !== '') {
            $partes[] = 'Camera: '.$spec['camera'];
        }
        $pal = is_array($spec['paleta'] ?? null) ? $spec['paleta'] : [];
        if ($pal !== []) {
            $partes[] = sprintf(
                'Palette: bg %s, primary %s, accent %s, text %s.',
                (string) ($pal['bg'] ?? '#0B0F19'),
                (string) ($pal['primary'] ?? '#1E293B'),
                (string) ($pal['accent'] ?? '#F97316'),
                (string) ($pal['text'] ?? '#F8FAFC'),
            );
        }

        $sig = (string) ($spec['assinatura_visual'] ?? 'nenhuma');
        $sigMap = [
            'faixa_diagonal' => 'Brand visual signature: subtle diagonal accent stripe across the upper corner for instant feed recognition.',
            'barra_topo' => 'Brand visual signature: clean top accent bar along the upper edge for instant feed recognition.',
            'moldura_editorial' => 'Brand visual signature: thin editorial accent frame around the composition for instant feed recognition.',
        ];
        if (isset($sigMap[$sig])) {
            $partes[] = $sigMap[$sig];
        }

        return implode(' ', $partes);
    }

    /**
     * Junta o bloco de estilo do canal à descrição de cada quadro (inicial, B e final). Bloco vazio
     * devolve as cenas como estão; descrição que já termina com o bloco não o recebe de novo.
     *
     * @param  array<int,mixed>  $beats
     * @return array<int,mixed>
     */
    public static function beatsComEstilo(array $beats, string $bloco): array
    {
        if (trim($bloco) === '') {
            return $beats;
        }

        return array_map(function ($b) use ($bloco) {
            if (is_array($b)) {
                foreach (['image_prompt', 'image_prompt_b', 'image_prompt_fim'] as $campo) {
                    // O estúdio corta a descrição em 1200 caracteres.
                    $b[$campo] = self::comEstilo((string) ($b[$campo] ?? ''), $bloco, 1200);
                }
            }

            return $b;
        }, $beats);
    }

    /**
     * Descrição de imagem com o bloco de estilo no fim, uma vez só. Passando de `$max`, quem
     * encolhe é a descrição, não o estilo. Descrição vazia continua vazia.
     */
    public static function comEstilo(string $prompt, string $bloco, int $max = 4000): string
    {
        $v = trim($prompt);
        $bloco = trim($bloco);
        if ($v === '' || $bloco === '' || str_ends_with($v, $bloco)) {
            return $v;
        }

        return mb_substr($v, 0, max(0, $max - 1 - mb_strlen($bloco))).' '.$bloco;
    }

    /**
     * Cores do título da capa (quadro do vídeo + título) a partir da paleta do canal: texto,
     * contorno e caixa. Sem paleta = vazio, e a capa fica no padrão branco e preto.
     *
     * @return array<string, string>
     */
    public static function coresDaCapa(?Profile $p): array
    {
        $spec = self::de($p)['style_spec'] ?? null;
        $pal = is_array($spec) && is_array($spec['paleta'] ?? null) ? $spec['paleta'] : [];
        $hex = fn ($v) => is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/', $v) ? $v : null;

        return array_filter(['texto' => $hex($pal['text'] ?? null), 'borda' => $hex($pal['bg'] ?? null), 'caixa' => $hex($pal['bg'] ?? null)]);
    }

    /**
     * Paleta do canal para o card animado ({bg, primary, accent, text}); null = sem paleta medida
     * (o motor usa a padrão). Só hex válido passa.
     *
     * @return array<string, string>|null
     */
    public static function temaDoCard(?Profile $p): ?array
    {
        $spec = self::de($p)['style_spec'] ?? null;
        $pal = is_array($spec) && is_array($spec['paleta'] ?? null) ? $spec['paleta'] : [];
        $out = [];
        foreach (['bg', 'primary', 'accent', 'text'] as $k) {
            if (! is_string($pal[$k] ?? null) || ! preg_match('/^#[0-9A-Fa-f]{6}$/', $pal[$k])) {
                return null;
            }
            $out[$k] = $pal[$k];
        }

        return $out;
    }

    /**
     * Cores extraídas do StyleSpec prontas para injetar em legendas ASS e motion_card.
     *
     * @return array<string, string>
     */
    public static function temaLegenda(?Profile $p): array
    {
        $spec = self::de($p)['style_spec'] ?? null;
        if (! is_array($spec) || ! is_array($spec['paleta'] ?? null)) {
            return [];
        }
        $pal = $spec['paleta'];

        return [
            'subtitle_color' => (string) ($pal['text'] ?? '#F8FAFC'),
            'subtitle_accent_color' => (string) ($pal['accent'] ?? '#F97316'),
            'subtitle_border_color' => (string) ($pal['bg'] ?? '#0B0F19'),
        ];
    }

    /**
     * Horários "HH:MM" válidos, sem repetição e em ordem. Até 6 por dia.
     *
     * @return array<int,string>
     */
    public static function horarios(mixed $in): array
    {
        $ok = [];
        foreach ((array) $in as $h) {
            if (is_string($h) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($h), $m)) {
                $ok[] = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
            }
        }
        $ok = array_values(array_unique($ok));
        sort($ok);

        return array_slice($ok, 0, 6);
    }
}
