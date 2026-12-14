<?php

namespace App\Jobs;

use App\Models\Draft;
use App\Models\Publication;
use App\Services\PublishService;
use App\Support\Esteira;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Publica um rascunho nas redes do tenant de forma ASSÍNCRONA (worker de fila).
 * Publicar em N redes é sequencial e lento (upload + API de cada rede); fazer no request
 * estourava timeout. Aqui o worker (timeout 1300s) publica e grava o resultado em drafts.publish;
 * o Studio faz polling de /api/studio/publish-status.
 */
class PublishDraftJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1300;

    public int $tries = 1;

    public function __construct(public int $draftId) {}

    public function handle(PublishService $publisher): void
    {
        $d = Draft::find($this->draftId);
        if (! $d) {
            return;
        }

        $results = $publisher->publishDraft($d);

        // O serviço anota cada rede publicada direto no banco (publish.done); relê pra não
        // sobrescrever esse registro com a cópia que este job carregou antes de publicar.
        $d->refresh();
        $escolhas = is_array($d->publish) ? $d->publish : [];

        $d->update([
            // 🧭 O desfecho REAL manda no status. Antes era 'publicado' fixo — inclusive quando
            // todas as redes falhavam, e a peça passava por publicada sem ter ido ao ar.
            'status' => Esteira::desfecho($results),
            'publish' => [
                'state' => 'done',
                'results' => $results,
                'finished_at' => now()->toIso8601String(),
                // Atravessa as rodadas: é o que impede repetir o post nas redes que já deram certo.
                'done' => is_array($escolhas['done'] ?? null) ? $escolhas['done'] : PublishService::feitos($d),
                // As escolhas do envio ficam pra tela repetir numa nova tentativa.
                'youtube_title' => (string) ($escolhas['youtube_title'] ?? ''),
                // A tela que perdeu a resposta reconhece o desfecho DESTA tentativa por ele.
                'attempt_id' => $escolhas['attempt_id'] ?? null,
                // Pares (perfil + rede) originais da tentativa: a recuperação nunca recombina.
                'pares' => $escolhas['pares'] ?? null,
            ],
        ]);

        // Arquivo de publicações: snapshot PERMANENTE do rascunho que foi ao ar.
        // tenant_id explícito (do próprio draft). content_text = textos publicados (≠ vazios)
        // juntados; media = a galeria do rascunho. record() é à prova de falha (não derruba o job).
        $texts = array_filter($d->texts ?? [], fn ($v) => trim((string) $v) !== '');
        $content = implode("\n\n---\n\n", array_map('strval', $texts));
        Publication::record(
            tenantId: (int) $d->tenant_id,
            sourceType: 'draft',
            sourceId: $d->id,
            keyword: (string) $d->keyword,
            contentText: $content,
            media: $d->media ?? [],
            // Rede pulada por já estar no ar não entra: o arquivo guarda a publicação original
            // (com a data dela), e regravar aqui trocaria a data pela de hoje.
            results: array_values(array_filter($results, fn ($r) => empty($r['skipped']))),
        );
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('PublishDraftJob falhou', ['draft' => $this->draftId, 'error' => $e->getMessage()]);
        $d = Draft::find($this->draftId);
        if ($d) {
            // A queda pode ter vindo no meio do lote: o que já foi ao ar (publish.done) fica.
            $feitos = PublishService::feitos($d);
            $tentativa = is_array($d->publish) ? ($d->publish['attempt_id'] ?? null) : null;
            // As escolhas do envio (redes e perfis) ficam: sem elas a tela não sabe o que recuperar.
            $escolhas = is_array($d->publish) ? $d->publish : [];
            $d->update(['publish' => array_filter([
                'attempt_id' => $tentativa,
                'state' => 'failed',
                'error' => $e->getMessage(),
                'finished_at' => now()->toIso8601String(),
                'done' => $feitos !== [] ? $feitos : null,
                'platforms' => $escolhas['platforms'] ?? null,
                'profile_ids' => $escolhas['profile_ids'] ?? null,
                'profile_names' => $escolhas['profile_names'] ?? null,
                // O par exato (perfil + rede) não se perde: sem ele a recuperação combinaria tudo.
                'pares' => $escolhas['pares'] ?? null,
                'destinos' => $escolhas['destinos'] ?? null,
            ], fn ($v) => $v !== null)]);
        }
    }
}
