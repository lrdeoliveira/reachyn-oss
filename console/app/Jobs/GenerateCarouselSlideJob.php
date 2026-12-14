<?php

namespace App\Jobs;

use App\Http\Controllers\Api\StudioController;
use App\Jobs\Concerns\CancelavelPeloUsuario;
use App\Models\Draft;
use App\Models\Tenant;
use App\Services\UsageService;
use App\Support\Composer;
use App\Support\EngineClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 🎠 Renderiza UM slide do carrossel.
 *
 * Dois modos, decididos no controller:
 *
 * - EDITORIAL (padrão) — a IA gera só o FUNDO; o texto é composto por cima pelo compositor nativo
 *   (next/og). Tipografia idêntica em todos os slides, ortografia correta, marca travada.
 * - ARTE-TOTAL — a imagem já vem com o texto renderizado dentro. Mais caro e sujeito a erro de
 *   ortografia, por isso é modo avançado.
 *
 * A CAPA é gerada primeiro, sozinha, e vira referência de todos os slides internos (o controller
 * dispara os internos só depois que ela grava a URL). É isso que faz N imagens parecerem uma peça
 * só em vez de N avulsas — regra herdada do sistema editorial de origem, onde era a diferença
 * entre um carrossel e nove imagens soltas.
 *
 * Cota: reservada no controller (reserve-then-consume) e ESTORNADA aqui se a geração falhar.
 * Espelha o GenerateStoryImageJob.
 */
class GenerateCarouselSlideJob implements ShouldQueue
{
    use CancelavelPeloUsuario;
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Imagem i2i leva ~2min. Se o provedor travar, falha em ~6min e LIBERA o worker.
    public int $timeout = 420;

    public int $tries = 1;

    public function __construct(
        public int $draftId,
        public int $tenantId,
        public int $index,            // índice 0-based dentro de carousel.slides
        public array $payload,        // body do /v1/image (prompt + aspect + style + imageUrls?)
        public string $mode,          // 'editorial' | 'arte-total'
        public string $format,        // formato do compositor (feed|retrato|story|paisagem)
        public int $weight,
        public ?int $costCredits = null,
        /**
         * Slides que esperam ESTE terminar pra começar (só a capa recebe lista cheia).
         * Cada item: ['index' => int, 'payload' => array]. A cota deles JÁ foi reservada no
         * controller — o usuário vê o custo total antes de mandar renderizar, e não descobre
         * slide a slide. Se a capa falhar, estorna todos e ninguém roda.
         *
         * @var list<array{index:int,payload:array<string,mixed>,debito?:int|null}>
         */
        public array $rest = [],
        /**
         * Identificador DESTA rodada de render (A5, revisão 7). O controller grava o mesmo valor em
         * cada slide alvo ao enfileirar. Se o slide for refeito enquanto este job ainda roda, o
         * valor do slide muda — e a resposta atrasada deste job não pode mais gravar nem marcar
         * erro por cima do slide novo. null = job antigo/sem controle (grava como sempre).
         */
        public ?string $attempt = null,
        public ?int $debitoId = null, // débito individual DESTE slide; o de cada interno viaja em rest[i]['debito']
    ) {}

    public function handle(UsageService $usage): void
    {
        if (! Draft::find($this->draftId)) {
            $this->refund($usage, $this->debitoId);

            return;
        }

        // A rodada já foi substituída (o slide foi refeito de novo): nem chama o motor — não gasta
        // a imagem à toa — e devolve a cota que esta rodada reservou. `falhar` só marca os slides
        // que ainda são desta rodada (os dependentes que ficariam sem capa); o slide novo fica.
        if ($this->obsoleta($this->index)) {
            Log::info('GenerateCarouselSlideJob: rodada substituída, ignorando', ['draft' => $this->draftId, 'index' => $this->index]);
            $this->falhar($usage, 'rodada substituída por uma tentativa mais nova');

            return;
        }

        $res = EngineClient::make(360)->post('/v1/image', $this->payload);
        $bg = $res->successful() ? (string) $res->json('url') : '';
        if ($bg === '') {
            Log::warning('GenerateCarouselSlideJob: geração sem URL', ['draft' => $this->draftId, 'index' => $this->index, 'status' => $res->status()]);
            $this->falhar($usage, 'a imagem do slide não foi gerada');

            return;
        }

        // No modo editorial o slide final é a composição; no arte-total, a própria imagem gerada.
        $final = $bg;
        if ($this->mode === 'editorial') {
            if ($composto = $this->compor($bg)) {
                $final = $composto;
            } else {
                // O compositor caiu, mas a IMAGEM foi paga e existe. Entregar o fundo cru é melhor
                // que perder o slide: o usuário vê o que saiu e pode recompor sem gastar de novo.
                Log::warning('GenerateCarouselSlideJob: composição falhou, entregando o fundo', ['draft' => $this->draftId, 'index' => $this->index]);
            }
        }

        if (! $this->gravar($bg, $final, $final !== $bg)) {
            // Resposta ATRASADA: o slide já pertence a outra rodada (ou sumiu). A imagem desta foi
            // paga e fica descartada; o slide válido não é tocado. A cota desta rodada volta (a
            // rodada nova reservou a própria), e os dependentes sem capa saem como cancelados.
            Log::info('GenerateCarouselSlideJob: resposta atrasada descartada', ['draft' => $this->draftId, 'index' => $this->index]);
            $this->falhar($usage, 'resposta atrasada de uma tentativa antiga');

            return;
        }

        // CAPA PRONTA → libera os internos, todos com a capa como referência visual. Eles rodam em
        // paralelo entre si (não dependem uns dos outros), o que mantém o tempo total perto do de
        // um slide só em vez de N.
        foreach ($this->rest as $r) {
            $payload = $r['payload'];
            $refs = array_values(array_filter((array) ($payload['imageUrls'] ?? []), 'is_string'));
            array_unshift($refs, $bg);                       // a capa entra como 1ª referência
            $payload['imageUrls'] = array_slice($refs, 0, 3); // teto do modelo i2i
            self::dispatch(
                $this->draftId, $this->tenantId, (int) $r['index'], $payload,
                $this->mode, $this->format, $this->weight, $this->costCredits,
                attempt: $this->attempt, debitoId: isset($r['debito']) ? (int) $r['debito'] : null,
            );
        }
    }

    /** Este job ainda é o dono do slide? false = outra rodada assumiu (ou o slide foi removido). */
    private function obsoleta(int $index): bool
    {
        if ($this->attempt === null) {
            return false;
        }
        $d = Draft::find($this->draftId);
        $c = $d && is_array($d->carousel) ? $d->carousel : [];

        return ($c['slides'][$index]['attempt'] ?? null) !== $this->attempt;
    }

    /** Compõe o texto do slide sobre o fundo gerado e persiste o PNG. Devolve a URL ou null. */
    private function compor(string $bg): ?string
    {
        $d = Draft::find($this->draftId);
        $t = Tenant::find($this->tenantId);

        return $d && $t ? self::comporSlide($d, $t, $this->index, $bg, $this->format) : null;
    }

    /**
     * A composição em si, fora do job: o ✨ Melhorar do carrossel troca só o FUNDO e recompõe o
     * mesmo texto por cima (StudioController::carouselEnhance), sem passar pela fila.
     */
    public static function comporSlide(Draft $d, Tenant $t, int $index, string $bg, string $format): ?string
    {
        $c = is_array($d->carousel) ? $d->carousel : [];
        $slides = $c['slides'] ?? [];
        if (! isset($slides[$index])) {
            return null;
        }
        $slide = $slides[$index];
        $blocks = array_values(array_filter(
            array_map(fn ($b) => trim((string) $b), (array) ($slide['blocks'] ?? [])),
            fn ($b) => $b !== ''
        ));
        if ($blocks === []) {
            return null;
        }
        $png = Composer::render([
            'type' => 'carousel',
            'format' => $format,
            'brand' => $t->brandKit(),
            'slide' => [
                'imageUrl' => $bg,
                'role' => (string) ($slide['role'] ?? 'hook'),
                'tag' => mb_substr(trim((string) ($slide['tag'] ?? '')), 0, 40),
                'blocks' => array_slice($blocks, 0, 4),
                'accent' => array_slice(array_values(array_filter((array) ($slide['accent'] ?? []), 'is_string')), 0, 3),
                'index' => $index + 1,
                'total' => max(1, count($slides)),
                'tone' => ($c['tone'] ?? 'light') === 'dark' ? 'dark' : 'light',
                'signature' => (string) ($c['signature'] ?? ''),
            ],
        ], 45);
        if ($png === null) {
            return null;
        }

        return StudioController::storeMedia($png, 'png', 'image');
    }

    /**
     * Grava as URLs no slide e põe o resultado na galeria, sob LOCK: os slides internos rodam em
     * paralelo e escrevem na MESMA coluna JSON — sem o lock, o último a gravar apagaria os outros.
     */
    private function gravar(string $bg, string $final, bool $composto): bool
    {
        return self::gravarSlide($this->draftId, $this->index, $bg, $final, $composto, false, $this->attempt) !== null;
    }

    /**
     * Um slide = UM arquivo na galeria. Refazer ou melhorar o slide TROCA o arquivo dele (mesmo
     * item, mesma posição); antes cada rodada anexava outro e a galeria ficava com duas, três
     * versões do mesmo slide, todas com o mesmo número de ordem (2026-12-10).
     *
     * `$attempt` (A5): quando informado, só grava se o slide ainda pertence a essa rodada de render.
     * Uma resposta atrasada de uma tentativa antiga devolve null e não sobrescreve o slide válido.
     *
     * @return array<string,mixed>|null o rascunho gravado: ['carousel' => ..., 'media' => ...]
     */
    public static function gravarSlide(int $draftId, int $index, string $bg, string $final, bool $composto, bool $melhorado = false, ?string $attempt = null): ?array
    {
        return DB::transaction(function () use ($draftId, $index, $bg, $final, $composto, $melhorado, $attempt) {
            $d = Draft::lockForUpdate()->find($draftId);
            if (! $d) {
                return null;
            }
            $c = is_array($d->carousel) ? $d->carousel : [];
            $slides = $c['slides'] ?? [];
            if (! isset($slides[$index])) {
                return null;
            }
            if ($attempt !== null && ($slides[$index]['attempt'] ?? null) !== $attempt) {
                return null;
            }
            $slides[$index]['image_url'] = $bg;      // o fundo cru — permite recompor sem regerar
            $slides[$index]['slide_url'] = $final;   // o slide entregável
            $slides[$index]['status'] = 'ready';
            $slides[$index]['enhanced'] = $melhorado; // fundo novo (refazer) volta a poder ser melhorado
            unset($slides[$index]['error'], $slides[$index]['cancelado']);
            $c['slides'] = $slides;

            $media = array_values($d->media ?? []);
            $pos = null;
            foreach ($media as $k => $m) {
                if (is_array($m) && ($m['style'] ?? '') === 'carrossel' && (int) ($m['carousel']['index'] ?? 0) === $index + 1) {
                    $pos = $k;
                    break;
                }
            }
            $ordem = ['index' => $index + 1, 'total' => max(1, count($slides))];
            if ($pos !== null) {
                $media[$pos] = array_merge($media[$pos], ['url' => $final, 'composed' => $composto, 'carousel' => $ordem]);
            } else {
                $media[] = [
                    'id' => Draft::mediaId(),
                    'kind' => 'image',
                    'url' => $final,
                    'style' => 'carrossel',
                    'platforms' => array_values(array_filter((array) ($c['platforms'] ?? []), 'is_string')),
                    'composed' => $composto,
                    // Agrupa os slides na galeria e preserva a ORDEM de publicação — é a mesma
                    // chave que o compositor de posts já grava.
                    'carousel' => $ordem,
                ];
            }
            $d->update(['carousel' => $c, 'media' => $media]);

            return ['carousel' => $c, 'media' => $media];
        });
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('GenerateCarouselSlideJob falhou', ['draft' => $this->draftId, 'index' => $this->index, 'error' => $e->getMessage()]);
        $this->falhar(app(UsageService::class), 'a geração do slide falhou');
    }

    /**
     * Estorna e marca o slide como erro — um slide interno que falha não derruba os outros.
     *
     * Só marca os slides que ainda pertencem a ESTA rodada: se o slide já foi refeito (ou ficou
     * pronto) por outra, o erro desta tentativa velha não o estraga. Os dependentes cancelados
     * levam `cancelado => true` pra tela dizer quais são e quanto custa retomar.
     */
    private function falhar(UsageService $usage, string $msg): void
    {
        $this->refund($usage, $this->debitoId);
        // A capa é o elo de que todos dependem: sem ela os internos perdem a referência visual e
        // sairiam como N imagens avulsas. Então ninguém roda, e a cota deles volta inteira.
        $indices = [$this->index];
        foreach ($this->rest as $r) {
            $this->refund($usage, isset($r['debito']) ? (int) $r['debito'] : null);
            $indices[] = (int) $r['index'];
        }
        DB::transaction(function () use ($msg, $indices) {
            $d = Draft::lockForUpdate()->find($this->draftId);
            if (! $d) {
                return;
            }
            $c = is_array($d->carousel) ? $d->carousel : [];
            $slides = $c['slides'] ?? [];
            foreach ($indices as $i) {
                if (! isset($slides[$i])) {
                    continue;
                }
                if ($this->attempt !== null && ($slides[$i]['attempt'] ?? null) !== $this->attempt) {
                    continue;
                }
                $slides[$i]['status'] = 'error';
                if ($i === $this->index) {
                    $slides[$i]['error'] = $msg;
                    unset($slides[$i]['cancelado']);
                } else {
                    $slides[$i]['error'] = 'cancelado: a capa não ficou pronta e é a referência visual dos demais';
                    $slides[$i]['cancelado'] = true;
                }
            }
            $c['slides'] = $slides;
            $d->update(['carousel' => $c]);
        });
    }

    private function refund(UsageService $usage, ?int $debito = null): void
    {
        if ($t = Tenant::find($this->tenantId)) {
            $usage->refund($t, 'image', $this->weight, $this->costCredits, $debito);
        }
    }
}
