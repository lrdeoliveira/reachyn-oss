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
 * Executa dublagem com lip sync de forma assíncrona no engine, salva o vídeo dublado
 * na galeria do rascunho e atualiza o estado (url, srtUrl, vttUrl) em cache por tenant.
 */
class TranslateVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1000;

    /** Uma tentativa: cada dublagem consome créditos reais. */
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
        public ?int $debitoId = null, // débito individual desta operação (UsageService::ultimoDebito no despacho)
    ) {}

    public static function cacheKey(string $jobId): string
    {
        return "heygen_translate:{$jobId}";
    }

    public function handle(UsageService $usage): void
    {
        $this->putState([
            'status' => 'processing',
        ]);

        try {
            $res = EngineClient::make(900)->post('/v1/heygen/translate', $this->payload);
        } catch (\Throwable $e) {
            Log::warning('TranslateVideoJob: exceção ao chamar engine', [
                'job_id' => $this->jobId,
                'tenant_id' => $this->tenantId,
                'error' => $e->getMessage(),
            ]);
            $this->failWithRefund($usage, 'Não foi possível dublar o vídeo no momento. Seus créditos foram estornados.');

            return;
        }

        $url = $res->successful() ? trim((string) $res->json('url')) : '';
        if ($url === '') {
            Log::warning('TranslateVideoJob: engine não retornou URL', [
                'job_id' => $this->jobId,
                'tenant_id' => $this->tenantId,
                'status' => $res->status(),
            ]);
            $this->failWithRefund($usage, 'Não foi possível concluir a dublagem do vídeo. Seus créditos foram estornados.');

            return;
        }

        $srtUrl = $this->optionalString($res->json('srtUrl') ?? $res->json('srt_url'));
        $vttUrl = $this->optionalString($res->json('vttUrl') ?? $res->json('vtt_url'));

        $savedDraftId = $this->salvarNaGaleria($url, $srtUrl, $vttUrl);

        $this->putState([
            'status' => 'done',
            'url' => $url,
            'srtUrl' => $srtUrl,
            'vttUrl' => $vttUrl,
            'draftId' => $savedDraftId,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('TranslateVideoJob falhou', [
            'job_id' => $this->jobId,
            'tenant_id' => $this->tenantId,
            'error' => $e->getMessage(),
        ]);
        $this->failWithRefund(app(UsageService::class), 'Não foi possível concluir a dublagem do vídeo. Seus créditos foram estornados.');
    }

    private function salvarNaGaleria(string $url, ?string $srtUrl, ?string $vttUrl): ?int
    {
        return DB::transaction(function () use ($url, $srtUrl, $vttUrl): ?int {
            $draft = null;
            if ($this->draftId !== null) {
                $draft = Draft::withoutGlobalScopes()
                    ->where('tenant_id', $this->tenantId)
                    ->lockForUpdate()
                    ->find($this->draftId);
            }

            if (! $draft) {
                $titulo = trim((string) ($this->payload['title'] ?? ''));
                $idioma = trim((string) ($this->payload['outputLanguage'] ?? ''));
                $keyword = $titulo !== '' ? $titulo : ($idioma !== '' ? "Dublagem ({$idioma})" : 'Dublagem');

                $draft = Draft::withoutGlobalScopes()->create([
                    'tenant_id' => $this->tenantId,
                    'keyword' => $keyword,
                    'status' => 'draft',
                    'media' => [],
                ]);
            }

            $item = [
                'id' => Draft::mediaId(),
                'kind' => 'video',
                'url' => $url,
                'style' => 'dublagem',
                'model' => 'Dublagem com Lip Sync',
                'platforms' => [],
            ];
            if ($srtUrl !== null) {
                $item['srt_url'] = $srtUrl;
            }
            if ($vttUrl !== null) {
                $item['vtt_url'] = $vttUrl;
            }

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

    private function optionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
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
