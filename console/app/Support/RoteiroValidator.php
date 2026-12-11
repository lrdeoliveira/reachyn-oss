<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Gate rápido de validação pré-render (cenas Vox) e conformidade de roteiro ("nunca diga",
 * abertura forte, fecho sem ressalva e limite de fala por cena).
 *
 * Roda em < 1 ms, sem custo de API/GPU e ANTES do débito de créditos na montagem.
 */
final class RoteiroValidator
{
    private const DEFAULT_MAX_CHARS = 260;

    /** @var list<string> */
    private const WEAK_OPENINGS = [
        'ola pessoal',
        'oi pessoal',
        'fala galera',
        'bom dia',
        'boa tarde',
        'boa noite',
        'neste video',
        'nesse video',
        'hoje vamos falar',
        'a mesma',
        'por isso',
    ];

    /** @var list<string> */
    private const WEAK_CLOSING_MARKERS = [
        'mas',
        'porem',
        'contudo',
        'entretanto',
    ];

    /**
     * Valida as cenas prontas do Vox antes do débito de créditos e do dispatch para /v1/voxassemble.
     *
     * @param  list<array<string, mixed>>  $cenas
     * @return list<array{sceneIndex:int,severity:string,code:string,message:string}>
     */
    public static function validarCenasVox(array $cenas, bool $narration): array
    {
        $issues = [];
        $total = count($cenas);
        if ($total < 2 || $total > 12) {
            return [[
                'sceneIndex' => 0,
                'severity' => 'blocker',
                'code' => 'scene_count_invalid',
                'message' => 'Monte de 2 a 12 cenas.',
            ]];
        }

        foreach ($cenas as $i => $cena) {
            $idx = $i + 1;
            $clip = trim((string) ($cena['clip_url'] ?? ''));
            if ($clip === '') {
                $issues[] = [
                    'sceneIndex' => $idx,
                    'severity' => 'blocker',
                    'code' => 'clip_url_missing',
                    'message' => "Cena {$idx} sem clip_url.",
                ];
            } elseif (! self::isHttpUrl($clip)) {
                $issues[] = [
                    'sceneIndex' => $idx,
                    'severity' => 'blocker',
                    'code' => 'clip_url_invalid',
                    'message' => "Cena {$idx} tem clip_url inválida.",
                ];
            }

            $imgB = trim((string) ($cena['image_b_url'] ?? ''));
            if ($imgB !== '' && ! self::isHttpUrl($imgB)) {
                $issues[] = [
                    'sceneIndex' => $idx,
                    'severity' => 'blocker',
                    'code' => 'image_b_url_invalid',
                    'message' => "Cena {$idx} tem image_b_url inválida.",
                ];
            }

            $script = trim((string) ($cena['script'] ?? ''));
            $caption = trim((string) ($cena['caption'] ?? ''));
            if ($narration && $script === '' && $caption === '') {
                $issues[] = [
                    'sceneIndex' => $idx,
                    'severity' => 'blocker',
                    'code' => 'script_missing',
                    'message' => "Cena {$idx} sem texto de narração (script/caption).",
                ];
            }

            if (mb_strlen($script) > 280) {
                $issues[] = [
                    'sceneIndex' => $idx,
                    'severity' => 'warning',
                    'code' => 'script_too_long',
                    'message' => "Cena {$idx} com fala longa (".mb_strlen($script).' caracteres).',
                ];
            }
        }

        return $issues;
    }

    /**
     * Filtra apenas achados bloqueantes.
     *
     * @param  list<array{sceneIndex:int,severity:string,code:string,message:string}>  $issues
     * @return list<array{sceneIndex:int,severity:string,code:string,message:string}>
     */
    public static function blockers(array $issues): array
    {
        return array_values(array_filter(
            $issues,
            static fn (array $item): bool => $item['severity'] === 'blocker',
        ));
    }

    /**
     * Revisa conformidade de falas contra lista "nunca diga" e regras de ritmo/abertura/fecho.
     *
     * @param  list<string>  $falas
     * @param  list<string>  $nuncaDiga
     * @return array{
     *     ok: bool,
     *     blockers: list<array{sceneIndex:int,severity:string,code:string,message:string,term?:string}>,
     *     warnings: list<array{sceneIndex:int,severity:string,code:string,message:string,term?:string}>
     * }
     */
    public static function revisarConformidade(
        array $falas,
        array $nuncaDiga = [],
        int $maxCharsPorCena = self::DEFAULT_MAX_CHARS,
    ): array {
        $maxChars = $maxCharsPorCena > 0 ? $maxCharsPorCena : self::DEFAULT_MAX_CHARS;
        $blockers = [];
        $warnings = [];

        if ($falas === []) {
            $blockers[] = [
                'sceneIndex' => 0,
                'severity' => 'blocker',
                'code' => 'scripts_empty',
                'message' => 'Nenhuma fala informada para revisão.',
            ];

            return ['ok' => false, 'blockers' => $blockers, 'warnings' => $warnings];
        }

        $forbidden = [];
        foreach ($nuncaDiga as $raw) {
            $r = trim((string) $raw);
            if ($r === '') {
                continue;
            }
            $n = self::normalize($r);
            if ($n !== '') {
                $forbidden[] = ['raw' => $r, 'norm' => $n];
            }
        }

        $lastIdx = count($falas) - 1;
        foreach ($falas as $i => $fala) {
            $idx = $i + 1;
            $trimmed = trim((string) $fala);
            if ($trimmed === '') {
                $warnings[] = [
                    'sceneIndex' => $idx,
                    'severity' => 'warning',
                    'code' => 'script_empty',
                    'message' => "Cena {$idx} está sem fala.",
                ];

                continue;
            }

            $normText = self::normalize($trimmed);

            foreach ($forbidden as $ft) {
                if (self::containsWordSequence($normText, $ft['norm'])) {
                    $blockers[] = [
                        'sceneIndex' => $idx,
                        'severity' => 'blocker',
                        'code' => 'forbidden_term',
                        'message' => "Cena {$idx} usa termo da lista 'nunca diga': \"{$ft['raw']}\".",
                        'term' => $ft['raw'],
                    ];
                }
            }

            $chars = mb_strlen($trimmed);
            if ($chars > $maxChars) {
                $warnings[] = [
                    'sceneIndex' => $idx,
                    'severity' => 'warning',
                    'code' => 'script_too_long',
                    'message' => "Cena {$idx} passa do limite recomendado ({$chars}/{$maxChars} caracteres).",
                ];
            }

            if ($i === 0) {
                foreach (self::WEAK_OPENINGS as $open) {
                    if ($normText === $open || str_starts_with($normText, $open.' ')) {
                        $warnings[] = [
                            'sceneIndex' => $idx,
                            'severity' => 'warning',
                            'code' => 'weak_opening',
                            'message' => "Cena 1 abre com saudação ou referência solta (\"{$open}\") — comece direto no gancho.",
                            'term' => $open,
                        ];

                        break;
                    }
                }
            }

            if ($i === $lastIdx) {
                foreach (self::WEAK_CLOSING_MARKERS as $mk) {
                    if (self::containsWordSequence($normText, $mk)) {
                        $warnings[] = [
                            'sceneIndex' => $idx,
                            'severity' => 'warning',
                            'code' => 'weak_closing',
                            'message' => "Última cena contém ressalva (\"{$mk}\") — feche com conclusão direta.",
                            'term' => $mk,
                        ];

                        break;
                    }
                }
            }
        }

        return [
            'ok' => $blockers === [],
            'blockers' => $blockers,
            'warnings' => $warnings,
        ];
    }

    private static function isHttpUrl(string $raw): bool
    {
        $parts = parse_url($raw);
        if (! is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    private static function normalize(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $folded = strtr($lower, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);
        $clean = (string) preg_replace('/[^a-z0-9]+/', ' ', $folded);

        return trim($clean);
    }

    private static function containsWordSequence(string $normHaystack, string $normNeedle): bool
    {
        if ($normHaystack === '' || $normNeedle === '') {
            return false;
        }

        return str_contains(' '.$normHaystack.' ', ' '.$normNeedle.' ');
    }
}
