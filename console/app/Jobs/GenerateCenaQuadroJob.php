<?php

namespace App\Jobs;

use App\Jobs\Concerns\CancelavelPeloUsuario;
use App\Jobs\Concerns\RetriesTransientEngineErrors;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Tenant;
use App\Services\UsageService;
use App\Support\EngineClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 🖼️ Gera o QUADRO de uma cena do storyboard (aba Vídeo) FORA do processo web e o grava em
 * `story.vox.beats[i].frame_url`. Primeiro passo do gerador único de cena (ver CenaController).
 *
 * Quadro novo SEMPRE derruba a aprovação e o clipe daquela cena (o clipe nasceu de outro quadro).
 *
 * 🎞️ PAR DE QUADROS (genérico): quando `$fim` vem preenchido, a cena tem quadro INICIAL e FINAL. O
 * inicial sai de `$payload` (ou é `$inicialUrl`, reaproveitado do final da cena anterior quando a
 * continuidade está ligada — aí não se gera imagem extra); o final sai de `$fim` com o inicial como
 * referência adicional, pra manter cenário e personagem. É TUDO OU NADA: se o final falha, nada é
 * gravado e as imagens reservadas (1 ou 2) são estornadas.
 *
 * Modo LOTE ("Gerar tudo"): `$animar` traz o plano do clipe já reservado. Ao gravar o quadro o job
 * o APROVA (a aprovação é da ação de lote, que o cliente pediu explicitamente) e dispara a mesma
 * animação do cena a cena — nenhuma lógica própria de lote.
 *
 * 🔗 CADEIA (continuidade ligada no lote): o inicial da cena N+1 é o final da N, então as cenas
 * dependentes não podem rodar em paralelo. `$depois` carrega os jobs seguintes (em ordem); ao
 * terminar, este job dispara o próximo com `inicialUrl` = o final que acabou de gerar. Se este job
 * desiste, estorna e libera TODOS os da fila de espera — nenhum fica reservado e travado.
 */
class GenerateCenaQuadroJob implements ShouldQueue
{
    use CancelavelPeloUsuario;
    use Dispatchable, InteractsWithQueue, Queueable, RetriesTransientEngineErrors, SerializesModels;

    // Até duas imagens (~1-9 min cada no estúdio local) numa passada.
    public int $timeout = 1300;

    // Retry idempotente: o quadro é gravado sob lock e o attach à galeria é dedup por URL.
    public int $tries = 3;

    /**
     * @param  array|null  $fim  {payload, refs_extra[], refs_max} — o quadro FINAL (genérico com par)
     * @param  int  $imagens  quantas imagens foram RESERVADAS na cota (1 ou 2) — o estorno devolve todas
     * @param  array<int,array<string,mixed>>  $depois  jobs seguintes da cadeia (argumentos nomeados do construtor)
     */
    public function __construct(
        public int $draftId,
        public int $tenantId,
        public int $index,
        public string $endpoint,    // /v1/voximage (colagem) ou /v1/image (genérico)
        public array $payload,
        public ?string $modelSlug = null,
        public ?int $costCredits = null,   // custo de UMA imagem
        public ?array $animar = null,      // plano do clipe (lote): {endpoint,payload,cost,style}
        public ?array $fim = null,
        public ?string $inicialUrl = null, // início reaproveitado (continua da cena anterior)
        public int $imagens = 1,
        public array $depois = [],
        public bool $encadeado = false,    // o início desta cena é o final da anterior
        public ?int $debitoQuadro = null,  // débito individual das imagens desta cena (C6); o do clipe vai em animar['debito']
    ) {}

    public function handle(): void
    {
        if (! Draft::find($this->draftId)) {
            $this->refund();

            return;
        }

        // ── INICIAL ──
        $urlB = '';
        if ($this->encadeado || ($this->inicialUrl ?? '') !== '') {
            $url = trim((string) $this->inicialUrl);
            if ($url === '') { // cadeia sem o final da anterior: não há de onde partir
                $this->refund();

                return;
            }
        } else {
            [$url, $urlB] = $this->gerar($this->payload);
            if ($url === '') {
                $this->refund();

                return;
            }
        }

        // ── FINAL (par de quadros) ──
        $urlFim = '';
        if ($this->fim !== null) {
            $p = (array) ($this->fim['payload'] ?? []);
            // O inicial vai PRIMEIRO nas referências: é ele que segura cenário e personagem do final.
            $refs = array_values(array_unique(array_filter([$url, ...(array) ($this->fim['refs_extra'] ?? [])])));
            $refs = array_slice($refs, 0, max(1, (int) ($this->fim['refs_max'] ?? 1)));
            $p['imageUrl'] = $refs[0];
            $p['imageUrls'] = $refs;
            $p['anchorIdentity'] = true;
            [$urlFim] = $this->gerar($p);
            if ($urlFim === '') {
                $this->refund(); // tudo ou nada

                return;
            }
        }

        $lote = $this->animar !== null;
        DB::transaction(function () use ($url, $urlB, $urlFim, $lote) {
            $d = Draft::lockForUpdate()->find($this->draftId);
            if (! $d) {
                return;
            }
            $upd = [];
            $story = is_array($d->story) ? $d->story : [];
            if (isset($story['vox']['beats'][$this->index])) {
                $b = $story['vox']['beats'][$this->index];
                unset($b['clip_url']);
                $b['frame_url'] = $url;
                // 2ª arte do Vox: vem junto com o quadro; quadro novo sem ela derruba a antiga.
                if ($urlB !== '') {
                    $b['frame_b_url'] = $urlB;
                } else {
                    unset($b['frame_b_url']);
                }
                if ($urlFim !== '') {
                    $b['frame_fim_url'] = $urlFim;
                } else {
                    unset($b['frame_fim_url']);
                }
                if ($this->encadeado || ($this->inicialUrl ?? '') !== '') {
                    $b['frame_encadeado'] = true;
                } else {
                    unset($b['frame_encadeado']);
                }
                $b['frame_ok'] = $lote;
                if ($lote) {
                    $b['pendente'] = ['tipo' => 'clip', 'em' => time()];
                } else {
                    unset($b['pendente']);
                }
                $story['vox']['beats'][$this->index] = $b;

                // 🔗 O início da cena seguinte (se ela continua desta) é o final que acabou de mudar:
                // ressincroniza, e a aprovação/clipe dela caem (o quadro final dela nasceu do início antigo).
                // Cena seguinte que está em geração agora (cadeia do lote) é a própria cadeia que a refaz.
                $prox = $story['vox']['beats'][$this->index + 1] ?? null;
                if ($urlFim !== '' && is_array($prox) && ! empty($prox['frame_encadeado']) && empty($prox['pendente'])) {
                    $prox['frame_url'] = $urlFim;
                    $prox['frame_ok'] = false;
                    unset($prox['clip_url']);
                    $story['vox']['beats'][$this->index + 1] = $prox;
                }
                $upd['story'] = $story;
            }
            $media = $d->media ?? [];
            // O inicial reaproveitado já está na galeria (era o final da cena anterior).
            $novas = array_filter([$this->encadeado || ($this->inicialUrl ?? '') !== '' ? null : $url, $urlB, $urlFim]);
            foreach ($novas as $u) {
                if (! collect($media)->contains(fn ($m) => ($m['url'] ?? null) === $u)) {
                    $media[] = array_merge(
                        ['id' => Draft::mediaId(), 'kind' => 'image', 'url' => $u, 'style' => 'roteiro', 'platforms' => [], 'scene' => $this->index + 1],
                        Draft::modelStamp($this->modelSlug ? GenModel::where('slug', $this->modelSlug)->first() : null),
                        Draft::imageMeta($u),
                    );
                    $upd['media'] = $media;
                }
            }
            if ($upd !== []) {
                $d->update($upd);
            }
        });

        if ($lote) {
            $c = $this->animar;
            $p = (array) $c['payload'];
            if (($c['endpoint'] ?? '') === '/v1/voxscene') {
                $p['image_url'] = $url;
            } elseif (($c['endpoint'] ?? '') === '/v1/filmclip') {
                // clipe do PAR: parte do inicial e termina no final.
                $p['imageUrl'] = $url;
                $p['endImageUrl'] = $urlFim;
            } else {
                $p['imageUrl'] = $url;
                $p['imageUrls'] = [$url];
            }
            GenerateVoxSceneJob::dispatch($this->draftId, $this->tenantId, $this->index, $p, 'video', 1, $c['cost'] ?? null, (string) $c['endpoint'], (string) ($c['style'] ?? 'vox'), isset($c['debito']) ? (int) $c['debito'] : null);
        }

        // 🔗 Próxima cena da cadeia: parte do final que esta acabou de gerar.
        if ($this->depois !== [] && $urlFim !== '') {
            $prox = $this->depois[0];
            $prox['inicialUrl'] = $urlFim;
            $prox['depois'] = array_slice($this->depois, 1);
            $this->renovarMarca((int) $prox['index']);
            self::dispatch(...$prox);
        } elseif ($this->depois !== []) {
            $this->abandonarFila(); // sem final não há continuidade: não deixa a fila reservada e travada
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('GenerateCenaQuadroJob falhou', ['draft' => $this->draftId, 'index' => $this->index, 'error' => $e->getMessage()]);
        $this->refund();
    }

    /** Gera UMA imagem e devolve [url, url_b]. '' = desistir (4xx/última tentativa); transitório lança (retry). */
    private function gerar(array $payload): array
    {
        $res = $this->endpoint === '/v1/image'
            ? EngineClient::paraGeracao($payload, 540)->post($this->endpoint, $payload)
            : EngineClient::make(420)->post($this->endpoint, $payload);
        $url = $this->engineUrlOrRetry($res, 'GenerateCenaQuadroJob', ['draft' => $this->draftId, 'index' => $this->index]);

        return [$url, $res->successful() ? trim((string) $res->json('url_b')) : ''];
    }

    /** Estorna as imagens reservadas (e o clipe reservado do lote), libera a cena e a fila que dependia dela. */
    private function refund(): void
    {
        $this->estornar($this->imagens, $this->costCredits, $this->animar, $this->debitoQuadro);
        $this->liberar($this->index);
        $this->abandonarFila();
    }

    /** Cenas que esperavam este job na cadeia: estorno + liberação (a continuidade quebrou). */
    private function abandonarFila(): void
    {
        foreach ($this->depois as $item) {
            $this->estornar((int) ($item['imagens'] ?? 1), $item['costCredits'] ?? null, $item['animar'] ?? null, isset($item['debitoQuadro']) ? (int) $item['debitoQuadro'] : null);
            $this->liberar((int) $item['index']);
        }
    }

    private function estornar(int $imagens, ?int $custo, ?array $animar, ?int $debitoQuadro = null): void
    {
        if ($t = Tenant::find($this->tenantId)) {
            $usage = app(UsageService::class);
            $usage->refund($t, 'image', max(1, $imagens), $custo, $debitoQuadro);
            if ($animar !== null) {
                $usage->refund($t, 'video', 1, $animar['cost'] ?? null, isset($animar['debito']) ? (int) $animar['debito'] : null);
            }
        }
    }

    private function liberar(int $index): void
    {
        DB::transaction(function () use ($index) {
            $d = Draft::lockForUpdate()->find($this->draftId);
            $story = is_array($d?->story) ? $d->story : [];
            if (! isset($story['vox']['beats'][$index]['pendente'])) {
                return;
            }
            unset($story['vox']['beats'][$index]['pendente']);
            $d->update(['story' => $story]);
        });
    }

    /** Cena que espera na cadeia: renova a marca `pendente` (senão o TTL de 25 min a libera no meio da espera). */
    private function renovarMarca(int $index): void
    {
        DB::transaction(function () use ($index) {
            $d = Draft::lockForUpdate()->find($this->draftId);
            $story = is_array($d?->story) ? $d->story : [];
            if (! isset($story['vox']['beats'][$index])) {
                return;
            }
            $story['vox']['beats'][$index]['pendente'] = ['tipo' => 'quadro', 'em' => time()];
            $d->update(['story' => $story]);
        });
    }
}
