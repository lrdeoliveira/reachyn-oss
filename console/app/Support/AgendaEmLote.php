<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * 🗓️ AGENDA EM LOTE — distribui N peças prontas nos horários fixos do perfil (12h e 19h).
 *
 * POR QUE EXISTE: a fábrica do Antares fecha com lote noturno + "2 por dia". O Reachyn já agenda
 * uma peça de cada vez (/api/studio/schedule); faltava espalhar um lote sem o usuário escolher
 * data e hora de cada uma.
 *
 * FUNÇÃO PURA: recebe as peças (na ordem desejada), os horários, o "agora" no fuso do usuário e
 * o que já está agendado; devolve o instante de cada peça. Regras:
 *  - uma peça por horário (é isso que dá o ritmo de 2 por dia com 12h e 19h);
 *  - nunca a mesma rede duas vezes no mesmo horário: horário já ocupado por um agendamento antigo
 *    que tem rede em comum com a peça é pulado;
 *  - folga mínima a partir de agora (o worker roda de minuto em minuto);
 *  - peça que não couber em `maxDias` fica sem horário (null), nunca empurrada para longe calada.
 */
class AgendaEmLote
{
    public const FOLGA_MINUTOS = 10;

    public const MAX_DIAS = 60;

    /**
     * @param  array<int,array{id:int,redes:array<int,string>}>  $pecas
     * @param  array<int,string>  $horarios  "HH:MM" no fuso de `$agora`
     * @param  array<int,array{at:CarbonImmutable,redes:array<int,string>}>  $ocupados
     * @return array<int,CarbonImmutable|null> id da peça → instante (UTC) ou null
     */
    public static function distribuir(array $pecas, array $horarios, CarbonImmutable $agora, array $ocupados = [], int $maxDias = self::MAX_DIAS): array
    {
        $horarios = CanalDoPerfil::horarios($horarios) ?: CanalDoPerfil::HORARIOS_PADRAO;
        $minimo = $agora->addMinutes(self::FOLGA_MINUTOS);

        // Redes já ocupadas por instante (chave = timestamp UTC).
        $redesEm = [];
        foreach ($ocupados as $o) {
            $k = $o['at']->getTimestamp();
            $redesEm[$k] = array_merge($redesEm[$k] ?? [], $o['redes']);
        }

        $slots = [];
        for ($dia = 0; $dia <= $maxDias; $dia++) {
            foreach ($horarios as $h) {
                [$hh, $mm] = array_map('intval', explode(':', $h));
                $s = $agora->startOfDay()->addDays($dia)->setTime($hh, $mm);
                if ($s->greaterThanOrEqualTo($minimo)) {
                    $slots[] = $s;
                }
            }
        }

        $usados = [];
        $out = [];
        foreach ($pecas as $p) {
            $out[$p['id']] = null;
            foreach ($slots as $i => $s) {
                if (isset($usados[$i])) {
                    continue;
                }
                $k = $s->getTimestamp();
                if (array_intersect($p['redes'], $redesEm[$k] ?? []) !== []) {
                    continue; // rede repetida no mesmo horário
                }
                $usados[$i] = true;
                $redesEm[$k] = array_merge($redesEm[$k] ?? [], $p['redes']);
                $out[$p['id']] = $s->utc();
                break;
            }
        }

        return $out;
    }
}
