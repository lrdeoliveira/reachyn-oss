<?php

namespace App\Jobs;

use App\Models\Draft;
use App\Support\Audit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ✂️ Corta a gravação nos trechos do plano (App\Support\CorteBruto) pelo ffmpeg-service e põe o
 * vídeo limpo na Galeria, no mesmo rascunho do original. O original fica intacto.
 *
 * Não gasta crédito: a transcrição já foi cobrada na rota. Uma tentativa só, porque recodificar
 * um vídeo longo é caro e o erro costuma se repetir.
 */
class LimparGravacaoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1600;

    public int $tries = 1;

    /**
     * @param  list<array{0: float, 1: float}>  $trechos
     */
    public function __construct(
        public int $draftId,
        public int $tenantId,
        public string $videoUrl,
        public array $trechos,
    ) {}

    public function handle(): void
    {
        $res = Http::baseUrl(rtrim((string) config('services.ffmpeg.url'), '/'))
            ->withHeaders(['X-Service-Token' => (string) config('services.ffmpeg.token')])
            ->timeout(1550)
            ->post('/keep-segments', ['video_url' => $this->videoUrl, 'segments' => $this->trechos]);
        $url = (string) ($res->json('url') ?? '');
        if (! $res->successful() || $url === '') {
            Log::warning('[limpar-gravacao] corte falhou', ['draft' => $this->draftId, 'status' => $res->status(), 'erro' => mb_substr((string) $res->json('error'), 0, 200)]);

            return;
        }

        DB::transaction(function () use ($url, $res) {
            $d = Draft::lockForUpdate()->where('tenant_id', $this->tenantId)->find($this->draftId);
            if (! $d) {
                return;
            }
            $media = $d->media ?? [];
            $media[] = ['id' => Draft::mediaId(), 'kind' => 'video', 'url' => $url, 'origem' => 'corte-bruto', 'platforms' => [], 'duration' => (float) $res->json('duration', 0)];
            $d->update(['media' => $media]);
        });

        Audit::log('acabamento.limpar_gravacao', ['tenant_id' => $this->tenantId, 'draft_id' => $this->draftId, 'trechos' => count($this->trechos)]);
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('[limpar-gravacao] job falhou', ['draft' => $this->draftId, 'error' => $e->getMessage()]);
    }
}
