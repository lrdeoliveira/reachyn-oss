<?php

namespace App\Console\Commands;

use App\Services\ZernioOAuth;
use Illuminate\Console\Command;

/** Registra (uma vez) o cliente OAuth do Reachyn no Zernio. O segredo vai cifrado para provider_keys. */
class ZernioOAuthRegistrar extends Command
{
    protected $signature = 'zernio:oauth-registrar {--forcar : registra de novo mesmo já tendo cliente}';

    protected $description = 'Registra o cliente OAuth do Reachyn no Zernio ("Ativar minhas redes grátis")';

    public function handle(ZernioOAuth $oauth): int
    {
        if ($oauth->disponivel() && ! $this->option('forcar')) {
            $this->info('Cliente OAuth já configurado. Use --forcar para registrar outro.');

            return self::SUCCESS;
        }
        $id = $oauth->registrar();
        $this->info("Cliente OAuth registrado ({$id}); retorno em {$oauth->redirectUri()}.");

        return self::SUCCESS;
    }
}
