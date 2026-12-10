<?php

namespace App\Jobs\Middleware;

use App\Support\CancelaGeracao;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Job de geração cancelado pelo usuário não roda: chama o `failed()` do próprio job (é ali que
 * cada um estorna a cota e marca o erro na peça) e sai da fila, sem nova tentativa.
 */
class ParaSeCancelada
{
    public function handle(object $job, Closure $next): void
    {
        if (self::foiCancelado($job)) {
            Log::info('geração cancelada pelo usuário', ['job' => $job::class, 'draft' => $job->draftId ?? null]);
            if (method_exists($job, 'failed')) {
                $job->failed(new \RuntimeException('Cancelado pelo usuário.'));
            }
            if (isset($job->job)) {
                $job->job->delete();
            }

            return;
        }
        $next($job);
    }

    public static function foiCancelado(object $job): bool
    {
        $draft = (int) ($job->draftId ?? 0);
        $tenant = (int) ($job->tenantId ?? 0);
        if ($draft <= 0 || $tenant <= 0) {
            return false;
        }
        $enviadoEm = (float) (isset($job->job) ? ($job->job->payload()['enviadoEm'] ?? 0) : 0);

        return CancelaGeracao::cancelada($tenant, $draft, $enviadoEm);
    }
}
