<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revisão 8, B6 — MIGRATION DE DADOS (só INSERT, idempotente).
 *
 * Antes de piloto_gastos o gasto de uma rodada vivia só na coluna `piloto_rodadas.gasto`. O código
 * antigo tratava "gasto da coluna maior que a soma das linhas" como gasto legado toda vez que os
 * números divergiam. Agora o gasto é derivado só das linhas: esta migration transforma essa
 * diferença num lançamento EXPLÍCITO (etapa `legado`, valor = gasto − soma das linhas, sem
 * lançamento do extrato) para cada rodada com gasto > soma. Não altera nem apaga nenhuma linha
 * existente; rodar de novo não duplica (só entra rodada sem linha `legado`).
 *
 * ORDEM: rodar ANTES de subir o código novo. Com o código novo no ar, o gasto da coluna passa a ser
 * regravado a partir das linhas e a diferença se perderia.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rodadas = DB::table('piloto_rodadas as r')
            ->where('r.gasto', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('piloto_gastos as l')->whereColumn('l.rodada_id', 'r.id')->where('l.etapa', 'legado'))
            ->get(['r.id', 'r.tenant_id', 'r.piloto_id', 'r.gasto', 'r.created_at'])
            ->all();
        foreach ($rodadas as $r) {
            $soma = (int) DB::table('piloto_gastos')->where('rodada_id', $r->id)->whereNotIn('etapa', ['reserva', 'liberacao'])->sum('valor');
            $diferenca = (int) $r->gasto - $soma;
            if ($diferenca <= 0) {
                continue;
            }
            DB::table('piloto_gastos')->insert([
                'tenant_id' => $r->tenant_id, 'piloto_id' => $r->piloto_id, 'rodada_id' => $r->id, 'formato' => null,
                'etapa' => 'legado', 'valor' => $diferenca, 'teorico' => false, 'ocorrido_em' => $r->created_at,
            ]);
        }
    }

    public function down(): void
    {
        // Dados: nada a desfazer automaticamente (as linhas `legado` são o registro do gasto antigo).
    }
};
