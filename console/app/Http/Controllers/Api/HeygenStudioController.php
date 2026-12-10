<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateApresentadorJob;
use App\Jobs\TranslateVideoJob;
use App\Models\Draft;
use App\Models\Profile;
use App\Models\Pronuncia;
use App\Models\Tenant;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use App\Support\EngineClient;
use App\Support\TextoFalado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Estúdio de Apresentadores (avatares e fotos falantes) e Dublagem com Lip Sync.
 *
 * Regras de segurança:
 *  - White-label: respostas e erros ao cliente nunca expõem o nome do provedor.
 *  - Anti-SSRF: toda URL de imagem, áudio ou vídeo passa por StudioController::ownMediaUrl().
 *  - Isolamento por tenant: o estado em cache guarda tenant_id e recusa com 404 consultas alheias.
 *  - Créditos: débito atômico via UsageService antes do dispatch; estorno automático no Job em falha.
 */
class HeygenStudioController extends Controller
{
    /**
     * Motores disponíveis para o Apresentador, com rótulo white-label e custo em créditos.
     *
     * @var array<string,array{id:string,label:string,credits:int,maxResolution:string}>
     */
    private const ENGINES = [
        'heygen-avatar-6-turbo' => [
            'id' => 'heygen-avatar-6-turbo',
            'label' => 'Avatar 6 Turbo · até 2K',
            'credits' => 45,
            'maxResolution' => '2k',
        ],
        'heygen-avatar-6' => [
            'id' => 'heygen-avatar-6',
            'label' => 'Avatar 6 Pro · 2K Cinema',
            'credits' => 85,
            'maxResolution' => '2k',
        ],
        'avatar_iv' => [
            'id' => 'avatar_iv',
            'label' => 'Avatar IV · Versátil',
            'credits' => 60,
            'maxResolution' => '1080p',
        ],
        'avatar_v' => [
            'id' => 'avatar_v',
            'label' => 'Avatar V · Hiper-realismo',
            'credits' => 95,
            'maxResolution' => '1080p',
        ],
    ];

    /** @var array<string,int> */
    private const DUBLAGEM_CREDITS = [
        'speed' => 40,
        'precision' => 70,
    ];

    /** @var list<string> */
    private const IDIOMAS_PRIORITARIOS = [
        'Portuguese',
        'English',
        'Spanish',
        'French',
        'German',
        'Italian',
        'Japanese',
    ];

    public function __construct(private UsageService $usage) {}

    /**
     * GET /api/studio/apresentadores
     * Retorna catálogo de avatares, vozes (cache de 15 min) e motores de apresentador.
     */
    public function apresentadores(): JsonResponse
    {
        $cacheKey = 'studio:apresentadores:catalogo:v1';
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return response()->json([
                'ok' => true,
                'avatars' => $cached['avatars'] ?? [],
                'voices' => $cached['voices'] ?? [],
                'engines' => array_values(self::ENGINES),
            ]);
        }

        $avatars = [];
        $voices = [];
        $sucesso = false;

        try {
            $resAvatars = EngineClient::make(30)->get('/v1/heygen/avatars', ['limit' => 40]);
            if ($resAvatars->successful()) {
                $body = $resAvatars->json();
                $avatars = is_array($body) ? (is_array($body['avatars'] ?? null) ? $body['avatars'] : (array_is_list($body) ? $body : [])) : [];
                $sucesso = true;
            }
        } catch (\Throwable $e) {
            Log::warning('HeygenStudioController: falha ao buscar avatares', ['error' => $e->getMessage()]);
        }

        try {
            $resVoices = EngineClient::make(30)->get('/v1/heygen/voices', ['limit' => 60]);
            if ($resVoices->successful()) {
                $body = $resVoices->json();
                $voices = is_array($body) ? (is_array($body['voices'] ?? null) ? $body['voices'] : (array_is_list($body) ? $body : [])) : [];
                $sucesso = true;
            }
        } catch (\Throwable $e) {
            Log::warning('HeygenStudioController: falha ao buscar vozes', ['error' => $e->getMessage()]);
        }

        if ($sucesso) {
            Cache::put($cacheKey, ['avatars' => $avatars, 'voices' => $voices], now()->addMinutes(15));
        }

        return response()->json([
            'ok' => true,
            'avatars' => $avatars,
            'voices' => $voices,
            'engines' => array_values(self::ENGINES),
        ]);
    }

    /**
     * POST /api/studio/apresentador
     * Valida entrada + anti-SSRF, aplica normalizador de pronúncia, debita créditos e enfileira job.
     */
    public function gerarApresentador(Request $r): JsonResponse
    {
        $tenant = $this->tenant($r);

        $data = $r->validate([
            'mode' => ['required', 'string', 'in:avatar,image'],
            'avatarId' => ['nullable', 'string', 'max:120'],
            'imageUrl' => ['nullable', 'string', 'max:2000'],
            'script' => ['nullable', 'string', 'max:5000'],
            'voiceId' => ['nullable', 'string', 'max:120'],
            'audioUrl' => ['nullable', 'string', 'max:2000'],
            'engine' => ['nullable', 'string', 'in:heygen-avatar-6-turbo,heygen-avatar-6,avatar_iv,avatar_v'],
            'resolution' => ['nullable', 'string', 'in:1080p,2k'],
            'motionPrompt' => ['nullable', 'string', 'max:1000'],
            'aspect' => ['nullable', 'string', 'in:9:16,16:9'],
            'draftId' => ['nullable', 'integer'],
            'profileId' => ['nullable', 'integer'],
        ]);

        $mode = (string) $data['mode'];
        $avatarId = trim((string) ($data['avatarId'] ?? ''));
        $rawImageUrl = trim((string) ($data['imageUrl'] ?? ''));
        $rawAudioUrl = trim((string) ($data['audioUrl'] ?? ''));
        $script = trim((string) ($data['script'] ?? ''));
        $voiceId = trim((string) ($data['voiceId'] ?? ''));
        $engineId = (string) ($data['engine'] ?? 'heygen-avatar-6-turbo');
        $resolution = (string) ($data['resolution'] ?? '1080p');
        $motionPrompt = trim((string) ($data['motionPrompt'] ?? ''));
        $aspect = (string) ($data['aspect'] ?? '9:16');

        if ($mode === 'avatar' && $avatarId === '') {
            return response()->json(['ok' => false, 'error' => 'Selecione um apresentador para continuar.'], 422);
        }

        $imageUrl = null;
        if ($mode === 'image') {
            if ($rawImageUrl === '') {
                return response()->json(['ok' => false, 'error' => 'Envie uma imagem para animar o apresentador.'], 422);
            }
            $imageUrl = StudioController::ownMediaUrl($rawImageUrl);
            if ($imageUrl === null) {
                return response()->json(['ok' => false, 'error' => 'A imagem precisa estar hospedada na sua galeria.'], 422);
            }
        } elseif ($rawImageUrl !== '') {
            $imageUrl = StudioController::ownMediaUrl($rawImageUrl);
            if ($imageUrl === null) {
                return response()->json(['ok' => false, 'error' => 'A imagem precisa estar hospedada na sua galeria.'], 422);
            }
        }

        if ($imageUrl !== null && str_ends_with(strtolower((string) parse_url($imageUrl, PHP_URL_PATH)), '.webp')) {
            return response()->json([
                'ok' => false,
                'error' => 'Use imagem PNG ou JPG para foto falante — formato WebP não é suportado.',
            ], 422);
        }

        $audioUrl = null;
        if ($rawAudioUrl !== '') {
            $audioUrl = StudioController::ownMediaUrl($rawAudioUrl);
            if ($audioUrl === null) {
                return response()->json(['ok' => false, 'error' => 'O áudio precisa estar hospedado na sua galeria.'], 422);
            }
        }

        if ($script === '' && $audioUrl === null) {
            return response()->json(['ok' => false, 'error' => 'Informe o roteiro ou envie um áudio para o apresentador.'], 422);
        }

        $draftId = $this->resolveDraftId($tenant, isset($data['draftId']) ? (int) $data['draftId'] : null);

        // Normaliza pronúncia quando há roteiro falado (dicionário da marca + perfil).
        $scriptFalado = $script;
        if ($script !== '') {
            $perfil = $this->resolveProfile($tenant, isset($data['profileId']) ? (int) $data['profileId'] : null);
            $dicionario = Pronuncia::dicionario($tenant->id, $perfil?->id);
            $lang = (string) ($tenant->content_lang ?? 'pt-BR');
            $scriptFalado = TextoFalado::preparar($script, $dicionario, $lang)['texto'];
        }

        $engineMeta = self::ENGINES[$engineId];
        $creditCost = $engineMeta['credits'];

        if (! $this->usage->tryConsume($tenant, 'video', 1, $creditCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite de vídeos do plano atingido.'], 402);
        }

        $jobId = (string) Str::uuid();
        $userId = (int) $r->user()->id;

        $payload = array_filter([
            'mode' => $mode,
            'avatarId' => $avatarId !== '' ? $avatarId : null,
            'imageUrl' => $imageUrl,
            'script' => $scriptFalado !== '' ? $scriptFalado : null,
            'voiceId' => $voiceId !== '' ? $voiceId : null,
            'audioUrl' => $audioUrl,
            'engine' => $engineId,
            'resolution' => $resolution,
            'motionPrompt' => $motionPrompt !== '' ? $motionPrompt : null,
            'aspect' => $aspect,
        ], static fn ($v) => $v !== null);

        Cache::put(GenerateApresentadorJob::cacheKey($jobId), [
            'tenant_id' => $tenant->id,
            'user_id' => $userId,
            'status' => 'queued',
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        GenerateApresentadorJob::dispatch(
            $jobId,
            $tenant->id,
            $userId,
            $draftId,
            $payload,
            $creditCost,
            $engineMeta['label'],
        );

        return response()->json([
            'ok' => true,
            'jobId' => $jobId,
            'status' => 'queued',
        ], 202);
    }

    /**
     * GET /api/studio/apresentador/{jobId}
     * Retorna estado do job de apresentador somente para o tenant dono (404 caso contrário).
     */
    public function statusApresentador(Request $r, string $jobId): JsonResponse
    {
        $tenant = $this->tenant($r);
        $state = Cache::get(GenerateApresentadorJob::cacheKey($jobId));

        if (! is_array($state) || (int) ($state['tenant_id'] ?? 0) !== $tenant->id) {
            return response()->json(['ok' => false, 'error' => 'Trabalho não encontrado.'], 404);
        }

        return response()->json([
            'ok' => true,
            'jobId' => $jobId,
            'status' => (string) ($state['status'] ?? 'queued'),
            'url' => $state['url'] ?? null,
            'draftId' => $state['draftId'] ?? null,
            'error' => $state['error'] ?? null,
        ]);
    }

    /**
     * GET /api/studio/dublagem/idiomas
     * Lista idiomas de dublagem (cache de 1h) com idiomas prioritários no topo.
     */
    public function idiomasDublagem(): JsonResponse
    {
        $cacheKey = 'studio:dublagem:idiomas:v1';
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return response()->json([
                'ok' => true,
                'languages' => $cached,
            ]);
        }

        $rawLanguages = [];
        $sucesso = false;

        try {
            $res = EngineClient::make(30)->get('/v1/heygen/translation-languages');
            if ($res->successful()) {
                $body = $res->json();
                $rawLanguages = is_array($body)
                    ? (is_array($body['languages'] ?? null) ? $body['languages'] : (array_is_list($body) ? $body : []))
                    : [];
                $sucesso = true;
            }
        } catch (\Throwable $e) {
            Log::warning('HeygenStudioController: falha ao buscar idiomas de dublagem', ['error' => $e->getMessage()]);
        }

        $sorted = $this->ordenarIdiomas($rawLanguages);

        if ($sucesso) {
            Cache::put($cacheKey, $sorted, now()->addHour());
        }

        return response()->json([
            'ok' => true,
            'languages' => $sorted,
        ]);
    }

    /**
     * POST /api/studio/dublagem
     * Valida vídeo da galeria (anti-SSRF), debita créditos (40 speed / 70 precision) e enfileira job.
     */
    public function dublarVideo(Request $r): JsonResponse
    {
        $tenant = $this->tenant($r);

        $data = $r->validate([
            'videoUrl' => ['required', 'string', 'max:2000'],
            'outputLanguage' => ['required', 'string', 'max:80'],
            'mode' => ['nullable', 'string', 'in:speed,precision'],
            'title' => ['nullable', 'string', 'max:160'],
            'draftId' => ['nullable', 'integer'],
        ]);

        $videoUrl = StudioController::ownMediaUrl((string) $data['videoUrl']);
        if ($videoUrl === null) {
            return response()->json(['ok' => false, 'error' => 'O vídeo precisa estar hospedado na sua galeria.'], 422);
        }

        $mode = (string) ($data['mode'] ?? 'speed');
        $outputLanguage = trim((string) $data['outputLanguage']);
        $title = trim((string) ($data['title'] ?? ''));
        $draftId = $this->resolveDraftId($tenant, isset($data['draftId']) ? (int) $data['draftId'] : null);

        $creditCost = self::DUBLAGEM_CREDITS[$mode];

        if (! $this->usage->tryConsume($tenant, 'video', 1, $creditCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite de vídeos do plano atingido.'], 402);
        }

        $jobId = (string) Str::uuid();
        $userId = (int) $r->user()->id;

        $payload = array_filter([
            'videoUrl' => $videoUrl,
            'outputLanguage' => $outputLanguage,
            'mode' => $mode,
            'title' => $title !== '' ? $title : null,
        ], static fn ($v) => $v !== null);

        Cache::put(TranslateVideoJob::cacheKey($jobId), [
            'tenant_id' => $tenant->id,
            'user_id' => $userId,
            'status' => 'queued',
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        TranslateVideoJob::dispatch(
            $jobId,
            $tenant->id,
            $userId,
            $draftId,
            $payload,
            $creditCost,
        );

        return response()->json([
            'ok' => true,
            'jobId' => $jobId,
            'status' => 'queued',
        ], 202);
    }

    /**
     * GET /api/studio/dublagem/{jobId}
     * Retorna estado da dublagem somente para o tenant dono (404 caso contrário).
     */
    public function statusDublagem(Request $r, string $jobId): JsonResponse
    {
        $tenant = $this->tenant($r);
        $state = Cache::get(TranslateVideoJob::cacheKey($jobId));

        if (! is_array($state) || (int) ($state['tenant_id'] ?? 0) !== $tenant->id) {
            return response()->json(['ok' => false, 'error' => 'Trabalho não encontrado.'], 404);
        }

        return response()->json([
            'ok' => true,
            'jobId' => $jobId,
            'status' => (string) ($state['status'] ?? 'queued'),
            'url' => $state['url'] ?? null,
            'srtUrl' => $state['srtUrl'] ?? null,
            'vttUrl' => $state['vttUrl'] ?? null,
            'draftId' => $state['draftId'] ?? null,
            'error' => $state['error'] ?? null,
        ]);
    }

    private function tenant(Request $r): Tenant
    {
        $t = TenantScope::activeTenant() ?? $r->user()->tenant;
        abort_unless($t instanceof Tenant, 404, 'Usuário sem tenant.');

        return $t;
    }

    private function resolveDraftId(Tenant $tenant, ?int $draftId): ?int
    {
        if ($draftId === null) {
            return null;
        }

        $exists = Draft::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('id', $draftId)
            ->exists();

        abort_unless($exists, 404, 'Rascunho não encontrado.');

        return $draftId;
    }

    private function resolveProfile(Tenant $tenant, ?int $profileId): ?Profile
    {
        if ($profileId !== null && $profileId > 0) {
            $perfil = Profile::where('tenant_id', $tenant->id)->where('id', $profileId)->first();
            if ($perfil) {
                return $perfil;
            }
        }

        return PronunciaController::perfilPadrao($tenant);
    }

    /**
     * Coloca os idiomas prioritários no topo preservando a ordem relativa dos demais.
     *
     * @param  array<array-key,mixed>  $languages
     * @return list<mixed>
     */
    private function ordenarIdiomas(array $languages): array
    {
        $priorityRank = array_flip(array_map('strtolower', self::IDIOMAS_PRIORITARIOS));
        $indexed = [];
        foreach (array_values($languages) as $idx => $item) {
            $name = '';
            if (is_string($item)) {
                $name = $item;
            } elseif (is_array($item)) {
                $name = (string) ($item['name'] ?? $item['label'] ?? $item['language'] ?? '');
            }
            $key = strtolower(trim($name));
            $rank = $priorityRank[$key] ?? (1000 + $idx);
            $indexed[] = ['rank' => $rank, 'idx' => $idx, 'item' => $item];
        }

        usort($indexed, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank'] ?: $a['idx'] <=> $b['idx']);

        return array_values(array_map(static fn (array $row) => $row['item'], $indexed));
    }
}
