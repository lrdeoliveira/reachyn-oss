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
 * Gera vídeo de apresentador (avatar ou foto falante) de forma assíncrona no engine,
 * salva o resultado na galeria do rascunho e atualiza o estado em cache por tenant.
 */
class GenerateApresentadorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1000;

    /** Uma tentativa: cada renderização de apresentador consome créditos reais. */
    public int $tries = 1;

    private bool $estornado = false;

    /**
     * @param  array<string,mixed>  $payload
     */
    public function __construct(
        public string $jobId,
        public int $tenantId,
        public int $userId,
        public ?int $draftId,
        public array $payload,
        public int $creditCost,
        public string $modelLabel = 'Avatar 6 Turbo',
        public ?int $debitoId = null, // débito individual desta operação (UsageService::ultimoDebito no despacho)
    ) {}

    public static function cacheKey(string $jobId): string
    {
        return "heygen_job:{$jobId}";
    }

    public function handle(UsageService $usage): void
    {
        $this->putState([
            'status' => 'processing',
        ]);

        try {
            $res = EngineClient::make(900)->post('/v1/heygen/avatar', $this->payload);
        } catch (\Throwable $e) {
            Log::warning('GenerateApresentadorJob: exceção ao chamar engine', [
                'job_id' => $this->jobId,
                'tenant_id' => $this->tenantId,
                'error' => $e->getMessage(),
            ]);
            $this->failWithRefund($usage, 'Não foi possível gerar o vídeo do apresentador no momento. Seus créditos foram estornados.');

            return;
        }

        $url = $res->successful() ? trim((string) $res->json('url')) : '';
        if ($url === '') {
            Log::warning('GenerateApresentadorJob: engine não retornou URL', [
                'job_id' => $this->jobId,
                'tenant_id' => $this->tenantId,
                'status' => $res->status(),
            ]);
            $this->failWithRefund($usage, 'Não foi possível gerar o vídeo do apresentador. Seus créditos foram estornados.');

            return;
        }

        $savedDraftId = $this->salvarNaGaleria($url);

        $this->putState([
            'status' => 'done',
            'url' => $url,
            'draftId' => $savedDraftId,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('GenerateApresentadorJob falhou', [
            'job_id' => $this->jobId,
            'tenant_id' => $this->tenantId,
            'error' => $e->getMessage(),
        ]);
        $this->failWithRefund(app(UsageService::class), 'Não foi possível concluir a geração do apresentador. Seus créditos foram estornados.');
    }

    private function salvarNaGaleria(string $url): ?int
    {
        return DB::transaction(function () use ($url): ?int {
            $draft = null;
            if ($this->draftId !== null) {
                $draft = Draft::withoutGlobalScopes()
                    ->where('tenant_id', $this->tenantId)
                    ->lockForUpdate()
                    ->find($this->draftId);
            }

            if (! $draft) {
                $draft = Draft::withoutGlobalScopes()->create([
                    'tenant_id' => $this->tenantId,
                    'keyword' => 'Apresentador',
                    'status' => 'draft',
                    'media' => [],
                ]);
            }

            $item = [
                'id' => Draft::mediaId(),
                'kind' => 'video',
                'url' => $url,
                'style' => 'apresentador',
                'model' => $this->modelLabel,
                'platforms' => [],
            ];
            $media = array_merge($draft->media ?? [], [$item]);
            $draft->update(['media' => $media]);

            return (int) $draft->id;
        });
    }

    private function failWithRefund(UsageService $usage, string $message): void
    {
        $atual = Cache::get(self::cacheKey($this->jobId));
        $jaEstornado = $this->estornado || (is_array($atual) && ($atual['refunded'] ?? false) === true);

        if (! $jaEstornado && $this->creditCost > 0) {
            $tenant = Tenant::find($this->tenantId);
            if ($tenant) {
                $usage->refund($tenant, 'video', 1, $this->creditCost, $this->debitoId);
            }
            $this->estornado = true;
        }

        $this->putState([
            'status' => 'failed',
            'error' => $message,
            'refunded' => true,
        ]);
    }

    /**
     * @param  array<string,mixed>  $fields
     */
    private function putState(array $fields): void
    {
        Cache::put(
            self::cacheKey($this->jobId),
            array_merge([
                'tenant_id' => $this->tenantId,
                'user_id' => $this->userId,
                'updated_at' => now()->toIso8601String(),
            ], $fields),
            now()->addHours(2),
        );
    }
}
