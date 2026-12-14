<?php

namespace App\Support\Piloto;

use App\Models\Piloto;
use App\Models\PilotoRodada;
use App\Models\Profile;
use App\Services\Piloto\PilotoMotor;

/**
 * Peças aprovadas x configuração de agora (revisão 8 B2, revisão 9 C2 e C3).
 *
 * A peça aprovada guarda perfis, redes por formato, formatos e dia (`dados.aprovado`) e só usa isso.
 * Aqui fica a comparação com a configuração atual (união dos formatos antigos e novos), o antes e
 * depois por peça, o custo previsto de um formato acrescentado e a versão (hash) do que a tela
 * mostrou, que a confirmação devolve para o servidor rejeitar uma tela desatualizada.
 */
final class DestinosAprovados
{
    /** Só nestes estados a peça ainda produz: um formato novo pode ser renderizado nela. */
    public const ESTADOS_PRODUZ = [Estados::PRODUCAO, Estados::AGUARDANDO_QUADROS];

    /**
     * @param  iterable<PilotoRodada>  $rodadas  peças aprovadas que ainda não foram à Agenda
     * @return list<array<string,mixed>>
     */
    public static function afetadas(Piloto $p, iterable $rodadas): array
    {
        $nomes = Profile::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->pluck('name', 'id')->all();
        $cfg = $p->cfg();
        $lista = [];
        foreach ($rodadas as $x) {
            $dados = (array) ($x->dados ?? []);
            // Os dias que valem para esta peça são os da variação em que ela nasceu.
            $semana = PadraoDaSemana::semanaDaPeca($cfg, $dados);
            $a = PilotoMotor::aprovado($dados);
            if ($a === null) {
                continue;
            }
            $novo = PilotoMotor::destinosDaConfig($p, $dados);
            $antigos = array_values(array_map('strval', (array) ($a['formatos'] ?? $novo['formatos'])));
            $iniciados = array_map('strval', array_keys((array) ($dados['pecas'] ?? [])));
            $produz = in_array($x->estado, self::ESTADOS_PRODUZ, true);
            $mudou = [];
            if (self::ordenado(array_map('intval', (array) $a['perfis'])) !== self::ordenado($novo['perfis'])) {
                $mudou[] = 'perfis';
            }
            // União dos formatos: o aprovado que segue na configuração compara as redes; o acrescentado
            // depois só conta quando a peça ainda produz (senão vale só para as próximas).
            $redesMudaram = false;
            $formatosNovos = [];
            foreach (array_values(array_unique(array_merge($antigos, $novo['formatos']))) as $f) {
                if (in_array($f, $antigos, true)) {
                    if (in_array($f, $novo['formatos'], true) && self::ordenado(array_map('strval', (array) ($a['redes'][$f] ?? []))) !== self::ordenado($novo['redes'][$f] ?? [])) {
                        $redesMudaram = true;
                    }

                    continue;
                }
                if ($produz) {
                    $formatosNovos[] = ['formato' => $f, 'redes' => $novo['redes'][$f] ?? [], 'custo_adicional' => self::custoDoFormato($p, $x, $f)];
                }
            }
            if ($redesMudaram) {
                $mudou[] = 'redes';
            }
            if ($formatosNovos !== []) {
                $mudou[] = 'formatos';
            }
            $dia = (int) ($a['dia'] ?? 0);
            $diaSaiu = $dia > 0 && ! isset($semana[$dia]);
            if ($diaSaiu) {
                $mudou[] = 'dia';
            }
            if ($mudou === []) {
                continue;
            }
            $lista[] = [
                'id' => $x->id, 'tema' => (string) $x->tema, 'estado' => $x->estado, 'dia' => PadraoDaSemana::NOMES[$dia] ?? null,
                'mudou' => $mudou,
                'perfis_aprovados' => self::perfis($a['perfis'], $nomes),
                'perfis_novos' => self::perfis($novo['perfis'], $nomes),
                'dia_saiu' => $diaSaiu,
                // Dias em que a peça pode ir ao ar agora, com os perfis que cada um daria.
                'dias_disponiveis' => array_values(array_map(fn (int $d) => [
                    'dia' => $d, 'nome' => PadraoDaSemana::NOMES[$d] ?? (string) $d,
                    'perfis' => self::perfis(PilotoMotor::destinosDaConfig($p, $dados, $d)['perfis'], $nomes),
                ], array_filter(array_map('intval', array_keys($semana)), fn (int $d) => isset(PadraoDaSemana::NOMES[$d])))),
                'formatos_novos' => $formatosNovos,
                'antes' => [
                    'dia' => PadraoDaSemana::NOMES[$dia] ?? null,
                    'perfis' => self::perfis($a['perfis'], $nomes),
                    'redes' => self::redes($antigos, (array) ($a['redes'] ?? [])),
                ],
                'depois' => [
                    // Dia que saiu da semana: o "depois" depende da escolha (novo dia ou manter a data).
                    'dia' => $diaSaiu ? null : (PadraoDaSemana::NOMES[$dia] ?? null),
                    'perfis' => self::perfis($novo['perfis'], $nomes),
                    'redes' => self::redes(array_values(array_unique(array_merge($antigos, $produz ? $novo['formatos'] : []))), $novo['redes'] + (array) ($a['redes'] ?? [])),
                ],
            ];
        }

        return $lista;
    }

    /** Versão (hash) da configuração e das peças que a tela exibiu. */
    public static function versao(Piloto $p, array $afetadas): string
    {
        // Todas as variações da semana entram na versão: mudar os dias ou os perfis de qualquer uma
        // muda a lista de afetadas, e a tela aberta antes da mudança é recusada (409).
        $semana = [];
        foreach ((array) ($p->cfg()['semanas'] ?? []) as $i => $variacao) {
            $dias = [];
            foreach ((array) $variacao as $dia => $d) {
                $dias[(int) $dia] = self::ordenado(PadraoDaSemana::ids($d['perfis'] ?? null));
            }
            ksort($dias);
            $semana[(int) $i] = $dias;
        }
        $pecas = array_map(fn (array $a) => [$a['id'], $a['estado'], $a['mudou'], $a['antes'], $a['depois'], $a['dia_saiu'],
            array_map(fn ($n) => [$n['formato'], $n['redes']], $a['formatos_novos'])], $afetadas);

        return substr(hash('sha256', (string) json_encode([
            'formatos' => array_values((array) $p->formatos), 'perfis' => self::ordenado(array_map('intval', (array) $p->profile_ids)),
            'redes' => $p->redesPorFormato(), 'semana' => $semana, 'pecas' => $pecas,
        ])), 0, 20);
    }

    /** Créditos que o formato acrescentado custaria nesta peça (previsão existente, só leitura), ou null sem roteiro. */
    private static function custoDoFormato(Piloto $p, PilotoRodada $x, string $formato): ?int
    {
        try {
            $prev = PrevisaoDeCusto::daRodada($p, $x);
        } catch (\Throwable) {
            return null;
        }

        return isset($prev['por_formato'][$formato]) ? (int) $prev['por_formato'][$formato]['total'] : null;
    }

    /**
     * @param  array<int,mixed>  $ids
     * @param  array<int|string,mixed>  $nomes
     * @return list<array{id:int,nome:string}>
     */
    private static function perfis(array $ids, array $nomes): array
    {
        return array_values(array_map(fn ($i) => ['id' => (int) $i, 'nome' => (string) ($nomes[(int) $i] ?? '')], $ids));
    }

    /**
     * @param  array<int,string>  $formatos
     * @param  array<string,mixed>  $porFormato
     * @return list<array{formato:string,redes:array<int,string>}>
     */
    private static function redes(array $formatos, array $porFormato): array
    {
        return array_values(array_map(fn (string $f) => ['formato' => $f, 'redes' => array_values(array_map('strval', (array) ($porFormato[$f] ?? [])))], $formatos));
    }

    /**
     * @param  array<int,mixed>  $v
     * @return array<int,mixed>
     */
    private static function ordenado(array $v): array
    {
        sort($v);

        return array_values($v);
    }
}
