<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\StudioController;
use App\Models\MidiaApagada;
use Illuminate\Console\Command;

/** Apaga de vez (registro + arquivo) o que está na lixeira da Galeria há mais de 30 dias. */
class LixeiraLimpar extends Command
{
    protected $signature = 'reachyn:lixeira-limpar';

    protected $description = 'Remove em definitivo os itens da lixeira da Galeria vencidos';

    public function handle(): int
    {
        $n = 0;
        MidiaApagada::withoutGlobalScopes()->where('apagado_em', '<', now()->subDays(MidiaApagada::DIAS))
            ->orderBy('id')->chunkById(100, function ($itens) use (&$n): void {
                foreach ($itens as $x) {
                    StudioController::apagarArquivoDaMidia((string) ($x->item['url'] ?? ''));
                    $x->delete();
                    $n++;
                }
            });
        $this->info("Lixeira: {$n} item(ns) removido(s) em definitivo.");

        return self::SUCCESS;
    }
}
