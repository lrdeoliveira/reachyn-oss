<?php

namespace App\Support\Piloto;

use App\Http\Controllers\Api\CenaController;
use App\Models\Draft;
use App\Models\Piloto;
use App\Models\PilotoRodada;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Orçamento semanal do piloto (revisão 7, achado A3).
 *
 * - O gasto é registrado POR OPERAÇÃO em `piloto_gastos` (rodada, formato, etapa), a partir dos
 *   lançamentos do extrato da MARCA (credit_transactions.tenant_id). Em conta isenta o saldo não
 *   muda, então vale o custo teórico do extrato (meta.would_be): a conta isenta vê o consumo.
 * - A semana conta pela data da operação, no fuso `piloto.fuso`.
 * - Estorno (imediato ou tardio, vindo de um job) é ligado ao gasto que desfaz SÓ pelo vínculo
 *   `meta.estorna_debito` (id do débito original; ver DebitosDoContexto, revisão 8 B5). Estorno sem
 *   vínculo não é atribuído ao piloto: aparece em `estornosSemVinculo()` para revisão.
 * - O gasto líquido da rodada, da semana e do painel é DERIVADO das linhas de piloto_gastos
 *   (gasto + estornos + `legado`): `piloto_rodadas.gasto` é só cópia gravada por sincronizarGasto()
 *   na mesma transação (B6). Não há acumulador paralelo nem inferência de "gasto legado".
 * - Antes de CADA etapa que gasta, `confere()` compara gasto + custo previsto da etapa com o teto.
 *
 * - RESERVA: depois de conferir e antes de disparar uma etapa que gasta, grava-se uma reserva (linha
 *   `etapa=reserva` em piloto_gastos, valor = custo previsto). A conferência soma
 *   gasto efetivo + reservas abertas, então duas etapas (mesmo em processos diferentes, ou com a
 *   trava expirada) não passam juntas do teto. Terminada a etapa, a reserva é liberada (linha
 *   `etapa=liberacao` ligada por estorna_id; a tabela só aceita INSERT) e o gasto real do extrato
 *   ocupa o lugar dela. Em falha, cancelamento ou peça arquivada, também é liberada. Reserva órfã
 *   (processo morreu) deixa de contar sozinha após `piloto.reserva_ttl_min` (45 min).
 * - INTERRUPÇÃO (C7): se o processo morre entre o débito e fechar(), o débito carimbado fica sem linha.
 *   Antes de liberar a reserva órfã, reconciliarInterrompida() o apropria (uma vez só) e o motor para
 *   a peça em vez de repetir a geração já contratada.
 * - ATRIBUIÇÃO: o motor roda a etapa dentro de CreditWallet::comMeta(), que carimba
 *   `meta.piloto_rodada` nos lançamentos feitos nela. Só esses lançamentos viram gasto do piloto:
 *   um gasto manual da mesma marca no mesmo instante não é contado.
 */
final class OrcamentoDoPiloto
{
    /** Etapas que gastam crédito (as demais não passam pelo teto). */
    public const ETAPAS_QUE_GASTAM = [Estados::FONTES, Estados::ROTEIRO, Estados::PRODUCAO];

    /** Linhas de piloto_gastos que NÃO são gasto: reserva (previsto) e a liberação dela. */
    public const ETAPA_RESERVA = 'reserva';

    public const ETAPA_LIBERACAO = 'liberacao';

    /** Linha de estorno (valor negativo, estorna_id = a linha de gasto que ela desfaz). */
    public const ETAPA_ESTORNO = 'estorno';

    /** Gasto anterior à tabela, lançado pela migration de dados (valor positivo, sem lançamento do extrato). */
    public const ETAPA_LEGADO = 'legado';

    private const JANELA_ESTORNO_DIAS = 21;

    public static function inicioDaSemana(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('piloto.fuso', 'America/Sao_Paulo'))->startOfWeek()->utc();
    }

    /**
     * Créditos gastos (ou, em conta isenta, que seriam gastos) nesta semana, descontados os estornos.
     * Soma só as linhas: cada gasto conta na semana da operação e cada estorno abate a semana do
     * gasto que ele desfaz (um estorno de hoje para um débito da semana passada não reduz esta).
     */
    public static function gastoDaSemana(Piloto $p): int
    {
        $inicio = self::inicioDaSemana();
        $gastos = (int) DB::table('piloto_gastos')->where('piloto_id', $p->id)->where('ocorrido_em', '>=', $inicio)
            ->whereNotIn('etapa', [self::ETAPA_RESERVA, self::ETAPA_LIBERACAO, self::ETAPA_ESTORNO])->sum('valor');
        $estornos = (int) DB::table('piloto_gastos as e')->join('piloto_gastos as g', 'g.id', '=', 'e.estorna_id')
            ->where('e.piloto_id', $p->id)->where('e.etapa', self::ETAPA_ESTORNO)->where('g.ocorrido_em', '>=', $inicio)->sum('e.valor');

        return max(0, $gastos + $estornos);
    }

    /** Gasto líquido de uma rodada: a soma das linhas dela (gasto + legado − estornos). */
    public static function gastoDaRodada(int $rodadaId): int
    {
        return max(0, (int) DB::table('piloto_gastos')->where('rodada_id', $rodadaId)
            ->whereNotIn('etapa', [self::ETAPA_RESERVA, self::ETAPA_LIBERACAO])->sum('valor'));
    }

    /**
     * Grava em piloto_rodadas.gasto o valor derivado das linhas (cópia de leitura para a tela).
     *
     * @param  list<int>  $rodadaIds
     */
    public static function sincronizarGasto(array $rodadaIds): void
    {
        foreach (array_unique(array_filter($rodadaIds)) as $id) {
            DB::table('piloto_rodadas')->where('id', $id)->update(['gasto' => self::gastoDaRodada((int) $id)]);
        }
    }

    /** Teto atingido (ou sem teto = false). Usado só para o aviso e para não abrir peça nova. */
    public static function atingido(Piloto $p): bool
    {
        $teto = (int) $p->teto_semanal;

        return $teto > 0 && self::gastoDaSemana($p) >= $teto;
    }

    /** Créditos reservados agora por etapas em andamento (reservas abertas e ainda dentro do prazo). */
    public static function reservadoAgora(Piloto $p): int
    {
        $ttl = max(1, (int) config('piloto.reserva_ttl_min', 45));

        return max(0, (int) DB::table('piloto_gastos as r')->where('r.piloto_id', $p->id)->where('r.etapa', self::ETAPA_RESERVA)
            ->where('r.ocorrido_em', '>=', now()->subMinutes($ttl))
            ->whereNotExists(fn ($q) => $q->from('piloto_gastos as l')->whereColumn('l.estorna_id', 'r.id')->where('l.etapa', self::ETAPA_LIBERACAO))
            ->sum('r.valor'));
    }

    /** Reserva o custo previsto da etapa; devolve o id da reserva (null = nada a reservar). */
    public static function reservar(Piloto $p, PilotoRodada $r, ?string $formato, int $valor): ?int
    {
        if ($valor <= 0) {
            return null;
        }

        return (int) DB::table('piloto_gastos')->insertGetId([
            'tenant_id' => $p->tenant_id, 'piloto_id' => $p->id, 'rodada_id' => $r->id, 'formato' => $formato,
            'etapa' => self::ETAPA_RESERVA, 'valor' => $valor, 'teorico' => false, 'ocorrido_em' => now(),
        ]);
    }

    /** Libera as reservas abertas da peça (etapa terminou, falhou, foi cancelada ou arquivada). */
    public static function liberar(int $rodadaId): void
    {
        $abertas = DB::table('piloto_gastos as r')->where('r.rodada_id', $rodadaId)->where('r.etapa', self::ETAPA_RESERVA)
            ->whereNotExists(fn ($q) => $q->from('piloto_gastos as l')->whereColumn('l.estorna_id', 'r.id')->where('l.etapa', self::ETAPA_LIBERACAO))
            ->get(['r.id', 'r.tenant_id', 'r.piloto_id', 'r.formato']);
        foreach ($abertas as $a) {
            DB::table('piloto_gastos')->insert([
                'tenant_id' => $a->tenant_id, 'piloto_id' => $a->piloto_id, 'rodada_id' => $rodadaId, 'formato' => $a->formato,
                'etapa' => self::ETAPA_LIBERACAO, 'estorna_id' => $a->id, 'valor' => 0, 'teorico' => false, 'ocorrido_em' => now(),
            ]);
        }
    }

    /**
     * Antes de disparar uma etapa: cabe no que sobra da semana (gasto + reservas abertas)?
     *
     * @param  int  $previsto  devolve o custo previsto da etapa (para o chamador reservar)
     * @return string|null null = pode; texto = o motivo da pausa
     */
    public static function confere(Piloto $p, PilotoRodada $r, int &$previsto = 0): ?string
    {
        $previsto = 0;
        $teto = (int) $p->teto_semanal;
        if ($teto <= 0 || ! in_array($r->estado, self::ETAPAS_QUE_GASTAM, true)) {
            return null;
        }
        $custo = self::previsaoDaEtapa($p, $r);
        if ($custo <= 0 && $r->estado === Estados::PRODUCAO) {
            // Produção sem nada novo a contratar (consultar, esperar, ler, avançar para a vitrine): o teto
            // não segura. Texto de IA (pesquisa/roteiro) não tem previsão, mas gasta: segue exigindo teto livre.
            return null;
        }
        self::conciliarEstornos($p);
        $gasto = self::gastoDaSemana($p) + self::reservadoAgora($p);
        if ($gasto < $teto && $gasto + $custo <= $teto) {
            $previsto = $custo;

            return null;
        }
        $sobra = max(0, $teto - $gasto);

        return $custo > 0 && $gasto < $teto
            ? "Teto de gasto da semana: faltam {$sobra} de {$teto} créditos (contando o que está reservado) e esta etapa precisa de cerca de {$custo}. A peça espera a próxima semana ou um teto maior."
            : "Teto de gasto da semana atingido ({$gasto} de {$teto} créditos, contando o que está reservado): a peça espera a próxima semana ou um teto maior.";
    }

    /** Formato que a produção atende neste tique (o mesmo critério de PilotoMotor::passoProducao). */
    public static function formatoDaVez(Piloto $p, PilotoRodada $r): ?string
    {
        $conferir = (bool) $p->cfg()['conferir_quadros'];
        foreach ((array) $p->formatos as $f) {
            $fase = (string) ($r->dados['pecas'][$f]['fase'] ?? 'storyboard');
            if ($fase === 'pronta' || ($fase === 'conferir' && $conferir)) {
                continue;
            }

            return (string) $f;
        }

        return null;
    }

    /** Créditos que a etapa da vez deve gastar (estimativa; texto de IA não entra). */
    public static function previsaoDaEtapa(Piloto $p, PilotoRodada $r): int
    {
        if ($r->estado !== Estados::PRODUCAO) {
            return 0;
        }
        $formato = self::formatoDaVez($p, $r);
        if ($formato === null) {
            return 0;
        }
        $peca = (array) ($r->dados['pecas'][$formato] ?? []);
        $fase = (string) ($peca['fase'] ?? 'storyboard');
        $f = PrevisaoDeCusto::daRodada($p, $r)['por_formato'][$formato] ?? null;
        if ($f === null) {
            return 0;
        }
        $conferir = (bool) $p->cfg()['conferir_quadros'];

        return match ($fase) {
            'quadros' => (int) $f['custo_quadros'],
            // Sem o portão dos quadros, o "gerar tudo" pede os quadros junto com os clipes. Numa nova
            // tentativa só entra o que ainda falta (cena com clipe pronto ou em geração já foi paga).
            'pedir_cenas' => self::previsaoDoQueFalta($p, $r, $peca, $f, $conferir),
            // A trilha é contratada UMA vez: depois de pedida (esperando ou lendo o resultado), pronta
            // ou abandonada, montar não reserva nada (a consulta não gera novo débito).
            'montar' => empty($peca['trilha_pedida_em']) && empty($peca['trilha_url']) && empty($peca['trilha_desistiu']) ? (int) $f['trilha'] : 0,
            default => 0,
        };
    }

    /**
     * Previsão de "gerar tudo" olhando o rascunho: só as cenas sem clipe, sem geração em andamento e
     * que não sejam card animado (sem custo). Sem rascunho legível, cai na previsão do filme inteiro.
     *
     * @param  array<string,mixed>  $peca
     * @param  array<string,mixed>  $f  linha de PrevisaoDeCusto::daRodada para o formato
     */
    private static function previsaoDoQueFalta(Piloto $p, PilotoRodada $r, array $peca, array $f, bool $conferir): int
    {
        $d = Draft::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->find((int) ($peca['draft_id'] ?? 0));
        $vox = is_array($d?->story) ? ($d->story['vox'] ?? null) : null;
        $beats = is_array($vox) ? array_values(array_filter((array) ($vox['beats'] ?? []), 'is_array')) : [];
        if ($beats === []) {
            return (int) $f['custo_clipes'] + ($conferir ? 0 : (int) $f['custo_quadros']);
        }
        $precos = PrevisaoDeCusto::precosUnitarios($p, $r);
        $custo = 0;
        foreach ($beats as $b) {
            $pend = $b['pendente'] ?? null;
            if (trim((string) ($b['clip_url'] ?? '')) !== '' || (is_array($pend) && time() - (int) ($pend['em'] ?? 0) < PrevisaoDeCusto::PENDENTE_TTL)
                || CenaController::ehCard($vox, $b)) {
                continue;
            }
            $custo += $precos['clipe'];
            if (! $conferir && trim((string) ($b['frame_url'] ?? '')) === '') {
                $custo += $precos['quadro'] * (trim((string) ($b['image_prompt_fim'] ?? '')) !== '' && ! $precos['vox'] ? 2 : 1);
            }
        }

        return $custo;
    }

    /** Último lançamento do extrato da marca: o que vier depois foi causado pela etapa que vai rodar. */
    public static function marca(int $tenantId): int
    {
        return (int) DB::table('credit_transactions')->where('tenant_id', $tenantId)->max('id');
    }

    /**
     * Grava os débitos que a etapa causou desde `$marca` e liga os estornos já ocorridos.
     *
     * @return int créditos gastos pela etapa (só os débitos; os estornos já descontam a rodada)
     */
    public static function registrar(Piloto $p, PilotoRodada $r, string $etapa, ?string $formato, int $marca): int
    {
        $novos = DB::table('credit_transactions')->where('tenant_id', $p->tenant_id)->where('id', '>', $marca)
            ->where('type', 'debit_generation')->orderBy('id')->get();
        $gasto = 0;
        foreach ($novos as $t) {
            $valor = self::valorDoLancamento($t);
            // Só o que a própria etapa lançou (carimbo do motor): gasto manual simultâneo não entra.
            if ($valor <= 0 || (int) (self::metaDe($t)['piloto_rodada'] ?? 0) !== (int) $r->id) {
                continue;
            }
            $criou = DB::table('piloto_gastos')->insertOrIgnore([
                'tenant_id' => $p->tenant_id, 'piloto_id' => $p->id, 'rodada_id' => $r->id, 'formato' => $formato, 'etapa' => $etapa,
                'credit_transaction_id' => $t->id, 'tipo_geracao' => $t->reference_id !== null ? mb_substr((string) $t->reference_id, 0, 32) : null,
                'valor' => $valor, 'teorico' => (int) $t->delta === 0, 'ocorrido_em' => $t->created_at,
            ]);
            if ($criou) {
                $gasto += $valor;
            }
        }

        return $gasto;
    }

    /**
     * Fecha uma etapa numa única transação: grava os débitos que ela causou, liga os estornos ao
     * débito que desfazem e copia o gasto líquido derivado para as rodadas atingidas (B6). A ordem
     * em que débito e estorno chegam não muda o resultado.
     *
     * @return int créditos debitados pela etapa (só os débitos novos; o líquido está em gastoDaRodada)
     */
    public static function fechar(Piloto $p, PilotoRodada $r, string $etapa, ?string $formato, int $marca): int
    {
        return DB::transaction(function () use ($p, $r, $etapa, $formato, $marca) {
            $gasto = self::registrar($p, $r, $etapa, $formato, $marca);
            self::conciliarEstornos($p);
            self::sincronizarGasto([(int) $r->id]);

            return $gasto;
        });
    }

    /**
     * Recuperação de interrupção (revisão 9, C7): grava os débitos carimbados com a rodada
     * (`meta.piloto_rodada`) que ainda não têm linha em piloto_gastos. É o que sobra quando o
     * processo morre (ou o fechamento falha) DEPOIS do débito e ANTES de fechar(): sem isto, o ciclo
     * seguinte pega uma posição nova do extrato e o débito antigo ficaria fora do teto.
     *
     * Chamada com a trava da marca na mão (nenhuma etapa desta marca está rodando), ANTES de liberar a
     * reserva órfã. Idempotente: a unique de credit_transaction_id impede a segunda apropriação.
     *
     * @return array{creditos:int,debitos:list<int>,etapa:?string,formato:?string} o que foi apropriado agora
     */
    public static function reconciliarInterrompida(Piloto $p, PilotoRodada $r): array
    {
        return DB::transaction(function () use ($p, $r) {
            $formatoDaReserva = DB::table('piloto_gastos')->where('rodada_id', $r->id)->where('etapa', self::ETAPA_RESERVA)->orderByDesc('id')->value('formato');
            $orfaos = DB::table('credit_transactions as c')->where('c.tenant_id', $p->tenant_id)->where('c.type', 'debit_generation')
                ->where('c.created_at', '>=', $r->created_at)
                ->whereNotExists(fn ($q) => $q->from('piloto_gastos as g')->whereColumn('g.credit_transaction_id', 'c.id'))
                ->orderBy('c.id')->get(['c.*'])
                // O carimbo é filtrado aqui (jsonb e sqlite comparam número e texto de jeitos diferentes).
                ->filter(fn ($t) => (int) (self::metaDe($t)['piloto_rodada'] ?? 0) === (int) $r->id);
            $resultado = ['creditos' => 0, 'debitos' => [], 'etapa' => null, 'formato' => null];
            foreach ($orfaos as $t) {
                $valor = self::valorDoLancamento($t);
                if ($valor <= 0) {
                    continue;
                }
                $etapa = mb_substr((string) (self::metaDe($t)['piloto_etapa'] ?? $r->estado), 0, 32);
                $criou = DB::table('piloto_gastos')->insertOrIgnore([
                    'tenant_id' => $p->tenant_id, 'piloto_id' => $p->id, 'rodada_id' => $r->id, 'formato' => $formatoDaReserva, 'etapa' => $etapa,
                    'credit_transaction_id' => $t->id, 'tipo_geracao' => $t->reference_id !== null ? mb_substr((string) $t->reference_id, 0, 32) : null,
                    'valor' => $valor, 'teorico' => (int) $t->delta === 0, 'ocorrido_em' => $t->created_at,
                ]);
                if ($criou) {
                    $resultado['creditos'] += $valor;
                    $resultado['debitos'][] = (int) $t->id;
                    $resultado['etapa'] = $etapa;
                    $resultado['formato'] = $formatoDaReserva !== null ? (string) $formatoDaReserva : null;
                }
            }
            if ($resultado['debitos'] !== []) {
                self::conciliarEstornos($p);
                self::sincronizarGasto([(int) $r->id]);
            }

            return $resultado;
        });
    }

    /**
     * Liga cada estorno do extrato da marca ao gasto do piloto que ele desfaz, SÓ pelo vínculo
     * `meta.estorna_debito` (id do débito original, gravado no estorno). Devolução parcial abate só o
     * valor devolvido; o que passar do saldo do débito (estorno duplicado) é descartado. Estorno sem
     * vínculo, ou que cita um débito de outra operação (entrega manual), não entra: ver
     * estornosSemVinculo(). Cada estorno vira no máximo uma linha (credit_transaction_id único).
     *
     * @return int créditos devolvidos agora
     */
    public static function conciliarEstornos(Piloto $p): int
    {
        return DB::transaction(function () use ($p) {
            $gastos = DB::table('piloto_gastos')->where('piloto_id', $p->id)->where('valor', '>', 0)
                ->whereNotNull('credit_transaction_id')->where('ocorrido_em', '>=', now()->subDays(self::JANELA_ESTORNO_DIAS))
                ->orderBy('credit_transaction_id')->get(['id', 'rodada_id', 'formato', 'valor', 'credit_transaction_id', 'tipo_geracao'])->keyBy('credit_transaction_id');
            if ($gastos->isEmpty()) {
                return 0;
            }
            $devolvido = DB::table('piloto_gastos')->where('etapa', self::ETAPA_ESTORNO)->whereIn('estorna_id', $gastos->pluck('id'))
                ->selectRaw('estorna_id, sum(-valor) as s')->groupBy('estorna_id')->pluck('s', 'estorna_id');
            $estornos = DB::table('credit_transactions')->where('tenant_id', $p->tenant_id)->where('type', 'refund_generation')
                ->where('id', '>', (int) $gastos->keys()->first())
                ->whereIn('meta->estorna_debito', $gastos->keys()->map(fn ($k) => (string) $k)->all())
                ->whereNotIn('id', DB::table('piloto_gastos')->whereNotNull('credit_transaction_id')->select('credit_transaction_id'))
                ->orderBy('id')->get();
            $total = 0;
            $rodadas = [];
            foreach ($estornos as $t) {
                $alvo = $gastos->get((int) (self::metaDe($t)['estorna_debito'] ?? 0));
                $valor = -self::valorDoLancamento($t); // estorno vale positivo aqui
                if ($alvo === null || $valor <= 0) {
                    continue;
                }
                $restante = (int) $alvo->valor - (int) ($devolvido[$alvo->id] ?? 0);
                $valor = min($valor, $restante);
                if ($valor <= 0) {
                    continue; // débito já devolvido por inteiro: estorno em duplicata não conta de novo
                }
                $criou = DB::table('piloto_gastos')->insertOrIgnore([
                    'tenant_id' => $p->tenant_id, 'piloto_id' => $p->id, 'rodada_id' => $alvo->rodada_id, 'formato' => $alvo->formato, 'etapa' => self::ETAPA_ESTORNO,
                    'credit_transaction_id' => $t->id, 'estorna_id' => $alvo->id, 'tipo_geracao' => $alvo->tipo_geracao,
                    'valor' => -$valor, 'teorico' => (int) $t->delta === 0, 'ocorrido_em' => $t->created_at,
                ]);
                if ($criou) {
                    $devolvido[$alvo->id] = (int) ($devolvido[$alvo->id] ?? 0) + $valor;
                    $total += $valor;
                    $rodadas[] = (int) $alvo->rodada_id;
                }
            }
            self::sincronizarGasto($rodadas);

            return $total;
        });
    }

    /**
     * Estornos da marca nesta semana que NÃO citam o débito que desfazem (jobs antigos, fluxo sem
     * contexto). O piloto não os atribui a nenhuma rodada: ficam para revisão.
     *
     * @return array{quantidade:int,creditos:int}
     */
    public static function estornosSemVinculo(Piloto $p): array
    {
        $linhas = DB::table('credit_transactions')->where('tenant_id', $p->tenant_id)->where('type', 'refund_generation')
            ->where('created_at', '>=', self::inicioDaSemana())->whereNull('meta->estorna_debito')->get();
        $creditos = 0;
        foreach ($linhas as $t) {
            $creditos += max(0, -self::valorDoLancamento($t));
        }

        return ['quantidade' => $linhas->count(), 'creditos' => $creditos];
    }

    /** Custo do lançamento em créditos: positivo = gasto, negativo = estorno (isenta: custo teórico). */
    private static function valorDoLancamento(object $t): int
    {
        if ((int) $t->delta !== 0) {
            return -(int) $t->delta;
        }

        return -(int) (self::metaDe($t)['would_be'] ?? 0);
    }

    /** @return array<string,mixed> */
    private static function metaDe(object $t): array
    {
        $meta = is_string($t->meta) ? json_decode($t->meta, true) : (array) $t->meta;

        return is_array($meta) ? $meta : [];
    }
}
