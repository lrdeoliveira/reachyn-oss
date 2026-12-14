<?php

namespace App\Console\Commands;

use App\Models\Piloto;
use App\Services\Piloto\PilotoMotor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 🤖 Um tique do piloto automático: cada peça em andamento anda no máximo um passo.
 * Agendado a cada 5 minutos (routes/console.php). Sem PILOTO_ATIVO=true não faz nada.
 */
class PilotoTique extends Command
{
    protected $signature = 'reachyn:piloto-tique {--piloto= : roda só este piloto}';

    protected $description = 'Anda um passo em cada peça dos pilotos automáticos ligados';

    public function handle(PilotoMotor $motor): int
    {
        if (! config('piloto.ativo')) {
            $this->line('Piloto desligado (PILOTO_ATIVO).');

            return self::SUCCESS;
        }
        $pilotos = Piloto::withoutGlobalScopes()->where('ativo', true)
            ->when($this->option('piloto'), fn ($q, $id) => $q->where('id', (int) $id))
            ->orderBy('id')->get();
        foreach ($pilotos as $p) {
            try {
                foreach ($motor->tique($p) as $linha) {
                    $this->line($linha);
                }
            } catch (\Throwable $e) {
                // Um piloto quebrado não segura os outros.
                Log::error('piloto: tique quebrou', ['piloto' => $p->id, 'erro' => $e->getMessage()]);
                $this->error("piloto {$p->id}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
