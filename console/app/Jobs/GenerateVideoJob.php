<?php

namespace App\Jobs;

use App\Jobs\Concerns\CancelavelPeloUsuario;
use App\Jobs\Concerns\RetriesTransientEngineErrors;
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
use Illuminate\Support\Facades\Log;

/**
 * Gera vídeo de forma ASSÍNCRONA (worker de fila). A geração leva minutos (Kling/Veo) e,
 * feita no request, estourava o timeout do proxy → o front recebia resposta cortada e
 * mostrava "undefined". Aqui o worker (timeout 1300s) chama o engine e anexa a mídia ao
 * rascunho; o Studio já faz polling da galeria até o vídeo aparecer. Cota: reservada no
 * controller (reserve-then-consume) e ESTORNADA aqui se a geração falhar.
 */
class GenerateVideoJob implements ShouldQueue
{
    use CancelavelPeloUsuario;
    use Dispatchable, InteractsWithQueue, Queueable, RetriesTransientEngineErrors, SerializesModels;

    public int $timeout = 1300;

    // Retry idempotente: um blip/5xx transitório do provedor no meio de minutos de geração era
    // descartado (tries=1). Agora retenta com backoff; erro permanente (4xx) desiste na hora.
    public int $tries = 3;

    public function __construct(
        public int $draftId,
        public int $tenantId,
        public string $endpoint,   // '/v1/video' ou '/v1/veo'
        public array $payload,
        public string $usageKind,  // bucket de cota: 'video' ou 'veo'
        public int $weight,
        public string $style,
        public array $platforms = [],  // redes a que esta mídia se destina (vazio = todas)
        public ?int $costCredits = null, // custo em créditos do modelo escolhido (null = custo fixo por tipo)
        public string $mediaKind = 'video', // tipo do item na galeria: 'video' (default) | 'audio' (música)
        public int $effectCount = 0,        // F1: transições/efeitos cobrados no controller (estornados aqui em falha)
        public ?string $modelName = null,   // display_name do motor — vai pro item pra Galeria mostrar quem gerou
    ) {}

    /**
     * Corta o áudio na duração pedida (fade no fim) pelo ffmpeg-service. Qualquer falha devolve a
     * URL original: melhor a faixa inteira do que perder uma geração paga.
     */
    public static function cortarAudio(string $url, int $segundos): string
    {
        try {
            $res = \Illuminate\Support\Facades\Http::baseUrl(rtrim((string) config('services.ffmpeg.url'), '/'))
                ->withHeaders(['X-Service-Token' => (string) config('services.ffmpeg.token')])
                ->acceptJson()->timeout(240)
                ->post('/trim-audio', ['url' => $url, 'seconds' => $segundos]);
            $novo = $res->successful() ? trim((string) $res->json('url')) : '';
            if ($novo === '') {
                Log::warning('GenerateVideoJob: corte do áudio falhou', ['status' => $res->status(), 'body' => mb_substr($res->body(), 0, 200)]);
            }

            return $novo !== '' ? $novo : $url;
        } catch (\Throwable $e) {
            Log::warning('GenerateVideoJob: corte do áudio lançou', ['error' => $e->getMessage()]);

            return $url;
        }
    }

    /**
     * Acabamento do clipe no ffmpeg-service: títulos por código por cima (nítidos) e volume
     * normalizado. Falhou = fica o clipe original (o vídeo pago não se perde), com aviso no log.
     */
    public static function acabarClipe(string $url, ?array $titulos): string
    {
        try {
            $res = \Illuminate\Support\Facades\Http::baseUrl(rtrim((string) config('services.ffmpeg.url'), '/'))
                ->withHeaders(['X-Service-Token' => (string) config('services.ffmpeg.token')])
                ->acceptJson()->timeout(420)
                ->post('/finish-clip', array_filter(['url' => $url, 'titulos' => $titulos]));
            $novo = $res->successful() ? trim((string) $res->json('url')) : '';
            if ($novo === '') {
                Log::warning('GenerateVideoJob: acabamento do clipe falhou', ['status' => $res->status(), 'body' => mb_substr($res->body(), 0, 200)]);
            }

            return $novo !== '' ? $novo : $url;
        } catch (\Throwable $e) {
            Log::warning('GenerateVideoJob: acabamento do clipe lançou', ['error' => $e->getMessage()]);

            return $url;
        }
    }

    public function handle(UsageService $usage): void
    {
        $d = Draft::find($this->draftId);
        if (! $d) {
            $this->refund($usage);

            return;
        }

        // GIF sem imagem (2026-12-10): gera o QUADRO primeiro, com o modelo de imagem escolhido,
        // e anima esse quadro. Falhou o quadro = estorna e para, sem cair no texto→vídeo.
        $payload = $this->payload;
        if (isset($payload['_quadro'])) {
            $quadro = EngineClient::make(600)->post('/v1/image', $payload['_quadro'])->json('url');
            unset($payload['_quadro']);
            if (! is_string($quadro) || $quadro === '') {
                Log::warning('GenerateVideoJob: o quadro do GIF não saiu', ['draft' => $this->draftId]);
                $this->recordFailure('Não foi possível gerar o quadro inicial do vídeo.');
                $this->refund($usage);

                return;
            }
            $payload['imageUrl'] = $quadro;
        }

        // Duração pedida da MÚSICA: o motor não aceita duração, então o corte é feito depois
        // (fica fora do corpo mandado ao engine, igual ao `_quadro`).
        $cortarEm = (int) ($payload['_max_seconds'] ?? 0);
        unset($payload['_max_seconds']);
        // Acabamento do clipe (Motion): títulos por código + volume. Fora do corpo do engine.
        $acabar = is_array($payload['_acabar'] ?? null) ? $payload['_acabar'] : null;
        unset($payload['_acabar']);

        $res = EngineClient::make(1200)
            ->post($this->endpoint, $payload);

        $url = $this->engineUrlOrRetry($res, 'GenerateVideoJob', ['draft' => $this->draftId]);
        // Toda música passa pelo tratamento de volume (pico abaixo de 0 dB); com duração, corta.
        if ($url !== '' && $this->mediaKind === 'audio') {
            $url = self::cortarAudio($url, max(0, $cortarEm));
        }
        if ($url !== '' && $acabar !== null) {
            $url = self::acabarClipe($url, is_array($acabar['titulos'] ?? null) ? $acabar['titulos'] : null);
        }
        if ($url === '') {
            $this->recordFailure('Não foi possível gerar o vídeo. Seus créditos foram estornados.');
            $this->refund($usage);

            return;
        }

        // Cancelado enquanto gerava: o clipe chegou, mas o usuário desistiu. Não entra na galeria e a cota volta.
        if ($this->canceladaPeloUsuario()) {
            $this->refund($usage);

            return;
        }

        // Anexa a mídia à galeria do rascunho (mesmo formato do attach síncrono). mediaKind = 'video'
        // por padrão; 'audio' para música (a galeria renderiza com <audio controls>).
        $item = ['id' => Draft::mediaId(), 'kind' => $this->mediaKind, 'url' => $url, 'style' => $this->style, 'platforms' => array_values($this->platforms)];
        // Quem gerou: a imagem já gravava (GenerateImageJob); o vídeo saía sem, e a Galeria ficava
        // sem a etiqueta do motor justamente no item mais caro.
        if ($this->modelName !== null && $this->modelName !== '') {
            $item['model'] = $this->modelName;
        }
        // Ficha técnica (tamanho, proporção, duração, fps, peso) medida no ffmpeg-service. Best-effort:
        // serviço fora do ar = item entra sem ficha, nunca derruba a geração que já deu certo.
        $item += Draft::probeMeta($url);
        $d->update(['media' => array_merge($d->media ?? [], [$item])]);
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('GenerateVideoJob falhou', ['draft' => $this->draftId, 'error' => $e->getMessage()]);
        $this->recordFailure('A geração do vídeo falhou. Seus créditos foram estornados.');
        $this->refund(app(UsageService::class));
    }

    private function recordFailure(string $msg): void
    {
        Cache::put(
            "draft:media_err:{$this->draftId}",
            ['at' => now()->getTimestampMs(), 'kind' => 'video', 'message' => $msg],
            now()->addHours(4)
        );
    }

    private function refund(UsageService $usage): void
    {
        $t = Tenant::find($this->tenantId);
        if ($t) {
            $usage->refund($t, $this->usageKind, $this->weight, $this->costCredits);
            if ($this->effectCount > 0) {
                $usage->refund($t, 'effect', $this->effectCount); // transições cobradas junto da montagem
            }
        }
    }
}
