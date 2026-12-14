<?php

namespace App\Console\Commands;

use App\Jobs\PublishDraftJob;
use App\Models\Draft;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Dispara as publicações AGENDADAS que já venceram.
 *
 * Roda a cada minuto. O agendamento em si (endpoint /api/studio/schedule) só grava a intenção;
 * quem publica continua sendo o mesmo PublishDraftJob do "publicar agora" — este comando é só o
 * gatilho que faltava.
 *
 * A transição scheduled → running relê a linha com trava dentro de uma transação que também cria
 * o job: duas execuções sobrepostas nunca publicam o mesmo rascunho duas vezes, um reagendamento
 * feito no meio do caminho é respeitado, e não sobra rascunho "publicando" sem job na fila.
 */
class PublishDue extends Command
{
    protected $signature = 'reachyn:publish-due {--dry-run : lista o que publicaria, sem disparar}';

    protected $description = 'Dispara as publicações agendadas cujo horário já chegou';

    public function handle(): int
    {
        // Sem escopo de tenant: é worker, varre todas as marcas. O claim abaixo já filtra por id.
        $due = Draft::withoutGlobalScopes()
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->whereRaw("publish->>'state' = 'scheduled'")
            ->orderBy('scheduled_at')
            ->limit(200) // teto por rodada: uma fila represada não vira um pico de publicações
            ->get(['id', 'tenant_id', 'scheduled_at', 'publish']);

        if ($due->isEmpty()) {
            return self::SUCCESS;
        }

        $disparados = 0;
        foreach ($due as $d) {
            $payload = is_array($d->publish) ? $d->publish : [];
            $redes = implode(', ', (array) ($payload['platforms'] ?? []));

            if ($this->option('dry-run')) {
                $this->line("rascunho {$d->id} (marca {$d->tenant_id}) → {$redes}");

                continue;
            }

            // A leitura acima é só a lista de candidatos. O que vale é o que está na linha AGORA,
            // relido com trava dentro da transação: se o cliente reagendou ou trocou as redes
            // entre a leitura e este ponto, publica-se a escolha nova (ou nada, se o horário novo
            // ainda não chegou), nunca a cópia antiga. A troca de estado e a criação do job entram
            // na mesma transação (a fila é a `database`, na mesma conexão): se o processo cair no
            // meio, o rascunho continua agendado e a próxima varredura o pega de novo.
            $disparou = DB::transaction(function () use ($d): bool {
                $atual = Draft::withoutGlobalScopes()->lockForUpdate()->find($d->id);
                $payload = is_array($atual?->publish) ? $atual->publish : [];
                if (! $atual || ($payload['state'] ?? null) !== 'scheduled'
                    || $atual->scheduled_at === null || $atual->scheduled_at->isFuture()) {
                    return false; // outra execução pegou, foi cancelado ou reagendado para depois
                }
                $payload['state'] = 'running';
                $payload['started_at'] = now()->toIso8601String();
                Draft::withoutGlobalScopes()->where('id', $atual->id)
                    ->update(['publish' => json_encode($payload), 'scheduled_at' => null]);
                Bus::dispatch(new PublishDraftJob($atual->id));

                return true;
            });
            if (! $disparou) {
                continue;
            }

            $disparados++;
        }

        if ($disparados > 0) {
            $this->info("{$disparados} publicação(ões) agendada(s) disparada(s).");
        }

        return self::SUCCESS;
    }
}
