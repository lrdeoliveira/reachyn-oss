<?php

namespace App\Jobs;

use App\Models\Draft;
use App\Models\Tenant;
use App\Services\UsageService;
use App\Support\EngineClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 🎬 Vídeo final guiado pela prévia em blocos (2026-12-11): engine POST /v1/video/referencia
 * (Seedance 2.5 reference-to-video), resultado na Galeria e estado em cache por tenant.
 * Uma tentativa só: cada submissão aceita é cobrada pelo provedor. Falhou = estorno integral.
 */
class GenerateVideoReferenciaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1000;

    public int $tries = 1;

    private bool $estornado = false;

    /** @param array<string,mixed> $payload */
    public function __construct(
        public string $jobId,
        public int $tenantId,
        public int $userId,
        public array $payload,
        public int $creditCost,
        public string $modelLabel,
        public ?int $debitoId = null, // débito individual desta operação (UsageService::ultimoDebito no despacho)
    ) {}

    public static function cacheKey(string $jobId): string
    {
        return "previz_final:{$jobId}";
    }

    public function handle(UsageService $usage): void
    {
        $this->putState(['status' => 'processing']);
        try {
            $res = EngineClient::make(900)->post('/v1/video/referencia', $this->payload);
        } catch (\Throwable $e) {
            Log::warning('[previz] vídeo final: exceção no engine', ['job_id' => $this->jobId, 'error' => $e->getMessage()]);
            $this->falhar($usage);

            return;
        }
        $url = $res->successful() ? trim((string) $res->json('url')) : '';
        if ($url === '') {
            Log::warning('[previz] vídeo final sem URL', ['job_id' => $this->jobId, 'status' => $res->status(), 'body' => mb_substr((string) $res->body(), 0, 600)]);
            $this->falhar($usage);

            return;
        }
        // O vídeo já foi entregue (e cobrado): guarda a URL no estado ANTES de criar o rascunho,
        // para não se perder se a criação falhar.
        $this->putState(['status' => 'processing', 'url' => $url]);
        try {
            $draftId = DB::transaction(function () use ($url): int {
                $d = Draft::withoutGlobalScopes()->create(['tenant_id' => $this->tenantId, 'keyword' => 'filme da prévia 3d', 'status' => 'draft', 'media' => []]);
                $d->update(['media' => [['id' => Draft::mediaId(), 'kind' => 'video', 'url' => $url, 'style' => 'previa-3d', 'model' => $this->modelLabel, 'platforms' => []]]]);

                return (int) $d->id;
            });
        } catch (\Throwable $e) {
            // Sem estorno: o vídeo foi entregue. Só a Galeria não recebeu; a URL segue no estado.
            Log::error('[previz] vídeo final entregue, mas o rascunho não foi criado', ['job_id' => $this->jobId, 'url' => $url, 'error' => $e->getMessage()]);
            $this->putState(['status' => 'done', 'url' => $url, 'draftId' => null]);

            return;
        }
        $this->putState(['status' => 'done', 'url' => $url, 'draftId' => $draftId]);
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('[previz] vídeo final: job falhou', ['job_id' => $this->jobId, 'error' => $e->getMessage()]);
        $this->falhar(app(UsageService::class));
    }

    private function falhar(UsageService $usage): void
    {
        $atual = Cache::get(self::cacheKey($this->jobId));
        $ja = $this->estornado || (is_array($atual) && ($atual['refunded'] ?? false) === true);
        if (! $ja && $this->creditCost > 0 && ($t = Tenant::find($this->tenantId))) {
            $usage->refund($t, 'video', 1, $this->creditCost, $this->debitoId);
            $this->estornado = true;
        }
        $this->putState(['status' => 'failed', 'error' => 'O vídeo final não saiu agora. Seus créditos foram estornados.', 'refunded' => true]);
    }

    /** @param array<string,mixed> $campos */
    private function putState(array $campos): void
    {
        Cache::put(self::cacheKey($this->jobId), array_merge(
            ['tenant_id' => $this->tenantId, 'user_id' => $this->userId, 'updated_at' => now()->toIso8601String()],
            $campos,
        ), now()->addHours(2));
    }
}
