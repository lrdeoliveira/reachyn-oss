<?php

namespace App\Support;

use App\Models\Profile;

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
     * @return array{link_padrao:string,horarios:array<int,string>,tempo_max_fonte:int,estatico_max:int,silencio_max:int,mesmo_tipo_max:int,backlog:array<int,string>}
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
        ];
    }

    /** Canal de um perfil (ou os padrões, sem perfil). */
    public static function de(?Profile $p): array
    {
        return self::normalizar(is_array($p?->canal) ? $p->canal : []);
    }

    /** Perfil-alvo: o pedido (se for da marca) ou o padrão da marca. */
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

        return $out;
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
