<?php

namespace App\Support\Piloto;

use Carbon\CarbonImmutable;

/**
 * Em que dia e hora o próximo vídeo do piloto vai ao ar. Função pura: recebe o que já está
 * agendado e devolve a primeira vaga livre da cadência.
 */
final class Agenda
{
    /** Dias da semana (1 = segunda … 7 = domingo) para cada cadência. */
    private const DIAS = [
        1 => [3],
        2 => [2, 5],
        3 => [1, 3, 5],
        4 => [1, 2, 4, 5],
        5 => [1, 2, 3, 4, 5],
        6 => [1, 2, 3, 4, 5, 6],
        7 => [1, 2, 3, 4, 5, 6, 7],
    ];

    /** @return array<int,int> */
    public static function dias(int $porSemana): array
    {
        return self::DIAS[max(1, min(7, $porSemana))];
    }

    /**
     * Primeira vaga: dia da cadência, na hora dada, a pelo menos `$antecedenciaMin` de agora e
     * que não caia num dia já ocupado.
     *
     * @param  array<int,CarbonImmutable>  $ocupados  datas já tomadas por outras peças do piloto
     */
    public static function proximaVaga(int $porSemana, string $hora, CarbonImmutable $agora, array $ocupados = [], int $antecedenciaMin = 120): CarbonImmutable
    {
        return self::proximaVagaNosDias(self::dias($porSemana), $hora, $agora, $ocupados, $antecedenciaMin);
    }

    /**
     * A mesma regra, com os dias da semana dados (padrão da semana do piloto).
     *
     * @param  array<int,int>  $dias  1 = segunda … 7 = domingo
     * @param  array<int,CarbonImmutable>  $ocupados
     */
    public static function proximaVagaNosDias(array $dias, string $hora, CarbonImmutable $agora, array $ocupados = [], int $antecedenciaMin = 120): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', preg_match('/^\d{1,2}:\d{2}$/', $hora) ? $hora : '12:00'));
        $dias = array_values(array_intersect([1, 2, 3, 4, 5, 6, 7], array_map('intval', $dias))) ?: self::dias(3);
        $tz = $agora->getTimezone();
        $tomados = [];
        foreach ($ocupados as $o) {
            $tomados[$o->setTimezone($tz)->format('Y-m-d')] = true;
        }
        $minimo = $agora->addMinutes($antecedenciaMin);
        for ($i = 0; $i < 400; $i++) {
            $dia = $agora->startOfDay()->addDays($i)->setTime($h, $m);
            if (in_array($dia->dayOfWeekIso, $dias, true) && $dia->gte($minimo) && ! isset($tomados[$dia->format('Y-m-d')])) {
                return $dia;
            }
        }

        return $minimo; // inalcançável na prática (400 dias sem vaga)
    }

    /**
     * Horários de `$qtd` formatos no MESMO dia de `$dia`: cada um no horário do canal (o seguinte
     * reaproveita o primeiro), com pelo menos `$intervalo` minutos entre eles, nunca antes de
     * `$minimo` nem antes de `$anterior` + intervalo (formato já agendado). Se empurrar para frente
     * passaria da meia-noite, puxa os horários para trás até caberem no dia. Não cabe = null, e o
     * chamador procura outro dia permitido: o formato nunca escapa para um dia fora do padrão
     * (achado da revisão de 2026-12-13: com um horário só às 23h, o 2º formato caía às 02h).
     *
     * @param  array<int,string>  $horarios
     * @return array<int,CarbonImmutable>|null
     */
    public static function horariosNoDia(CarbonImmutable $dia, array $horarios, int $qtd, int $intervalo, CarbonImmutable $minimo, ?CarbonImmutable $anterior = null): ?array
    {
        if ($qtd <= 0) {
            return [];
        }
        $piso = $anterior !== null && $anterior->addMinutes($intervalo)->gt($minimo) ? $anterior->addMinutes($intervalo) : $minimo;
        $hora = function (int $k) use ($dia, $horarios): CarbonImmutable {
            $txt = (string) ($horarios[$k] ?? $horarios[0] ?? '12:00');
            [$h, $m] = array_map('intval', explode(':', preg_match('/^\d{1,2}:\d{2}$/', $txt) ? $txt : '12:00'));

            return $dia->setTime($h, $m);
        };
        $t = [];
        for ($k = 0; $k < $qtd; $k++) { // para frente: horário do canal, intervalo e pisos
            $q = $hora($k);
            $min = $k === 0 ? $piso : $t[$k - 1]->addMinutes($intervalo);
            $t[$k] = $q->lt($min) ? $min : $q;
        }
        $fim = $dia->setTime(23, 59);
        if ($t[$qtd - 1]->gt($fim)) { // para trás: o último no fim do dia, os outros antes dele
            for ($k = $qtd - 1; $k >= 0; $k--) {
                $teto = $k === $qtd - 1 ? $fim : $t[$k + 1]->subMinutes($intervalo);
                if ($t[$k]->gt($teto)) {
                    $t[$k] = $teto;
                }
            }
        }
        if ($t[0]->lt($piso) || $t[0]->format('Y-m-d') !== $dia->format('Y-m-d')) {
            return null;
        }

        return $t;
    }
}
