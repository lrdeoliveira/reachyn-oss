<?php

namespace App\Support\Piloto;

use App\Models\Draft;
use App\Models\PilotoRodada;
use App\Services\PublishService;
use Carbon\CarbonImmutable;

/**
 * Horários ainda ativos dos rascunhos de uma peça (revisão 8, B3).
 *
 * O PublishDue publica pelo agendamento do RASCUNHO, não pelo estado da rodada. Por isso cancelar,
 * recusar ou limpar uma peça tem de conferir cada rascunho dela: um formato agendado sobrevive ao
 * cancelamento da rodada e publica escondido. Chamar sempre dentro de uma transação, com `travar`.
 */
final class AgendamentosDaPeca
{
    /**
     * @return list<array{formato:string,draft_id:int,quando:string,quando_texto:string}>
     */
    public static function ativos(PilotoRodada $x, bool $travar = false): array
    {
        $pecas = (array) ($x->dados['pecas'] ?? []);
        $ids = array_values(array_filter(array_map(fn ($p) => (int) ($p['draft_id'] ?? 0), $pecas)));
        if ($ids === []) {
            return [];
        }
        $q = Draft::withoutGlobalScopes()->where('tenant_id', $x->tenant_id)->whereIn('id', $ids);
        if ($travar) {
            $q->lockForUpdate();
        }
        $drafts = $q->get()->keyBy('id');
        $out = [];
        foreach ($pecas as $formato => $peca) {
            $d = $drafts->get((int) ($peca['draft_id'] ?? 0));
            if (! $d || ($d->publish['state'] ?? null) !== 'scheduled') {
                continue;
            }
            $quando = $d->scheduled_at !== null ? CarbonImmutable::parse($d->scheduled_at)->utc() : null;
            $out[] = [
                'formato' => (string) $formato,
                'draft_id' => (int) $d->id,
                'quando' => $quando?->toIso8601String() ?? '',
                'quando_texto' => $quando?->setTimezone('America/Sao_Paulo')->format('d/m H:i') ?? 'sem horário',
            ];
        }

        return $out;
    }

    /**
     * Desmarca o agendamento de cada rascunho listado (mesma regra do "cancelar agendamento" da
     * Agenda: guarda a memória do que já foi ao ar, para não repetir o post). Só toca no que ainda
     * está 'scheduled'. Devolve quantos foram desmarcados.
     *
     * @param  list<array{draft_id:int}>  $ativos
     */
    public static function cancelar(PilotoRodada $x, array $ativos): int
    {
        $n = 0;
        foreach ($ativos as $a) {
            $d = Draft::withoutGlobalScopes()->where('tenant_id', $x->tenant_id)->lockForUpdate()->find((int) $a['draft_id']);
            if (! $d || ($d->publish['state'] ?? null) !== 'scheduled') {
                continue;
            }
            $feitos = PublishService::feitos($d);
            $n += Draft::withoutGlobalScopes()->where('id', $d->id)->whereRaw("publish->>'state' = 'scheduled'")
                ->update(['publish' => $feitos !== [] ? json_encode(['done' => $feitos]) : null, 'scheduled_at' => null]);
        }

        return $n;
    }

    /** Frase curta para a tela: "9:16 em 15/12 12:00 e 16:9 em 15/12 19:00". */
    public static function texto(array $ativos): string
    {
        return implode(' e ', array_map(fn ($a) => "{$a['formato']} em {$a['quando_texto']}", $ativos));
    }
}
