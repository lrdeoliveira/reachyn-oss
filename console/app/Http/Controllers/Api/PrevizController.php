<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateVideoReferenciaJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Services\UsageService;
use App\Support\MarcaAtiva;
use App\Support\PrevizPrompt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 🎬 Prévia em blocos (2026-12-11). POST /api/previz → renderiza no Blender do servidor (receita
 * `previz`, sem custo de crédito: é CPU do servidor, sem IA) o rascunho cinza da tomada e devolve
 * o vídeo + o prompt de 7 partes para o modelo de vídeo. Ver App\Support\PrevizPrompt.
 *
 * Só o PLANO numérico vai ao Blender (o bridge reconfirma cada campo); nomes, eventos e visual
 * ficam aqui e entram só no prompt.
 */
class PrevizController extends Controller
{
    /**
     * Modelos do vídeo final (reference-to-video pela API da Higgsfield). Só os que entenderam a
     * prévia no comparativo de 2026-12-11 (mesma prévia, 5 s): Wan 3.0 e Kling O3 ficaram de fora
     * porque copiam os blocos da prévia ao pé da letra.
     *
     * `faixas` = US$ por segundo GERADO com vídeo de entrada (POST /estimate da API, 2026-12-11; o
     * vídeo de referência não é cobrado). A chave é o valor que o schema do modelo aceita
     * (Kling usa o modo std/pro). `imagens` e `duracaoMax` são os tetos do schema: acima disso o
     * engine corta, então o preço e as citações "image N" seguem o mesmo teto.
     */
    public const MODELOS_FINAL = [
        'vid-higgsfield-seedance-20' => [
            'faixas' => ['480p' => ['480p', 0.0991], '720p' => ['720p', 0.2128]],
            'imagens' => 8, 'duracaoMax' => 12, 'nota' => 'Quase igual ao 2.5, uns 30% mais barato',
        ],
        'vid-higgsfield-seedance-25' => [
            'faixas' => ['480p' => ['480p', 0.1387], '720p' => ['720p', 0.3264]],
            'imagens' => 8, 'duracaoMax' => 12, 'nota' => 'O mais fiel à ficha e ao cenário',
        ],
        'vid-higgsfield-kling-omni' => [
            'faixas' => ['std' => ['720p', 0.0945], 'pro' => ['1080p', 0.1252]],
            'imagens' => 4, 'duracaoMax' => 10, 'nota' => 'Até 4 fichas e 10 s',
        ],
        'vid-higgsfield-minimax-h3' => [
            'faixas' => ['2k' => ['2K', 0.13]],
            'imagens' => 8, 'duracaoMax' => 12, 'nota' => 'Sai em 2K',
        ],
    ];

    /** Modelo padrão: o mais barato entre os que mantêm personagem e cenário. */
    public const MODELO_FINAL = 'vid-higgsfield-seedance-20';

    /** Renders da prévia simultâneos no servidor inteiro (blender-bridge). */
    public const PREVIZ_SLOTS = 2;

    public function __construct(private UsageService $usage) {}

    /** Créditos: US$/s × segundos cobrados (até o teto do modelo) × 200, arredondando para cima. */
    public static function creditosFinal(string $faixa, int $segundos, string $modelo = self::MODELO_FINAL): int
    {
        $m = self::MODELOS_FINAL[$modelo] ?? self::MODELOS_FINAL[self::MODELO_FINAL];
        $usd = ($m['faixas'][$faixa] ?? reset($m['faixas']))[1];

        return (int) ceil(round($usd * min($segundos, $m['duracaoMax']) * 200, 4));
    }

    /**
     * O prompt da prévia cita "as in image N" para cada personagem, veículo e cenário; quem não
     * anexou a ficha N deixaria o modelo procurando uma imagem que não veio. Tira só a citação.
     */
    public static function semImagemSobrando(string $prompt, int $imagens): string
    {
        return (string) preg_replace_callback('/,? as in image (\d+)/', fn ($m) => (int) $m[1] <= $imagens ? $m[0] : '', $prompt);
    }

    /** GET /api/previz/final → os modelos do vídeo final que este usuário pode usar, com preço. */
    public function finalInfo(Request $r): JsonResponse
    {
        $plano = MarcaAtiva::de($r)?->plan;
        $modelos = [];
        foreach (self::MODELOS_FINAL as $slug => $m) {
            $vm = GenModel::resolveSelectable($slug, 'video', $plano);
            if (! $vm || $vm->provider !== 'higgsfield') {
                continue;
            }
            $modelos[] = [
                'slug' => $slug,
                'nome' => $vm->display_name,
                'nota' => $m['nota'],
                'imagensMax' => $m['imagens'],
                'duracaoMax' => $m['duracaoMax'],
                'faixas' => array_map(fn ($k, $f) => ['key' => $k, 'label' => $f[0], 'creditosPorSegundo' => round($f[1] * 200, 2)],
                    array_keys($m['faixas']), $m['faixas']),
            ];
        }
        $padrao = collect($modelos)->firstWhere('slug', self::MODELO_FINAL) ?? ($modelos[0] ?? null);

        return response()->json([
            'ok' => true,
            'disponivel' => $modelos !== [],
            'padrao' => $padrao['slug'] ?? null,
            'modelos' => $modelos,
        ]);
    }

    /**
     * POST /api/previz/final {modelo?, video, prompt, imagens[], duracao, aspecto, resolucao} → 202 {jobId}.
     * A prévia vai como "video 1" e as fichas como "image 1..N", na ordem do prompt.
     */
    public function final(Request $r): JsonResponse
    {
        $d = $r->validate([
            'video' => 'required|string|max:1000',
            'prompt' => 'required|string|min:20|max:3000',
            'imagens' => 'sometimes|array|max:8',
            'imagens.*' => 'string|max:1000',
            'duracao' => 'required|integer|min:5|max:12',
            'aspecto' => 'required|in:16:9,9:16,1:1',
            'resolucao' => 'required|string|max:10',
            'modelo' => 'sometimes|string|in:'.implode(',', array_keys(self::MODELOS_FINAL)),
        ]);
        $slug = $d['modelo'] ?? self::MODELO_FINAL;
        $m = self::MODELOS_FINAL[$slug];
        if (! isset($m['faixas'][$d['resolucao']])) {
            return response()->json(['ok' => false, 'error' => 'Esta resolução não existe neste modelo.'], 422);
        }
        $t = MarcaAtiva::de($r);
        $vm = GenModel::resolveSelectable($slug, 'video', $t?->plan);
        if (! $t || ! $vm || $vm->provider !== 'higgsfield') {
            return response()->json(['ok' => false, 'error' => 'O vídeo final ainda não está disponível na sua conta.'], 422);
        }
        $video = StudioController::ownMediaUrl($d['video']);
        if ($video === null || ! str_ends_with(strtolower((string) parse_url($video, PHP_URL_PATH)), '.mp4')) {
            return response()->json(['ok' => false, 'error' => 'Use a prévia renderizada aqui como vídeo de referência.'], 422);
        }
        $imagens = [];
        foreach ((array) ($d['imagens'] ?? []) as $u) {
            $own = StudioController::ownMediaUrl((string) $u);
            if ($own === null) {
                return response()->json(['ok' => false, 'error' => 'As fichas precisam vir da sua galeria.'], 422);
            }
            $imagens[] = $own;
        }
        $imagens = array_slice($imagens, 0, $m['imagens']);
        $prompt = self::semImagemSobrando($d['prompt'], count($imagens));
        $segundos = min((int) $d['duracao'], $m['duracaoMax']);
        $custo = self::creditosFinal($d['resolucao'], $segundos, $slug);
        if (! $this->usage->tryConsume($t, 'video', 1, $custo)) {
            return response()->json(['ok' => false, 'error' => 'Créditos insuficientes para o vídeo final.'], 402);
        }
        $debitoJob = $this->usage->ultimoDebito();
        $jobId = (string) Str::uuid();
        $userId = (int) $r->user()->id;
        Cache::put(GenerateVideoReferenciaJob::cacheKey($jobId), [
            'tenant_id' => $t->id, 'user_id' => $userId, 'status' => 'queued', 'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));
        try {
            GenerateVideoReferenciaJob::dispatch($jobId, $t->id, $userId, [
                'model' => $vm->provider_model_id,
                'prompt' => $prompt,
                'aspect' => $d['aspecto'],
                'duration' => (string) $segundos,
                'resolution' => $d['resolucao'],
                'imageUrls' => $imagens,
                'videoUrls' => [$video],
            ], $custo, (string) $vm->display_name, debitoId: $debitoJob);
        } catch (\Throwable $e) {
            // Não entrou na fila: estorna o que foi debitado e não deixa o estado "queued" órfão.
            $this->usage->refund($t, 'video', 1, $custo, $debitoJob);
            Cache::forget(GenerateVideoReferenciaJob::cacheKey($jobId));
            Log::warning('[previz] vídeo final: falha ao enfileirar', ['error' => $e->getMessage()]);

            return response()->json(['ok' => false, 'error' => 'Não foi possível iniciar o vídeo final agora. Seus créditos foram estornados.'], 503);
        }

        return response()->json(['ok' => true, 'jobId' => $jobId, 'creditos' => $custo, 'status' => 'queued'], 202);
    }

    /** GET /api/previz/final/{jobId} → estado, só para o tenant dono. */
    public function finalStatus(Request $r, string $jobId): JsonResponse
    {
        $st = Cache::get(GenerateVideoReferenciaJob::cacheKey($jobId));
        if (! is_array($st) || (int) ($st['tenant_id'] ?? 0) !== (int) MarcaAtiva::id($r)) {
            return response()->json(['ok' => false, 'error' => 'Trabalho não encontrado.'], 404);
        }

        return response()->json(['ok' => true] + array_intersect_key($st, array_flip(['status', 'url', 'draftId', 'error'])));
    }

    public function render(Request $r): JsonResponse
    {
        $d = $r->validate([
            'plano' => 'required|array',
            'plano.duracao' => 'required|integer|min:5|max:12', // a referência de 4,0 s foi recusada (2026-12-11)
            'plano.aspecto' => 'sometimes|in:16:9,9:16,1:1',
            'plano.cenario' => 'sometimes|in:vazio,rua,sala,ponte',
            'plano.atores' => 'sometimes|array|max:6',
            'plano.atores.*.acao' => 'sometimes|in:parado,anda,corre,atravessa,aproxima,afasta',
            'plano.objetos' => 'sometimes|array|max:8',
            'plano.veiculos' => 'sometimes|array|max:3',
            'plano.camera' => 'sometimes|array',
            'plano.camera.movimento' => 'sometimes|in:static,dolly_in,dolly_out,pan,orbit,tracking,crane_up,crane_down',
            'nomes' => 'sometimes|array',
            'nomes.*' => 'array|max:8',
            'nomes.*.*' => 'nullable|string|max:60',
            'eventos' => 'sometimes|array|max:8',
            'eventos.*.segundo' => 'required_with:eventos|integer|min:0|max:12',
            'eventos.*.texto' => 'required_with:eventos|string|max:200',
            'visual' => 'sometimes|nullable|string|max:600',
        ]);

        // validate() devolve só as chaves com regra; o plano inteiro (coordenadas, alturas,
        // tempos) vem do input e é clampado campo a campo no bridge.
        $plano = (array) $r->input('plano');

        // Semáforo global: o render ocupa o Blender do servidor por até ~480 s, então só
        // PREVIZ_SLOTS renderizam ao mesmo tempo, somando todos os usuários.
        $lock = null;
        for ($i = 0; $i < self::PREVIZ_SLOTS; $i++) {
            $l = Cache::lock("previz:slot:{$i}", 500);
            if ($l->get()) {
                $lock = $l;
                break;
            }
        }
        if ($lock === null) {
            return response()->json(['ok' => false, 'error' => 'Muitas prévias sendo geradas agora. Tente em instantes.'], 429);
        }

        try {
            return $this->renderar($r, $d, $plano);
        } finally {
            $lock->release();
        }
    }

    /** @param array<string,mixed> $d */
    private function renderar(Request $r, array $d, array $plano): JsonResponse
    {
        $res = Http::baseUrl(rtrim((string) config('services.engine.url'), '/'))
            ->withHeaders(['X-Admin-Token' => (string) config('services.engine.admin_token')])
            ->acceptJson()->timeout(480)
            ->post('/v1/mesh/render', ['meshUrl' => '', 'receita' => 'previz', 'params' => ['size' => 640, 'plano' => $plano]]);
        if (! $res->successful()) {
            Log::warning('[previz] render falhou', ['status' => $res->status(), 'body' => mb_substr((string) $res->body(), 0, 800)]);

            return response()->json(['ok' => false, 'error' => 'A prévia não renderizou agora. Tente de novo em instantes.'], 502);
        }
        $video = collect((array) $res->json('files', []))->firstWhere('mime', 'video/mp4');
        $url = (string) ($video['url'] ?? '');
        if ($url === '') {
            return response()->json(['ok' => false, 'error' => 'A prévia saiu sem vídeo.'], 502);
        }

        ['prompt' => $prompt, 'avisos' => $avisos] = PrevizPrompt::montar(
            $plano, (array) ($d['nomes'] ?? []), (array) ($d['eventos'] ?? []), (string) ($d['visual'] ?? ''),
        );

        $t = MarcaAtiva::de($r);
        if ($t) {
            try {
                $dr = Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr('prévia 3d '.now()->format('d/m His'), 0, 80)]);
                $dr->update(['media' => [['id' => (int) (microtime(true) * 1000).'-'.bin2hex(random_bytes(3)), 'kind' => 'video', 'url' => $url]]]);
            } catch (\Throwable $e) {
                Log::warning('[previz] falha ao guardar na galeria', ['error' => $e->getMessage()]);
            }
        }

        return response()->json(['ok' => true, 'video' => $url, 'prompt' => $prompt, 'avisos' => $avisos]);
    }
}
