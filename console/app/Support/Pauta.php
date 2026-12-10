<?php

namespace App\Support;

use App\Models\Draft;
use App\Models\Publication;
use Illuminate\Support\Str;

/**
 * 🗂️ PAUTA SEM REPETIÇÃO — diz se um tema já foi produzido pela marca.
 *
 * POR QUE EXISTE: o arquivo do canal da fábrica do Antares guarda um backlog de temas "para não
 * repetir". No Reachyn o histórico já existe — os rascunhos e as publicações da marca —, então a
 * comparação é contra eles, não contra uma lista paralela que alguém teria de manter.
 *
 * Comparação sem IA: normaliza (minúsculas, sem acento, sem palavra vazia) e mede a sobreposição
 * das palavras (Jaccard). "Por que o mar é salgado" e "o mar é salgado por quê?" batem; "mar
 * salgado" e "mar morto" não.
 */
class Pauta
{
    /** Sobreposição mínima de palavras para considerar o mesmo tema. */
    public const PARECIDO = 0.6;

    private const VAZIAS = [
        'a', 'o', 'as', 'os', 'um', 'uma', 'uns', 'umas', 'de', 'da', 'do', 'das', 'dos', 'e', 'em', 'no', 'na',
        'nos', 'nas', 'por', 'para', 'pra', 'com', 'sem', 'que', 'como', 'se', 'ao', 'aos', 'the', 'of',
        'and', 'to', 'in', 'is', 'eh', 'sao', 'mais', 'muito', 'seu', 'sua', 'porque', 'qual',
    ];

    /** @return array<int,string> palavras significativas, sem acento e sem repetição */
    public static function palavras(string $tema): array
    {
        $t = mb_strtolower(Str::ascii($tema));
        $t = (string) preg_replace('/[^a-z0-9]+/', ' ', $t);
        $out = [];
        foreach (preg_split('/\s+/', trim($t), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
            if (mb_strlen($p) > 1 && ! in_array($p, self::VAZIAS, true)) {
                $out[$p] = true;
            }
        }

        return array_keys($out);
    }

    /** Sobreposição (0..1) entre dois temas. */
    public static function semelhanca(string $a, string $b): float
    {
        $pa = self::palavras($a);
        $pb = self::palavras($b);
        if ($pa === [] || $pb === []) {
            return 0.0;
        }
        $inter = count(array_intersect($pa, $pb));
        $uniao = count(array_unique(array_merge($pa, $pb)));

        return $uniao > 0 ? $inter / $uniao : 0.0;
    }

    /**
     * O tema já produzido mais parecido com `$tema`, ou null.
     *
     * @param  array<int,array{id:int|string,tema:string}>  $produzidos
     * @return array{id:int|string,tema:string,semelhanca:float}|null
     */
    public static function jaProduzido(string $tema, array $produzidos): ?array
    {
        $melhor = null;
        foreach ($produzidos as $p) {
            $s = self::semelhanca($tema, (string) $p['tema']);
            if ($s >= self::PARECIDO && ($melhor === null || $s > $melhor['semelhanca'])) {
                $melhor = ['id' => $p['id'], 'tema' => (string) $p['tema'], 'semelhanca' => round($s, 2)];
            }
        }

        return $melhor;
    }

    /**
     * Temas que a marca já produziu: rascunhos com trabalho (não os vazios de "+ Novo") e
     * publicações. Os 500 mais recentes bastam para o "não repetir".
     *
     * @return array<int,array{id:int|string,tema:string}>
     */
    public static function produzidos(int $tenantId, ?int $exceto = null): array
    {
        $out = [];
        $drafts = Draft::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->when($exceto, fn ($q) => $q->where('id', '!=', $exceto))
            ->where(fn ($q) => $q->whereNotNull('story')->orWhereNotNull('film')->orWhereNotNull('texts')
                ->orWhereNotNull('media')->orWhereNotNull('carousel'))
            ->orderByDesc('id')->limit(500)->get(['id', 'keyword']);
        foreach ($drafts as $d) {
            if (trim((string) $d->keyword) !== '') {
                $out[] = ['id' => $d->id, 'tema' => (string) $d->keyword];
            }
        }
        $pubs = Publication::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->orderByDesc('id')->limit(500)->get(['source_id', 'keyword']);
        foreach ($pubs as $p) {
            if (trim((string) $p->keyword) !== '') {
                $out[] = ['id' => (string) $p->source_id, 'tema' => (string) $p->keyword];
            }
        }

        return $out;
    }

    /**
     * Backlog anotado: cada tema com o rascunho que já o produziu (se houver) e o próximo livre.
     *
     * @param  array<int,string>  $backlog
     * @param  array<int,array{id:int|string,tema:string}>  $produzidos
     * @return array{itens:array<int,array{tema:string,produzido:bool,parecido_com:?array}>,proximo:?string}
     */
    public static function anotar(array $backlog, array $produzidos): array
    {
        $itens = [];
        $proximo = null;
        foreach ($backlog as $tema) {
            $ja = self::jaProduzido($tema, $produzidos);
            $itens[] = ['tema' => $tema, 'produzido' => $ja !== null, 'parecido_com' => $ja];
            if ($ja === null && $proximo === null) {
                $proximo = $tema;
            }
        }

        return ['itens' => $itens, 'proximo' => $proximo];
    }
}
