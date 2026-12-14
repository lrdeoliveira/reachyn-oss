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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Gera vídeo de forma ASSÍNCRONA (worker de fila). A geração leva minutos (Kling/Veo) e,
 * feita no request, estourava o timeout do proxy → o front recebia resposta cortada e
 * mostrava "undefined". Aqui o worker (timeout calculado por etapas, até 2400s) chama o engine e anexa a mídia ao
 * rascunho; o Studio já faz polling da galeria até o vídeo aparecer. Cota: reservada no
 * controller (reserve-then-consume) e ESTORNADA aqui se a geração falhar.
 */
class GenerateVideoJob implements ShouldQueue
{
    use CancelavelPeloUsuario;
    use Dispatchable, InteractsWithQueue, Queueable, RetriesTransientEngineErrors, SerializesModels;

    // Teto do job. É RECALCULADO no construtor pelas etapas que esta geração realmente tem
    // (ver orcamento()); 1300 é só o piso. O retry_after da fila e o --timeout dos workers têm
    // de ficar acima de TIMEOUT_MAX (config/queue.php e docker-compose*.yml).
    public int $timeout = 1300;

    // Retry idempotente: um blip/5xx transitório do provedor no meio de minutos de geração era
    // descartado (tries=1). Agora retenta com backoff; erro permanente (4xx) desiste na hora.
    public int $tries = 3;

    /** Tetos por etapa (s). Os mesmos números das chamadas HTTP abaixo. */
    public const TIMEOUT_QUADRO = 600;      // GIF sem imagem: quadro inicial no /v1/image

    public const TIMEOUT_PRINCIPAL = 1200;  // chamada cara ao engine

    public const TIMEOUT_AUDIO = 240;       // corte/volume da música

    public const TIMEOUT_ACABAMENTO = 420;  // títulos + volume do clipe

    public const MARGEM = 60;               // sobra pro anexo, a ficha técnica e o fim limpo

    /** Teto absoluto do job. queue.php:retry_after e o --timeout dos workers ficam ACIMA disto. */
    public const TIMEOUT_MAX = 2400;

    /** Identifica ESTA operação (cobrança única + recuperação do original em nova tentativa). */
    public string $opId;

    /** Quando entrou na fila (epoch s), pra medir a espera. */
    public int $enfileiradoEm;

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
        public ?int $debitoId = null,       // débito individual da geração (UsageService::ultimoDebito no despacho)
        public ?int $debitoEfeito = null,   // débito individual dos efeitos cobrados junto da montagem
    ) {
        $this->opId = bin2hex(random_bytes(8));
        $this->enfileiradoEm = now()->getTimestamp();
        $this->timeout = self::orcamento($payload, $mediaKind);
    }

    /**
     * Teto do job = soma das etapas que ESTA geração vai ter + margem, limitado a TIMEOUT_MAX.
     * Antes eram 1300 s fixos: imagem (300 s) + vídeo (1050 s) já estourava, e o GIF com quadro
     * podia somar até 1800 s. Vídeo simples: 1260 s (piso 1300); GIF com quadro: 1860 s;
     * com tudo (quadro + música + acabamento): corta em 2400 s e as etapas finais se ajustam
     * ao que sobrar (ver orcamentoRestante()).
     */
    public static function orcamento(array $payload, string $mediaKind): int
    {
        $total = self::TIMEOUT_PRINCIPAL + self::MARGEM;
        if (isset($payload['_quadro'])) {
            $total += self::TIMEOUT_QUADRO;
        }
        if ($mediaKind === 'audio') {
            $total += self::TIMEOUT_AUDIO;
        }
        if (is_array($payload['_acabar'] ?? null)) {
            $total += self::TIMEOUT_ACABAMENTO;
        }

        return min(self::TIMEOUT_MAX, max(1300, $total));
    }

    /**
     * Corta o áudio na duração pedida (fade no fim) pelo ffmpeg-service. Qualquer falha devolve a
     * URL original: melhor a faixa inteira do que perder uma geração paga.
     */
    public static function cortarAudio(string $url, int $segundos, int $timeout = self::TIMEOUT_AUDIO): string
    {
        return self::postarFfmpeg('/trim-audio', ['url' => $url, 'seconds' => $segundos], $timeout, 'corte do áudio') ?? $url;
    }

    /**
     * Acabamento do clipe no ffmpeg-service: títulos por código por cima (nítidos) e volume
     * normalizado. Falhou = fica o clipe original (o vídeo pago não se perde), com aviso no log.
     */
    public static function acabarClipe(string $url, ?array $titulos, int $timeout = self::TIMEOUT_ACABAMENTO): string
    {
        return self::postarFfmpeg('/finish-clip', array_filter(['url' => $url, 'titulos' => $titulos]), $timeout, 'acabamento do clipe') ?? $url;
    }

    /** POST no ffmpeg-service; devolve a URL nova ou null se falhou (nunca lança). */
    public static function postarFfmpeg(string $rota, array $corpo, int $timeout, string $rotulo): ?string
    {
        try {
            $res = Http::baseUrl(rtrim((string) config('services.ffmpeg.url'), '/'))
                ->withHeaders(['X-Service-Token' => (string) config('services.ffmpeg.token')])
                ->acceptJson()->timeout(max(5, $timeout))
                ->post($rota, $corpo);
            $novo = $res->successful() ? trim((string) $res->json('url')) : '';
            if ($novo === '') {
                Log::warning("GenerateVideoJob: {$rotulo} falhou", ['status' => $res->status(), 'body' => mb_substr($res->body(), 0, 200)]);

                return null;
            }

            return $novo;
        } catch (\Throwable $e) {
            Log::warning("GenerateVideoJob: {$rotulo} lançou", ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** Segundos que ainda cabem no teto do job (já descontada a margem) desde $inicio. */
    private function orcamentoRestante(int $inicio): int
    {
        return $this->timeout - self::MARGEM - (now()->getTimestamp() - $inicio);
    }

    public function handle(UsageService $usage): void
    {
        $inicio = now()->getTimestamp();
        $espera = max(0, $inicio - $this->enfileiradoEm);

        $d = Draft::find($this->draftId);
        if (! $d) {
            $this->refund($usage);

            return;
        }

        // NOVA TENTATIVA com a saída original já gravada: NÃO chama o motor de novo (já foi pago);
        // só refaz o que faltou do acabamento.
        $original = Cache::get($this->chaveOriginal());
        $gravado = $this->itemGravado($d);
        if ($gravado !== null) {
            if (empty($gravado['pendente'])) {
                return; // já concluída por uma tentativa anterior
            }
            $this->finalizar((string) ($gravado['original'] ?? $gravado['url']), $gravado['tempos'] ?? [], $inicio);

            return;
        }

        $tempos = ['espera_s' => $espera];
        $palavras = is_string($original) ? (array) Cache::get($this->chaveOriginal().':palavras', []) : [];

        // GIF sem imagem (2026-12-10): gera o QUADRO primeiro, com o modelo de imagem escolhido,
        // e anima esse quadro. Falhou o quadro = estorna e para, sem cair no texto→vídeo.
        $payload = $this->payload;
        $url = is_string($original) ? $original : '';
        if ($url === '') {
            if (isset($payload['_quadro'])) {
                $t = now()->getTimestamp();
                $quadro = EngineClient::make(self::TIMEOUT_QUADRO)->post('/v1/image', $payload['_quadro'])->json('url');
                $tempos['quadro_s'] = now()->getTimestamp() - $t;
                unset($payload['_quadro']);
                if (! is_string($quadro) || $quadro === '') {
                    Log::warning('GenerateVideoJob: o quadro do GIF não saiu', ['draft' => $this->draftId]);
                    $this->recordFailure('Não foi possível gerar o quadro inicial do vídeo.');
                    $this->refund($usage);

                    return;
                }
                $payload['imageUrl'] = $quadro;
            }

            // Pós-processamento (música/acabamento) lê o payload ORIGINAL do job em finalizar();
            // aqui só tira os campos que o engine não conhece.
            unset($payload['_max_seconds'], $payload['_acabar'], $payload['_quadro']);

            $t = now()->getTimestamp();
            $res = EngineClient::make(self::TIMEOUT_PRINCIPAL)->post($this->endpoint, $payload);
            $url = $this->engineUrlOrRetry($res, 'GenerateVideoJob', ['draft' => $this->draftId]);
            $tempos['geracao_s'] = now()->getTimestamp() - $t;
            // Tempo de cada palavra cantada (só o Eleven Music informa): fica no item pra legenda futura.
            $palavras = self::palavrasDaMusica($res->json('words'));
            if ($url !== '' && $palavras !== []) {
                Cache::put($this->chaveOriginal().':palavras', $palavras, now()->addDays(2));
            }
            if ($url === '') {
                $this->recordFailure('Não foi possível gerar o vídeo. Seus créditos foram estornados.');
                $this->refund($usage);

                return;
            }
            // A saída paga fica guardada já: se o worker morrer daqui em diante, a nova tentativa
            // não regenera o arquivo.
            Cache::put($this->chaveOriginal(), $url, now()->addDays(2));
        }

        // Cancelado enquanto gerava: o clipe chegou, mas o usuário desistiu. Não entra na galeria e a cota volta.
        if ($this->canceladaPeloUsuario()) {
            $this->refund($usage);

            return;
        }

        // Persiste a ORIGINAL na galeria ANTES do pós-processamento (mesmo formato do attach
        // síncrono). mediaKind = 'video' por padrão; 'audio' para música.
        $pendentes = $this->etapasDeAcabamento();
        $item = ['id' => Draft::mediaId(), 'kind' => $this->mediaKind, 'url' => $url, 'style' => $this->style, 'platforms' => array_values($this->platforms), 'op' => $this->opId];
        // Quem gerou: a imagem já gravava (GenerateImageJob); o vídeo saía sem, e a Galeria ficava
        // sem a etiqueta do motor justamente no item mais caro.
        if ($this->modelName !== null && $this->modelName !== '') {
            $item['model'] = $this->modelName;
        }
        $item['tempos'] = $tempos;
        if ($this->mediaKind === 'audio' && $palavras !== []) {
            // A letra pedida acompanha as palavras cantadas: o alinhamento/legenda lê os dois do item.
            $item['words'] = $palavras;
            $item['letra'] = mb_substr(trim((string) ($this->payload['lyrics'] ?? '')), 0, 5000);
        }
        if ($pendentes !== []) {
            $item['original'] = $url;
            $item['pendente'] = $pendentes;
            // Guarda o que o acabamento precisa pra ser refeito DEPOIS, sem o payload do job
            // (RefazerAcabamentoJob / POST /api/studio/media/refazer-acabamento).
            if (is_array($this->payload['_acabar'] ?? null)) {
                $item['acabar_titulos'] = is_array($this->payload['_acabar']['titulos'] ?? null) ? $this->payload['_acabar']['titulos'] : null;
            }
            if ($this->mediaKind === 'audio') {
                $item['max_seconds'] = max(0, (int) ($this->payload['_max_seconds'] ?? 0));
            }
        } else {
            // Ficha técnica (tamanho, proporção, duração, fps, peso) medida no ffmpeg-service. Best-effort:
            // serviço fora do ar = item entra sem ficha, nunca derruba a geração que já deu certo.
            $item += Draft::probeMeta($url);
        }
        // Sobre a galeria atual: o rascunho foi lido antes da geração (minutos), e outros jobs
        // anexam mídia nesse tempo.
        Draft::anexarMidia($d->id, $item);

        if ($pendentes !== []) {
            $this->finalizar($url, $tempos, $inicio);
        } else {
            $this->logTempos($tempos);
        }
    }

    /**
     * Palavras cantadas devolvidas pelo engine [{word,start,end}] (segundos), saneadas.
     *
     * @return list<array{word:string,start:float,end:float}>
     */
    public static function palavrasDaMusica(mixed $bruto): array
    {
        $out = [];
        foreach (is_array($bruto) ? $bruto : [] as $w) {
            if (is_array($w) && is_string($w['word'] ?? null) && is_numeric($w['start'] ?? null) && is_numeric($w['end'] ?? null)) {
                $out[] = ['word' => mb_substr($w['word'], 0, 80), 'start' => round((float) $w['start'], 3), 'end' => round((float) $w['end'], 3)];
            }
        }

        return array_slice($out, 0, 2000);
    }

    /** @return list<string> etapas de acabamento que esta geração pede */
    private function etapasDeAcabamento(): array
    {
        $e = [];
        if ($this->mediaKind === 'audio') {
            $e[] = 'audio';
        }
        if (is_array($this->payload['_acabar'] ?? null)) {
            $e[] = 'acabamento';
        }

        return $e;
    }

    /**
     * Acabamento sobre a ORIGINAL já gravada. Falha/estouro = a original fica, o item ganha
     * `pendente` + `aviso`, e nada é regenerado nem estornado.
     *
     * @param  array<string,int>  $tempos
     */
    private function finalizar(string $original, array $tempos, int $inicio): void
    {
        $t = now()->getTimestamp();
        $url = $original;
        $falhas = [];

        if ($this->mediaKind === 'audio') {
            $resta = $this->orcamentoRestante($inicio);
            $novo = $resta >= 15
                ? self::postarFfmpeg('/trim-audio', ['url' => $url, 'seconds' => max(0, (int) ($this->payload['_max_seconds'] ?? 0))], min(self::TIMEOUT_AUDIO, $resta), 'corte do áudio')
                : null;
            $novo === null ? $falhas[] = 'audio' : $url = $novo;
        }
        $acabar = is_array($this->payload['_acabar'] ?? null) ? $this->payload['_acabar'] : null;
        if ($acabar !== null) {
            $resta = $this->orcamentoRestante($inicio);
            $titulos = is_array($acabar['titulos'] ?? null) ? $acabar['titulos'] : null;
            $novo = $resta >= 15
                ? self::postarFfmpeg('/finish-clip', array_filter(['url' => $url, 'titulos' => $titulos]), min(self::TIMEOUT_ACABAMENTO, $resta), 'acabamento do clipe')
                : null;
            $novo === null ? $falhas[] = 'acabamento' : $url = $novo;
        }
        $tempos['acabamento_s'] = ($tempos['acabamento_s'] ?? 0) + (now()->getTimestamp() - $t);

        $meta = $falhas === [] ? Draft::probeMeta($url) : [];
        Draft::mudar($this->draftId, function (Draft $x) use ($url, $falhas, $tempos, $meta, $original) {
            $media = array_map(function ($m) use ($url, $falhas, $tempos, $meta, $original) {
                if (($m['op'] ?? null) !== $this->opId) {
                    return $m;
                }
                $m['url'] = $url;
                $m['tempos'] = $tempos;
                if ($falhas === []) {
                    unset($m['pendente'], $m['aviso'], $m['original'], $m['acabar_titulos'], $m['max_seconds']);
                    $m += $meta;
                } else {
                    $m['url'] = $original;
                    $m['pendente'] = $falhas;
                    $m['aviso'] = 'O acabamento ('.implode(' e ', $falhas).') não terminou; a mídia original foi mantida.';
                }

                return $m;
            }, $x->media ?? []);

            return ['media' => array_values($media)];
        });
        $this->logTempos($tempos, $falhas);
    }

    /** @param  array<string,int>  $tempos */
    private function logTempos(array $tempos, array $pendencias = []): void
    {
        Log::info('GenerateVideoJob: tempos por etapa', ['draft' => $this->draftId, 'op' => $this->opId, 'endpoint' => $this->endpoint, 'pendencias' => $pendencias] + $tempos);
    }

    private function chaveOriginal(): string
    {
        return "video:original:{$this->opId}";
    }

    /** Item desta operação já gravado na galeria do rascunho (tentativa anterior). */
    private function itemGravado(?Draft $d): ?array
    {
        foreach (($d?->media ?? []) as $m) {
            if (is_array($m) && ($m['op'] ?? null) === $this->opId) {
                return $m;
            }
        }

        return null;
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('GenerateVideoJob falhou', ['draft' => $this->draftId, 'error' => $e->getMessage()]);
        // A saída paga JÁ está na galeria (estourou/morreu no acabamento): a mídia fica, sem
        // estorno e sem erro de geração; só marca a pendência.
        $gravado = $this->itemGravado(Draft::find($this->draftId));
        if ($gravado !== null) {
            if (empty($gravado['pendente'])) {
                return;
            }
            Draft::mudar($this->draftId, fn (Draft $x) => ['media' => array_values(array_map(function ($m) {
                if (($m['op'] ?? null) === $this->opId && empty($m['aviso'])) {
                    $m['aviso'] = 'O acabamento não terminou; a mídia original foi mantida.';
                }

                return $m;
            }, $x->media ?? []))]);

            return;
        }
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
        // UM estorno por operação, mesmo com retry + failed() no mesmo job.
        if (! Cache::add("video:estorno:{$this->opId}", 1, now()->addDays(2))) {
            return;
        }
        $t = Tenant::find($this->tenantId);
        if ($t) {
            $usage->refund($t, $this->usageKind, $this->weight, $this->costCredits, $this->debitoId);
            if ($this->effectCount > 0) {
                $usage->refund($t, 'effect', $this->effectCount, null, $this->debitoEfeito); // transições cobradas junto da montagem
            }
        }
    }
}
