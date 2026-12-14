<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\ProviderCreditController;
use App\Models\AppSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Registra uma recarga da carteira pré-paga da API da Higgsfield (US$). A API não informa o
 * saldo, só o consumo (GET /models/usage); o card do operador mostra recargas − consumo.
 *
 *   php artisan provedor:higgsfield-recarga 20                 # recarga de agora
 *   php artisan provedor:higgsfield-recarga 20 --em=2026-12-11 # recarga com data
 *   php artisan provedor:higgsfield-recarga --listar
 */
class SaldoHiggsfieldApi extends Command
{
    protected $signature = 'provedor:higgsfield-recarga
        {usd? : Valor da recarga em US$}
        {--em= : Data da recarga (padrão: agora)}
        {--listar : Só mostra as recargas registradas}';

    protected $description = 'Registra uma recarga da carteira da API da Higgsfield (US$)';

    public function handle(): int
    {
        $recargas = AppSetting::getValue(ProviderCreditController::HIGGSFIELD_API_RECARGAS, []);
        $recargas = is_array($recargas) ? $recargas : [];

        if (! $this->option('listar')) {
            $usd = $this->argument('usd');
            if (! is_numeric($usd) || (float) $usd <= 0) {
                $this->error('Passe o valor da recarga em US$ (ex.: 20).');

                return self::FAILURE;
            }
            $em = $this->option('em') ? Carbon::parse((string) $this->option('em'))->utc() : now()->utc();
            $recargas[] = ['usd' => round((float) $usd, 2), 'em' => $em->toIso8601String()];
            AppSetting::setValue(ProviderCreditController::HIGGSFIELD_API_RECARGAS, $recargas);
            Cache::forget('provider:balances:v3');
            Cache::forget('provider:higgsfield-api:gasto:v1');
            ProviderCreditController::avisarRecargaAoEngine();
        }

        foreach ($recargas as $r) {
            $this->line(sprintf('US$ %.2f em %s', $r['usd'], $r['em']));
        }
        $this->info(sprintf('Total recarregado: US$ %.2f', array_sum(array_column($recargas, 'usd'))));

        return self::SUCCESS;
    }
}
