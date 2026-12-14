<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Exceptions\InsufficientCreditsException;
use App\Models\GenModel;
use App\Models\Tenant;
use App\Services\UsageService;
use Illuminate\Http\JsonResponse;

/**
 * Cobrança das rotas de TEXTO por IA que chamam o engine direto, no mesmo padrão das gerações
 * de imagem e vídeo: reserva os créditos ANTES de chamar a IA, estorna se a chamada falhar e
 * devolve 402 com mensagem legível quando falta saldo.
 *
 * Preço: o do modelo de texto quando a rota manda um modelo ao engine (`gen_models.cost_credits`,
 * como já faziam roteiro, legenda e resumo); sem modelo, o valor de `config('texto_ia.custos')`.
 *
 * Quem não paga: organização `exempt` (operador RedFoxCode e uso interno) é tratada no
 * CreditWallet, que só registra o consumo no extrato, sem tocar no saldo. Jobs disparados por
 * rotas que já debitaram a geração inteira (história, carrossel, plano do filme, leitura do
 * roteiro da animação) não passam por aqui, então não há cobrança em dobro.
 */
trait CobraTextoDeIA
{
    /** Créditos de uma chamada: o preço do modelo quando há modelo; senão, o da config. */
    private function custoDeTexto(string $rota, ?GenModel $gm = null): int
    {
        if ($gm) {
            return max(0, (int) $gm->cost_credits);
        }

        $custos = (array) config('texto_ia.custos', []);

        return max(0, (int) ($custos[$rota] ?? $custos['padrao'] ?? 1));
    }

    /**
     * Reserva os créditos de uma chamada de texto. Devolve a resposta 402 pronta quando não dá
     * (sem saldo ou texto fora do plano); null quando a reserva foi feita (ou o custo é zero).
     *
     * `$debito` recebe o id do lançamento do débito (UsageService::ultimoDebito) — é ele que o
     * estorno cita; fica null quando nada foi debitado (custo 0).
     */
    private function reservaTexto(Tenant $t, int $custo, ?int &$debito = null): ?JsonResponse
    {
        $debito = null;
        if ($custo <= 0) {
            return null;
        }

        try {
            $usage = app(UsageService::class);
            if (! $usage->tryConsume($t, 'text', 1, $custo)) {
                return response()->json([
                    'ok' => false,
                    'code' => 'text_not_in_plan',
                    'error' => 'Geração de texto com IA não está incluída no seu plano.',
                ], 402);
            }
            $debito = $usage->ultimoDebito();
        } catch (InsufficientCreditsException $e) {
            $msg = "Créditos insuficientes para gerar texto com IA: esta ação custa {$e->required} e o saldo é {$e->balance}.";

            return response()->json([
                'ok' => false,
                'code' => 'insufficient_credits',
                'error' => $msg,
                'message' => $msg,
                'required' => $e->required,
                'balance' => $e->balance,
            ], 402);
        }

        return null;
    }

    /** Devolve os créditos de uma chamada que falhou (falha nossa não é cobrada). `$debito` = o de reservaTexto(). */
    private function estornaTexto(Tenant $t, int $custo, ?int $debito): void
    {
        if ($custo > 0) {
            app(UsageService::class)->refund($t, 'text', 1, $custo, $debito);
        }
    }

    /**
     * Executa `$run` cobrando uma chamada de texto: reserva, roda e estorna se a resposta vier
     * com erro (status >= 400) ou se `$run` lançar exceção.
     *
     * @param  \Closure(): JsonResponse  $run
     */
    /** Débito da cobrança de texto em curso em cobrandoTexto() (vínculo da devolução por reserva). */
    private ?int $debitoTextoEmCurso = null;

    private function cobrandoTexto(Tenant $t, string $rota, ?GenModel $gm, \Closure $run): JsonResponse
    {
        $custo = $this->custoDeTexto($rota, $gm);
        if ($negado = $this->reservaTexto($t, $custo, $debito)) {
            return $negado;
        }

        // ajustaSeReserva() dentro do $run devolve a diferença citando este débito.
        $this->debitoTextoEmCurso = $debito;
        try {
            $res = $run();
        } catch (\Throwable $e) {
            $this->estornaTexto($t, $custo, $debito);
            throw $e;
        } finally {
            $this->debitoTextoEmCurso = null;
        }

        if ($res->getStatusCode() >= 400) {
            $this->estornaTexto($t, $custo, $debito);
        }

        return $res;
    }
}
