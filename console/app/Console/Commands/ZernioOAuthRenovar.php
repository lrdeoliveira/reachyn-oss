<?php

namespace App\Console\Commands;

use App\Models\ZernioKey;
use App\Services\ZernioOAuth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Renova todo dia os tokens das contas próprias dos clientes. O refresh token vence em 30 dias sem
 * uso: sem isto, cliente que fica um mês sem publicar perderia a conexão.
 */
class ZernioOAuthRenovar extends Command
{
    protected $signature = 'zernio:oauth-renovar';

    protected $description = 'Renova os tokens das contas Zernio próprias dos clientes';

    public function handle(ZernioOAuth $oauth): int
    {
        $falhas = 0;
        foreach (ZernioKey::whereNotNull('organization_id')->where('is_active', true)->whereNotNull('refresh_token')->get() as $k) {
            try {
                $oauth->accessToken($k, true);
            } catch (\Throwable $e) {
                $falhas++;
                Log::warning('Zernio OAuth: renovação falhou', ['conta' => $k->id, 'org' => $k->organization_id, 'error' => $e->getMessage()]);
            }
        }
        $this->info($falhas ? "{$falhas} conta(s) não renovaram (ver log)." : 'Tokens renovados.');

        return self::SUCCESS;
    }
}
