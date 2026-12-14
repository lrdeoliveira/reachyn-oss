<?php

namespace App\Support;

use App\Models\CreditTransaction;

/**
 * Ponte entre um débito de geração e o estorno que o desfaz (revisão 8, achado B5).
 *
 * Cada débito criado neste processo entra aqui. Todo job despachado leva a lista no payload
 * (`debitos`); o worker a restaura ao começar o job. Na hora de estornar, o UsageService pergunta
 * qual débito o estorno desfaz e grava `meta.estorna_debito` com o id do lançamento. Quem sabe o id do
 * próprio débito (cena do lote, job encadeado) o passa explicitamente; o contexto só serve de fallback quando
 * há um único candidato (C6). Sem o vínculo o estorno não é atribuído a nenhuma operação (o Piloto não o conta).
 *
 * Instância única por aplicação (container): cada teste e cada processo começam vazios.
 */
final class DebitosDoContexto
{
    /** @var list<int> */
    private array $ids = [];

    /** @var array<string,list<int>> contexto anterior de cada job em andamento */
    private array $salvos = [];

    public function registrar(int $debitoId): void
    {
        if (! in_array($debitoId, $this->ids, true)) {
            $this->ids[] = $debitoId;
        }
    }

    /** @return list<int> */
    public function ids(): array
    {
        return $this->ids;
    }

    /**
     * Roda `$fn` com um contexto limpo (os débitos de antes ficam guardados e voltam depois).
     * O motor do Piloto usa por etapa: um job só enxerga os débitos da etapa que o despachou.
     *
     * @template T
     *
     * @param  callable():T  $fn
     * @return T
     */
    public function escopo(callable $fn): mixed
    {
        $antes = $this->ids;
        $this->ids = [];
        try {
            return $fn();
        } finally {
            $this->ids = $antes;
        }
    }

    /** O worker começou um job: o contexto passa a ser o dos débitos que o despacharam. */
    public function iniciarJob(string $chave, array $ids): void
    {
        $this->salvos[$chave] = $this->ids;
        $this->ids = array_values(array_unique(array_map('intval', $ids)));
    }

    /** O job terminou (ou falhou): volta ao contexto anterior. Idempotente. */
    public function encerrarJob(string $chave): void
    {
        if (array_key_exists($chave, $this->salvos)) {
            $this->ids = $this->salvos[$chave];
            unset($this->salvos[$chave]);
        }
    }

    /**
     * Vínculo EXPLÍCITO (revisão 9, C6): o chamador sabe o id do próprio débito (cena, job encadeado)
     * e o estorno cita exatamente ele. Vale se o lançamento é um débito de geração desta marca e deste
     * tipo; devolução acima do saldo do débito é cortada na conciliação do orçamento.
     *
     * @return int|null o próprio id, ou null se o id não é um débito desta marca/tipo
     */
    public function debitoExplicito(int $tenantId, string $tipo, int $debitoId): ?int
    {
        $existe = CreditTransaction::query()->where('id', $debitoId)->where('tenant_id', $tenantId)
            ->where('type', 'debit_generation')->where('reference_id', $tipo)->exists();

        return $existe ? $debitoId : null;
    }

    /**
     * Fallback pelo contexto: o débito que um estorno de `$valor` créditos (da geração `$tipo`) desfaz,
     * SÓ quando há um único candidato inequívoco (débito do tipo com saldo restante >= valor).
     * Mais de um candidato (lote com vários débitos do mesmo tipo) = ambíguo: o estorno fica sem
     * vínculo, para revisão (ver OrcamentoDoPiloto::estornosSemVinculo), em vez de adivinhar.
     * Débito já totalmente devolvido não é candidato.
     *
     * @return int|null id do lançamento do débito; null = sem referência inequívoca
     */
    public function debitoDesfeitoPor(int $tenantId, string $tipo, int $valor): ?int
    {
        if ($valor <= 0 || $this->ids === []) {
            return null;
        }
        $candidatos = [];
        $debitos = CreditTransaction::query()->whereIn('id', $this->ids)->where('tenant_id', $tenantId)
            ->where('type', 'debit_generation')->where('reference_id', $tipo)->orderBy('id')->get();
        foreach ($debitos as $d) {
            if (self::valorDoDebito($d) - self::jaDevolvido((int) $d->id) >= $valor) {
                $candidatos[] = (int) $d->id;
            }
        }

        return count($candidatos) === 1 ? $candidatos[0] : null;
    }

    /** Custo do débito em créditos (conta isenta: o custo teórico de meta.would_be). */
    public static function valorDoDebito(CreditTransaction $d): int
    {
        return (int) $d->delta !== 0 ? -(int) $d->delta : -(int) (($d->meta['would_be'] ?? 0));
    }

    /** Créditos já devolvidos a este débito (estornos que o citam em meta.estorna_debito). */
    public static function jaDevolvido(int $debitoId): int
    {
        $soma = 0;
        foreach (CreditTransaction::query()->where('type', 'refund_generation')->where('meta->estorna_debito', (string) $debitoId)->get() as $e) {
            $soma += (int) $e->delta !== 0 ? (int) $e->delta : (int) ($e->meta['would_be'] ?? 0);
        }

        return $soma;
    }
}
