<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\ProviderCreditController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Grava a última leitura do saldo da ASSINATURA Higgsfield (não da conta de API).
 *
 * Quem chama é um timer do host (script próprio, não incluído neste repositório), a cada 5 min: ele
 * roda `higgsfield account status --json` com o login da assinatura e passa o número por aqui.
 * O console não tem a CLI nem o login, e a ponte de CLIs (que antes fazia isso) também serve o
 * outro produto — por isso a leitura entra pelo cache, e não por uma chamada ao vivo.
 */
class SaldoHiggsfield extends Command
{
    protected $signature = 'provedor:higgsfield-saldo
        {--creditos= : Créditos disponíveis na assinatura}
        {--plano= : Plano da assinatura (ex.: plus)}
        {--erro= : Mensagem quando a CLI não conseguiu ler o saldo}';

    protected $description = 'Grava a leitura do saldo da assinatura Higgsfield (chamado pelo timer da VPS)';

    public function handle(): int
    {
        $erro = trim((string) $this->option('erro'));
        $creditos = $this->option('creditos');

        if ($erro === '' && ! is_numeric($creditos)) {
            $this->error('Passe --creditos=<número> ou --erro=<mensagem>.');

            return self::FAILURE;
        }

        Cache::forever(ProviderCreditController::HIGGSFIELD_CACHE, [
            'saldo' => $erro === '' ? (float) $creditos : null,
            'plano' => $erro === '' ? (trim((string) $this->option('plano')) ?: null) : null,
            'erro' => $erro === '' ? null : mb_substr($erro, 0, 200),
            'em' => now()->toIso8601String(),
        ]);
        Cache::forget('provider:balances:v2');

        $this->info($erro === '' ? "Saldo Higgsfield gravado: {$creditos}" : "Erro gravado: {$erro}");

        return self::SUCCESS;
    }
}
