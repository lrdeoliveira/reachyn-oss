<?php

namespace App\Jobs;

use App\Mail\GenerationReady;
use App\Models\Character;
use App\Models\Tenant;
use App\Services\ModelSheetService;
use App\Services\Notifier;
use App\Services\UsageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Gera o MODEL SHEET determinístico: para cada grupo (turnaround/cabeça/poses/acessórios/paleta)
 * gera os shots individuais (i2i ancorado na base, concorrente) e COMPÕE a folha num template fixo
 * (ffmpeg-service). Substitui o antigo GenerateCharacterJob 'sheet-panel' (1 imagem = 1 folha inteira
 * desenhada pela IA, com layout/rótulos inconsistentes). Assíncrono (a geração leva minutos).
 *
 * `only` = regenerar SÓ um grupo (upsert por kind, mantém os outros). Cota reservada no controller
 * (reserve-then-consume); shots que falharem são ESTORNADOS aqui.
 */
class GenerateModelSheetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1300;

    // O sheet leva 10-16 min; um reinício do worker (deploy/crash/OOM) matava o job com tries=1 e
    // ele caía em MaxAttemptsExceeded (nunca terminava). tries=3 deixa retomar; o handle() abaixo
    // PULA as pranchas já geradas quando é uma re-tentativa (attempts()>1) → o retry continua de
    // onde parou, não refaz tudo nem re-cobra (a cota é consumida 1× no dispatch). retry_after do
    // driver (1360s) é > timeout, então worker concorrente não rouba o job em execução.
    public int $tries = 3;

    /**
     * Pranchas já feitas por um job ANTERIOR da mesma geração (continuação). Com 7 pranchas (~52
     * quadros desde 2026-12-09) a geração completa não cabe nos 1300 s de um job: ao passar de
     * BUDGET segundos com pranchas por fazer, o job dispara OUTRO com esta lista e termina. Fica
     * fora do construtor para os jobs já enfileirados antes do deploy continuarem desserializando.
     *
     * @var array<int,string>
     */
    public array $done = [];

    /** Segundos de trabalho depois dos quais o job passa o bastão (uma prancha leva até ~6 min). */
    public const BUDGET = 780;

    public function __construct(
        public int $characterId,
        public int $tenantId,
        public ?array $bible,
        public string $lang = 'pt-BR',
        public ?string $only = null,   // null = folha completa; kind = regenerar 1 grupo
        public int $perWeight = 1,
        public ?int $perCost = null,
        public string $tweak = '',     // ajuste livre do usuário (só na regeneração de 1 grupo)
        public ?int $debitoId = null,  // débito único da reserva dos shots (UsageService::ultimoDebito no despacho)
    ) {}

    public function handle(ModelSheetService $sheets, UsageService $usage): void
    {
        $c = Character::withoutGlobalScopes()->find($this->characterId);
        if (! $c) {
            return;
        }
        if (! $c->base_url) {
            $c->update(['status' => '', 'sheet_pending' => 0]);

            return;
        }

        $groups = $sheets->groups($c, $this->bible ?? (is_array($c->bible) ? $c->bible : null), $this->lang, $this->only, $this->tweak);
        if ($groups === []) {
            $c->update(['status' => '', 'sheet_pending' => 0]);

            return;
        }

        // sheets[] existente indexado por kind (p/ upsert na regeneração de 1 grupo).
        $existing = [];
        foreach ((array) ($c->sheets ?? []) as $s) {
            if (! empty($s['kind'])) {
                $existing[(string) $s['kind']] = $s;
            }
        }
        // Folhas LEGADO substituídas pelas equivalentes novas: gerar 'angles' remove 'turnaround';
        // 'head' remove 'expressions' (a folha antiga sumiria duplicada na galeria).
        foreach (['angles' => 'turnaround', 'head' => 'expressions'] as $new => $legacy) {
            if (isset($groups[$new])) {
                unset($existing[$legacy]);
            }
        }

        // Retomada: numa RE-TENTATIVA (worker reiniciou no meio), pula as pranchas que a tentativa
        // anterior já compôs — o retry continua de onde parou em vez de refazer/re-cobrar tudo.
        $resume = $this->attempts() > 1;
        $failedTotal = 0;
        $inicio = microtime(true);
        $feitas = $this->done;
        foreach ($groups as $kind => $group) {
            if (in_array((string) $kind, $this->done, true)) {
                continue; // feita pelo job anterior desta mesma geração
            }
            if ($resume && ! empty($existing[(string) $kind]['url'])) {
                continue; // já gerada numa tentativa anterior
            }
            // ⏱ Passa o bastão: o tempo deste job acabou e ainda há prancha por fazer.
            if ($feitas !== $this->done && microtime(true) - $inicio > self::BUDGET) {
                $this->refundFailed($usage, $failedTotal);
                $next = new self($this->characterId, $this->tenantId, $this->bible, $this->lang, $this->only, $this->perWeight, $this->perCost, $this->tweak, $this->debitoId);
                $next->done = $feitas;
                dispatch($next);

                return; // status/sheet_pending seguem "gerando" — quem fecha é o último job
            }
            $res = $sheets->buildSheet($c, $group);
            $failedTotal += (int) $res['failed'];
            if ($res['url']) {
                $existing[(string) $kind] = ['kind' => (string) $kind, 'url' => $res['url']];
                // Turnaround novo = vistas novas: as antigas são de outra prancha e não valem mais.
                if ((string) $kind === 'angles') {
                    $c->views = ($res['views'] ?? []) ?: null;
                }
            }
            // grava incremental: o front vê as folhas aparecendo uma a uma no polling.
            $c->update(['sheets' => $this->ordered($existing)]);
            $feitas[] = (string) $kind;
        }

        // sheet_url primário = a folha do turnaround (angles); fallback = 1ª folha.
        $ordered = $this->ordered($existing);
        $primary = null;
        foreach ($ordered as $s) {
            if (($s['kind'] ?? '') === 'angles') {
                $primary = $s['url'] ?? null;
                break;
            }
        }
        $c->update([
            'sheets' => $ordered,
            'sheet_url' => $primary ?? ($ordered[0]['url'] ?? $c->sheet_url),
            'status' => '',
            'sheet_pending' => 0,
        ]);

        // S2: model sheet completo é geração LONGA (~10+ min) → e-mail "ficou pronto" (só no bundle
        // completo, não na regeneração de 1 prancha; 1 e-mail por personagem/dia via throttle).
        if ($this->only === null && $ordered !== []) {
            $org = Tenant::find($this->tenantId)?->organization;
            if ($org) {
                app(Notifier::class)->send(
                    $org,
                    'generation_ready',
                    new GenerationReady('O model sheet de "'.mb_substr($c->name, 0, 60).'"', rtrim((string) config('services.studio.url'), '/').'/biblioteca?sec=personagens'),
                    'generation_ready:sheet:'.$c->id,
                    86400,
                );
            }
        }

        // Estorna a cota dos shots que falharam (a paleta não consome; só shots de IA).
        // ⚠️ `perCost` é o custo de UM shot — o UsageService já multiplica pelo peso (nº de shots).
        // Passar `perCost * $failedTotal` aqui estornava ao QUADRADO, espelhando o mesmo erro que a
        // reserva tinha no CharacterController (débito de 8.649 onde o certo eram 279).
        $this->refundFailed($usage, $failedTotal);
    }

    private function refundFailed(UsageService $usage, int $failedTotal): void
    {
        if ($failedTotal > 0) {
            $t = Tenant::find($this->tenantId);
            if ($t) {
                // Devolução PARCIAL (só os shots que falharam) do débito único da reserva: cita esse débito.
                $usage->refund($t, 'image', $this->perWeight * $failedTotal, $this->perCost, $this->debitoId);
            }
        }
    }

    /** Reordena na ordem canônica (KINDS) e PRESERVA folhas extras (figurinos manuais do addOutfit,
     *  kind fora de KINDS) no fim — pra regenerar o model sheet não apagar os figurinos do cliente. */
    private function ordered(array $byKind): array
    {
        $out = [];
        foreach (ModelSheetService::KINDS as $k) {
            if (isset($byKind[$k])) {
                $out[] = $byKind[$k];
                unset($byKind[$k]);
            }
        }
        foreach ($byKind as $extra) {
            $out[] = $extra; // figurinos manuais e quaisquer folhas não-canônicas
        }

        return $out;
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('GenerateModelSheetJob falhou', ['char' => $this->characterId, 'error' => $e->getMessage()]);
        $c = Character::withoutGlobalScopes()->find($this->characterId);
        if ($c) {
            $c->update(['status' => '', 'sheet_pending' => 0]);
        }
        // estorna a reserva restante (best-effort): não sabemos quantos rodaram, então não estorna
        // aqui pra não duplicar; o handle() já estorna os falhos. Falha dura = perda mínima aceitável.
    }
}
