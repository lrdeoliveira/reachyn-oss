<?php

namespace App\Jobs;

use App\Models\Draft;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Refaz SÓ o acabamento (corte da música / títulos + volume) de um item de galeria que ficou com
 * `pendente`, partindo do ORIGINAL já salvo. NÃO chama o motor de geração, NÃO debita e NÃO estorna:
 * a geração já foi paga e o ffmpeg-service não cobra. Falhou de novo = o original e o aviso ficam.
 * A trava (`chave()`) é posta pelo controller e solta aqui no fim (ou em failed()).
 */
class RefazerAcabamentoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = GenerateVideoJob::TIMEOUT_AUDIO + GenerateVideoJob::TIMEOUT_ACABAMENTO + GenerateVideoJob::MARGEM;

    public function __construct(public int $draftId, public string $mediaId) {}

    public static function chave(int $draftId, string $mediaId): string
    {
        return "acabamento:refazer:{$draftId}:{$mediaId}";
    }

    public static function emAndamento(int $draftId, string $mediaId): bool
    {
        return Cache::has(self::chave($draftId, $mediaId));
    }

    public function handle(): void
    {
        try {
            $this->refazer();
        } finally {
            Cache::forget(self::chave($this->draftId, $this->mediaId));
        }
    }

    private function refazer(): void
    {
        $item = collect(Draft::withoutGlobalScopes()->find($this->draftId)?->media ?? [])
            ->first(fn ($m) => is_array($m) && (string) ($m['id'] ?? '') === $this->mediaId);
        $pendentes = is_array($item) && is_array($item['pendente'] ?? null) ? array_values($item['pendente']) : [];
        if ($pendentes === []) {
            return; // sumiu ou já foi concluído
        }

        $original = (string) ($item['original'] ?? $item['url'] ?? '');
        $url = $original;
        $falhas = [];
        $inicio = now()->getTimestamp();

        if (in_array('audio', $pendentes, true)) {
            $novo = GenerateVideoJob::postarFfmpeg('/trim-audio', ['url' => $url, 'seconds' => max(0, (int) ($item['max_seconds'] ?? 0))], GenerateVideoJob::TIMEOUT_AUDIO, 'corte do áudio (refazer)');
            $novo === null ? $falhas[] = 'audio' : $url = $novo;
        }
        if (in_array('acabamento', $pendentes, true)) {
            $titulos = is_array($item['acabar_titulos'] ?? null) ? $item['acabar_titulos'] : null;
            $novo = GenerateVideoJob::postarFfmpeg('/finish-clip', array_filter(['url' => $url, 'titulos' => $titulos]), GenerateVideoJob::TIMEOUT_ACABAMENTO, 'acabamento do clipe (refazer)');
            $novo === null ? $falhas[] = 'acabamento' : $url = $novo;
        }
        // Etapas desconhecidas (ex.: 'quadro') não têm o que refazer aqui: continuam pendentes.
        foreach ($pendentes as $e) {
            if (! in_array($e, ['audio', 'acabamento'], true)) {
                $falhas[] = $e;
            }
        }
        $gasto = now()->getTimestamp() - $inicio;
        $meta = $falhas === [] ? Draft::probeMeta($url) : [];

        Draft::mudar($this->draftId, function (Draft $x) use ($url, $falhas, $meta, $original, $gasto) {
            return ['media' => array_values(array_map(function ($m) use ($url, $falhas, $meta, $original, $gasto) {
                if (! is_array($m) || (string) ($m['id'] ?? '') !== $this->mediaId) {
                    return $m;
                }
                $m['tempos'] = array_merge((array) ($m['tempos'] ?? []), ['acabamento_s' => (int) ($m['tempos']['acabamento_s'] ?? 0) + $gasto]);
                if ($falhas === []) {
                    $m['url'] = $url;
                    unset($m['pendente'], $m['aviso'], $m['original'], $m['acabar_titulos'], $m['max_seconds']);
                    $m += $meta;
                } else {
                    $m['url'] = $original;
                    $m['pendente'] = $falhas;
                    $m['aviso'] = 'O acabamento ('.implode(' e ', $falhas).') não terminou de novo; a mídia original foi mantida.';
                }

                return $m;
            }, $x->media ?? []))];
        });
        Log::info('RefazerAcabamentoJob', ['draft' => $this->draftId, 'media' => $this->mediaId, 'pendencias' => $falhas, 'acabamento_s' => $gasto]);
    }

    public function failed(\Throwable $e): void
    {
        Cache::forget(self::chave($this->draftId, $this->mediaId));
        Log::warning('RefazerAcabamentoJob falhou', ['draft' => $this->draftId, 'media' => $this->mediaId, 'error' => $e->getMessage()]);
    }
}
