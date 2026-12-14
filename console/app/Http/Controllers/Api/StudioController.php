<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InsufficientCreditsException;
use App\Http\Controllers\Controller;
use App\Jobs\DubVideo;
use App\Jobs\GenerateCarouselPlanJob;
use App\Jobs\GenerateCarouselSlideJob;
use App\Jobs\GenerateCarouselVideoJob;
use App\Jobs\GenerateImageJob;
use App\Jobs\GenerateStoryClipJob;
use App\Jobs\GenerateStoryImageJob;
use App\Jobs\GenerateStoryJob;
use App\Jobs\GenerateVideoJob;
use App\Jobs\PublishDraftJob;
use App\Jobs\RefazerAcabamentoJob;
use App\Models\Character;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\MidiaApagada;
use App\Models\Profile;
use App\Models\Prompt;
use App\Models\Pronuncia;
use App\Models\Scenario;
use App\Models\Tenant;
use App\Services\Concerns\BuildsShortMontage;
use App\Services\Piloto\PilotoMotor;
use App\Services\PublishService;
use App\Services\UsageService;
use App\Support\AgendaEmLote;
use App\Support\Audit;
use App\Support\CanalDoPerfil;
use App\Support\Composer;
use App\Support\EngineClient;
use App\Support\Esteira;
use App\Support\EstiloCatalogo;
use App\Support\FormatVariant;
use App\Support\FundoTransparente;
use App\Support\GenPayload;
use App\Support\IdentityLock;
use App\Support\MarcaAtiva;
use App\Support\MotionPrompt;
use App\Support\Networks;
use App\Support\Piloto\Aprendizados;
use App\Support\RoteiroValidator;
use App\Support\SinalDeUso;
use App\Support\Skills;
use App\Support\TextoFalado;
use App\Support\TituloScore;
use App\Support\ValidaPublicacao;
use App\Support\VolumeDaTrilha;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Porta do dashboard antigo (reachyn-os): fluxo pesquisar→conteúdo→mídia→aprovar→publicar
 * em torno de um "rascunho" (Draft). Substitui os /api/studio/* do Next antigo, agora
 * autenticado (Sanctum) + tenant-scoped, chamando o engine Go.
 */
class StudioController extends Controller implements HasMiddleware
{
    use BuildsShortMontage; // montagem /v1/storyvideo compartilhada com o Estúdio de Animação
    use Concerns\CobraTextoDeIA;
    use Concerns\ResolvesTextModel;

    // RBK-002: gate de assinatura só nos métodos que GASTAM crédito de IA / publicam.
    // Leitura/config (show, *Update, search-keys/config, mediaDelete, upload, publishStatus) ficam livres.
    public static function middleware(): array
    {
        return [
            // Freemium: pesquisa normal (+ resumo embutido) liberada também no TRIAL.
            // A cota diária do trial é aplicada dentro de research() (tryConsumeDaily).
            new Middleware('trial-or-subscribed', only: ['research']),
            // Gerar/publicar e derivados que gastam IA: exigem plano pago (trial NÃO libera).
            // deepResearch fica aqui: pesquisa profunda continua Studio-only (check interno premium).
            // Histórias (stickman): agora em TODOS os planos pagos — cobrado por CRÉDITOS (F4), não
            // mais exclusivo do Studio. O custo está nos débitos por cena (image/video/short).
            // GERAÇÃO (créditos) — exige item de plano. 'submit' NÃO está aqui: publicar é produto à parte.
            new Middleware('subscribed', only: [
                'deepResearch', 'imagePrompt', 'mediaPrompts', 'searchTest',
                'text', 'media', 'veo', 'thumbnail', 'clip', 'dub', 'voiceClone',
                'story', 'storyScenes', 'storyReference', 'storyReferenceUrl', 'storyCast', 'storyCastGenerate',
                'storyClearMedia', 'storyAudio', 'storyImage', 'storyEditImage', 'storyClip', 'storyVideo', 'storyTexts',
                'storyExport', 'storyFinalUpload',
                // Fusão FoxAssets (2026-08-01): inpaint/refino local gastam crédito de imagem
                // igual a `media` — mesmo gate. `frameToBase` fica FORA (não consome crédito).
                'inpaint', 'refineLocal',
                // 🎞️ Motion: a tela estática sai pelo `media` (já gated); `motionClip` é o clipe.
                'motionClip',
            ]),
            // PUBLICAÇÃO — publicar exige o item de publicação, não o plano de geração.
            // Conteúdo pode ser gerado (plano) OU subido pronto (/studio/upload, sem gate).
            new Middleware('publishing', only: ['submit']),
        ];
    }

    public function __construct(private UsageService $usage) {}

    private function engine(): PendingRequest
    {
        // X-Admin-Token em TODAS as chamadas /v1/* (o engine passou a exigir o token
        // compartilhado nas rotas de geração, não só /v1/admin). Defesa em profundidade.
        return EngineClient::make(600);
    }

    private function tenant(Request $r)
    {
        $t = MarcaAtiva::obrigatoria($r);

        return $t;
    }

    /** Modelo de imagem T2I escolhido pelo cliente (request `model`, slug), validando kind=image +
     *  subtype=text_to_image + plano. Slug ausente/inválido → fallback `$fallback` (a geração nunca
     *  trava; imagem tem default seguro). i2i não tem seletor na Fase 2 (continua nano-banana). */
    private function imageT2IModel(Request $r, ?string $plan, string $fallback, ?string &$trocado = null): ?GenModel
    {
        $chosen = $r->input('model');
        if (is_string($chosen) && trim($chosen) !== '') {
            $gm = GenModel::resolveSelectable($chosen, 'image', $plan);
            if ($gm && $gm->subtype === 'text_to_image') {
                return $gm;
            }
            // Escolha explícita que não resolve (slug inválido, modelo desligado no Filament ou
            // acima do plano) CAI NO PADRÃO de propósito — plano menor não deve travar a geração
            // (CliBridgeImageModelTest::test_plano_menor_cai_no_t2i_padrao_sem_erro). O custo sai
            // do modelo que REALMENTE rodou, então ninguém é cobrado a mais. O que faltava era
            // avisar: o usuário escolhia um motor e recebia outro sem nada na tela.
            $trocado = trim($chosen);
        }

        return GenModel::resolveSelectable($fallback, 'image', $plan);
    }

    /** Persona (estilo) a aplicar na geração, resolvida em TEXTO — o engine recebe o conteúdo
     *  pronto, não um slug: quem guarda o catálogo é o console, onde o cliente edita e cria as
     *  dele na aba Prompts.
     *
     *  Duas origens, nessa ordem: `personaId` (persona salva — o global scope BelongsToTenant
     *  garante que só resolve prompt do próprio tenant, e o kind tem de bater com o alvo) e
     *  `persona` (texto digitado na hora, quando o cliente escolhe "Escrever a minha").
     *  Nenhuma das duas → string vazia = sem persona, comportamento de antes. */
    private function resolvePersona(Request $r, string $kind): string
    {
        // 🎨 CATÁLOGO ÚNICO (`estiloId`): a direção vem do servidor, pelo id — nunca do texto do
        // cliente. `corPersonaId` (persona de Cor do próprio cliente) é anexada dentro do teto.
        $cor = $kind === 'image' ? Prompt::conteudoDoTenant(MarcaAtiva::id($r), $r->input('corPersonaId'), 'image') : '';
        if (($estilo = EstiloCatalogo::direcaoDoRequest($r, $kind)) !== null) {
            return EstiloCatalogo::compor($estilo, $cor);
        }
        if ($id = $r->input('personaId')) {
            $p = Prompt::where('tenant_id', MarcaAtiva::id($r))->personas($kind)->find($id);

            return EstiloCatalogo::compor((string) ($p?->content ?? ''), $cor);
        }
        if ($texto = trim((string) $r->input('persona', ''))) {
            return EstiloCatalogo::compor(mb_substr($texto, 0, 4000), $cor);
        }
        if ($cor !== '') {
            return $cor; // só a cor escolhida: substitui a direção automática, como antes
        }

        // "Automático" (nenhuma persona escolhida) na IMAGEM com estilo fotográfico → a persona
        // BUDO, como o Roteiro já faz (GenerateController::resolvePersona). pedido do dono em
        // 2026-12-06: o Estúdio avulso passava sem direção de fotografia nenhuma. "Nenhum"
        // explícito (semPersona) manda o pedido cru; estilo estilizado (anime/3d/…) não leva BUDO.
        if ($kind !== 'image' || $r->boolean('semPersona')
            || ! in_array((string) $r->input('style', 'realista'), self::ESTILOS_FOTOGRAFICOS, true)) {
            return '';
        }

        return (string) (Prompt::where('tenant_id', MarcaAtiva::id($r))->personas('image')
            ->whereIn('title', Prompt::DIRETOR_FOTO_IMAGEM)->value('content') ?? '');
    }

    /** Estilos em que a direção de fotografia BUDO faz sentido (mesma lista do GenerateController). */
    private const ESTILOS_FOTOGRAFICOS = ['realista', 'cinematico', ''];

    /** Refinadores DISPONÍVEIS agora (GET /api/studio/refiners) — lê o /health do bridge e
     *  devolve só os adapters realmente presentes no host. Assim a UI nunca oferece um motor
     *  que não responde (o cursor/agy podem sumir num reinstall de CLI).
     *
     *  Nomenclatura: desde 2026-07-20 o select mostra o nome REAL da CLI (ordem do dono,
     *  já que só ele usa o Reachyn hoje). ⚠️ Contraria a guideline #6 (white-label) — se
     *  entrar cliente, voltar o mapa pra 'Studio B/C/D' aqui e nos display_name do seeder.
     *  Bridge fora do ar ou sem token → lista vazia → o select some da UI e a geração
     *  segue sem refino. */
    public function refiners(Request $r): JsonResponse
    {
        $this->tenant($r); // exige tenant (rota autenticada)

        $rotulos = ['cursor' => 'cursor', 'agy' => 'agy'];
        $url = (string) config('services.cli_bridge.url', '');
        if ($url === '') {
            return response()->json(['ok' => true, 'refiners' => []]);
        }

        $out = Cache::remember('studio:refiners', 300, function () use ($url, $rotulos) {
            try {
                $resp = Http::timeout(5)->get(rtrim($url, '/').'/health');
                if (! $resp->successful()) {
                    return [];
                }
                $provs = $resp->json('providers') ?? [];
                $list = [];
                foreach ($rotulos as $id => $label) {
                    if (($provs[$id]['present'] ?? false) && ($provs[$id]['can_enhance'] ?? false)) {
                        $list[] = ['id' => $id, 'label' => $label];
                    }
                }

                return $list;
            } catch (\Throwable $e) {
                return []; // bridge fora do ar não pode derrubar a tela de geração
            }
        });

        return response()->json(['ok' => true, 'refiners' => $out]);
    }

    /** CLI do host que REESCREVE o pedido aplicando a persona antes de gerar (cli-bridge).
     *  Allowlist fechada — o valor vai virar nome de processo no host, então nada de texto
     *  livre aqui. Vazio/inválido = sem refino (a persona é só apensada ao prompt). */
    private function resolveRefiner(Request $r): string
    {
        $v = (string) $r->input('refiner', '');

        return in_array($v, ['cursor', 'agy'], true) ? $v : '';
    }

    /** Monta o gen_lines.video do payload a partir do modelo de vídeo escolhido. Provider nativo →
     *  só o primary (engine resolveVideoModel). KIE → provider='kie' + o SPEC de input (capabilities.kie,
     *  schema-driven); o engine trata o fallback internamente se o agregador falhar.
     *  O spec NUNCA é exposto ao cliente — vem do catálogo e só trafega console→engine. */
    private function videoGenLine(GenModel $vm, ?array $quality = null): array
    {
        // Fonte única: GenPayload (unificação 2026-07-16 — era quadruplicado com Filme/Animação).
        return GenPayload::videoGenLine($vm, $quality);
    }

    // videoQuality() / audioModel() / ttsParams() vivem no trait BuildsShortMontage —
    // compartilhados com o Estúdio de Animação (modos Histórias/Quadrinhos).

    /** Persona EFETIVA de texto (Sprint A Hollywood): 🗣️ Voz da Marca do tenant (sempre, se
     *  definida) + o 🎬 Roteirista escolhido (request `persona`). Vira a craft-intro do redator
     *  no engine (/v1/text, /v1/summarize) — o contrato JSON/limites ficam intactos lá. */
    public static function textPersona(Request $r, $t): string
    {
        $parts = [];
        if (($bv = trim((string) ($t->brand_voice ?? ''))) !== '') {
            $parts[] = 'VOZ DA MARCA (aplique SEMPRE — tom, vocabulário e restrições da marca): '.mb_substr($bv, 0, 1200);
        }
        if (($p = trim((string) $r->input('persona'))) !== '') {
            $parts[] = mb_substr($p, 0, 2000);
        }
        // RITMO (S2 — composição de eixos): compõe com a Voz da Marca + roteirista/diretor sem
        // substituí-los. Afeta densidade de voiceover e o pacing dos beats. Vazio = normal.
        $paces = [
            'contemplativo' => 'PACING — contemplative: let scenes breathe, fewer words per beat, lingering moments, calm rhythm; favor mood and silence over information density.',
            'frenetico' => 'PACING — frenetic: fast, punchy, high-energy; short snappy voiceover, quick beat-to-beat momentum, no lingering; every second earns attention.',
        ];
        if (($pc = trim((string) $r->input('pace'))) !== '' && isset($paces[$pc])) {
            $parts[] = $paces[$pc];
        }

        return implode("\n\n", $parts);
    }

    /** Tamanho máximo da letra no Eleven Music v2.5 (o engine recusa acima disso). */
    public const ELEVEN_LETRA_MAX = 5000;

    /** POST /api/studio/music { draftId, prompt, lyrics?, instrumental?, seconds?, model? } → gera UMA faixa (Lyria do Google por padrão;
     *  music-2.6-free é grátis na API) e anexa à galeria do rascunho como áudio (kind=audio, a galeria
     *  renderiza com <audio controls>). Assíncrono (worker → engine /v1/music). Cobrança PROVISÓRIA no
     *  bucket 'image' (barato; o provedor é grátis) — bucket/pricing próprio de música vem depois. */
    public function studioMusic(Request $r)
    {
        $t = $this->tenant($r);
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'música']);
        $prompt = trim((string) $r->input('prompt'));
        if ($prompt === '') {
            return response()->json(['ok' => false, 'error' => 'Descreva a música (estilo, mood, tema).'], 422);
        }
        $instrumental = filter_var($r->input('instrumental', false), FILTER_VALIDATE_BOOLEAN);
        $lyrics = $instrumental ? '' : (string) $r->input('lyrics', '');
        $model = trim((string) $r->input('model', ''));
        // Modelo do ComfyUI pelo slug do catálogo (máquina local, GPU pequena ou servidor remoto, 2026-12-09): vai ao engine o
        // provider_model_id ("yue2"). resolveSelectable respeita quem pode ver (só operador).
        $comfyGm = $model !== '' ? GenModel::resolveSelectable($model, 'audio', $t->plan) : null;
        if ($comfyGm && in_array($comfyGm->provider, ['comfy', 'comfyui', 'google', 'elevenlabs'], true) && $comfyGm->slug === $model) {
            $model = (string) $comfyGm->provider_model_id;
        }
        // Onde a música é gerada vai para a peça (a galeria mostra). Sem escolha = Lyria 3 Pro.
        $motorMusica = $comfyGm?->display_name ?? GenModel::resolveSelectable('audio-lyria-pro', 'audio', $t->plan)?->display_name;
        $isLocalFree = in_array($model, ['yue2', 'comfy', 'audio-local-yue2'], true)
            || str_ends_with($model, ':yue2');
        // Eleven Music v2.5: canta a letra do cliente e entrega a faixa na duração pedida (a letra não
        // pode ser cortada no meio). Com letra o teto combinado é de 120 s.
        $eleven = $comfyGm?->provider === 'elevenlabs';
        $comLetra = trim($lyrics) !== '';
        if ($eleven && $comLetra && mb_strlen($lyrics) > self::ELEVEN_LETRA_MAX) {
            return response()->json(['ok' => false, 'error' => 'A letra passa de '.self::ELEVEN_LETRA_MAX.' caracteres para este modelo. Encurte a letra.'], 422);
        }
        // RESERVE-THEN-CONSUME no bucket 'audio' (0 crédito quando geração local YuE2).
        $cost = $isLocalFree ? 0 : 1;
        if ($cost > 0 && ! $this->usage->tryConsume($t, 'audio', 1)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido.'], 402);
        }
        $debito = $cost > 0 ? $this->usage->ultimoDebito() : null;
        $payload = ['prompt' => $prompt, 'lyrics' => $lyrics, 'instrumental' => $instrumental];
        // Duração: o motor entrega a faixa do tamanho que quiser (~3 min). Com `seconds`, o job
        // corta no fim com fade. 0 = faixa inteira.
        $segundos = (int) $r->input('seconds', 0);
        if (in_array($segundos, [15, 30, 60, 90, 120], true)) {
            if (! ($eleven && $comLetra)) {
                $payload['_max_seconds'] = $segundos;
            }
            $payload['seconds'] = $segundos; // sugestão ao modelo; o corte exato é no job (Eleven com letra: a duração já é exata)
        }
        if ($model !== '') {
            $payload['model'] = $isLocalFree && ! str_contains($model, ':') ? 'yue2' : $model;
        }
        // `solicitacao` = id estável desta encomenda (o `op` do job): o item que o job grava na galeria
        // leva o mesmo `op`. Quem encomenda (o Piloto) lê exatamente esse item, não "a faixa nova".
        $job = new GenerateVideoJob($d->id, $t->id, '/v1/music', $payload, 'audio', $cost, 'music', [], null, 'audio', 0, $motorMusica, $debito);
        dispatch($job);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'solicitacao' => $job->opId, 'message' => 'Música em geração — aparece na galeria em instantes.']);
    }

    /** POST /api/studio/tts { draftId?, text, voice_id?, lang? } → narração AVULSA (TTS), fora do
     *  fluxo de Histórias (ver storyAudio() pra narração por cena de uma história). Sem draftId,
     *  cria um rascunho novo (mesmo padrão de media()). Síncrono — o /v1/tts do engine é rápido. */
    public function tts(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $text = trim((string) $r->input('text'));
        if ($text === '') {
            return response()->json(['ok' => false, 'error' => 'Informe o texto da narração.'], 422);
        }
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr($text, 0, 80)]);

        // Modelo/qualidade da narração (catálogo kind=audio): tier escolhido = bitrate + preço.
        $am = $this->audioModel($r, $t->plan);
        $aq = $this->videoQuality($am, $r);
        $aCost = GenPayload::custoNarracao($am, $aq, $text); // por caractere quando o modelo cobra assim
        // RESERVE-THEN-CONSUME (AUD-002) — bucket 'audio' (separado de imagem), o mesmo do preview de
        // narração de Histórias (storyAudio) e da música (studioMusic). Custo = tier do catálogo.
        if (! $this->usage->tryConsume($t, 'audio', 1, $aCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $debito = $this->usage->ultimoDebito();
        $lang = (string) ($r->input('lang') ?: ($t->content_lang ?? 'pt-BR'));
        $voiceId = GenPayload::vozParaModelo($am, (string) ($r->input('voice_id') ?: $t->voice_id), $lang, (string) ($t->heygen_voice_id ?? ''));
        // ⏱️ timestamps=true → o engine devolve também words [{word,start,end}] + duration: o
        // relógio real da fala, pra sincronizar legenda/corte em montagem EXTERNA à nossa.
        $quer = $r->boolean('timestamps');
        // 🗣️ Voz do canal: a voz recebe o texto FALADO (dicionário do perfil + números por extenso);
        // os timestamps voltam com a grafia original (TextoFalado::realinhar).
        $voz = TextoFalado::preparar($text, Pronuncia::dicionario($t->id, $this->perfilDaVoz($r, $t)?->id), $lang);
        $res = $this->engine()->post('/v1/tts', array_merge(['text' => $voz['texto'] ?: $text, 'voiceId' => $voiceId, 'lang' => $lang], $quer ? ['timestamps' => true] : [], $this->ttsParams($r, $am, $aq)));
        $url = $res->successful() ? (string) $res->json('url') : '';
        if ($url === '') {
            $this->usage->refund($t, 'audio', 1, $aCost, $debito); // geração falhou → estorna

            return response()->json(['ok' => false, 'error' => 'geração de narração falhou'], 502);
        }
        // Volume de entrega: a voz saía com pico em 0 dBFS (geral de 2026-12-11). Falhou = original.
        $url = GenerateVideoJob::cortarAudio($url, 0);
        $media = $this->attach($d, 'audio', $url, ['style' => 'narracao']);

        $out = ['ok' => true, 'draftId' => $d->id, 'url' => $url, 'media' => $media, 'falado' => $voz['texto'], 'avisos' => array_values(array_filter([...(array) $voz['avisos'], self::avisoDaConferencia($res->json('conferencia'))]))];
        if ($quer) {
            $out['words'] = TextoFalado::realinhar(array_values(array_filter((array) $res->json('words'), 'is_array')), $voz['segmentos']);
            $out['duration'] = (float) $res->json('duration');
        }

        return response()->json($out);
    }

    private function draft(Request $r, int|string $id): Draft
    {
        return Draft::where('id', $id)->where('tenant_id', $this->tenant($r)->id)->firstOrFail();
    }

    /** POST /api/studio/research { keyword } → pesquisa + resumo e cria o rascunho. */
    public function research(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $keyword = trim((string) $r->input('keyword'));
        if ($keyword === '') {
            return response()->json(['ok' => false, 'error' => 'informe um tema'], 400);
        }

        // Cota DIÁRIA de pesquisa no TRIAL (anti denial-of-wallet). Assinantes/exempt não
        // passam por aqui: pagam a busca em créditos logo abaixo (exempt só registra).
        $trialResearch = $t->inTrial() && ! $t->hasActivePlan();
        if ($trialResearch && ! $this->usage->tryConsumeDaily($t, 'research', UsageService::RESEARCH_TRIAL_DAILY)) {
            return response()->json([
                'ok' => false,
                'error' => 'research_daily_limit',
                'message' => 'Limite de pesquisas do teste atingido hoje ('.UsageService::RESEARCH_TRIAL_DAILY.'/dia). Assine um plano para liberar.',
            ], 402);
        }

        // Conta paga: a busca custa créditos (config texto_ia.custos.pesquisa). Conta em teste não
        // tem saldo; o teto dela é a cota diária acima. exempt só registra (CreditWallet).
        $custoBusca = $trialResearch ? 0 : $this->custoDeTexto('pesquisa');
        if ($negado = $this->reservaTexto($t, $custoBusca, $debitoBusca)) {
            return $negado;
        }

        $sources = (array) $r->input('sources', ['web']);
        if ($sources === []) {
            $sources = ['web'];
        }
        $payload = ['keyword' => $keyword, 'sources' => $sources];
        // BYOK: chaves de pesquisa do próprio tenant (vazias = usa as do sistema)
        $keys = array_filter((array) ($t->search_keys ?? []), fn ($v) => trim((string) $v) !== '');
        if ($keys !== []) {
            $payload['keys'] = $keys;
        }
        // Principal/fallback por função (tenant ou defaults) → engine respeita a ordem.
        $payload['lines'] = $t->searchLines();
        $res = $this->engine()->post('/v1/research', $payload);
        if (! $res->successful()) {
            if ($trialResearch) {
                $this->usage->refundDaily($t, 'research'); // não cobra a cota do trial por falha nossa
            }
            $this->estornaTexto($t, $custoBusca, $debitoBusca);

            return response()->json(['ok' => false, 'error' => 'pesquisa falhou'], 502);
        }
        $results = $res->json('results') ?? [];
        $answer = (string) $res->json('answer');

        $summary = $answer;
        $brief = '';
        if ($results !== []) {
            // RESUMO cobrado por MODELO (seletor textModel; default Equilibrado). Sem saldo → devolve
            // a pesquisa SEM resumo (o cliente resume depois pelo botão, quando tiver créditos).
            $tm = $this->textModelFor($r, $t->plan);
            $debitoResumo = null;
            try {
                $resumoPago = $this->usage->tryConsume($t, 'text', 1, $tm?->cost_credits);
                $debitoResumo = $resumoPago ? $this->usage->ultimoDebito() : null;
            } catch (InsufficientCreditsException) {
                // A busca já foi paga e entregue: sem saldo pro resumo, devolve sem ele (antes a
                // exceção escapava como 402 e a pesquisa paga se perdia).
                $resumoPago = false;
            }
            if ($resumoPago) {
                $sum = $this->engine()->post('/v1/summarize', ['keyword' => $keyword, 'sources' => $results, 'persona' => self::textPersona($r, $t), 'gen_lines' => $this->textGenLines($tm)]);
                if ($sum->successful()) {
                    $this->ajustaSeReserva($t, $tm, $sum, 1, $debitoResumo);
                    $summary = (string) ($sum->json('summary') ?: $answer);
                    $brief = (string) $sum->json('brief');
                } else {
                    $this->usage->refund($t, 'text', 1, $tm?->cost_credits, $debitoResumo); // falha nossa não cobra
                }
            }
        }

        $research = ['answer' => $answer, 'summary' => $summary, 'brief' => $brief, 'results' => $results];
        $draft = Draft::create(['tenant_id' => $t->id, 'keyword' => $keyword, 'research' => $research]);

        return response()->json(['ok' => true, 'draftId' => $draft->id, 'research' => $research]);
    }

    /** POST /api/studio/resummarize { draftId, persona? } → REGERA o resumo da pesquisa com o
     *  roteirista escolhido (ex.: 📄 Resumidor Executivo), reusando as fontes já coletadas no
     *  rascunho — sem nova pesquisa, sem custo de busca. */
    public function resummarize(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $research = is_array($d->research) ? $d->research : [];
        $results = is_array($research['results'] ?? null) ? $research['results'] : [];
        if ($results === []) {
            return response()->json(['ok' => false, 'error' => 'este rascunho não tem fontes de pesquisa para resumir'], 422);
        }
        // Cobrado por MODELO (seletor textModel; default Equilibrado). Estornado se o engine falhar.
        $tm = $this->textModelFor($r, $t->plan);
        if (! $this->usage->tryConsume($t, 'text', 1, $tm?->cost_credits)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para geração de texto.'], 402);
        }
        $debitoResumoManual = $this->usage->ultimoDebito();
        $sum = $this->engine()->post('/v1/summarize', ['keyword' => $d->keyword, 'sources' => $results, 'persona' => self::textPersona($r, $t), 'gen_lines' => $this->textGenLines($tm)]);
        if (! $sum->successful()) {
            $this->usage->refund($t, 'text', 1, $tm?->cost_credits, $debitoResumoManual);

            return response()->json(['ok' => false, 'error' => 'não foi possível regerar o resumo'], 502);
        }
        $this->ajustaSeReserva($t, $tm, $sum, 1, $debitoResumoManual);
        // Só resumo e brief mudam, sobre a pesquisa atual (o resumo leva segundos no motor).
        $research = Draft::mudar($d->id, function (Draft $x) use ($sum) {
            $research = is_array($x->research) ? $x->research : [];
            $research['summary'] = (string) ($sum->json('summary') ?: ($research['summary'] ?? ''));
            $research['brief'] = (string) ($sum->json('brief') ?: ($research['brief'] ?? ''));

            return ['research' => $research];
        })?->research ?? [];

        return response()->json(['ok' => true, 'research' => $research]);
    }

    /** GET|POST /api/studio/brand-voice → lê/salva a 🗣️ Voz da Marca do tenant (tom, vocabulário,
     *  restrições) — prefixada em TODA geração de texto: posts, resumos, roteiros e locução. */
    public function brandVoice(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        if ($r->isMethod('post')) {
            $t->brand_voice = mb_substr(trim((string) $r->input('brand_voice')), 0, 1200);
            $t->save();
            Audit::log('studio.brand_voice', ['tenant_id' => $t->id, 'len' => mb_strlen((string) $t->brand_voice)]);
        }

        return response()->json(['ok' => true, 'brand_voice' => (string) ($t->brand_voice ?? '')]);
    }

    /** GET|POST /api/studio/brand-kit → lê/salva o 🎨 Brand Kit VISUAL do tenant (cor, contraste, logo,
     *  handle) usado pelo compositor de posts. Pareia com a Voz da Marca (brand_voice). Tudo opcional:
     *  campos vazios caem nos defaults (Tenant::brandKit) — o compositor nunca fica sem identidade. */
    public function brandKit(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        if ($r->isMethod('post')) {
            $hex = fn ($v) => preg_match('/^#[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$/', (string) $v) ? (string) $v : null;
            $t->brand_primary = $hex($r->input('brand_primary'));
            $t->brand_ink = $hex($r->input('brand_ink'));
            $t->brand_handle = ($h = mb_substr(trim((string) $r->input('brand_handle')), 0, 40)) !== '' ? $h : null;
            // logo: só aceita URL do NOSSO storage (anti-SSRF); vazio limpa.
            $logo = trim((string) $r->input('brand_logo_url'));
            $t->brand_logo_url = ($logo !== '' && self::isOwnMediaUrl($logo)) ? $logo : null;
            $t->save();
            Audit::log('studio.brand_kit', ['tenant_id' => $t->id]);
        }

        return response()->json(['ok' => true, 'brand_kit' => $t->brandKit()]);
    }

    /** POST /api/studio/compose { draftId, imageUrl, format?, kicker?, titulo|slides[], subtitulo?, cta?, platforms[]? }
     *  Compositor de posts NATIVO: veste uma imagem crua (do nosso storage) com a identidade da marca
     *  (título, logo, CTA) via next/og no serviço web, e anexa o(s) PNG(s) como nova(s) mídia(s) do draft.
     *  `slides[]` (>1 título) gera um CARROSSEL coeso (mesma arte+marca, pager N/M, kicker no 1º slide e
     *  CTA no último). Não gasta crédito de IA (é composição, não geração) — só compute+storage. Token interno. */
    public function compose(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $draftId = $r->input('draftId');
        if (! $draftId) {
            return response()->json(['ok' => false, 'error' => 'Selecione um rascunho.'], 422);
        }
        $d = $this->draft($r, $draftId);

        // Imagem base: precisa ser do NOSSO storage (anti-SSRF, igual media()).
        $imageUrl = (string) $r->input('imageUrl', '');
        if ($imageUrl === '' || ! self::isOwnMediaUrl($imageUrl)) {
            return response()->json(['ok' => false, 'error' => 'Imagem de base inválida.'], 422);
        }

        // Título único OU carrossel (slides[] = 1 título por slide). Cap 10 slides.
        $slides = array_values(array_filter(
            array_map(fn ($s) => trim((string) $s), (array) $r->input('slides', [])),
            fn ($s) => $s !== ''
        ));
        if ($slides === []) {
            $one = trim((string) $r->input('titulo'));
            if ($one === '') {
                return response()->json(['ok' => false, 'error' => 'Informe o título do post.'], 422);
            }
            $slides = [$one];
        }
        $slides = array_slice($slides, 0, 10);
        $total = count($slides);

        $valid = ['feed', 'retrato', 'story', 'paisagem'];
        $format = in_array($r->input('format'), $valid, true) ? (string) $r->input('format') : 'feed';
        $platforms = Networks::only($r->input('platforms', []));

        if (! Composer::disponivel()) {
            return response()->json(['ok' => false, 'error' => 'Compositor indisponível (config).'], 503);
        }
        $brand = $t->brandKit();
        $kicker = mb_substr(trim((string) $r->input('kicker')), 0, 40);
        $subtitulo = mb_substr(trim((string) $r->input('subtitulo')), 0, 300);
        $cta = mb_substr(trim((string) $r->input('cta')), 0, 40);

        $items = [];
        $media = $d->media ?? [];
        foreach ($slides as $i => $titulo) {
            $content = [
                'imageUrl' => $imageUrl,
                'titulo' => mb_substr($titulo, 0, 200),
                // Carrossel: kicker só no 1º slide, CTA só no último, subtítulo só no post único.
                'kicker' => ($total === 1 || $i === 0) ? ($kicker ?: null) : null,
                'subtitulo' => $total === 1 ? ($subtitulo ?: null) : null,
                'cta' => ($total === 1 || $i === $total - 1) ? ($cta ?: null) : null,
            ];
            if ($total > 1) {
                $content['pager'] = ['index' => $i + 1, 'total' => $total];
            }
            $png = Composer::render(['format' => $format, 'brand' => $brand, 'content' => $content]);
            if ($png === null) {
                if ($items === []) {
                    return response()->json(['ok' => false, 'error' => 'Falha ao compor a imagem.'], 502);
                }
                break; // carrossel parcial: preserva os slides já compostos
            }
            $url = self::storeMedia($png, 'png', 'image');
            $item = array_merge(['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => 'composto', 'platforms' => $platforms, 'composed' => true], Draft::imageMeta($url));
            if ($total > 1) {
                $item['carousel'] = ['index' => $i + 1, 'total' => $total];
            }
            $media = $this->attachImageLocked($d->id, $item, null);
            $items[] = $item;
        }

        Audit::log('studio.compose', ['tenant_id' => $t->id, 'draft_id' => $d->id, 'format' => $format, 'slides' => count($items)]);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'item' => $items[0] ?? null, 'items' => $items, 'media' => $media]);
    }

    /**
     * POST /api/studio/carousel { draftId?, topic, slides?, format?, mode?, lang?, platforms?, personaId?/persona? }
     * 🎠 Gera o PLANO EDITORIAL do carrossel (headline vencedora + arquitetura narrativa de N slides
     * + brief de imagem por slide). ASSÍNCRONO: o front faz polling do rascunho até carousel.status
     * sair de 'generating'.
     *
     * NÃO gera imagem nenhuma e NÃO gasta crédito de imagem. O plano existe pra ser revisado antes
     * do render — que é onde o dinheiro é gasto (N slides = N imagens).
     */
    public function carousel(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $topic = trim((string) $r->input('topic'));
        if ($topic === '') {
            return response()->json(['ok' => false, 'error' => 'Descreva o tema ou cole o conteúdo do carrossel.'], 422);
        }
        $slides = (int) $r->input('slides', 9);
        if (! in_array($slides, [5, 7, 9, 12], true)) {
            $slides = 9;
        }
        $format = in_array($r->input('format'), ['feed', 'retrato', 'story', 'paisagem'], true) ? (string) $r->input('format') : 'retrato';
        $mode = $r->input('mode') === 'arte-total' ? 'arte-total' : 'editorial';
        $lang = in_array($r->input('lang'), ['pt-BR', 'en-US'], true) ? (string) $r->input('lang') : ($t->content_lang ?? 'pt-BR');
        $platforms = Networks::only($r->input('platforms', []));

        $d = $r->input('draftId') ? $this->draft($r, $r->input('draftId')) : null;
        if (! $d) {
            $d = Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr($topic, 0, 80)]);
        }

        // O plano é UMA geração de texto — cobrada pelo modelo do seletor, estornada se falhar.
        $tm = $this->textModelFor($r, $t->plan);
        if (! $this->usage->tryConsume($t, 'text', 1, $tm?->cost_credits)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para geração de texto.'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        $payload = [
            'topic' => $topic,
            'slides' => $slides,
            'lang' => $lang,
            'persona' => self::textPersona($r, $t),
            'brand' => [
                'name' => (string) $t->name,
                'handle' => (string) ($t->brand_handle ?? ''),
                'primary' => (string) ($t->brand_primary ?? Tenant::BRAND_PRIMARY_DEFAULT),
                'has_logo' => trim((string) $t->brand_logo_url) !== '',
            ],
            // As referências da marca mandam nos briefs de imagem. Sem brief lido, o engine cai num
            // registro sóbrio — nunca no escuro por default (erro clássico de carrossel gerado).
            'visual_brief' => (string) ($t->visual_brief ?? ''),
        ];

        $d->update(['carousel' => [
            'topic' => $topic,
            'format' => $format,
            'mode' => $mode,
            'lang' => $lang,
            'platforms' => $platforms,
            'slide_count' => $slides,
            'status' => 'generating',
            // 🎨 Estilo do canal (Paleta de cores): guardado no plano, aplicado em cada slide.
            'estilo_do_canal' => $r->boolean('estilo_do_canal'),
            'profile_id' => is_numeric($r->input('profileId')) ? (int) $r->input('profileId') : null,
            // Assinatura de rodapé repetida em todos os slides: é o que faz o feed parecer coleção
            // curada em vez de N imagens soltas.
            'signature' => trim(now()->format('Y.m.d').' · '.(string) ($t->brand_handle ?? ''), ' ·'),
        ]]);

        GenerateCarouselPlanJob::dispatch($d->id, $t->id, $payload, $tm?->provider_model_id, $tm?->cost_credits, $debito);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'status' => 'generating']);
    }

    /**
     * POST /api/studio/carousel-render { draftId, tone?, only? }
     * 🎠 Renderiza os slides do plano já aprovado. A CAPA vai primeiro e vira referência visual dos
     * internos (que aí rodam em paralelo) — sem isso, saem N imagens avulsas em vez de uma peça.
     *
     * `only` (índice 0-based) re-renderiza UM slide sozinho, usando a capa já pronta como
     * referência: é o caminho barato pra consertar um slide fraco sem repagar o carrossel inteiro.
     *
     * `retomar: true` (A5, revisão 7) refaz só os slides que ficaram em erro — a capa e os
     * dependentes cancelados dela, ou os internos que falharam um a um. Custo = 1 imagem por slide
     * em erro; os slides prontos não são tocados nem cobrados.
     *
     * Custo: 1 imagem POR SLIDE, reservado aqui de uma vez (reserve-then-consume). O usuário vê o
     * total antes de confirmar; se a capa falhar, o job estorna tudo.
     *
     * Cada rodada leva um `attempt` gravado nos slides alvo e repassado ao job: uma resposta
     * atrasada de uma rodada antiga não sobrescreve o slide que outra rodada já refez.
     */
    public function carouselRender(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $c = is_array($d->carousel) ? $d->carousel : [];
        $slides = $c['slides'] ?? [];
        if (! is_array($slides) || $slides === []) {
            return response()->json(['ok' => false, 'error' => 'Gere o plano do carrossel antes de renderizar.'], 422);
        }
        $mode = ($c['mode'] ?? 'editorial') === 'arte-total' ? 'arte-total' : 'editorial';
        $format = in_array($c['format'] ?? '', ['feed', 'retrato', 'story', 'paisagem'], true) ? (string) $c['format'] : 'retrato';
        if ($mode === 'editorial' && ! Composer::disponivel()) {
            return response()->json(['ok' => false, 'error' => 'Compositor indisponível (config).'], 503);
        }
        // Registro tonal: claro por padrão. Escurecer um feed cujas referências são claras é o erro
        // mais comum de carrossel gerado — então o escuro é escolha explícita, nunca default.
        if (in_array($r->input('tone'), ['light', 'dark'], true)) {
            $c['tone'] = (string) $r->input('tone');
            $tom = $c['tone'];
            Draft::mudar($d->id, fn (Draft $x) => ['carousel' => ['tone' => $tom] + (is_array($x->carousel) ? $x->carousel : [])]);
        }

        // Quais slides entram nesta rodada.
        $only = $r->has('only') ? (int) $r->input('only') : null;
        if ($only !== null && ! isset($slides[$only])) {
            return response()->json(['ok' => false, 'error' => 'Slide inexistente.'], 422);
        }
        $capaPronta = trim((string) ($slides[0]['image_url'] ?? '')) !== '';
        $retomar = $only === null && $r->boolean('retomar');
        if ($retomar) {
            $alvos = array_keys(array_filter($slides, fn ($sl) => is_array($sl) && ($sl['status'] ?? '') === 'error'));
            if ($alvos === []) {
                return response()->json(['ok' => false, 'error' => 'Nenhum slide com erro para retomar.'], 422);
            }
        } else {
            $alvos = $only !== null ? [$only] : array_keys($slides);
        }
        // Sem a capa na rodada, os internos dependem de uma capa JÁ pronta (referência visual).
        $semCapaNaRodada = ! in_array(0, $alvos, true);
        if ($semCapaNaRodada && ! $capaPronta) {
            return response()->json(['ok' => false, 'error' => 'Renderize a capa primeiro — ela é a referência visual dos demais slides.'], 422);
        }

        // Modelo e custo: iguais aos da geração de imagem avulsa (i2i quando há referência).
        $weight = $this->usage->weightFor('image');
        $gmT2I = $this->imageT2IModel($r, $t->plan, GenModel::DEFAULT_T2I);
        $gmI2I = GenModel::resolveSelectable('img-referencia', 'image', $t->plan);
        $custo = ($gmI2I?->cost_credits) ?? ($gmT2I?->cost_credits);

        // Reserva a cota de TODOS os slides desta rodada de uma vez: o usuário sabe o custo total
        // antes, e não descobre no meio que acabou a cota com o carrossel pela metade.
        $reservados = 0;
        $debitoDoSlide = []; // índice do slide => id do débito individual dele
        foreach ($alvos as $alvo) {
            if (! $this->usage->tryConsume($t, 'image', $weight, $custo)) {
                foreach ($debitoDoSlide as $debitoReservado) {
                    $this->usage->refund($t, 'image', $weight, $custo, $debitoReservado);
                }

                return response()->json([
                    'ok' => false,
                    'error' => 'Limite do plano atingido: um carrossel de '.count($alvos).' slides consome '.count($alvos).' imagens.',
                ], 402);
            }
            $reservados++;
            $debitoDoSlide[$alvo] = $this->usage->ultimoDebito();
        }

        // Marca os alvos como "renderizando" pra tela sair do estado parado imediatamente.
        foreach ($alvos as $i) {
            $slides[$i]['status'] = 'rendering';
            unset($slides[$i]['error']);
        }
        $c['slides'] = $slides;
        // Marca só os alvos, sobre o carrossel atual: refazer um slide enquanto os outros ainda
        // renderizam regravava os outros com o estado lido antes (a imagem pronta sumia).
        $tentativa = (string) Str::uuid();
        Draft::mudar($d->id, function (Draft $x) use ($alvos, $tentativa) {
            $atual = is_array($x->carousel) ? $x->carousel : [];
            foreach ($alvos as $i) {
                if (isset($atual['slides'][$i])) {
                    $atual['slides'][$i]['status'] = 'rendering';
                    $atual['slides'][$i]['attempt'] = $tentativa;
                    unset($atual['slides'][$i]['error'], $atual['slides'][$i]['cancelado']);
                }
            }

            return ['carousel' => $atual];
        });

        $payloads = [];
        $c['estilo_prompt'] = ! empty($c['estilo_do_canal'])
            ? CanalDoPerfil::promptDoEstilo(CanalDoPerfil::perfil($t->id, $c['profile_id'] ?? null), false) : '';
        foreach ($alvos as $i) {
            $payloads[$i] = $this->carouselSlidePayload($slides[$i], $c, $mode, $format, $gmT2I, $gmI2I, $t, $r, $capaPronta ? (string) $slides[0]['image_url'] : '');
        }

        if ($only !== null || $semCapaNaRodada) {
            // Slides avulsos (cada um com a capa pronta como referência): um job por slide.
            foreach ($alvos as $i) {
                GenerateCarouselSlideJob::dispatch($d->id, $t->id, $i, $payloads[$i], $mode, $format, $weight, $custo, attempt: $tentativa, debitoId: $debitoDoSlide[$i] ?? null);
            }
        } else {
            // Capa primeiro; os internos viajam junto e o job os libera assim que a capa grava.
            $rest = [];
            foreach ($alvos as $i) {
                if ($i !== 0) {
                    $rest[] = ['index' => $i, 'payload' => $payloads[$i], 'debito' => $debitoDoSlide[$i] ?? null];
                }
            }
            GenerateCarouselSlideJob::dispatch($d->id, $t->id, 0, $payloads[0], $mode, $format, $weight, $custo, $rest, $tentativa, $debitoDoSlide[0] ?? null);
        }

        Audit::log('studio.carousel.render', ['tenant_id' => $t->id, 'draft_id' => $d->id, 'slides' => count($alvos), 'mode' => $mode]);

        return response()->json([
            'ok' => true, 'draftId' => $d->id, 'slides' => count($alvos), 'mode' => $mode,
            'message' => $retomar
                ? (count($alvos) === 1 ? 'Slide em geração.' : count($alvos).' slides em geração.')
                : ($only !== null ? 'Slide em geração.' : 'Capa em geração — os demais slides entram assim que ela ficar pronta.'),
        ]);
    }

    /**
     * POST /api/studio/carousel-enhance { draftId, index }
     * ✨ Melhora UM slide do carrossel NO LUGAR.
     *
     * Por que não é o /enhance comum: aquele processa o arquivo final e anexa OUTRA imagem. No
     * carrossel isso dava dois problemas: o upscale por IA mexe nas letras já desenhadas, e o
     * resultado virava um arquivo solto, fora da ordem dos slides. Aqui o que é melhorado é o
     * FUNDO (sem texto); o mesmo texto é recomposto por cima, nítido, e o arquivo do slide é
     * trocado. No modo arte-total (texto dentro da imagem) não há fundo separado: melhora a
     * própria imagem.
     *
     * Custo: o do modelo de melhorar (grátis quando roda na máquina local), estornado se falhar.
     */
    public function carouselEnhance(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $c = is_array($d->carousel) ? $d->carousel : [];
        $slides = is_array($c['slides'] ?? null) ? $c['slides'] : [];
        $i = (int) $r->input('index', -1);
        $bg = trim((string) ($slides[$i]['image_url'] ?? ''));
        if (! isset($slides[$i]) || ($slides[$i]['status'] ?? '') !== 'ready' || ! self::isOwnMediaUrl($bg)) {
            return response()->json(['ok' => false, 'error' => 'Renderize o slide antes de melhorar.'], 422);
        }
        $mode = ($c['mode'] ?? 'editorial') === 'arte-total' ? 'arte-total' : 'editorial';
        $format = in_array($c['format'] ?? '', ['feed', 'retrato', 'story', 'paisagem'], true) ? (string) $c['format'] : 'retrato';
        if ($mode === 'editorial' && ! Composer::disponivel()) {
            return response()->json(['ok' => false, 'error' => 'Compositor indisponível (config).'], 503);
        }

        // Mesma escolha do ✨ Melhorar da galeria: máquina local primeiro (grátis), senão nuvem.
        $gm = GenModel::resolveSelectable(self::UPSCALE_LOCAL, 'image', $t->plan);
        $local = $gm !== null;
        $gm ??= GenModel::resolveSelectable('edit-upscale-pro', 'edit', $t->plan);
        if (! $gm) {
            return response()->json(['ok' => false, 'error' => 'Melhorar está indisponível agora (nenhum motor de ampliação ativo).'], 404);
        }
        $weight = $this->usage->weightFor('image');
        $cost = $gm->cost_credits;
        if (! $this->usage->tryConsume($t, 'image', $weight, $cost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $debitoMelhora = $this->usage->ultimoDebito();

        try {
            $novo = $this->engine()->timeout($local ? 580 : 300)->post(
                '/v1/enhance',
                GenPayload::enhancePayload($gm, self::downscaledImageUrl($bg, $local ? 1024 : 1536), $local ? 'png' : 'jpg')
            )->json('url');
        } catch (\Throwable) {
            $novo = null;
        }
        $novo = is_string($novo) ? trim($novo) : '';
        $final = $novo;
        if ($novo !== '' && $mode === 'editorial') {
            // Sem a recomposição o slide ficaria SEM o texto: nesse caso nada é trocado.
            $final = (string) GenerateCarouselSlideJob::comporSlide($d, $t, $i, $novo, $format);
        }
        if ($novo === '' || $final === '') {
            $this->usage->refund($t, 'image', $weight, $cost, $debitoMelhora);

            return response()->json(['ok' => false, 'error' => 'Não foi possível melhorar este slide. Nada foi cobrado e o slide ficou como estava.'], 502);
        }

        $gravado = GenerateCarouselSlideJob::gravarSlide($d->id, $i, $novo, $final, $mode === 'editorial', true);
        Audit::log('studio.carousel.enhance', ['tenant_id' => $t->id, 'draft_id' => $d->id, 'slide' => $i + 1]);

        return response()->json([
            'ok' => true, 'draftId' => $d->id,
            'carousel' => $gravado['carousel'] ?? $c, 'media' => $gravado['media'] ?? ($d->media ?? []),
        ]);
    }

    /**
     * Palavras/segundo de LEITURA SILENCIOSA de texto curto na tela. Adulto lê prosa a ~3,3–4,2
     * p/s; texto editorial curto, quebrado em blocos e com realce, lê mais rápido que prosa —
     * mas o espectador também precisa VER a imagem. 3,6 é o meio-termo que sobreviveu ao teste.
     */
    private const CARROSSEL_LEITURA_PPS = 3.6;

    /**
     * Motor de VÍDEO do formato Vox.
     *
     * ⚠️ TENTEI TROCAR PRO GEMINI OMNI (2026-08-04) E NÃO DÁ — registrado aqui pra ninguém tentar
     * de novo. O método de origem do formato usa Omni como padrão "por ter custo mais
     * interessante" (40 créditos contra 90), e a troca parecia óbvia. Só que o Omni NÃO aceita
     * quadro inicial: a CLI recusa com "Model does not accept --start-image".
     *
     * E o Vox é i2v por definição — a colagem do GPT Image 2 É a peça, o clipe só a anima. Motor
     * sem quadro inicial não serve, por mais barato que seja. Descoberto do jeito caro: as 6
     * imagens da peça foram geradas e pagas antes de os 6 clipes falharem.
     *
     * Um motor mais barato ainda é desejável (o vídeo é 79% do preço), mas o requisito é
     * inegociável: precisa aceitar `start_image`. O catálogo do bridge agora reporta isso com
     * honestidade (ver higgsmodels.go — a detecção era otimista e mentia).
     *
     * Slug do catálogo, não id do provedor: preço e disponibilidade por plano vêm daqui.
     *
     * ⚠️ 2026-08-04 (histórico): era 'vid-realista' (Seedance 2 pelo agregador). A saída do
     * agregador desativou aquela linha e ninguém repontou esta constante — `resolveSelectable`
     * filtra por `active()`, então o preset devolvia "O motor do formato Vox não está disponível
     * no seu plano" pra TODO mundo. Referência a slug por string é ponteiro solto: o catálogo muda
     * por migration e o código não acompanha. Ver CatalogoIntegridadeTest, que falha quando um
     * slug citado no código sai do ar.
     *
     * ⚠️ 2026-12-05: era 'vid-premium' (Veo). No teste de todos os modelos a chave do Google não
     * tinha Veo (404 no veo-3.1-fast-generate-preview) — o Vox inteiro estava sem motor. Agora é
     * o Hailuo pela assinatura do mmx, que passou no teste.
     */
    public const VOX_VIDEO_SLUG = 'vid-grok';

    /** Reserva do Vox para quem não é operador (2026-12-07): o `vid-mmx-cli` ficou só do operador
     *  (assinatura pessoal), então o cliente usa o MESMO Hailuo 2.3 pela API oficial. */
    public const VOX_VIDEO_SLUG_API = 'vid-grok';

    /** Motor de vídeo do Vox para este usuário: o da CLI (operador) ou o Hailuo pela API. */
    public static function voxVideoModel(?string $plan): ?GenModel
    {
        return GenModel::resolveSelectable(self::VOX_VIDEO_SLUG, 'video', $plan)
            ?? GenModel::resolveSelectable(self::VOX_VIDEO_SLUG_API, 'video', $plan);
    }

    /**
     * 📏 RÉGUA DE LOCUÇÃO da MONTAGEM (fala por cena sobre clipe de duração FIXA).
     *
     * Mesmos números do engine (charsPerSec/narrationRespiro em engine/internal/content/
     * longform.go) e da tela (VideoStudio.tsx): ~12,2 caracteres por segundo, MEDIDO em locução
     * PT-BR, menos ~0,6s de respiro (entrada/saída). Aqui o teto NÃO é fixo em 65 como no Vox:
     * o clipe externo tem a duração que tem, então o teto sai de `duração_real × 12,2`.
     *
     * ⚠️ Mudou a régua no Go? Muda aqui e na tela junto — são as três metades da mesma verdade.
     */
    private const MONTAGEM_CHARS_POR_SEG = 12.2;

    private const MONTAGEM_RESPIRO_SEG = 0.6;

    /**
     * 💳 Saldo do provedor de IA, pra luz de status na tela.
     *
     * O cliente precisa saber ANTES de clicar em gerar. Sem isto ele só descobre que a conta zerou
     * quando a peça sai pela metade — caso real 2026-08-04: 3 de 6 cenas entregues, sem motivo
     * visível na tela. `ok:false` = não deu pra saber; a tela não mostra nada nesse caso (mostrar
     * "0" sem ter perguntado assusta à toa e ensina a ignorar o indicador).
     */
    public function saldoProvedor()
    {
        $res = $this->engine()->get('/v1/saldo');
        if (! $res->successful()) {
            return response()->json(['ok' => false]);
        }

        return response()->json([
            'ok' => (bool) $res->json('ok'),
            'credits' => (float) $res->json('credits'),
        ]);
    }

    /**
     * ✅ ROTEIRO DO VOX, sem gerar mídia. `POST /api/studio/vox-roteiro {prompt, scenes, aspect}`
     * devolve `{ok, beats:[{caption, script, image_prompt}]}` pra tela mostrar e o cliente editar.
     *
     * POR QUE ISTO EXISTE: até aqui a única forma de ler o roteiro era pagar a peça inteira e
     * assistir. Roteiro ruim descoberto no fim = peça toda perdida — em 2026-08-04 foram TRÊS
     * peças (≈600 créditos) pra entregar uma. Escrever o roteiro custa uma chamada de texto;
     * gerar a peça custa uma imagem + um clipe POR CENA. Separar as duas etapas põe a revisão do
     * lado barato.
     *
     * NÃO consome cota de geração de mídia de propósito: é texto, e cobrar por ler o roteiro
     * empurraria o cliente de volta pro "gera e torce", que é o comportamento caro.
     */
    public function voxRoteiro(Request $r)
    {
        $data = $r->validate([
            'prompt' => 'required|string|max:4000',
            'scenes' => 'nullable|integer|min:2|max:12',
            'aspect' => 'nullable|string|max:10',
            'lang' => 'nullable|string|max:10',
            // 📰 Regras EXTRAS de estrutura (seção ROTEIRO da aba /video (estilo Vox)): texto livre que o
            // engine APENDA ao prompt de segmentação padrão — nunca o substitui. Teto aqui e
            // de novo no engine (voxExtra): o corpo vem do navegador.
            'script_rules' => 'nullable|string|max:2000',
            // 🎨 ESTILO da peça (unificação Vídeo+Vox, 2026-08-06). 'vox' = o preset editorial
            // (colagem de papel, motor próprio); qualquer outro valor = caminho GENÉRICO, que é
            // o que a aba Vídeo sempre fez. Só o 'vox' vira `preset` no engine.
            'style' => 'nullable|string|max:40',
            // ⏱️ Duração da CENA — dela sai o teto de caracteres do script (beatScriptSize no
            // engine). O Vox é 6s por doutrina, mas aceita 8s desde 2026-08-30: é o beat do Vox
            // Factory (a ferramenta do Google Labs Flow que a casa usa), cujo teto de 90
            // caracteres sai da MESMA régua de 12,2 c/s. Sem o 8 aqui, um roteiro escrito lá caía
            // em silêncio no clipe de 6s (65 caracteres de fala) e a narração truncava.
            'duration' => 'nullable|string|max:4',
            // 📚 Rascunho pesquisado (plano Physia R1, 2026-12-10): com ele, o material das fontes
            // vai junto e o roteiro só usa fatos de lá. A tela só manda quando o cliente deixa
            // marcado "usar a pesquisa".
            'draftId' => 'nullable|integer',
        ]);

        $vox = ($data['style'] ?? 'vox') === 'vox';
        $duration = in_array($data['duration'] ?? '', ['5', '6', '8', '10'], true) ? (string) $data['duration'] : ($vox ? '6' : '5');
        $payload = [
            'prompt' => $data['prompt'],
            'scenes' => (int) ($data['scenes'] ?? 6),
            'aspect' => $data['aspect'] ?? '9:16',
            'lang' => $data['lang'] ?? 'pt-BR',
            // No Vox só 6 ou 8 (o formato é de beat curto); pedido fora disso volta pra doutrina.
            'duration' => $vox ? (in_array($duration, ['6', '8'], true) ? $duration : '6') : $duration,
        ];
        if ($vox) {
            $payload['preset'] = 'vox';
        }
        // 🧠 Regras de ofício da etapa Roteiro (Skills) entram ANTES das regras do cliente, que só
        // refinam. NÃO no Vox: o preset tem doutrina própria, testada — fica intacta.
        // 📝 Regras do canal (as notas que o dono ligou como regra em "O que o piloto aprendeu")
        // valem em TODO roteiro da marca. O piloto já as manda no script_rules: não repete.
        $doCanal = Aprendizados::noRoteiro(Aprendizados::regrasDaMarca($this->tenant($r)->id));
        $doCliente = trim((string) ($data['script_rules'] ?? ''));
        if ($doCanal !== '' && ! str_contains($doCliente, $doCanal)) {
            $doCliente = trim($doCanal."\n".$doCliente);
        }
        $rules = mb_substr(trim(($vox ? '' : Skills::regrasDoRoteiro()."\n").$doCliente), 0, 2000);
        if ($rules !== '') {
            $payload['extra_rules'] = $rules;
        }

        $draft = null;
        if (! empty($data['draftId'])) {
            $draft = $this->draft($r, $data['draftId']); // escopo do tenant: rascunho alheio = 404
            if ($material = self::materialDaPesquisa($draft)) {
                $payload['material'] = $material;
            }
        }

        // Cobra o modelo escolhido na tela; sem escolha, o preço da config (texto_ia.custos.padrao).
        $t = $this->tenant($r);
        $gm = trim((string) $r->input('textModel')) !== '' ? GenModel::resolveSelectable($r->input('textModel'), 'text', $t->plan) : null;

        return $this->cobrandoTexto($t, 'padrao', $gm, function () use ($r, $t, $gm, $payload, $draft) {
            $res = $this->engine()->post('/v1/beats', $payload + $this->textLinesFor($r));

            $beats = $res->successful() ? (array) $res->json('beats') : [];
            if ($beats === []) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Não consegui escrever o roteiro agora — tente de novo em instantes.',
                ], 422);
            }
            $this->ajustaSeReserva($t, $gm, $res);
            $semLastro = array_values(array_filter((array) $res->json('fatos_sem_lastro', []), 'is_string'));
            SinalDeUso::registrar($t->id, $draft?->id, 'roteiro_gerado', [
                'com_pesquisa' => isset($payload['material']),
                'beats' => count($beats),
                'fatos_sem_lastro' => count($semLastro),
            ]);

            return response()->json(['ok' => true, 'beats' => $beats, 'com_pesquisa' => isset($payload['material']), 'fatos_sem_lastro' => $semLastro]);
        });
    }

    /**
     * 🎬 MONTADOR da aba /video. `POST /api/studio/vox-montar {clipUrls[], draftId?, music?,
     * musicPrompt?, aspect?}` → concatena clipes JÁ NO NOSSO STORAGE (subidos em /api/studio/upload
     * ou escolhidos da galeria) na ordem dada e anexa o filme à galeria como peça Vox.
     *
     * POR QUE ISTO EXISTE: o dono gera clipes fora (ex.: Google Flow) e precisava de um editor
     * externo só pra juntar os MP4s. O caminho de montagem JÁ existia inteiro (/v1/filmassemble →
     * ffmpeg-service /concat-clips, o mesmo da aba Filme) — faltava só uma porta sem exigir o
     * fluxo de keyframes do Filme.
     *
     * 🎙️ 2026-08-06 — deixou de ser SÓ concat: aceita `scripts[]` (a fala de cada clipe),
     * `narration`, `subtitles`, `voice_id` e `durations[]`. O clipe externo agora vira peça
     * completa (voz ancorada por cena + legenda word-level + trilha). Sem `scripts` o
     * comportamento é byte-a-byte o de antes — concat puro.
     *
     * Anti-SSRF: cada URL passa por ownMediaUrl — só mídia do NOSSO domínio entra no concat.
     */
    /** Cenas prontas (com clipe) do storyboard Vox salvo, na ordem — null se não há 2 ou mais. */
    private static function cenasVoxProntas(Draft $d): ?array
    {
        $cenas = [];
        foreach ((array) ($d->story['vox']['beats'] ?? []) as $b) {
            $clip = is_array($b) ? self::ownMediaUrl((string) ($b['clip_url'] ?? '')) : null;
            if ($clip === null) {
                continue;
            }
            $cenas[] = [
                'clip_url' => $clip,
                'image_b_url' => self::ownMediaUrl((string) ($b['frame_b_url'] ?? '')) ?? '',
                'caption' => mb_substr((string) ($b['caption'] ?? ''), 0, 200),
                'script' => mb_substr(trim((string) ($b['script'] ?? '')), 0, 600),
                'sfx' => mb_substr((string) ($b['sfx'] ?? ''), 0, 120),
            ];
        }

        return count($cenas) >= 2 ? $cenas : null;
    }

    /**
     * 🖼️🎵 Campos de capa e faixa pronta da montagem, já validados para o engine — ou a mensagem
     * de erro. Só mídia do NOSSO storage (anti-SSRF, igual aos clipes) e com a extensão certa:
     * uma capa .mp4 ou uma faixa .jpg falhariam minutos depois, no meio da montagem.
     *
     * - coverUrl: imagem sobreposta nos ~5 primeiros quadros do arquivo final (vira a miniatura
     *   no Instagram/WhatsApp). coverFirstFrames ausente = padrão do formato (ligada no 9:16).
     * - musicUrl: faixa pronta no lugar da trilha gerada; o fim dela coincide com o fim do vídeo.
     *
     * @return array<string, mixed>|string
     */
    private static function capaEFaixa(Request $r): array|string
    {
        $out = [];
        $ext = fn (string $u): string => strtolower((string) pathinfo((string) parse_url($u, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (trim((string) $r->input('coverUrl', '')) !== '') {
            $capa = self::ownMediaUrl((string) $r->input('coverUrl'));
            if ($capa === null || ! in_array($ext($capa), ['jpg', 'jpeg', 'png', 'webp'], true)) {
                return 'A capa precisa ser uma imagem (JPG, PNG ou WebP) do seu acervo.';
            }
            $out['coverUrl'] = $capa;
            if ($r->has('coverFirstFrames') && $r->input('coverFirstFrames') !== null) {
                $out['coverFirstFrames'] = $r->boolean('coverFirstFrames');
            }
        }
        if (trim((string) $r->input('musicUrl', '')) !== '') {
            $faixa = self::ownMediaUrl((string) $r->input('musicUrl'));
            if ($faixa === null || ! in_array($ext($faixa), ['mp3', 'm4a', 'aac', 'wav', 'ogg', 'opus', 'flac'], true)) {
                return 'A trilha precisa ser um arquivo de áudio do seu acervo.';
            }
            $out['musicUrl'] = $faixa;
        }

        return $out;
    }

    /**
     * ✅ Gate rápido de conformidade ("nunca diga", abertura forte, fecho sem ressalva e limite de fala)
     * para rodar antes da etapa de Mídia sem gastar créditos de IA/GPU.
     */
    public function revisarRoteiro(Request $r): JsonResponse
    {
        $validated = $r->validate([
            'scripts' => 'required|array|min:1|max:30',
            'scripts.*' => 'nullable|string|max:1200',
            'nuncaDiga' => 'nullable|array|max:100',
            'nuncaDiga.*' => 'string|max:120',
            'maxCharsPerScene' => 'nullable|integer|min:40|max:1200',
        ]);

        /** @var list<string> $scripts */
        $scripts = array_values(array_map(
            static fn (mixed $s): string => (string) ($s ?? ''),
            (array) $validated['scripts'],
        ));
        /** @var list<string> $nuncaDiga */
        $nuncaDiga = array_values(array_map(
            static fn (mixed $s): string => (string) $s,
            (array) ($validated['nuncaDiga'] ?? []),
        ));
        $maxChars = (int) ($validated['maxCharsPerScene'] ?? 260);

        return response()->json(RoteiroValidator::revisarConformidade($scripts, $nuncaDiga, $maxChars));
    }

    /**
     * 🎨 Extrator de Estilo do Canal ("alfaiate na vitrine"): recebe 1–3 clipes do acervo,
     * extrai keyframes via ffmpeg-service (/frames-at) e devolve StyleSpec estruturado.
     */
    public function extrairEstilo(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $validated = $r->validate([
            'videoUrls' => 'required|array|min:1|max:3',
            'videoUrls.*' => 'required|string|max:2048',
            'hint' => 'nullable|string|max:400',
            'profileId' => 'nullable|integer',
            'saveToProfile' => 'nullable|boolean',
        ]);

        $urls = [];
        foreach ((array) $validated['videoUrls'] as $raw) {
            $url = self::ownMediaUrl((string) $raw);
            if ($url === null) {
                return response()->json(['ok' => false, 'error' => 'Os vídeos de referência precisam ser do seu acervo — suba o arquivo primeiro.'], 422);
            }
            $ext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (! in_array($ext, ['mp4', 'mov', 'webm', 'm4v'], true)) {
                return response()->json(['ok' => false, 'error' => 'Apenas arquivos de vídeo (MP4, MOV, WebM, M4V) são aceitos na extração de estilo.'], 422);
            }
            $urls[] = $url;
        }

        $res = EngineClient::make(180)->post('/v1/style/extract', [
            'videoUrls' => $urls,
            'hint' => trim((string) ($validated['hint'] ?? '')),
        ]);
        if (! $res->successful()) {
            return response()->json([
                'ok' => false,
                'error' => (string) ($res->json('error') ?? 'Falha ao extrair estilo dos vídeos.'),
            ], $res->status() >= 400 && $res->status() < 500 ? $res->status() : 502);
        }

        $spec = CanalDoPerfil::normalizarStyleSpec($res->json('styleSpec'));
        if ($spec === null) {
            return response()->json(['ok' => false, 'error' => 'Especificação de estilo vazia.'], 502);
        }

        $profile = null;
        if (! empty($validated['profileId']) || filter_var($validated['saveToProfile'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $profile = CanalDoPerfil::perfil($t->id, $validated['profileId'] ?? null);
            if ($profile !== null) {
                CanalDoPerfil::mudar($profile, fn (array $c) => ['style_spec' => $spec] + $c);
            }
        }

        return response()->json([
            'ok' => true,
            'style_spec' => $spec,
            'frames_analyzed' => (int) ($res->json('framesAnalyzed') ?? 0),
            'prompt' => (string) ($res->json('prompt') ?? ''),
            'tema_legenda' => $profile !== null ? CanalDoPerfil::temaLegenda($profile) : [
                'subtitle_color' => (string) $spec['paleta']['text'],
                'subtitle_accent_color' => (string) $spec['paleta']['accent'],
                'subtitle_border_color' => (string) $spec['paleta']['bg'],
            ],
            'profile_id' => $profile?->id,
        ]);
    }

    /**
     * 🔧 Refino focal de um único elemento do StyleSpec (ex.: "paleta", "camera", "bolhinhas").
     */
    public function refinarEstilo(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $validated = $r->validate([
            'element' => 'required|string|max:120',
            'instruction' => 'required|string|max:500',
            'profileId' => 'nullable|integer',
            'spec' => 'nullable|array',
        ]);

        $profile = CanalDoPerfil::perfil($t->id, $validated['profileId'] ?? null);
        $currentSpec = CanalDoPerfil::normalizarStyleSpec(
            $validated['spec'] ?? ($profile !== null ? (CanalDoPerfil::de($profile)['style_spec'] ?? null) : null)
        );
        if ($currentSpec === null) {
            return response()->json(['ok' => false, 'error' => 'Nenhum estilo encontrado para refinar — extraia um estilo primeiro.'], 422);
        }

        $res = EngineClient::make(90)->post('/v1/style/refine', [
            'spec' => $currentSpec,
            'element' => trim((string) $validated['element']),
            'instruction' => trim((string) $validated['instruction']),
        ]);
        if (! $res->successful()) {
            return response()->json([
                'ok' => false,
                'error' => (string) ($res->json('error') ?? 'Falha ao refinar estilo.'),
            ], $res->status() >= 400 && $res->status() < 500 ? $res->status() : 502);
        }

        $updated = CanalDoPerfil::normalizarStyleSpec($res->json('styleSpec'));
        if ($updated === null) {
            return response()->json(['ok' => false, 'error' => 'Especificação refinada inválida.'], 502);
        }

        if ($profile !== null) {
            CanalDoPerfil::mudar($profile, fn (array $c) => ['style_spec' => $updated] + $c);
        }

        return response()->json([
            'ok' => true,
            'style_spec' => $updated,
            'prompt' => (string) ($res->json('prompt') ?? ''),
            'tema_legenda' => $profile !== null ? CanalDoPerfil::temaLegenda($profile) : [
                'subtitle_color' => (string) $updated['paleta']['text'],
                'subtitle_accent_color' => (string) $updated['paleta']['accent'],
                'subtitle_border_color' => (string) $updated['paleta']['bg'],
            ],
            'profile_id' => $profile?->id,
        ]);
    }

    /**
     * 🧪 Validação barata (preview de ~10s) usando o StyleSpec salvo no perfil antes de montar um vídeo inteiro.
     */
    public function testarEstilo(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $validated = $r->validate([
            'profileId' => 'nullable|integer',
            'spec' => 'nullable|array',
            'tema' => 'nullable|string|max:240',
            'aspect' => 'nullable|string|in:16:9,9:16',
        ]);

        $profile = CanalDoPerfil::perfil($t->id, $validated['profileId'] ?? null);
        $spec = CanalDoPerfil::normalizarStyleSpec(
            $validated['spec'] ?? ($profile !== null ? (CanalDoPerfil::de($profile)['style_spec'] ?? null) : null)
        );
        if ($spec === null) {
            return response()->json(['ok' => false, 'error' => 'Nenhum estilo salvo para testar — extraia um estilo primeiro.'], 422);
        }

        if (! $this->usage->tryConsume($t, 'short', 1)) {
            return response()->json(['ok' => false, 'error' => 'Teste de estilo não está incluído no seu plano (ou o limite acabou).'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        $tema = trim((string) ($validated['tema'] ?? '')) ?: 'Teste visual rápido do estilo do canal em 10 segundos';
        $aspect = (string) ($validated['aspect'] ?? '16:9');
        $d = Draft::create(['tenant_id' => $t->id, 'keyword' => 'teste-estilo-10s']);

        $stylePrompt = $profile !== null && empty($validated['spec'])
            ? CanalDoPerfil::promptDoEstilo($profile)
            : trim((string) ($spec['diretriz_imagem'] ?? '')).' '.trim((string) ($spec['diretriz_video'] ?? ''));

        $payload = [
            'prompt' => trim($tema.' — '.$stylePrompt),
            'scenes' => 2,
            'aspect' => $aspect,
            'narration' => false,
            'subtitles' => false,
            'music' => false,
            'subtitleColor' => (string) $spec['paleta']['text'],
            'subtitleAccentColor' => (string) $spec['paleta']['accent'],
            'subtitleBorderColor' => (string) $spec['paleta']['bg'],
        ];

        GenerateVideoJob::dispatch($d->id, $t->id, '/v1/video', $payload, 'short', 1, 'teste-estilo', [], null, 'video', debitoId: $debito);

        return response()->json([
            'ok' => true,
            'draftId' => $d->id,
            'message' => 'Preview de 10s em geração — confira na Galeria antes de produzir o vídeo completo.',
        ]);
    }

    /**
     * 🖼️ Validação ultrarrápida (1 único quadro) do StyleSpec antes do preview de 10s.
     */
    public function testarEstiloQuadro(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $validated = $r->validate([
            'profileId' => 'nullable|integer',
            'spec' => 'nullable|array',
            'tema' => 'nullable|string|max:240',
            'aspect' => 'nullable|string|in:16:9,9:16,1:1',
        ]);

        $profile = CanalDoPerfil::perfil($t->id, $validated['profileId'] ?? null);
        $spec = CanalDoPerfil::normalizarStyleSpec(
            $validated['spec'] ?? ($profile !== null ? (CanalDoPerfil::de($profile)['style_spec'] ?? null) : null)
        );
        if ($spec === null) {
            return response()->json(['ok' => false, 'error' => 'Nenhum estilo salvo para testar — extraia um estilo primeiro.'], 422);
        }

        if (! $this->usage->tryConsume($t, 'image', 1)) {
            return response()->json(['ok' => false, 'error' => 'Limite de imagens do plano atingido.'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        $tema = trim((string) ($validated['tema'] ?? '')) ?: 'Cena representativa do estilo visual do canal';
        $aspect = (string) ($validated['aspect'] ?? '16:9');
        $d = Draft::create(['tenant_id' => $t->id, 'keyword' => 'teste-estilo-quadro']);

        $stylePrompt = $profile !== null && empty($validated['spec'])
            ? CanalDoPerfil::promptDoEstilo($profile)
            : trim((string) ($spec['diretriz_imagem'] ?? ''));

        // Payload no mesmo formato dos outros dispatches de imagem (array pro /v1/image).
        // Se o dispatch falhar, a cota consumida acima volta e o rascunho órfão some.
        $payload = ['prompt' => trim($tema.' — '.$stylePrompt), 'aspect' => $aspect, 'style' => 'teste-estilo'];
        try {
            GenerateImageJob::dispatch($d->id, $t->id, $payload, 'teste-estilo', 1, debitoId: $debito);
        } catch (\Throwable $e) {
            $this->usage->refund($t, 'image', 1, null, $debito);
            $d->delete();
            report($e);

            return response()->json(['ok' => false, 'error' => 'Não foi possível enfileirar o quadro-teste. Tente de novo.'], 502);
        }

        return response()->json([
            'ok' => true,
            'draftId' => $d->id,
            'message' => 'Quadro-teste em geração — compare lado a lado na Galeria antes de rodar vídeo.',
        ]);
    }

    /**
     * 🔎 Sugestor de temas de alta busca via YouTube Autocomplete (zero custo de IA/API),
     * filtrando automaticamente temas que já estão no backlog do canal.
     */
    public function sugerirTemas(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $validated = $r->validate([
            'seed' => 'required|string|max:120',
            'lang' => 'nullable|string|max:10',
            'profileId' => 'nullable|integer',
            'limit' => 'nullable|integer|min:1|max:40',
        ]);

        $profile = CanalDoPerfil::perfil($t->id, $validated['profileId'] ?? null);
        $backlog = $profile !== null ? (array) (CanalDoPerfil::de($profile)['backlog'] ?? []) : [];

        $res = EngineClient::make(20)->post('/v1/topics/suggest', [
            'seed' => trim((string) $validated['seed']),
            'lang' => (string) ($validated['lang'] ?? 'pt'),
            'exclude' => array_values($backlog),
            'limit' => (int) ($validated['limit'] ?? 20),
        ]);
        if (! $res->successful()) {
            return response()->json([
                'ok' => false,
                'error' => (string) ($res->json('error') ?? 'Falha ao buscar sugestões de temas.'),
            ], 502);
        }

        return response()->json([
            'ok' => true,
            'topics' => (array) ($res->json('topics') ?? []),
            'excluded_from_backlog' => count($backlog),
        ]);
    }

    /**
     * 🎞️ Busca de B-roll (vídeos) e imagens livres de direitos (Pixabay) para baratear a produção.
     */
    public function stockSearch(Request $r): JsonResponse
    {
        $validated = $r->validate([
            'provider' => 'nullable|string|in:pixabay,adobe',
            'query' => 'required|string|max:120',
            'kind' => 'nullable|string|in:video,image',
            'orientation' => 'nullable|string|in:horizontal,vertical',
            'perPage' => 'nullable|integer|min:1|max:24',
        ]);

        $res = EngineClient::make(25)->post('/v1/stock/search', [
            'provider' => (string) ($validated['provider'] ?? 'pixabay'),
            'query' => trim((string) $validated['query']),
            'kind' => (string) ($validated['kind'] ?? 'video'),
            'orientation' => (string) ($validated['orientation'] ?? ''),
            'perPage' => (int) ($validated['perPage'] ?? 12),
        ]);
        if (! $res->successful()) {
            return response()->json([
                'ok' => false,
                'error' => (string) ($res->json('error') ?? 'Banco de mídia indisponível.'),
            ], $res->status() >= 400 && $res->status() < 500 ? $res->status() : 502);
        }

        return response()->json([
            'ok' => true,
            'items' => (array) ($res->json('items') ?? []),
        ]);
    }

    public function voxMontar(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $r->validate([
            'clipUrls' => 'required|array|min:2|max:12',
            'clipUrls.*' => 'string|max:2048',
            'musicPrompt' => 'nullable|string|max:300',
            // 🎙️ MONTAGEM COMPLETA (2026-08-06): a fala de CADA clipe. Alinhada por índice com
            // clipUrls; item vazio = cena muda. Vazio/ausente = concat puro, como sempre foi.
            'scripts' => 'nullable|array|max:12',
            'scripts.*' => 'nullable|string|max:600',
            // Duração REAL de cada clipe (s), medida no arquivo. Serve pra CORTAR a fala que não
            // cabe: o /concat-clips NÃO estica o clipe — fala maior vaza pra próxima cena e a
            // última é cortada (ver longform.go:169 e anchor_voice_starts no ffmpeg-service).
            'durations' => 'nullable|array|max:12',
            'durations.*' => 'nullable|numeric',
            'voice_id' => 'nullable|string|max:64',
            // 🖼️ Capa nos primeiros quadros e 🎵 faixa pronta casada com o fim (2026-12-10).
            'coverUrl' => 'nullable|string|max:2048',
            'coverFirstFrames' => 'nullable|boolean',
            'musicUrl' => 'nullable|string|max:2048',
        ]);
        $capaEFaixa = self::capaEFaixa($r);
        if (is_string($capaEFaixa)) {
            return response()->json(['ok' => false, 'error' => $capaEFaixa], 422);
        }

        // Só URLs do nosso storage E com extensão de vídeo — um .jpg no meio derrubaria o concat
        // no ffmpeg com um erro ilegível, minutos depois. Recusa clara agora é mais barata.
        $clips = [];
        foreach ((array) $r->input('clipUrls') as $u) {
            $url = self::ownMediaUrl((string) $u);
            if ($url === null) {
                return response()->json(['ok' => false, 'error' => 'Um dos clipes não é do seu acervo — suba o arquivo primeiro.'], 422);
            }
            $ext = strtolower((string) pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
            if (! in_array($ext, ['mp4', 'mov', 'webm', 'm4v'], true)) {
                return response()->json(['ok' => false, 'error' => 'Só clipes de vídeo entram na montagem.'], 422);
            }
            $clips[] = $url;
        }

        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'vox-montagem']);

        $aspect = in_array($r->input('aspect'), ['9:16', '16:9'], true) ? (string) $r->input('aspect') : '9:16';

        // 📰 VOX: valida cenas e voz ANTES de debitar créditos — evita cobrar e estornar em erro de entrada.
        $isVoxStory = $r->input('style') === 'vox' && ($cenas = self::cenasVoxProntas($d)) !== null;
        $voxNarration = false;
        $voxVoiceId = null;
        if ($isVoxStory) {
            $voxNarration = filter_var($r->input('narration', true), FILTER_VALIDATE_BOOLEAN);
            $voxBlockers = RoteiroValidator::blockers(RoteiroValidator::validarCenasVox($cenas, $voxNarration));
            if ($voxBlockers !== []) {
                return response()->json([
                    'ok' => false,
                    'error' => $voxBlockers[0]['message'],
                    'issues' => $voxBlockers,
                ], 422);
            }
            // idioma EFETIVO do Vox = o do próprio rascunho (o mesmo que vai no payload), não o do pedido/tenant
            $voxVoiceId = $voxNarration ? $this->voiceIdEscolhida($r, $t, (string) ($d->story['vox']['lang'] ?? 'pt-BR')) : null;
            if ($voxVoiceId === false) {
                return response()->json(['ok' => false, 'error' => 'Voz de narração inválida — escolha um narrador da lista.'], 422);
            }
        }

        // Mesmo preço da montagem da aba Filme: 1 short (a trilha gerada já está no bucket).
        if (! $this->usage->tryConsume($t, 'short', 1)) {
            return response()->json(['ok' => false, 'error' => 'Montagem de vídeo não está incluída no seu plano (ou o limite acabou).'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        // 📰 VOX: as cenas aprovadas do storyboard salvo montam com o MESMO acabamento do filme
        // completo do formato (2ª arte por cena, SFX, corte com rastro, tipografia animada) via
        // /v1/voxassemble. A fonte é o rascunho (verdade do servidor), não a lista do navegador.
        if ($isVoxStory) {
            $payload = [
                'cenas' => $cenas, 'aspect' => $aspect, 'lang' => (string) ($d->story['vox']['lang'] ?? 'pt-BR'),
                'narration' => $voxNarration, 'voiceId' => (string) ($voxVoiceId ?? ''),
                'ttsModel' => (string) $this->modeloVozPedido($r, $t)?->provider_model_id,
                'subtitles' => $voxNarration && filter_var($r->input('subtitles', false), FILTER_VALIDATE_BOOLEAN),
                // Tamanho da legenda (0 = padrão do formato); a tipografia do Vox continua a dele.
                'music' => filter_var($r->input('music', true), FILTER_VALIDATE_BOOLEAN),
                'musicVolume' => VolumeDaTrilha::valor($r),
                'musicPrompt' => mb_substr(trim((string) $r->input('musicPrompt', '')), 0, 300),
                // Estilo das letras (posição, fonte, tamanho, cores, caixa). A animação é a do formato:
                // o que não vier fica no padrão do Vox.
            ] + array_diff_key(self::subtitleStyleFrom($r), ['subtitleAnim' => 1]) + $capaEFaixa;
            GenerateVideoJob::dispatch($d->id, $t->id, '/v1/voxassemble', $payload, 'short', 1, 'vox', Networks::only($r->input('platforms', [])), null, 'video', debitoId: $debito);

            return response()->json(['ok' => true, 'draftId' => $d->id, 'message' => 'Filme em montagem — aparece na Galeria (categoria Vox) em alguns minutos.']);
        }

        $payload = [
            'clipUrls' => $clips,
            // Trilha OPCIONAL (default ligada, como no Filme): o /v1/filmassemble gera a música
            // e mixa por baixo do áudio original dos clipes.
            'music' => filter_var($r->input('music', true), FILTER_VALIDATE_BOOLEAN),
            'musicVolume' => VolumeDaTrilha::valor($r),
            'musicPrompt' => mb_substr(trim((string) $r->input('musicPrompt', '')), 0, 300),
            'aspect' => $aspect,
        ] + $capaEFaixa;

        // ── 🎙️ MONTAGEM COMPLETA — narração POR CENA + legenda (2026-08-06) ──────────────────
        // Até aqui o montador SÓ concatenava: quem exportava os clipes de fora (Google Flow etc.)
        // subia o vídeo cru e não tinha como completar a peça. O caminho já existia inteiro e
        // ninguém o usava daqui: `scripts` (locução por cena) → /v1/filmassemble → ffmpeg-service
        // /concat-clips, que ancora cada fala no início da sua cena (anchor_voice_starts) e queima
        // a legenda word-level. Sem `scripts` o payload é byte-a-byte o de antes (concat puro).
        $scripts = [];
        foreach ((array) $r->input('scripts', []) as $s) {
            $scripts[] = mb_substr(trim((string) $s), 0, 600);
        }
        $scripts = array_slice($scripts, 0, count($clips));
        if (array_filter($scripts) !== []) {
            // 📏 TETO POR CENA, cobrado no servidor. O concat NÃO estica o clipe: fala maior que a
            // cena vaza pra próxima e a última é cortada. A tela já barra antes (contador N/teto),
            // mas o corpo vem do navegador — aqui é a rede de baixo, com a MESMA régua do engine
            // (charsPerSec = 12,2 em engine/internal/content/longform.go).
            $durs = (array) $r->input('durations', []);
            foreach ($scripts as $i => $s) {
                if ($s === '') {
                    continue;
                }
                $dur = (float) ($durs[$i] ?? 0);
                if ($dur <= 0) {
                    continue; // duração desconhecida → não dá pra calcular teto; segue como veio
                }
                $teto = (int) floor(max(0.0, $dur - self::MONTAGEM_RESPIRO_SEG) * self::MONTAGEM_CHARS_POR_SEG);
                if ($teto > 0 && mb_strlen($s) > $teto) {
                    return response()->json([
                        'ok' => false,
                        'error' => sprintf('A fala da cena %d tem %d caracteres e só cabem %d nos %.1fs do clipe — encurte antes de montar (a montagem não estica o vídeo: a fala vazaria pra cena seguinte).', $i + 1, mb_strlen($s), $teto, $dur),
                    ], 422);
                }
            }
            $narration = filter_var($r->input('narration', true), FILTER_VALIDATE_BOOLEAN);
            if ($narration) {
                // Voz validada contra a allowlist do provedor (mesma regra do media()): id ruim
                // tem de virar 422 agora, não um job cobrado que morre no provedor minutos depois.
                $voiceId = $this->voiceIdEscolhida($r, $t);
                if ($voiceId === false) {
                    return response()->json(['ok' => false, 'error' => 'Voz de narração inválida — escolha um narrador da lista.'], 422);
                }
                $payload['scripts'] = $scripts;
                $payload['narration'] = true;
                $payload['voiceId'] = $voiceId;
                if ($am = $this->modeloVozPedido($r, $t)) {
                    $payload['ttsModel'] = $am->provider_model_id;
                }
                // Legenda word-level só existe COM narração (é o áudio que dá os tempos) — o
                // ffmpeg-service já impõe isso (`subtitles and narration`); dizer aqui evita
                // mandar um estilo de legenda que ninguém leria.
                if (filter_var($r->input('subtitles', false), FILTER_VALIDATE_BOOLEAN)) {
                    $payload['subtitles'] = true;
                    $payload = array_merge($payload, self::subtitleStyleFrom($r));
                    // 📰 Montagem ÚNICA: a peça Vox sai com a MESMA tipografia animada do formato
                    // (condensada carimbando palavra a palavra) — antes só o "Gerar Filme Completo"
                    // a produzia, e a montagem cena a cena avisava que não tinha.
                    if ($r->input('style') === 'vox') {
                        $payload['subtitleAnim'] = 'vox';
                    }
                }
            }
        }
        // style 'vox' → a galeria classifica como peça Vox (catOf em galeria/page.tsx), não
        // como clipe solto — mesma razão do preset vox no media().
        GenerateVideoJob::dispatch($d->id, $t->id, '/v1/filmassemble', $payload, 'short', 1, 'vox', Networks::only($r->input('platforms', [])), null, 'video', debitoId: $debito);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'message' => 'Filme em montagem — aparece na Galeria (categoria Vox) em alguns minutos.']);
    }

    /**
     * 💾 STORYBOARD do Vox persistido no rascunho (V2 — regeneração por beat). `POST
     * /api/studio/vox-storyboard {beats[], draftId?, tema?, aspect?, vox_style_extra?,
     * vox_direction_extra?}` → grava em story.vox e devolve o estado salvo.
     *
     * POR QUE PERSISTIR: o fluxo cena a cena atravessa VÁRIOS requests (gerar cena → olhar →
     * regenerar → montar), e o storyboard só no estado do navegador morria num F5 — com as cenas
     * já pagas apontando pra um roteiro que não existe mais. `story.vox` é uma CHAVE PRÓPRIA
     * dentro do json `story` existente (nada de tabela/coluna nova): o fluxo de Histórias só lê
     * story.scenes, então os dois coexistem no mesmo rascunho.
     *
     * clip_url é PRESERVADO por índice quando script e image_prompt não mudaram — editar a frase
     * ou a ilustração invalida a cena (ela foi gerada do texto antigo) e derruba o clipe daquele
     * índice, que volta a pedir geração. Manter clipe de texto velho seria mentir na tela.
     */
    public function voxStoryboard(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $r->validate([
            'beats' => 'required|array|min:1|max:12',
            'tema' => 'nullable|string|max:4000',
            'estilo_do_canal' => 'nullable|boolean',
            'profileId' => 'nullable|integer',
            'aspect' => 'nullable|string|max:10',
            'vox_style_extra' => 'nullable|string|max:2000',
            'vox_direction_extra' => 'nullable|string|max:2000',
            // 🎙️ Narrador escolhido na tela. Vazio = padrão da conta (voz do tenant).
            'voice_id' => 'nullable|string|max:64',
            // 🎨 Unificação Vídeo+Vox (2026-08-06): a peça guarda o ESTILO, o MOTOR e a DURAÇÃO
            // da cena junto do storyboard. O fluxo cena a cena atravessa dias — a cena regerada
            // amanhã tem de sair no mesmo estilo/motor que estava na tela quando o roteiro foi
            // aprovado, senão a emenda aparece na montagem.
            'style' => 'nullable|string|max:40',
            'model' => 'nullable|string|max:64',
            'duration' => 'nullable|string|max:4',
            // 🎬 Gerador ÚNICO de cena (CenaController): o que o quadro e o clipe de CADA cena leem
            // do storyboard salvo — estilo do catálogo (a direção é resolvida no servidor), os
            // personagens da biblioteca (trava de identidade + imagem de referência), a imagem base
            // e o motor de imagem do quadro.
            'estilo_id' => 'nullable|string|max:60',
            'char_ids' => 'nullable|array|max:3',
            'char_ids.*' => 'integer',
            'img_base' => 'nullable|string|max:2000',
            'image_model' => 'nullable|string|max:64',
            // 🔗 Continuidade entre cenas (só genérico): o quadro inicial da cena N+1 é o final da N.
            'encadear' => 'nullable',
            // 🎭 Clipe direto do personagem, sem quadro (só motor com `ref_video`, hoje o Grok).
            'sem_quadro' => 'nullable',
        ]);
        // Valida ANTES de gravar: id inválido salvo no rascunho só apareceria lá na frente, na
        // geração do filme, com a peça inteira paga.
        $voiceId = $this->voiceIdEscolhida($r, $t);
        if ($voiceId === false) {
            return response()->json(['ok' => false, 'error' => 'Voz de narração inválida — escolha um narrador da lista.'], 422);
        }
        $beats = self::voxBeatsFrom($r); // mesma allowlist/sanitização do caminho monolítico
        if ($beats === []) {
            return response()->json(['ok' => false, 'error' => 'Storyboard vazio — gere os capítulos antes de salvar.'], 422);
        }
        // 🎨 Estilo do canal (Paleta de cores → profiles.canal.style_spec) no fim da descrição de cada
        // quadro. Fora do Vox, que tem visual próprio. Idempotente: quadro que já termina com o
        // bloco não ganha outro, então salvar de novo não empilha e não derruba quadro aprovado.
        if ($r->boolean('estilo_do_canal') && ($r->input('style') ?? 'vox') !== 'vox') {
            $beats = CanalDoPerfil::beatsComEstilo($beats, CanalDoPerfil::promptDoEstilo(CanalDoPerfil::perfil($t->id, $r->input('profileId'))));
        }

        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr(trim((string) $r->input('tema', '')), 0, 120) ?: 'vox']);

        $vox = null;
        DB::transaction(function () use ($d, $r, $beats, $voiceId, &$vox) {
            $locked = Draft::lockForUpdate()->find($d->id);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $old = $story['vox']['beats'] ?? [];
            foreach ($beats as $i => $b) {
                // QUADRO depende da ilustração; CLIPE depende do quadro E da frase. Mudou a
                // ilustração → o quadro (e a aprovação) e o clipe daquela cena caem; mudou só a
                // frase → o quadro e a aprovação ficam, o clipe cai. Mantê-los seria mentir na tela.
                // O card (motion_dsl) conta como arte: trocar a diretiva derruba o clipe renderizado.
                $mesmaArte = isset($old[$i]) && ($old[$i]['image_prompt'] ?? null) === $b['image_prompt']
                    && ($old[$i]['motion_dsl'] ?? '') === ($b['motion_dsl'] ?? '');
                $mesmaFrase = $mesmaArte && ($old[$i]['script'] ?? null) === $b['script'];
                // 🎞️ PAR de quadros (genérico): o quadro FINAL depende do `image_prompt_fim`. Cena com fim
                // pedido no roteiro só tem par completo se o frame_fim_url sobreviveu.
                $pedeFim = trim((string) ($b['image_prompt_fim'] ?? '')) !== '';
                $fimMantido = false;
                if ($mesmaArte && ! empty($old[$i]['frame_url'])) {
                    $beats[$i]['frame_url'] = (string) $old[$i]['frame_url'];
                    $beats[$i]['frame_ok'] = ! empty($old[$i]['frame_ok']);
                    // A 2ª arte só vale se a ilustração dela também não mudou.
                    if (! empty($old[$i]['frame_b_url']) && ($old[$i]['image_prompt_b'] ?? '') === ($b['image_prompt_b'] ?? '')) {
                        $beats[$i]['frame_b_url'] = (string) $old[$i]['frame_b_url'];
                    }
                    // O quadro final só vale se a descrição dele também não mudou (mesma lógica da 2ª arte).
                    if (! empty($old[$i]['frame_fim_url']) && ($old[$i]['image_prompt_fim'] ?? '') === ($b['image_prompt_fim'] ?? '')) {
                        $beats[$i]['frame_fim_url'] = (string) $old[$i]['frame_fim_url'];
                        $fimMantido = true;
                    }
                    if (! empty($old[$i]['frame_encadeado'])) {
                        $beats[$i]['frame_encadeado'] = true;
                    }
                    // Par incompleto não fica aprovado: a aprovação é do PAR.
                    if ($pedeFim && ! $fimMantido) {
                        $beats[$i]['frame_ok'] = false;
                    }
                }
                if ($mesmaFrase && ! empty($old[$i]['clip_url']) && (! $pedeFim || $fimMantido)) {
                    $beats[$i]['clip_url'] = (string) $old[$i]['clip_url'];
                }
                if (isset($old[$i]['pendente'])) {
                    $beats[$i]['pendente'] = $old[$i]['pendente']; // geração em curso não se perde ao salvar
                }
            }
            // 🔗 Cena que continua da anterior (frame_encadeado): o início dela É o final da anterior. Se o
            // final da anterior mudou ou caiu (prompt do fim editado), o início ficou velho — a aprovação e o
            // clipe daquela cena caem (as imagens ficam; refazer o quadro da anterior ressincroniza).
            foreach ($beats as $i => $b) {
                if ($i > 0 && ! empty($b['frame_encadeado']) && ($beats[$i - 1]['frame_fim_url'] ?? '') !== ($b['frame_url'] ?? null)) {
                    $beats[$i]['frame_ok'] = false;
                    unset($beats[$i]['clip_url']);
                }
            }
            $story['vox'] = [
                'tema' => mb_substr(trim((string) $r->input('tema', '')), 0, 4000),
                'aspect' => in_array($r->input('aspect'), ['9:16', '16:9'], true) ? (string) $r->input('aspect') : '9:16',
                'style_extra' => mb_substr(trim((string) $r->input('vox_style_extra', '')), 0, 2000),
                'direction_extra' => mb_substr(trim((string) $r->input('vox_direction_extra', '')), 0, 2000),
                // 🎙️ Narrador da peça, já validado. Guardado JUNTO do storyboard (e não só no
                // navegador) porque o fluxo atravessa dias: o filme gerado amanhã tem de sair na
                // mesma voz que a tela mostrava quando o roteiro foi aprovado.
                // ⚠️ Não invalida clip_url: o clipe cena a cena é MUDO (/v1/voxscene não narra),
                // então trocar de voz não torna cena nenhuma mentirosa.
                'voice_id' => $voiceId,
                // 🎨 Estilo/motor/duração da peça (unificação Vídeo+Vox). 'vox' = preset
                // editorial; qualquer outro = caminho genérico da aba Vídeo. `model` só existe
                // no genérico (o Vox tem motor próprio, VOX_VIDEO_SLUG).
                'style' => mb_substr(trim((string) $r->input('style', 'vox')), 0, 40) ?: 'vox',
                'model' => mb_substr(trim((string) $r->input('model', '')), 0, 64),
                // 8s entrou em 2026-08-30: é o beat do Vox Factory (Google Labs Flow), cujo teto
                // de 90 caracteres sai da mesma régua de 12,2 c/s que a nossa.
                'duration' => in_array($r->input('duration'), ['5', '6', '8', '10'], true) ? (string) $r->input('duration') : '6',
                'estilo_id' => mb_substr(trim((string) $r->input('estilo_id', '')), 0, 60),
                'char_ids' => array_slice(array_values(array_filter(array_map('intval', (array) $r->input('char_ids', [])))), 0, 3),
                'img_base' => (string) (self::ownMediaUrl((string) $r->input('img_base', '')) ?? ''),
                'image_model' => mb_substr(trim((string) $r->input('image_model', '')), 0, 64),
                // 🔗 Plano-sequência: padrão LIGADO no genérico (no Vox não existe, é ignorado).
                'encadear' => filter_var($r->input('encadear', true), FILTER_VALIDATE_BOOLEAN),
                'sem_quadro' => filter_var($r->input('sem_quadro', false), FILTER_VALIDATE_BOOLEAN),
                'beats' => $beats,
            ];
            $upd = ['story' => $story];
            // ✍️ keyword = TEMA do Vox quando o rascunho ainda tem um placeholder: é a keyword
            // que o /v1/text usa pra escrever a copy de publicação (seção "Texto de publicação"
            // da aba /video (estilo Vox)) — placeholder ali = legenda genérica. Keyword REAL (de pesquisa/outro
            // fluxo no mesmo rascunho) não é tocada: não é nossa pra sobrescrever.
            $tema = mb_substr(trim((string) $r->input('tema', '')), 0, 200);
            if ($tema !== '' && in_array($locked->keyword, ['', 'vox', 'vox-montagem', 'upload', 'galeria', 'Publicação'], true)) {
                $upd['keyword'] = $tema;
            }
            $locked->update($upd);
            $vox = $story['vox'];
        });

        return response()->json(['ok' => true, 'draftId' => $d->id, 'vox' => $vox]);
    }

    /**
     * Beats APROVADOS vindos da tela, saneados pro engine.
     *
     * Só passa o que o formato usa (caption/script/image_prompt/image_prompt_b/image_prompt_fim/sfx) e descarta o resto:
     * o corpo vem do navegador, então campo extra aqui é campo que o cliente pode injetar no prompt
     * do modelo. Beat sem `script` é descartado — é ele que vira a narração, e cena muda no meio da
     * peça é pior que cena a menos.
     *
     * ⚠️ `image_prompt_fim` (quadro final do genérico) também: sem ele o roteiro aprovado volta sem o fim da cena.
     * ⚠️ `image_prompt_b` PRECISA estar nesta allowlist. É a arte do segundo plano do beat (ver
     * voxSegundoPlano no engine): se ele cair aqui, o roteiro aprovado volta pro engine sem a
     * segunda imagem e a peça perde metade da densidade visual — sem erro, sem log, só um vídeo
     * mais pobre que o gerado sem aprovação. Campo novo do beat entra AQUI também, sempre.
     *
     * Vazio ⇒ o engine segmenta como sempre (fluxo de uma tacada só, intacto).
     *
     * @return array<int,array{caption:string,script:string,image_prompt:string,image_prompt_b:string,image_prompt_fim:string}>
     */
    private static function voxBeatsFrom(Request $r): array
    {
        // 🧊 Card animado no lugar do clipe de IA: só fora do Vox (colagem tem formato próprio).
        $comCard = ($r->input('style') ?? 'vox') !== 'vox';
        $out = [];
        foreach ((array) $r->input('beats', []) as $b) {
            if (! is_array($b)) {
                continue;
            }
            $script = trim((string) ($b['script'] ?? ''));
            if ($script === '') {
                continue;
            }
            $out[] = [
                'caption' => mb_substr(trim((string) ($b['caption'] ?? '')), 0, 200),
                'script' => mb_substr($script, 0, 600),
                'image_prompt' => mb_substr(trim((string) ($b['image_prompt'] ?? '')), 0, 1200),
                'image_prompt_b' => mb_substr(trim((string) ($b['image_prompt_b'] ?? '')), 0, 1200),
                // Como a cena TERMINA (quadro final do genérico). Vazio no Vox e em roteiro antigo.
                'image_prompt_fim' => mb_substr(trim((string) ($b['image_prompt_fim'] ?? '')), 0, 1200),
                'sfx' => mb_substr(trim((string) ($b['sfx'] ?? '')), 0, 120),
            ] + ($comCard && ($card = mb_substr(trim((string) ($b['motion_dsl'] ?? '')), 0, 300)) !== '' ? ['motion_dsl' => $card] : []);
        }

        // Teto igual ao de cenas: lista gigante vinda do navegador vira custo de IA por cena.
        return array_slice($out, 0, 12);
    }

    /**
     * PISO de tempo (s) que um QUADRO do revelado fica na tela, derivado do bloco que ele acabou
     * de revelar. É piso, não duração final: quando há narração, quem manda é a fala, e este
     * valor só impede que o corte venha antes de dar pra LER o que apareceu.
     *
     * Por que não é um valor fixo: os tetos de palavras do formato (docs/REGRAS-DO-CARROSSEL.md)
     * vão de ≤6 num chapéu a ≤18 numa âncora. Com tempo uniforme, ou o chapéu se arrasta ou a
     * âncora passa antes de dar pra ler — e ninguém volta o Reels.
     *
     * O respiro extra vai pro ÚLTIMO quadro de capa e de assinatura: a capa é o gancho (decide o
     * scroll) e o CTA precisa assentar antes do corte final.
     */
    public static function carrosselDuracaoBloco(string $bloco, string $papel, bool $ultimo, bool $comFala = true): float
    {
        $palavras = count(preg_split('/\s+/u', trim($bloco), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $respiro = $ultimo ? match ($papel) {
            'capa' => 0.8,
            'assinatura' => 1.0,
            default => 0.0,
        } : 0.0;

        if (! $comFala) {
            // Vídeo MUDO: ninguém espera a voz, só lê. 3,6 palavras/s é ritmo de locução e deixava
            // 9 slides com 83 s (2026-12-11). Leitura silenciosa corre a ~5 palavras/s.
            return round(min(6.0, max(1.6, 0.6 + $palavras / 5.0 + $respiro)), 2);
        }

        return round(min(9.0, max(2.0, 0.8 + $palavras / self::CARROSSEL_LEITURA_PPS + $respiro)), 2);
    }

    /**
     * Texto de um bloco pronto pra fala. Fecha a frase com ponto: sem pontuação final o TTS sobe
     * a entonação como se fosse pergunta, e a peça inteira soa hesitante.
     */
    public static function carrosselFala(string $bloco): string
    {
        $txt = rtrim(trim($bloco), " \t\n\r.;:,");

        return $txt === '' ? '' : $txt.'.';
    }

    /**
     * POST /api/studio/carousel-video { draftId, narration?, music?, aspect? }
     * 🎞️ Monta os slides JÁ RENDERIZADOS do carrossel num vídeo vertical.
     *
     * DE ONDE VEM O VÍDEO: reusa a montagem do Short (`/v1/storyvideo` → ffmpeg-service
     * `/shortform`), que já transforma imagem em clipe com Ken Burns, sincroniza narração e
     * concatena. Nada de pipeline nova — o que faltava era a fiação e a duração por slide.
     *
     * NÃO GASTA IMAGEM: os PNGs dos slides já existem (`slide_url`). O vídeo é compute, não
     * geração — por isso o custo é o de montagem slides-only (40 créd), o mesmo já praticado na
     * história sem clipe (ver storyVideo), e não os 440 do Short com vídeo.
     *
     * LEGENDA DESLIGADA SEMPRE: o texto já está DESENHADO no slide pelo compositor. Queimar
     * legenda por cima escreveria a mesma frase duas vezes na tela.
     */
    public function carouselVideo(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $c = is_array($d->carousel) ? $d->carousel : [];
        $slides = is_array($c['slides'] ?? null) ? $c['slides'] : [];
        $prontos = array_filter($slides, fn ($s) => ($s['status'] ?? '') === 'ready' && trim((string) ($s['image_url'] ?? '')) !== '');
        if (count($prontos) < 2) {
            return response()->json([
                'ok' => false,
                'error' => 'Renderize o carrossel antes: o vídeo precisa de pelo menos 2 slides prontos.',
            ], 422);
        }
        if (($c['mode'] ?? 'editorial') !== 'editorial') {
            // No arte-total o texto já está DENTRO da imagem: o vídeo recompõe o texto por cima do
            // fundo e escreveria tudo duas vezes.
            return response()->json([
                'ok' => false,
                'error' => 'O vídeo do carrossel funciona no acabamento Editorial. Neste carrossel o texto faz parte da imagem.',
            ], 422);
        }
        if (! Composer::disponivel()) {
            return response()->json(['ok' => false, 'error' => 'Compositor indisponível (config).'], 503);
        }

        // Narração LIGADA por padrão: um carrossel virado vídeo sem voz é um slideshow mudo, e no
        // feed ele perde pro carrossel original — que ao menos o leitor controla no próprio ritmo.
        // É a voz que dá razão ao formato existir. Desligar é escolha explícita.
        $narracao = filter_var($r->input('narration', true), FILTER_VALIDATE_BOOLEAN);

        // 💳 Montagem slides-only: mesmo preço da história sem clipe (o custo real é TTS + CPU).
        // Não há geração de imagem aqui — os fundos já existem e compor é CPU.
        $custo = 40;
        if (! $this->usage->tryConsume($t, 'short', 1, $custo)) {
            return response()->json(['ok' => false, 'error' => 'Limite de vídeos do plano atingido.'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        $lang = (string) ($c['lang'] ?? ($t->content_lang ?? 'pt-BR'));
        // Os beats reais são montados no job (compor N quadros é lento); aqui só o resto do payload.
        [$montagem, $fxCount, $platforms] = $this->buildShortMontage($r, $t, [], $lang, '9:16');
        unset($montagem['beats']);
        if ($platforms === []) {
            $platforms = Networks::only((array) ($c['platforms'] ?? []));
        }

        if ($fxCount > 0 && ! $this->usage->tryConsume($t, 'effect', $fxCount)) {
            $this->usage->refund($t, 'short', 1, $custo, $debito);

            return response()->json(['ok' => false, 'error' => 'Créditos insuficientes para os efeitos ('.$fxCount.').'], 402);
        }
        $debitoFx = $fxCount > 0 ? $this->usage->ultimoDebito() : null;

        // Só o estado do vídeo, sobre o carrossel atual (um slide pode estar sendo refeito).
        Draft::mudar($d->id, fn (Draft $x) => ['carousel' => ['video' => ['status' => 'rendering']] + (is_array($x->carousel) ? $x->carousel : [])]);

        GenerateCarouselVideoJob::dispatch($d->id, $t->id, $montagem, $platforms, $custo, $fxCount, $narracao, $debito, $debitoFx);

        Audit::log('studio.carousel.video', [
            'tenant_id' => $t->id, 'draft_id' => $d->id,
            'slides' => count($prontos), 'narracao' => $narracao,
        ]);

        return response()->json([
            'ok' => true, 'draftId' => $d->id, 'slides' => count($prontos),
            'message' => 'Vídeo do carrossel em montagem — aparece na galeria em alguns minutos.',
        ]);
    }

    /**
     * Monta o body do /v1/image de UM slide. No modo editorial o pedido é só o FUNDO (o texto entra
     * na composição), e por isso o prompt proíbe explicitamente letra na imagem: fundo com texto
     * fantasma da IA por baixo do texto real é o defeito mais visível do formato.
     *
     * @param  array<string,mixed>  $slide
     * @param  array<string,mixed>  $c
     * @return array<string,mixed>
     */
    private function carouselSlidePayload(array $slide, array $c, string $mode, string $format, ?GenModel $gmT2I, ?GenModel $gmI2I, Tenant $t, Request $r, string $capaUrl): array
    {
        $img = (array) ($slide['image'] ?? []);
        $brief = trim((string) ($img['subject'] ?? ''));
        $partes = [];
        foreach (['subject' => 'Subject', 'composition' => 'Composition', 'lighting' => 'Lighting', 'color_treatment' => 'Color treatment', 'style' => 'Style', 'mood' => 'Mood', 'metaphor' => 'Metaphor'] as $k => $label) {
            if ($v = trim((string) ($img[$k] ?? ''))) {
                $partes[] = $label.': '.$v;
            }
        }
        if ($partes === []) {
            // Sem brief (o engine degradou nessa etapa) o slide ainda renderiza: cai no tema.
            $partes[] = 'Subject: an editorial photograph that illustrates "'.mb_substr((string) ($c['topic'] ?? ''), 0, 160).'"';
        }
        $prompt = CanalDoPerfil::comEstilo(implode('. ', $partes), (string) ($c['estilo_prompt'] ?? ''), 2400);
        $evitar = trim((string) ($img['avoid'] ?? ''));
        if ($mode !== 'editorial') {
            // Arte-total pede o texto DENTRO da imagem. O brief costuma trazer "no text, no
            // lettering" no `avoid`: as duas ordens juntas faziam slide sair sem texto (2026-12-11).
            $evitar = trim((string) preg_replace('/\b(no|without|avoid)?\s*(any\s+)?(text|lettering|letters|typography|captions?|words|writing)\b[^,.;]*[,.;]?/i', '', $evitar), ' ,.;');
        }
        if ($evitar !== '') {
            $prompt .= '. AVOID: '.$evitar;
        }
        if ($mode === 'editorial') {
            // O texto é composto por cima. Letra gerada aqui vira ruído sob o texto real.
            $prompt .= '. This image is a BACKGROUND PLATE: render NO text, NO lettering, NO captions, NO logos, NO watermarks and NO user interface anywhere in the frame. '.((string) ($slide['role'] ?? '') === 'capa'
                ? 'Keep the lower half darker and visually calm so a headline can be composed on top.'
                : 'Place the main subject in the UPPER half of the frame, fully visible and not cropped at the top: the lower half will be covered by a text panel, so keep it calm and free of anything important.');
        } else {
            $blocks = array_values(array_filter(array_map(fn ($b) => trim((string) $b), (array) ($slide['blocks'] ?? []))));
            if ($blocks !== []) {
                $prompt .= '. Render this exact text inside the image as crisp, correctly spelled typography, without paraphrasing or omitting any block: "'.implode('" / "', $blocks).'"'
                    .'. Typography rules: one bold sans-serif family for the whole piece; the FIRST block is the largest element, later blocks clearly smaller; '
                    .(($c['tone'] ?? 'light') === 'dark' ? 'white text on a dark, low-detail area' : 'dark text on a light, low-detail area')
                    .' with strong contrast; generous margins, nothing touching the edges.';
            }
        }

        $aspect = ['feed' => '1:1', 'retrato' => '4:5', 'story' => '9:16', 'paisagem' => '16:9'][$format] ?? '4:5';
        $refs = [];
        if ($capaUrl !== '' && (int) ($slide['index'] ?? 1) !== 1 && self::isOwnMediaUrl($capaUrl)) {
            $refs[] = $capaUrl;
        }
        $payload = ['prompt' => $prompt, 'aspect' => $aspect, 'style' => 'realista'];
        $gm = $refs !== [] ? $gmI2I : $gmT2I;
        if ($refs !== []) {
            $payload['imageUrls'] = $refs;
        }
        // provider/model (+ spec do motor quando o provider é schema-driven) pela FONTE ÚNICA.
        // Era montado à mão aqui com um ramo `provider === 'kie'` — morto desde a saída do
        // agregador, e que deixava o spec do Magnific de fora justamente por ser um ramo próprio.
        $payload = array_merge($payload, GenPayload::imagePayloadBase($gm));

        return $payload;
    }

    /**
     * POST /api/studio/visual-brief { refs?[] }
     * 🖼️ Lê as referências visuais da marca (visão) e guarda o briefing no tenant: paleta, registro
     * tonal, tipografia, estilo de imagem e assinatura de rodapé. É o bloco que comanda os briefs
     * de imagem do carrossel — as referências mandam, o assunto obedece.
     *
     * Sem `refs` no request, usa os assets do Hub marcados como referência da marca.
     */
    public function visualBrief(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $refs = array_values(array_filter(
            (array) $r->input('refs', []),
            fn ($u) => is_string($u) && self::isOwnMediaUrl($u)   // anti-SSRF: só mídia nossa
        ));
        if ($refs === []) {
            return response()->json(['ok' => false, 'error' => 'Escolha ao menos uma imagem de referência da marca.'], 422);
        }

        return $this->cobrandoTexto($t, 'leitura_visual', null, function () use ($t, $refs) {
            $res = EngineClient::make(150)->post('/v1/visualbrief', ['refs' => array_slice($refs, 0, 6)]);
            $brief = $res->successful() ? trim((string) $res->json('brief')) : '';
            if ($brief === '') {
                return response()->json(['ok' => false, 'error' => 'Não foi possível ler as referências.'], 502);
            }
            $t->update(['visual_brief' => $brief, 'visual_brief_at' => now()]);
            Audit::log('studio.visualbrief', ['tenant_id' => $t->id, 'refs' => count($refs)]);

            return response()->json(['ok' => true, 'brief' => $brief, 'at' => $t->visual_brief_at]);
        });
    }

    /** POST /api/studio/shot-card { draftId, shot:{ imageUrl, projectTitle, shotNumber, shotTitle?, camera?, lighting?, lens?,
     *  movement?, duration?, format?, audio?, voiceover?, directorNote?, keyIdeas?[] } }
     *  Gera um SHOT-CARD (model sheet de storyboard) da cena via next/og (template StoryboardCard) e anexa o PNG como
     *  mídia do draft. Documento por cena — quadro + specs + Director's Note, estilo prancha de produção. O cliente
     *  monta o `shot`; aqui só validamos, compomos (token interno) e salvamos. Não gasta crédito de IA. */
    public function shotCard(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $draftId = $r->input('draftId');
        if (! $draftId) {
            return response()->json(['ok' => false, 'error' => 'Selecione um rascunho.'], 422);
        }
        $d = $this->draft($r, $draftId);

        $shot = (array) $r->input('shot', []);
        $imageUrl = (string) ($shot['imageUrl'] ?? '');
        if ($imageUrl === '' || ! self::isOwnMediaUrl($imageUrl)) {
            return response()->json(['ok' => false, 'error' => 'Gere a imagem da cena antes do shot-card.'], 422);
        }
        $projectTitle = trim((string) ($shot['projectTitle'] ?? ''));
        if ($projectTitle === '') {
            return response()->json(['ok' => false, 'error' => 'Falta o título do projeto.'], 422);
        }

        $token = (string) config('services.web.compose_token');
        if ($token === '') {
            return response()->json(['ok' => false, 'error' => 'Compositor indisponível (config).'], 503);
        }
        $webUrl = rtrim((string) config('services.web.url'), '/').'/api/compose';

        // Sanitiza/limita todos os campos de texto (o cliente monta o shot; não confiar no tamanho).
        $str = fn ($v, $n) => (($s = mb_substr(trim((string) ($v ?? '')), 0, $n)) !== '' ? $s : null);
        $ideas = array_values(array_filter(array_map(
            fn ($s) => mb_substr(trim((string) $s), 0, 80),
            array_slice((array) ($shot['keyIdeas'] ?? []), 0, 8)
        ), fn ($s) => $s !== ''));

        $brand = $t->brandKit();
        $payloadShot = [
            'imageUrl' => $imageUrl,
            'projectTitle' => mb_substr($projectTitle, 0, 80),
            'sequence' => $str($shot['sequence'] ?? null, 40),
            'shotNumber' => max(1, (int) ($shot['shotNumber'] ?? 1)),
            'shotTitle' => $str($shot['shotTitle'] ?? null, 80),
            'camera' => $str($shot['camera'] ?? null, 60),
            'lighting' => $str($shot['lighting'] ?? null, 60),
            'lens' => $str($shot['lens'] ?? null, 40),
            'movement' => $str($shot['movement'] ?? null, 120),
            'duration' => $str($shot['duration'] ?? null, 20),
            'format' => $str($shot['format'] ?? null, 12),
            'audio' => $str($shot['audio'] ?? null, 120),
            'voiceover' => $str($shot['voiceover'] ?? null, 400),
            'directorNote' => $str($shot['directorNote'] ?? null, 600),
            'keyIdeas' => $ideas,
            'primary' => is_array($brand) ? ($brand['primary'] ?? null) : null,
        ];

        try {
            $resp = Http::withHeaders(['X-Compose-Token' => $token])
                ->timeout(30)
                ->post($webUrl, ['type' => 'shotcard', 'shot' => $payloadShot]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => 'Falha ao compor o shot-card.'], 502);
        }
        if (! $resp->successful() || ! str_starts_with((string) $resp->header('Content-Type'), 'image/')) {
            return response()->json(['ok' => false, 'error' => 'O compositor não retornou uma imagem.'], 502);
        }

        $url = self::storeMedia($resp->body(), 'png', 'image');
        $item = array_merge(['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => 'shotcard', 'platforms' => [], 'composed' => true], Draft::imageMeta($url));
        $media = $this->attachImageLocked($d->id, $item, null);

        Audit::log('studio.shotcard', ['tenant_id' => $t->id, 'draft_id' => $d->id, 'shot' => (int) ($shot['shotNumber'] ?? 1)]);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'item' => $item, 'media' => $media]);
    }

    /** POST /api/studio/deepsearch { keyword } → pesquisa profunda (Jina DeepSearch). Plano Studio. */
    public function deepResearch(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        if (! ($t->limits()['premium'] ?? false)) {
            return response()->json(['ok' => false, 'error' => 'Pesquisa profunda é exclusiva do plano Studio.'], 402);
        }
        $keyword = trim((string) $r->input('keyword'));
        if ($keyword === '') {
            return response()->json(['ok' => false, 'error' => 'informe um tema'], 400);
        }
        $payload = ['keyword' => $keyword];
        $keys = array_filter((array) ($t->search_keys ?? []), fn ($v) => trim((string) $v) !== '');
        if ($keys !== []) {
            $payload['keys'] = $keys;
        }
        // Principal/fallback por função (tenant ou defaults) → engine respeita a ordem.
        $payload['lines'] = $t->searchLines();

        return $this->cobrandoTexto($t, 'pesquisa_profunda', null, function () use ($payload, $t, $keyword) {
            $res = $this->engine()->post('/v1/deepsearch', $payload);
            if (! $res->successful()) {
                return response()->json(['ok' => false, 'error' => 'pesquisa profunda falhou'], 502);
            }
            $summary = (string) $res->json('summary');
            $research = [
                'answer' => $summary,
                'summary' => $summary,
                'brief' => (string) ($res->json('brief') ?: $summary),
                'results' => $res->json('results') ?? [],
            ];
            $draft = Draft::create(['tenant_id' => $t->id, 'keyword' => $keyword, 'research' => $research]);

            return response()->json(['ok' => true, 'draftId' => $draft->id, 'research' => $research]);
        });
    }

    /** GET /api/studio/search-keys → status (configurado ou não) de cada provedor de pesquisa. */
    public function searchKeys(Request $r): JsonResponse
    {
        $saved = (array) ($this->tenant($r)->search_keys ?? []);
        $configured = [];
        foreach (['tavily', 'brave', 'jina', 'scrapecreators'] as $k) {
            $configured[$k] = isset($saved[$k]) && trim((string) $saved[$k]) !== '';
        }

        return response()->json(['ok' => true, 'configured' => $configured]);
    }

    /** POST /api/studio/search-keys → salva as chaves BYOK (merge das não-vazias) ou limpa. */
    public function searchKeysUpdate(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        if ($r->boolean('clear')) {
            $t->update(['search_keys' => null]);

            return response()->json(['ok' => true, 'cleared' => true]);
        }
        $keys = (array) ($t->search_keys ?? []);
        foreach (['tavily', 'brave', 'jina', 'scrapecreators'] as $k) {
            $v = trim((string) $r->input($k, ''));
            if ($v !== '') {
                $keys[$k] = $v;
            }
        }
        $t->update(['search_keys' => $keys ?: null]);

        return response()->json(['ok' => true]);
    }

    /**
     * GET /api/studio/search-config → configuração de principal/fallback por função.
     * Retorna as linhas efetivas (tenant OU defaults), status das chaves BYOK e os
     * defaults recomendados (pra UI exibir "recomendado").
     */
    public function searchConfig(Request $r): JsonResponse
    {
        $t = $this->tenant($r);

        $saved = (array) ($t->search_keys ?? []);
        $keysConfigured = [];
        foreach (['tavily', 'brave', 'jina', 'scrapecreators'] as $k) {
            $keysConfigured[$k] = isset($saved[$k]) && trim((string) $saved[$k]) !== '';
        }

        return response()->json([
            'ok' => true,
            'lines' => $t->searchLines(),
            'keys_configured' => $keysConfigured,
            'recommended' => Tenant::SEARCH_LINES_DEFAULT,
        ]);
    }

    /**
     * POST /api/studio/search-config → salva SÓ as linhas (principal/fallback) por função.
     * As chaves BYOK continuam no searchKeysUpdate (POST /api/studio/search-keys).
     * Valida provedor por função; fallback "" ou provedor válido ≠ primary. Inválido → 422.
     */
    public function searchConfigUpdate(Request $r): JsonResponse
    {
        $t = $this->tenant($r);

        if ($r->boolean('clear')) {
            $t->update(['search_lines' => null]);

            return response()->json(['ok' => true, 'cleared' => true, 'lines' => $t->fresh()->searchLines()]);
        }

        $providers = Tenant::SEARCH_PROVIDERS;
        $lines = [];
        foreach ($providers as $fn => $valid) {
            $in = (array) $r->input("lines.$fn", $r->input($fn, []));
            $primary = trim((string) ($in['primary'] ?? ''));
            $fallback = trim((string) ($in['fallback'] ?? ''));

            if ($primary === '' || ! in_array($primary, $valid, true)) {
                return response()->json([
                    'ok' => false,
                    'error' => "Provedor principal inválido para '$fn' (permitidos: ".implode(', ', $valid).').',
                ], 422);
            }
            if ($fallback !== '' && ! in_array($fallback, $valid, true)) {
                return response()->json([
                    'ok' => false,
                    'error' => "Provedor de fallback inválido para '$fn' (permitidos: ".implode(', ', $valid).' ou vazio).',
                ], 422);
            }
            if ($fallback !== '' && $fallback === $primary) {
                return response()->json([
                    'ok' => false,
                    'error' => "O fallback de '$fn' não pode ser igual ao principal.",
                ], 422);
            }
            $lines[$fn] = ['primary' => $primary, 'fallback' => $fallback];
        }

        $t->update(['search_lines' => $lines]);

        return response()->json(['ok' => true, 'lines' => $lines]);
    }

    /**
     * POST /api/studio/search-test { provider, key? } → testa uma chave de provedor de pesquisa.
     * A key efetiva = a enviada no body OU a salva do tenant (BYOK) OU a do sistema (no engine).
     * Repassa o veredito do engine ({ ok, latency_ms, error }).
     */
    public function searchTest(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $provider = trim((string) $r->input('provider'));
        $valid = ['tavily', 'brave', 'jina', 'scrapecreators'];
        if (! in_array($provider, $valid, true)) {
            return response()->json(['ok' => false, 'error' => 'provedor inválido'], 422);
        }

        $payload = ['provider' => $provider];
        // Precedência: key do body > key salva do tenant > (engine usa a do sistema).
        $key = trim((string) $r->input('key', ''));
        if ($key === '') {
            $key = trim((string) (((array) ($t->search_keys ?? []))[$provider] ?? ''));
        }
        if ($key !== '') {
            $payload['key'] = $key;
        }

        $res = $this->engine()->post('/v1/search-test', $payload);
        if (! $res->successful()) {
            return response()->json(['ok' => false, 'error' => 'teste de chave falhou'], 502);
        }

        return response()->json([
            'ok' => (bool) $res->json('ok'),
            'latency_ms' => $res->json('latency_ms'),
            'error' => $res->json('error'),
        ]);
    }

    /** POST /api/studio/imageprompt { draftId } → sugere descrição de imagem a partir do resumo. */
    public function imagePrompt(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $summary = $d->research['summary'] ?? $d->research['brief'] ?? '';
        if (trim((string) $summary) === '') {
            return response()->json(['ok' => false, 'error' => 'Sem resumo de pesquisa neste rascunho.'], 400);
        }

        return $this->cobrandoTexto($this->tenant($r), 'padrao', null, function () use ($d, $summary) {
            $res = $this->engine()->post('/v1/imageprompt', ['keyword' => $d->keyword, 'summary' => $summary]);
            $prompt = $res->successful() ? (string) $res->json('prompt') : '';
            if (trim($prompt) === '') {
                return response()->json(['ok' => false, 'error' => 'não foi possível sugerir agora — tente de novo.'], 502);
            }

            return response()->json(['ok' => true, 'prompt' => $prompt]);
        });
    }

    /**
     * POST /api/studio/mediaprompts { draftId, kind?, aspect?, duration? } → sugere o(s) prompt(s)
     * de mídia JÁ condizentes com o tipo/tamanho/duração escolhidos. kind="image"|"video" gera só
     * o do tipo pedido; vazio = ambos (retrocompat). O prompt de vídeo é orientado a movimento/câmera.
     * Retrocompat: também devolve `prompt` (= imagePrompt) para consumidores antigos.
     */
    public function mediaPrompts(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $summary = $d->research['summary'] ?? $d->research['brief'] ?? '';
        if (trim((string) $summary) === '') {
            return response()->json(['ok' => false, 'error' => 'Sem resumo de pesquisa neste rascunho.'], 400);
        }
        // Textos das publicações priorizados por rank (aderência ao resumo) desc → o engine
        // combina resumo + textos, dando mais peso aos posts mais aderentes ao resumo.
        $meta = $d->texts_meta ?? [];
        $ordered = collect($d->texts ?? [])
            ->filter(fn ($t) => trim((string) $t) !== '')
            ->sortByDesc(fn ($t, $p) => (float) ($meta[$p]['rank'] ?? 0))
            ->values()->all();
        // tipo/tamanho/duração: o prompt é gerado só DEPOIS de definidos, p/ nascer condizente.
        $kind = in_array($r->input('kind'), ['image', 'video'], true) ? $r->input('kind') : '';
        $aspect = (string) $r->input('aspect', '');
        $duration = (string) $r->input('duration', '');
        // Cobra o modelo escolhido na tela; sem escolha o engine usa o padrão dele e o preço é o
        // da config (texto_ia.custos.padrao). Falha ou resposta vazia é estornada.
        $t = $this->tenant($r);
        $gm = trim((string) $r->input('textModel')) !== '' ? GenModel::resolveSelectable($r->input('textModel'), 'text', $t->plan) : null;

        return $this->cobrandoTexto($t, 'padrao', $gm, function () use ($r, $t, $gm, $d, $summary, $ordered, $kind, $aspect, $duration) {
            $res = $this->engine()->post('/v1/mediaprompts', [
                'keyword' => $d->keyword, 'summary' => $summary, 'texts' => $ordered,
                'kind' => $kind, 'aspect' => $aspect, 'duration' => $duration,
            ] + $this->textLinesFor($r));
            $imagePrompt = $res->successful() ? (string) $res->json('imagePrompt') : '';
            $videoPrompt = $res->successful() ? (string) $res->json('videoPrompt') : '';
            if (trim($imagePrompt) === '' && trim($videoPrompt) === '') {
                return response()->json(['ok' => false, 'error' => 'não foi possível sugerir agora — tente de novo.'], 502);
            }
            $this->ajustaSeReserva($t, $gm, $res);

            return response()->json([
                'ok' => true,
                'imagePrompt' => $imagePrompt,
                'videoPrompt' => $videoPrompt,
                'prompt' => $imagePrompt, // retrocompat
            ]);
        });
    }

    /** GET /api/studio/voices → vozes de narração disponíveis (da conta do provedor de voz). */
    public function voices(Request $r): JsonResponse
    {
        // ?lang=en-US traz as vozes de inglês (narração em inglês, 2026-12-10); sem nada, as de PT-BR.
        $lang = in_array($r->query('lang'), ['pt-BR', 'en-US'], true) ? (string) $r->query('lang') : 'pt-BR';
        // ?audioModel=<slug> de um modelo com vozes próprias no catálogo (HeyGen Voice): a lista sai
        // dele, filtrada pelo idioma. `own` avisa a tela que "Padrão da conta" não vale aqui.
        if ($r->filled('audioModel')) {
            $am = GenModel::resolveSelectable((string) $r->query('audioModel'), 'audio', $this->tenant($r)->plan);
            $proprias = self::vozesDoModelo($am);
            if ($proprias !== null) {
                $vozes = GenPayload::vozesDoIdioma($proprias, $lang); // código completo; prefixo só se não houver
                usort($vozes, fn ($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']));
                // A voz que a marca clonou neste provedor vem primeiro, nos dois idiomas.
                $clonada = $am->provider === 'heygen' ? trim((string) $this->tenant($r)->heygen_voice_id) : '';
                if ($clonada !== '') {
                    array_unshift($vozes, ['id' => $clonada, 'name' => 'Minha voz (clonada)', 'language' => $lang]);
                }

                return response()->json(['ok' => true, 'own' => true, 'voices' => $vozes]);
            }
        }
        $res = $this->engine()->get('/v1/voices', ['lang' => $lang]);
        if (! $res->successful()) {
            return response()->json(['ok' => false, 'error' => 'não foi possível listar as vozes agora', 'voices' => []]);
        }

        // Narradores em ordem alfabética (pedido de 2026-12-08): a lista do provedor vem sem ordem.
        $vozes = array_values(array_filter((array) $res->json('voices'), 'is_array'));
        usort($vozes, fn ($a, $b) => strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        return response()->json(['ok' => true, 'voices' => $vozes]);
    }

    /** Vozes cadastradas no próprio modelo (capabilities.<provider>.voices: [{id,name,language,...}]).
     *  null = o modelo usa as vozes da conta do provedor padrão. */
    private static function vozesDoModelo(?GenModel $am): ?array
    {
        $vs = $am?->capabilities[$am->provider]['voices'] ?? null;
        if (! is_array($vs) || ! $vs) {
            return null;
        }

        return array_values(array_filter($vs, fn ($v) => is_array($v) && is_string($v['id'] ?? null) && $v['id'] !== ''));
    }

    /** Quantas vozes cabem numa rodada de amostras e o tamanho máximo da frase de cada uma. */
    private const AMOSTRAS_MAX_VOZES = 6;

    private const AMOSTRAS_MAX_CHARS = 140;

    /**
     * POST /api/studio/voice-samples { text, voice_ids[], lang?, audioModel? }
     * → { ok, text, samples: [{ voice_id, url }], failed: [voice_id] }
     *
     * 🔊 AMOSTRAS DE VOZ: a MESMA frase curta (a abertura do roteiro) em até 6 vozes, para escolher
     * o narrador ouvindo o texto de verdade em vez de adivinhar pelo nome. Não cria rascunho nem
     * entra na galeria — amostra é descartável.
     *
     * COBRANÇA: a rodada inteira custa UMA narração (bucket 'audio'), não uma por voz. A frase é
     * cortada em 140 caracteres, então seis amostras somam o texto de uma narração comum. Se
     * nenhuma voz sair, estorna. O throttle da rota é o segundo freio (anti denial-of-wallet).
     *
     * Voz que falha não derruba as outras: volta em `failed` e a tela mostra as que saíram.
     */
    public function voiceSamples(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $text = self::fraseDeAmostra((string) $r->input('text'));
        if ($text === '') {
            return response()->json(['ok' => false, 'error' => 'Escreva a narração da primeira cena para ouvir as vozes.'], 422);
        }

        // Ids vêm do navegador: formato conferido e, quando o provedor responde, só os que ele lista.
        // Modelo com vozes próprias no catálogo (HeyGen): só as dele.
        $vozesDoModelo = self::vozesDoModelo($this->audioModel($r, $t->plan));
        $permitidas = $vozesDoModelo !== null ? array_column($vozesDoModelo, 'id') : $this->voiceIdsDisponiveis();
        $ids = [];
        foreach ((array) $r->input('voice_ids') as $id) {
            $id = is_string($id) ? trim($id) : '';
            if ($id === '' || in_array($id, $ids, true) || ! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id)) {
                continue;
            }
            if ($permitidas !== null && ! in_array($id, $permitidas, true) && $id !== (string) $t->voice_id && $id !== (string) $t->heygen_voice_id) {
                continue;
            }
            $ids[] = $id;
            if (count($ids) >= self::AMOSTRAS_MAX_VOZES) {
                break;
            }
        }
        if (! $ids) {
            return response()->json(['ok' => false, 'error' => 'Escolha pelo menos uma voz da lista.'], 422);
        }

        $am = $this->audioModel($r, $t->plan);
        $aq = $this->videoQuality($am, $r);
        $aCost = GenPayload::custoNarracao($am, $aq, str_repeat($text, count($ids))); // a rodada inteira
        if (! $this->usage->tryConsume($t, 'audio', 1, $aCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $debitoAmostra = $this->usage->ultimoDebito();

        $lang = (string) ($r->input('lang') ?: ($t->content_lang ?? 'pt-BR'));
        $params = $this->ttsParams($r, $am, $aq);
        // Prazo da rodada: a rota é síncrona e o proxy da frente corta em ~100 s. Passou de 75 s,
        // as vozes que faltam voltam em `failed` em vez de a resposta inteira se perder.
        $prazo = microtime(true) + 75;
        $samples = [];
        $failed = [];
        foreach ($ids as $id) {
            if (microtime(true) >= $prazo) {
                $failed[] = $id;

                continue;
            }
            try {
                // Amostra de voz: frase de teste — a conferência só gastaria o prazo de 25 s.
                $res = $this->engine()->timeout(25)->post('/v1/tts', array_merge(['text' => $text, 'voiceId' => $id, 'lang' => $lang, 'conferir' => false], $params));
                $url = $res->successful() ? (string) $res->json('url') : '';
            } catch (\Throwable) {
                $url = '';
            }
            if ($url === '') {
                $failed[] = $id;
            } else {
                $samples[] = ['voice_id' => $id, 'url' => $url];
            }
        }

        if (! $samples) {
            $this->usage->refund($t, 'audio', 1, $aCost, $debitoAmostra);

            return response()->json(['ok' => false, 'error' => 'Não foi possível gerar as amostras agora.'], 502);
        }

        return response()->json(['ok' => true, 'text' => $text, 'samples' => $samples, 'failed' => $failed]);
    }

    /**
     * A frase que vira amostra: a 1ª sentença do texto, limitada a 140 caracteres sem cortar
     * palavra. Curta de propósito — é o que mantém a rodada no custo de uma narração.
     */
    public static function fraseDeAmostra(string $texto): string
    {
        $texto = trim((string) preg_replace('/\s+/u', ' ', $texto));
        if ($texto === '') {
            return '';
        }
        if (preg_match('/^(.{20,}?[.!?…])(\s|$)/u', $texto, $m)) {
            $texto = $m[1];
        }
        if (mb_strlen($texto) <= self::AMOSTRAS_MAX_CHARS) {
            return $texto;
        }
        $corte = mb_substr($texto, 0, self::AMOSTRAS_MAX_CHARS);
        $espaco = mb_strrpos($corte, ' ');

        return rtrim($espaco !== false && $espaco > 60 ? mb_substr($corte, 0, $espaco) : $corte, ' ,;:');
    }

    /**
     * 🎙️ IDs das vozes que o provedor lista (allowlist do seletor de narrador), em cache curto.
     *
     * Por que cache: a allowlist é consultada em TODA geração com voz (media/vox) e a lista muda
     * de mês em mês — uma ida ao provedor por clique só somaria latência ao caminho caro.
     *
     * null = não deu pra saber (engine/provedor fora do ar). É diferente de "lista vazia": com
     * null quem valida FALHA-ABERTO (aceita o id no formato certo), senão uma indisponibilidade
     * momentânea do provedor derrubaria toda geração narrada — Cache::remember trata null como
     * miss, então a próxima chamada tenta de novo.
     *
     * @return array<int,string>|null
     */
    private function voiceIdsDisponiveis(): ?array
    {
        // Todas as vozes da conta (PT e inglês): a lista da tela é filtrada por idioma, a validação não.
        return Cache::remember('studio:voice_ids:v2', 300, function (): ?array {
            $res = $this->engine()->get('/v1/voices', ['lang' => 'all']);
            if (! $res->successful()) {
                return null;
            }
            $ids = [];
            foreach ((array) $res->json('voices') as $v) {
                $id = trim((string) (is_array($v) ? ($v['id'] ?? '') : ''));
                if ($id !== '') {
                    $ids[] = $id;
                }
            }

            return $ids ?: null;
        });
    }

    /**
     * 🎙️ VOZ da narração pedida no corpo, VALIDADA — ou `false` quando o id não presta.
     *
     * Regra: vazio (ou igual à do tenant) = a voz do tenant, o "padrão da conta". Id diferente só
     * passa se estiver na allowlist do provedor (voiceIdsDisponiveis) — o corpo vem do navegador e
     * um id qualquer viraria uma voz aleatória (ou um 4xx do provedor no meio do job, minutos
     * depois de cobrar). Formato conferido antes, pra nem ir ao provedor com lixo.
     *
     * @param  ?string  $lang  idioma EFETIVO da peça (o do payload); null = o do pedido ou do tenant
     * @return string|false
     */
    private function voiceIdEscolhida(Request $r, Tenant $t, ?string $lang = null)
    {
        $padrao = (string) ($t->voice_id ?? '');
        $pedida = trim((string) $r->input('voice_id', ''));
        // Modelo de voz escolhido com vozes próprias (HeyGen Voice): a voz vale se for dele; senão,
        // a 1ª do idioma. A allowlist do provedor padrão não se aplica a essas vozes.
        $am = $this->modeloVozPedido($r, $t);
        if ($am && self::vozesDoModelo($am) !== null) {
            $lang ??= in_array($r->input('lang'), ['pt-BR', 'en-US'], true) ? (string) $r->input('lang') : (string) ($t->content_lang ?? 'pt-BR');

            return GenPayload::vozParaModelo($am, $pedida, $lang, (string) ($t->heygen_voice_id ?? ''));
        }
        if ($pedida === '' || $pedida === $padrao) {
            return $padrao;
        }
        // A voz clonada do tenant pode NÃO estar na lista pública do provedor — por isso ela é
        // comparada antes, e só o resto passa pela allowlist.
        if (! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $pedida)) {
            return false;
        }
        $ids = $this->voiceIdsDisponiveis();
        if ($ids === null) {
            return $pedida; // falha-aberto: provedor fora do ar não pode travar a geração
        }

        return in_array($pedida, $ids, true) ? $pedida : false;
    }

    /** Modelo de narração pedido EXPLICITAMENTE (`audioModel`); null = sem escolha (o serviço usa o
     *  padrão, como sempre). Diferente de audioModel(), não cai no 1º do catálogo: rotas que nunca
     *  mandaram modelo seguem iguais quando a tela não escolhe. */
    private function modeloVozPedido(Request $r, Tenant $t): ?GenModel
    {
        $slug = $r->input('audioModel');

        return is_string($slug) && trim($slug) !== '' ? GenModel::resolveSelectable($slug, 'audio', $t->plan) : null;
    }

    /** PATCH /api/studio/research { draftId, summary } → edita o resumo de referência. */
    public function researchUpdate(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $research = $d->research ?? [];
        $research['summary'] = (string) $r->input('summary');
        $d->update(['research' => $research]);

        return response()->json(['ok' => true]);
    }

    /** GET /api/studio/draft?id= → estado do rascunho. */
    public function show(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->query('id'));

        return response()->json(['ok' => true, 'draft' => [
            'id' => $d->id,
            'keyword' => $d->keyword,
            'research' => $d->research,
            'texts' => $d->texts ?? (object) [],
            'texts_meta' => $d->texts_meta ?? (object) [],
            'media' => $d->media ?? [],
            'image_prompt' => $d->image_prompt,
            'image_url' => $d->image_url,
            'video_url' => $d->video_url,
            'status' => $d->status,
            // 🧭 Etapa DERIVADA (Esteira) + redes que já receberam esta peça — a aba Publicar usa
            // pra avisar "já publicado" em vez de repetir o post.
            'etapa' => Esteira::etapa($d),
            'published_platforms' => PublishService::redesFeitas($d),
            'published_deliveries' => PublishService::entregas($d), // por perfil + rede
            'youtube_title' => (string) ($d->publish['youtube_title'] ?? ''),
            'scheduled_at' => $d->scheduled_at?->toIso8601String(), // agendado e ainda não disparado
            'story' => $d->story,
            'film' => $d->film, // FILME contínuo (aba /filme) — polling do plano/keyframes/clipes
            'carousel' => $d->carousel, // 🎠 plano + estado de render dos slides (polling da aba Mídia)
            'last_media_error' => Cache::get("draft:media_err:{$d->id}"),
        ]]);
    }

    /**
     * POST /api/studio/story { theme, character?, scenes? } → gera história de stickman em N cenas
     * (image/video prompt + voiceover por cena) via engine /v1/story; persiste no rascunho.
     * `scenes` opcional (clamp 3..20; ausente = default do engine). Sem limite fixo de 10.
     * Cria um rascunho na hora se não houver (mídia/história funcionam sem pesquisa prévia).
     */
    public function story(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $theme = trim((string) $r->input('theme'));
        if ($theme === '') {
            return response()->json(['ok' => false, 'error' => 'descreva o tema/ideia da história'], 422);
        }
        $character = trim((string) $r->input('character'));
        // TÍTULO (opcional): nome da história. Se o operador não escolher, a IA escolhe no roteiro
        // (mesmo padrão do Estúdio de Animação/Movies) — persiste entre regenerações se já houver um.
        $title = mb_substr(trim((string) $r->input('title', '')), 0, 120);
        // ROTEIRISTA (opcional): craft/voz do roteirista escolhido (aba Prompts → "🎬 Roteirista: ...").
        // Substitui a craft-intro padrão no engine, mantendo estrutura+lock+JSON. Cap de segurança.
        $persona = self::textPersona($r, $t); // 🗣️ Voz da Marca + roteirista/diretor do request
        // Cenário BASE (opcional): mundo/ambiente compartilhado por todas as cenas. O override por
        // cena vive em scenes[].scenario (autosave). Cap de tamanho aqui; o engine também clampa.
        $scenario = mb_substr(trim((string) $r->input('scenario')), 0, 600);
        // idioma da narração/cenas: 'pt-BR' ou 'en-US'; inválido/ausente → padrão da conta (tenant) ou pt-BR.
        $lang = (string) $r->input('lang');
        if (! in_array($lang, ['pt-BR', 'en-US'], true)) {
            $lang = $t->content_lang ?? 'pt-BR';
        }
        // Nº de cenas: clamp 3..50 (alinhado ao engine; 0/ausente = default 8). Teto alto (sem limite
        // prático); acima de ~18 o engine trunca a geração e completa via top-up.
        $sceneCount = (int) $r->input('scenes', 0);
        if ($sceneCount > 0) {
            $sceneCount = max(3, min(50, $sceneCount));
        }

        $d = $r->input('draftId') ? $this->draft($r, $r->input('draftId')) : null;
        if (! $d) {
            $d = Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr($title !== '' ? $title : $theme, 0, 80)]);
        }

        // Teto MENSAL de histórias (custo alto: N cenas com mídia) — Studio = 8/mês. A cota é
        // 1 unidade por HISTÓRIA (independe do nº de cenas); o gasto por cena é gateado pelos
        // buckets image/video/short na geração de cada mídia (anti denial-of-wallet).
        // RESERVE-THEN-CONSUME: reserva atômica antes de gerar; estorna se a geração falhar.
        if (! $this->usage->tryConsume($t, 'story', 1)) {
            return response()->json([
                'ok' => false,
                'error' => 'story_quota_exceeded',
                'message' => 'Você atingiu o limite de histórias do mês ('.($t->limits()['story'] ?? 0).'). O limite renova no início do próximo mês.',
            ], 402);
        }

        // Geração ASSÍNCRONA (etapa 2): o roteiro vem de reasoning model (M3) e em histórias longas
        // leva ~1-2min — feito no request, prendia o browser/proxy. Marcamos o rascunho como
        // 'generating' (preservando cenas atuais, elenco e ref do personagem) e DISPARAMOS o job;
        // o front faz polling do rascunho até story.status sair de 'generating'.
        $prev = is_array($d->story) ? $d->story : [];
        // Sem título novo no request → mantém o que já existia (ex.: o que a IA escolheu antes),
        // pra não perder o nome da história numa regeneração de seção.
        if ($title === '' && ! empty($prev['title'])) {
            $title = (string) $prev['title'];
        }
        $story = ['theme' => $theme, 'character' => $character, 'scenario' => $scenario, 'lang' => $lang, 'persona' => $persona, 'title' => $title, 'status' => 'generating'];
        if (! empty($prev['scenes'])) {
            $story['scenes'] = $prev['scenes']; // não some a história da tela durante a regeneração
        }
        if (! empty($prev['character_ref'])) {
            $story['character_ref'] = $prev['character_ref'];
        }
        if (! empty($prev['cast'])) {
            $story['cast'] = $prev['cast'];
        }
        if (! empty($prev['scenario_ref'])) {
            $story['scenario_ref'] = $prev['scenario_ref']; // imagem-âncora do cenário base
        }
        // S2: espinha dramática aprovada (passo 1). Vem do request OU foi guardada no draft.story.
        $structure = self::sanitizeStructure($r->input('structure') ?? ($prev['structure'] ?? null));
        if ($structure) {
            $story['structure'] = $structure; // preserva pra reexibir/regerar
            // Cenas e referências vêm da história ATUAL (um job de cena pode ter gravado agora).
            Draft::mudar($d->id, function (Draft $x) use ($story) {
                $atual = is_array($x->story) ? $x->story : [];
                foreach (['scenes', 'character_ref', 'cast', 'scenario_ref'] as $k) {
                    if (! empty($atual[$k])) {
                        $story[$k] = $atual[$k];
                    }
                }

                return ['story' => $story];
            });
        }

        // ROTEIRO cobrado por MODELO (seletor textModel; default Equilibrado); o job estorna se falhar.
        $tm = $this->textModelFor($r, $t->plan);
        if (! $this->usage->tryConsume($t, 'text', 1, $tm?->cost_credits)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para geração de texto.'], 402);
        }
        $debitoJob = $this->usage->ultimoDebito();
        GenerateStoryJob::dispatch($d->id, $t->id, $theme, $character, $scenario, $lang, $sceneCount, $persona, $structure, $tm?->provider_model_id, $tm?->cost_credits, $title, $debitoJob);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'status' => 'generating']);
    }

    /** POST /api/studio/story-structure { draftId?, theme, pace? } → 🎬 SALA DE ROTEIRO passo 1 (S2):
     *  destila o tema numa ESPINHA dramática (logline, pergunta, atos, viradas) como dados editáveis.
     *  Texto puro (sem cota de mídia; gate de assinatura). O passo 2 (gerar história) recebe a
     *  estrutura aprovada. Grava em draft.story.structure. */
    public function storyStructure(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $theme = trim((string) $r->input('theme'));
        if ($theme === '') {
            return response()->json(['ok' => false, 'error' => 'descreva o tema/ideia da história'], 422);
        }
        $d = $r->input('draftId') ? $this->draft($r, $r->input('draftId')) : Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr($theme, 0, 80)]);
        $lang = in_array($r->input('lang'), ['pt-BR', 'en-US'], true) ? (string) $r->input('lang') : ($t->content_lang ?? 'pt-BR');
        // O engine SEMPRE aceitou `gen_lines` em /v1/storystructure, mas o console nunca enviava:
        // a espinha dramática caía no modelo default do engine e a escolha do seletor de texto da
        // UI não valia nesta etapa (enquanto valia no resto). Mesmo padrão dos demais call sites.
        $tm = $this->textModelFor($r, $t->plan);

        return $this->cobrandoTexto($t, 'padrao', $tm, function () use ($r, $t, $tm, $d, $theme, $lang) {
            $res = $this->engine()->post('/v1/storystructure', [
                'theme' => $theme,
                'lang' => $lang,
                'persona' => self::textPersona($r, $t), // roteirista + ritmo (compõe)
                'gen_lines' => $this->textGenLines($tm),
            ]);
            if (! $res->successful()) {
                return response()->json(['ok' => false, 'error' => 'não foi possível montar a estrutura agora'], 502);
            }
            $this->ajustaSeReserva($t, $tm, $res);
            $structure = self::sanitizeStructure($res->json());
            // Sobre a história atual: jobs de cena gravam imagem e clipe nela enquanto o engine pensa.
            Draft::mudar($d->id, function (Draft $x) use ($structure, $theme) {
                $story = is_array($x->story) ? $x->story : [];
                $story['structure'] = $structure;
                $story['theme'] = $theme;

                return ['story' => $story, 'keyword' => mb_substr($theme, 0, 80)];
            });

            return response()->json(['ok' => true, 'draftId' => $d->id, 'structure' => $structure]);
        });
    }

    /** Sanitiza a ESPINHA dramática (S2): allowlist logline/dramatic_question/acts[]/turning_points[],
     *  strings curtas (vem do engine E do request de regeneração). Vazio/inválido = null. */
    public static function sanitizeStructure($st): ?array
    {
        if (! is_array($st)) {
            return null;
        }
        $out = [
            'logline' => mb_substr(trim((string) ($st['logline'] ?? '')), 0, 400),
            'dramatic_question' => mb_substr(trim((string) ($st['dramatic_question'] ?? '')), 0, 400),
            'acts' => [],
            'turning_points' => [],
        ];
        foreach (array_slice((array) ($st['acts'] ?? []), 0, 6) as $a) {
            if (! is_array($a)) {
                continue;
            }
            $out['acts'][] = [
                'name' => mb_substr(trim((string) ($a['name'] ?? '')), 0, 80),
                'summary' => mb_substr(trim((string) ($a['summary'] ?? '')), 0, 400),
                'charge' => in_array(trim((string) ($a['charge'] ?? '')), ['+', '-'], true) ? trim((string) $a['charge']) : '',
            ];
        }
        foreach (array_slice((array) ($st['turning_points'] ?? []), 0, 8) as $tp) {
            if (($v = mb_substr(trim((string) $tp), 0, 200)) !== '') {
                $out['turning_points'][] = $v;
            }
        }
        if ($out['logline'] === '' && $out['acts'] === []) {
            return null;
        }

        return $out;
    }

    /** PATCH /api/studio/story-scenes { draftId, scenes } → salva as cenas editadas (voiceover,
     *  image_url, audio_url) no rascunho. Autosave do gerador de Histórias — NÃO gasta crédito de
     *  IA. URLs de mídia só são aceitas se forem do nosso storage (anti-SSRF/spoof). */
    public function storyScenes(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $incoming = (array) $r->input('scenes', []);
        // MERGE só dos campos de TEXTO, sob LOCK. As URLs de mídia (image_url/video_url/audio_url)
        // são gravadas exclusivamente pelos caminhos atômicos do servidor (media/storyClip/storyAudio);
        // este autosave NUNCA as toca — assim o front não apaga um vídeo/imagem recém-gerado por
        // outra requisição (lost-update). O lock evita corrida com os jobs que escrevem as URLs.
        DB::transaction(function () use ($d, $incoming) {
            $locked = Draft::lockForUpdate()->find($d->id);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $existing = $story['scenes'] ?? [];
            $scenes = [];
            foreach ($incoming as $idx => $sc) {
                if (! is_array($sc)) {
                    continue;
                }
                $base = $existing[$idx] ?? [];
                $scenes[$idx] = array_merge($base, [
                    'title' => (string) ($sc['title'] ?? ($base['title'] ?? '')),
                    'image_prompt' => (string) ($sc['image_prompt'] ?? ($base['image_prompt'] ?? '')),
                    'video_prompt' => (string) ($sc['video_prompt'] ?? ($base['video_prompt'] ?? '')),
                    'voiceover' => (string) ($sc['voiceover'] ?? ($base['voiceover'] ?? '')),
                    // scenario = override de CENÁRIO desta cena (vazio = usa o cenário base da história).
                    'scenario' => mb_substr((string) ($sc['scenario'] ?? ($base['scenario'] ?? '')), 0, 600),
                    // use_base = incluir a base (Cena de Referência) nesta cena (default true).
                    'use_base' => array_key_exists('use_base', $sc) ? (bool) $sc['use_base'] : ($base['use_base'] ?? true),
                    // spec = FICHA DE CENA (S1): plano/movimento/luz/emoção. Sanitizado (allowlist);
                    // ausente no request = mantém o que veio da geração (preservado no $base).
                    'spec' => array_key_exists('spec', $sc) ? self::sanitizeSceneSpec($sc['spec']) : ($base['spec'] ?? null),
                    // approved = cena TRAVADA (S4): o front confirma antes de regerar/limpar a mídia.
                    'approved' => array_key_exists('approved', $sc) ? (bool) $sc['approved'] : ($base['approved'] ?? false),
                ]); // array_merge preserva image_url/video_url/audio_url/refs já no $base
            }
            $story['scenes'] = array_values($scenes);
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true]);
    }

    /** POST /api/studio/story-reference (multipart: file, draftId?, castIndex?|sceneIndex?) → carrega
     *  uma imagem de REFERÊNCIA; vira base i2i. Destino: cena (scenes[sceneIndex].refs[]) se sceneIndex
     *  dado, senão personagem do elenco (cast[castIndex].ref_url) ou character_ref legado. Sem custo. */
    public function storyReference(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $r->validate(['file' => 'required|file|mimes:jpg,jpeg,png,webp|max:10240']); // AUD-006/AUD-024
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'historia']);
        $file = $r->file('file');
        $ext = strtolower((string) ($file->guessExtension() ?: 'jpg'));
        $url = self::storeUploadedFile($file, $ext, 'image');
        $this->applyRef($r, $d->id, $url);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'url' => $url]);
    }

    /** POST /api/studio/story-reference-url { draftId?, url, castIndex?|sceneIndex? } → usa uma imagem
     *  JÁ existente (da galeria, nosso storage) como referência. Sem upload e sem custo de IA. */
    public function storyReferenceUrl(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $url = (string) $r->input('url', '');
        if ($url === '' || ! self::isOwnMediaUrl($url)) {
            return response()->json(['ok' => false, 'error' => 'imagem inválida'], 422);
        }
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'historia']);
        $this->applyRef($r, $d->id, $url);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'url' => $url]);
    }

    /** POST /api/studio/story-scene-image-set { draftId, index, url } → FIXA a imagem da cena
     *  numa mídia da galeria (troca direta, sem custo — paridade com o 📌 do Filme). O autosave
     *  NUNCA toca URLs de mídia; por isso este endpoint atômico próprio (own-media + lock). */
    public function storySceneImageSet(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $i = (int) $r->input('index', -1);
        $url = (string) $r->input('url', '');
        if ($url === '' || ! self::isOwnMediaUrl($url)) {
            return response()->json(['ok' => false, 'error' => 'imagem inválida'], 422); // anti-SSRF
        }
        DB::transaction(function () use ($d, $i, $url) {
            $locked = Draft::lockForUpdate()->find($d->id);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = $story['scenes'] ?? [];
            if (! isset($scenes[$i])) {
                return;
            }
            $scenes[$i]['image_url'] = $url;
            $story['scenes'] = $scenes;
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true, 'index' => $i, 'url' => $url]);
    }

    /** POST /api/studio/story-scene-video-set { draftId, index, url } → FIXA um vídeo da galeria
     *  como o CLIPE desta cena (troca direta, sem custo — paridade com o fixar de imagem). O join
     *  do Short usa scenes[i].video_url, então o vídeo fixado entra no lugar do i2v. */
    public function storySceneVideoSet(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $i = (int) $r->input('index', -1);
        $url = (string) $r->input('url', '');
        if ($url === '' || ! self::isOwnMediaUrl($url)) {
            return response()->json(['ok' => false, 'error' => 'vídeo inválido'], 422); // anti-SSRF
        }
        DB::transaction(function () use ($d, $i, $url) {
            $locked = Draft::lockForUpdate()->find($d->id);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = $story['scenes'] ?? [];
            if (! isset($scenes[$i])) {
                return;
            }
            $scenes[$i]['video_url'] = $url;
            $story['scenes'] = $scenes;
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true, 'index' => $i, 'url' => $url]);
    }

    /** Roteia uma URL de referência ao destino certo: refs da CENA (sceneIndex) têm precedência;
     *  senão personagem do ELENCO (castIndex) ou character_ref legado. */
    private function applyRef(Request $r, int $draftId, string $url): void
    {
        // Cenário BASE (imagem-âncora do AMBIENTE, compartilhada por todas as cenas).
        if ($r->boolean('scenarioBase')) {
            $this->applyScenarioRef($draftId, $url);

            return;
        }
        $sceneIndex = $this->sceneIndexOf($r);
        if ($sceneIndex !== null) {
            $this->applySceneRef($draftId, $url, $sceneIndex);

            return;
        }
        $this->applyCharacterRef($draftId, $url, $this->castIndexOf($r));
    }

    /** Grava a imagem-âncora do CENÁRIO BASE (story.scenario_ref) sob lock — usada como ref i2i por
     *  TODAS as cenas (1 slot reservado, junto com até 2 personagens). */
    private function applyScenarioRef(int $draftId, string $url): void
    {
        DB::transaction(function () use ($draftId, $url) {
            $locked = Draft::lockForUpdate()->find($draftId);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $story['scenario_ref'] = $url;
            $locked->update(['story' => $story]);
        });
    }

    /** castIndex (0..2) do request, ou null se ausente/fora do range — direciona a referência a um
     *  personagem do ELENCO (cast[i].ref_url) em vez do character_ref único legado. */
    private function castIndexOf(Request $r): ?int
    {
        if (! $r->has('castIndex')) {
            return null;
        }
        $i = (int) $r->input('castIndex');

        return ($i >= 0 && $i <= 2) ? $i : null;
    }

    /** sceneIndex (>=0) do request, ou null se ausente/negativo — direciona a referência às refs
     *  de uma CENA específica (scenes[i].refs[]) em vez do elenco/character_ref. */
    private function sceneIndexOf(Request $r): ?int
    {
        if (! $r->has('sceneIndex')) {
            return null;
        }
        $i = (int) $r->input('sceneIndex');

        return $i >= 0 ? $i : null;
    }

    /** Grava uma URL de referência no rascunho, sob lock: em cast[castIndex].ref_url quando
     *  castIndex dado (elenco), senão em character_ref (referência única legada). */
    private function applyCharacterRef(int $draftId, string $url, ?int $castIndex): void
    {
        DB::transaction(function () use ($draftId, $url, $castIndex) {
            $locked = Draft::lockForUpdate()->find($draftId);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            if ($castIndex !== null) {
                $cast = $story['cast'] ?? [];
                $cast[$castIndex] = array_merge($cast[$castIndex] ?? [], ['ref_url' => $url]);
                $story['cast'] = array_values($cast);
            } else {
                $story['character_ref'] = $url;
            }
            $locked->update(['story' => $story]);
        });
    }

    /** Anexa uma URL de referência a scenes[sceneIndex].refs[] (cenário/props da cena), sob lock.
     *  Dedup + cap em 3 (limite prático do nano-banana, junto com a base). Cena inexistente = no-op. */
    private function applySceneRef(int $draftId, string $url, int $sceneIndex): void
    {
        DB::transaction(function () use ($draftId, $url, $sceneIndex) {
            $locked = Draft::lockForUpdate()->find($draftId);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = $story['scenes'] ?? [];
            if (! isset($scenes[$sceneIndex])) {
                return;
            }
            $refs = array_values(array_filter((array) ($scenes[$sceneIndex]['refs'] ?? []), 'is_string'));
            if (! in_array($url, $refs, true)) {
                $refs[] = $url;
            }
            $scenes[$sceneIndex]['refs'] = array_slice($refs, 0, 3);
            $story['scenes'] = $scenes;
            $locked->update(['story' => $story]);
        });
    }

    /** POST /api/studio/story-scene-ref-remove { draftId, index, url } → remove UMA ref de cenário
     *  de scenes[index].refs (sob lock). Não apaga a mídia da galeria (a ref pode ser reusada). */
    public function storySceneRefRemove(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId')); // valida tenant
        $i = (int) $r->input('index', -1);
        $url = (string) $r->input('url', '');
        $did = $d->id;
        DB::transaction(function () use ($did, $i, $url) {
            $locked = Draft::lockForUpdate()->find($did);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = $story['scenes'] ?? [];
            if (! isset($scenes[$i])) {
                return;
            }
            $refs = array_values(array_filter((array) ($scenes[$i]['refs'] ?? []), fn ($u) => is_string($u) && $u !== $url));
            $scenes[$i]['refs'] = $refs;
            $story['scenes'] = $scenes;
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true]);
    }

    /** POST /api/studio/story-base-ref-clear { draftId, target: 'scenario'|'cast'|'character', castIndex? }
     *  → limpa a IMAGEM de uma base (cenário, personagem do elenco, ou ref legada) SEM apagar o item
     *  nem a mídia da galeria (a imagem pode ser reusada). Sob lock. Sem custo. */
    public function storyBaseRefClear(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $target = (string) $r->input('target');
        $castIndex = $this->castIndexOf($r);
        $did = $d->id;
        DB::transaction(function () use ($did, $target, $castIndex) {
            $locked = Draft::lockForUpdate()->find($did);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            if ($target === 'scenario') {
                unset($story['scenario_ref']);
            } elseif ($target === 'character') {
                unset($story['character_ref']);
            } elseif ($target === 'cast' && $castIndex !== null) {
                $cast = $story['cast'] ?? [];
                if (isset($cast[$castIndex])) {
                    $cast[$castIndex]['ref_url'] = '';
                    $story['cast'] = array_values($cast);
                }
            }
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true]);
    }

    /** POST /api/studio/story-scene-add { draftId } → anexa uma CENA em branco ao fim da história,
     *  herdando os prompts de imagem/vídeo da última cena (mantém o padrão global). Sem custo. */
    public function storySceneAdd(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $did = $d->id;
        DB::transaction(function () use ($did) {
            $locked = Draft::lockForUpdate()->find($did);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = array_values($story['scenes'] ?? []);
            $last = end($scenes) ?: [];
            $scenes[] = [
                'title' => 'Nova cena',
                'image_prompt' => (string) ($last['image_prompt'] ?? ''), // herda o padrão (já contém o lock)
                'video_prompt' => (string) ($last['video_prompt'] ?? ''),
                'voiceover' => '',
                'refs' => [],
            ];
            $story['scenes'] = $scenes;
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true, 'draftId' => $d->id]);
    }

    /** POST /api/studio/story-scene-remove { draftId, index } → remove scenes[index] e tira da
     *  galeria a mídia gerada dessa cena (image/video/audio). Sob lock. Sem custo. */
    public function storySceneRemove(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $i = (int) $r->input('index', -1);
        $did = $d->id;
        DB::transaction(function () use ($did, $i) {
            $locked = Draft::lockForUpdate()->find($did);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = array_values($story['scenes'] ?? []);
            if (! isset($scenes[$i])) {
                return;
            }
            // URLs de mídia da cena que saem da galeria junto (refs ficam — podem ser reusadas).
            $urls = array_filter([
                (string) ($scenes[$i]['image_url'] ?? ''),
                (string) ($scenes[$i]['video_url'] ?? ''),
                (string) ($scenes[$i]['audio_url'] ?? ''),
            ]);
            array_splice($scenes, $i, 1);
            $story['scenes'] = array_values($scenes);
            $upd = ['story' => $story];
            if ($urls !== []) {
                $upd['media'] = array_values(array_filter($locked->media ?? [], fn ($m) => ! in_array(($m['url'] ?? null), $urls, true)));
            }
            $locked->update($upd);
        });

        return response()->json(['ok' => true, 'draftId' => $d->id]);
    }

    /** POST /api/studio/story-scene-move { draftId, index, dir } → reordena uma cena trocando-a
     *  com a vizinha (dir: up|down). Sob lock. Sem custo. */
    public function storySceneMove(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $i = (int) $r->input('index', -1);
        $dir = (string) $r->input('dir');
        $j = $dir === 'up' ? $i - 1 : ($dir === 'down' ? $i + 1 : -1);
        $did = $d->id;
        DB::transaction(function () use ($did, $i, $j) {
            $locked = Draft::lockForUpdate()->find($did);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = array_values($story['scenes'] ?? []);
            if (! isset($scenes[$i]) || ! isset($scenes[$j])) {
                return;
            }
            [$scenes[$i], $scenes[$j]] = [$scenes[$j], $scenes[$i]];
            $story['scenes'] = $scenes;
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true, 'draftId' => $d->id]);
    }

    /** PATCH /api/studio/story-cast { draftId, cast:[{name,desc}] } → salva nomes/descrições do
     *  ELENCO (até 3 personagens). Autosave SEM custo. As ref_url são gravadas só pelos caminhos
     *  atômicos (gerar/upload) — este merge as PRESERVA (não deixa o front apagar uma referência). */
    public function storyCast(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $incoming = array_slice((array) $r->input('cast', []), 0, 3);
        DB::transaction(function () use ($d, $incoming) {
            $locked = Draft::lockForUpdate()->find($d->id);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $existing = $story['cast'] ?? [];
            $cast = [];
            foreach ($incoming as $idx => $c) {
                if (! is_array($c)) {
                    continue;
                }
                $base = $existing[$idx] ?? [];
                $cast[$idx] = [
                    'name' => mb_substr((string) ($c['name'] ?? ($base['name'] ?? '')), 0, 60),
                    'desc' => mb_substr((string) ($c['desc'] ?? ($base['desc'] ?? '')), 0, 600),
                    'ref_url' => (string) ($base['ref_url'] ?? ''), // preservada (gravada por gerar/upload)
                ];
            }
            $story['cast'] = array_values($cast);
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true, 'draftId' => $d->id]);
    }

    /** POST /api/studio/story-cast-generate { draftId, index, desc?, style? } → gera o CHARACTER
     *  SHEET (retrato canônico, fundo neutro) do personagem [index] via t2i e grava cast[index].
     *  ref_url — essa ref vira a âncora i2i das cenas. Consome 1 do bucket 'image'. */
    public function storyCastGenerate(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $i = (int) $r->input('index', -1);
        if ($i < 0 || $i > 2) {
            return response()->json(['ok' => false, 'error' => 'personagem inválido'], 422);
        }
        $story = is_array($d->story) ? $d->story : [];
        $cast = $story['cast'] ?? [];
        $desc = trim((string) ($r->input('desc') ?: ($cast[$i]['desc'] ?? '')));
        if ($desc === '') {
            return response()->json(['ok' => false, 'error' => 'Descreva o personagem antes de gerar a referência.'], 422);
        }
        $style = (string) $r->input('style', 'realista');
        // RESERVE-THEN-CONSUME (AUD-002) bucket 'image'. Estorna se a geração falhar.
        $weight = $this->usage->weightFor('image');
        if (! $this->usage->tryConsume($t, 'image', $weight)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para geração de imagem.'], 402);
        }
        $debitoRef = $this->usage->ultimoDebito();
        // Character sheet: UM personagem, fundo neutro, sem texto/props — vira a referência i2i.
        $prompt = 'Character reference sheet of a single character: '.$desc
            .'. Full body, front view, centered, plain neutral light-gray background, soft even lighting, no text, no extra characters, no props.';
        $url = $this->engine()->post('/v1/image', ['prompt' => $prompt, 'aspect' => '3:4', 'style' => $style])->json('url');
        if (! $url) {
            $this->usage->refund($t, 'image', $weight, null, $debitoRef);

            return response()->json(['ok' => false, 'error' => 'geração não retornou URL'], 502);
        }
        DB::transaction(function () use ($d, $i, $url, $desc) {
            $locked = Draft::lockForUpdate()->find($d->id);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $cast = $story['cast'] ?? [];
            $cast[$i] = array_merge($cast[$i] ?? [], ['desc' => $desc, 'ref_url' => $url]);
            $story['cast'] = array_values($cast);
            $locked->update(['story' => $story]);
        });

        return response()->json(['ok' => true, 'draftId' => $d->id, 'index' => $i, 'url' => $url]);
    }

    /** POST /api/studio/story-clear-media { draftId, index, kind } → remove a mídia GERADA de uma
     *  cena (kind: image|video|audio): limpa scenes[index].{kind}_url e tira o item da galeria.
     *  Sob lock; sem custo de IA. */
    /** POST /api/studio/story-clear-all-media { draftId } → LIMPA as mídias geradas de TODAS as
     *  cenas (imagem/vídeo/áudio) e tira da galeria os itens intermediários (com `scene`). O
     *  ROTEIRO (títulos/prompts/voiceovers) fica intacto — é o "recomeçar a produção". */
    public function storyClearAllMedia(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        DB::transaction(function () use ($d) {
            $locked = Draft::lockForUpdate()->find($d->id);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = $story['scenes'] ?? [];
            foreach ($scenes as $i => $sc) {
                unset($scenes[$i]['image_url'], $scenes[$i]['video_url'], $scenes[$i]['audio_url']);
            }
            $story['scenes'] = array_values($scenes);
            $media = array_values(array_filter($locked->media ?? [], fn ($m) => ! isset($m['scene'])));
            $locked->update(['story' => $story, 'media' => $media]);
        });

        return response()->json(['ok' => true]);
    }

    public function storyClearMedia(Request $r): JsonResponse
    {
        $kind = (string) $r->input('kind');
        if (! in_array($kind, ['image', 'video', 'audio'], true)) {
            return response()->json(['ok' => false, 'error' => 'tipo inválido'], 422);
        }
        $d = $this->draft($r, $r->input('draftId')); // valida tenant
        $i = (int) $r->input('index', -1);
        $did = $d->id;
        DB::transaction(function () use ($did, $i, $kind) {
            $locked = Draft::lockForUpdate()->find($did);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = $story['scenes'] ?? [];
            if (! isset($scenes[$i])) {
                return;
            }
            $field = $kind.'_url';
            $url = (string) ($scenes[$i][$field] ?? '');
            $scenes[$i][$field] = '';
            $story['scenes'] = $scenes;
            $upd = ['story' => $story];
            if ($url !== '') { // tira o item correspondente da galeria
                $upd['media'] = array_values(array_filter($locked->media ?? [], fn ($m) => ($m['url'] ?? null) !== $url));
            }
            $locked->update($upd);
        });

        return response()->json(['ok' => true]);
    }

    /** POST /api/studio/story-audio { draftId, index, voice_id?, quality?, audioStyle? } → gera o
     *  áudio (preview) do voiceover da cena e o anexa à cena. Consome 1 do bucket 'audio' cobrando
     *  o tier do catálogo kind=audio (cota de runtime anti denial-of-wallet, secure-baseline #8). */
    public function storyAudio(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $story = is_array($d->story) ? $d->story : [];
        $scenes = $story['scenes'] ?? [];
        $i = (int) $r->input('index', -1);
        if (! isset($scenes[$i]) || trim((string) ($scenes[$i]['voiceover'] ?? '')) === '') {
            return response()->json(['ok' => false, 'error' => 'cena sem narração para gerar'], 422);
        }
        // Modelo/qualidade da narração (catálogo kind=audio): tier escolhido = bitrate + preço.
        $am = $this->audioModel($r, $t->plan);
        $aq = $this->videoQuality($am, $r);
        $aCost = GenPayload::custoNarracao($am, $aq, (string) $scenes[$i]['voiceover']);
        // RESERVE-THEN-CONSUME (AUD-002): o preview de narração também gasta crédito de IA (TTS) — bucket 'audio'.
        if (! $this->usage->tryConsume($t, 'audio', 1, $aCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $debitoAudio = $this->usage->ultimoDebito();
        $lang = (string) ($story['lang'] ?? ($t->content_lang ?? 'pt-BR'));
        $voiceId = GenPayload::vozParaModelo($am, (string) ($r->input('voice_id') ?: $t->voice_id), $lang, (string) ($t->heygen_voice_id ?? ''));
        $fala = TextoFalado::falado((string) $scenes[$i]['voiceover'], Pronuncia::dicionario($t->id, $this->perfilDaVoz($r, $t)?->id), $lang);
        $res = $this->engine()->post('/v1/tts', array_merge(['text' => $fala ?: $scenes[$i]['voiceover'], 'voiceId' => $voiceId, 'lang' => $lang], $this->ttsParams($r, $am, $aq)));
        $url = $res->successful() ? (string) $res->json('url') : '';
        if ($url === '') {
            $this->usage->refund($t, 'audio', 1, $aCost, $debitoAudio); // geração falhou → estorna

            return response()->json(['ok' => false, 'error' => 'geração de narração falhou'], 502);
        }
        // Persiste a URL na cena E anexa o áudio à galeria (kind=audio), atomicamente sob lock —
        // recarrega o rascunho travado para não atropelar mídia/cenas gravadas em paralelo.
        $did = $d->id;
        DB::transaction(function () use ($url, $i, $did) {
            $locked = Draft::lockForUpdate()->find($did);
            if (! $locked) {
                return;
            }
            $story = is_array($locked->story) ? $locked->story : [];
            $scenes = $story['scenes'] ?? [];
            $upd = [];
            if (isset($scenes[$i])) {
                $scenes[$i]['audio_url'] = $url;
                $story['scenes'] = $scenes;
                $upd['story'] = $story;
            }
            $media = $locked->media ?? [];
            if (! collect($media)->contains(fn ($m) => ($m['url'] ?? null) === $url)) {
                $media[] = ['id' => self::mediaId(), 'kind' => 'audio', 'url' => $url, 'style' => 'narracao', 'platforms' => [], 'scene' => $i + 1];
                $upd['media'] = $media;
            }
            if ($upd !== []) {
                $locked->update($upd);
            }
        });

        $aviso = self::avisoDaConferencia($res->json('conferencia'));

        return response()->json(['ok' => true, 'index' => $i, 'url' => $url, 'avisos' => $aviso ? [$aviso] : []]);
    }

    /**
     * 👂 A narração passou pela conferência do Whisper no engine (a fala diz o que o texto manda?).
     * Reprovada mesmo depois de gerar de novo → devolve a frase para o cliente ouvir antes de usar.
     * Sem conferência (serviço fora/desligado) ou aprovada → null.
     */
    public static function avisoDaConferencia(mixed $conf): ?string
    {
        if (! is_array($conf) || ($conf['ok'] ?? true) !== false) {
            return null;
        }
        $motivo = trim((string) ($conf['motivo'] ?? ''));
        $motivo = preg_replace(['/^idioma: esperado (\w+), ouvido (\w+)$/', '/^trecho em (\w+) aos ([\d.]+)s$/', '/^fala diferente do roteiro.*$/', '/^áudio sem fala$/'],
            ['a voz falou em outro idioma ($2)', 'um trecho saiu em outro idioma ($1), perto de $2 s', 'a fala não bate com o texto (pode ter cortado ou trocado palavras)', 'o áudio saiu sem fala'], $motivo) ?: 'a fala não bate com o texto';

        return 'Ouça antes de usar: '.$motivo.'. Já geramos de novo uma vez e o problema continuou.';
    }

    /** POST /api/studio/story-clip { draftId, index, duration? } → gera o VÍDEO (image-to-video)
     *  da cena a partir da imagem JÁ gerada + o video_prompt. ASSÍNCRONO (i2v leva minutos e
     *  estourava o proxy): o worker chama /v1/video (scenes=1, i2v) e grava em scenes[index].
     *  video_url; o front faz polling do rascunho. Consome 1 do bucket 'video'. */
    public function storyClip(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $story = is_array($d->story) ? $d->story : [];
        $scenes = $story['scenes'] ?? [];
        $i = (int) $r->input('index', -1);
        if (! isset($scenes[$i])) {
            return response()->json(['ok' => false, 'error' => 'cena inexistente'], 422);
        }
        $img = (string) ($scenes[$i]['image_url'] ?? '');
        if ($img === '' || ! self::isOwnMediaUrl($img)) {
            return response()->json(['ok' => false, 'error' => 'Gere a imagem da cena antes de animar o vídeo.'], 422);
        }
        $duration = in_array($r->input('duration'), ['5', '10'], true) ? (string) $r->input('duration') : '5';
        // Modelo de vídeo escolhido (opcional) — clipe i2v de UMA cena. Só modelos que o engine
        // roteia: o premium (Veo) é fluxo à parte e não faz sentido por-cena (custo alto × N
        // cenas). Resolve server-side. (Exigia provider==='kie' até 2026-08-04 — sem nenhum kie
        // ativo, animar cena de história com modelo escolhido caía sempre neste 422.)
        $vm = GenModel::resolveSelectable($r->input('model'), 'video', $t->plan);
        if ($r->filled('model') && (! $vm || ! $vm->isClipCapable())) {
            return response()->json(['ok' => false, 'error' => 'Para cenas de história, escolha um modelo de vídeo padrão.'], 422);
        }
        // Qualidade (resolução) escolhida (v2): preço por duração (p5/p10) quando o modelo tem tiers;
        // sem tiers (modelo legado) → cost_credits fixo do modelo, como antes.
        $q = $this->videoQuality($vm, $r);
        $cost = $q
            ? ((($duration === '10' ? ($q['p10'] ?? null) : ($q['p5'] ?? null))) ?? $vm?->cost_credits)
            : $vm?->cost_credits; // null = custo fixo por tipo (fallback)
        // RESERVE-THEN-CONSUME (AUD-002) bucket 'video' (clipe i2v), cobrando o custo do MODELO+tier.
        if (! $this->usage->tryConsume($t, 'video', 1, $cost)) {
            return response()->json(['ok' => false, 'error' => 'Limite de vídeos do plano atingido.'], 402);
        }
        // SÓ o video_prompt (movimento da cena). NUNCA cair pro image_prompt — ele é a descrição
        // ESTÁTICA do personagem (o "boneco cinza"), e usá-lo fazia o vídeo virar o personagem em
        // vez de animar a cena. Vazio = o engine anima a imagem (i2v) com movimento natural sutil.
        $prompt = (string) ($scenes[$i]['video_prompt'] ?? '');
        // CENÁRIO efetivo da cena = override da cena OU o cenário BASE da história (reforça o
        // ambiente na geração do vídeo, não só no texto do roteiro).
        $sceneScenario = trim((string) ($scenes[$i]['scenario'] ?? '')) ?: trim((string) ($story['scenario'] ?? ''));
        if ($sceneScenario !== '') {
            $prompt = 'Scene setting / scenario: '.$sceneScenario.'. '.$prompt;
        }
        $aspect = $r->input('aspect') === '16:9' ? '16:9' : '9:16'; // formato Short (9:16) | Normal (16:9)
        // Estilo PRÓPRIO do clipe (videoStyleDirective do engine, allowlist). 'realista' = padrão
        // histórico da Histórias (sem diretiva — anima a imagem ao natural).
        $vStyles = ['realista', 'cinematografico', 'dinamico', 'documental', 'timelapse', 'anime', '3d', 'noir', 'vintage', 'aereo', 'slowmotion', 'cyberpunk', 'vlog'];
        $vStyle = in_array($r->input('videoStyle'), $vStyles, true) ? (string) $r->input('videoStyle') : 'realista';
        $payload = [
            'prompt' => $prompt,
            'imageUrl' => $img,   // i2v: anima a imagem JÁ gerada da cena
            'scenes' => 1,        // 1 clipe (atalho i2v direto no engine)
            'duration' => $duration,
            'aspect' => $aspect,
            'style' => $vStyle,
        ];
        // modelo escolhido → gen_lines.video (KIE schema-driven, ver videoGenLine), com o `extra`
        // do tier de qualidade mesclado no spec (resolução/mode).
        if ($vm) {
            $payload['gen_lines'] = $this->videoGenLine($vm, $q);
        }
        GenerateStoryClipJob::dispatch($d->id, $t->id, $i, $payload, 'video', 1, $cost);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'index' => $i, 'message' => 'Vídeo da cena em geração — aparece em alguns minutos.']);
    }

    /** POST /api/studio/story-image { draftId, index, prompt?, imageUrls?, aspect?, style? } → gera a
     *  IMAGEM de UMA cena de forma ASSÍNCRONA (job grava story.scenes[index].image_url; o front faz
     *  polling). i2i (nano-banana com refs) leva ~2min e, síncrono, estourava o proxy (HTTP 499).
     *  Consome 1 do bucket 'image'. As refs (imageUrls) são validadas como mídia NOSSA (anti-SSRF). */
    public function storyImage(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $story = is_array($d->story) ? $d->story : [];
        $scenes = $story['scenes'] ?? [];
        $i = (int) $r->input('index', -1);
        if (! isset($scenes[$i])) {
            return response()->json(['ok' => false, 'error' => 'cena inexistente'], 422);
        }
        $prompt = trim((string) $r->input('prompt')) ?: (string) ($scenes[$i]['image_prompt'] ?? $d->keyword);
        if ($r->boolean('estilo_do_canal')) {
            // 🎨 Estilo do canal (Paleta de cores) no fim da descrição da cena.
            $prompt = CanalDoPerfil::comEstilo($prompt, CanalDoPerfil::promptDoEstilo(CanalDoPerfil::perfil($t->id, $r->input('profileId')), false), 4000);
        }
        $imgAspect = in_array($r->input('aspect'), ['9:16', '1:1', '16:9', '4:5'], true) ? (string) $r->input('aspect') : '9:16';
        $style = (string) $r->input('style', 'minimalista');
        // Refs i2i: só URLs do NOSSO storage (anti-SSRF), cap 3 (limite nano-banana). Inválidas → t2i.
        $imageUrls = array_slice(array_values(array_filter((array) $r->input('imageUrls', []), fn ($u) => is_string($u) && self::isOwnMediaUrl($u))), 0, 3);

        $weight = $this->usage->weightFor('image');
        // Modelo: com refs = i2i img-referencia (KIE nano-banana-2); senão t2i ESCOLHÍVEL (request
        // `model`), fallback GenModel::DEFAULT_T2I (img-cli-mmx).
        $imgGm = $imageUrls !== []
            ? GenModel::resolveSelectable('img-referencia', 'image', $t->plan)
            : $this->imageT2IModel($r, $t->plan, GenModel::DEFAULT_T2I);
        // Qualidade (resolução) escolhida — no t2i E no i2i (img-referencia tem tiers 1K/2K/4K).
        // Preço do tier (`p`) tem precedência sobre o cost_credits do modelo.
        $imgQ = $this->videoQuality($imgGm, $r);
        $imgCost = ($imgQ['p'] ?? null) ?? $imgGm?->cost_credits;
        // RESERVE-THEN-CONSUME (AUD-002): reserva antes de enfileirar; o job estorna se a geração falhar.
        if (! $this->usage->tryConsume($t, 'image', $weight, $imgCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $payload = ['prompt' => $prompt, 'aspect' => $imgAspect, 'style' => $style];
        if ($imageUrls !== []) {
            $payload['imageUrls'] = $imageUrls; // i2i: refs da cena (o engine ancora o personagem nelas)
            // ANCORAGEM (anti-drift): o engine cola o IDENTITY LOCK — o personagem/produto vem EXATO
            // da referência (a base é a 1ª ref = identidade; encadeamento entra depois = continuidade),
            // sem re-desenhar a cada cena. Só na geração de cena; a EDIÇÃO i2i (story-edit-image) não liga.
            $payload['anchorIdentity'] = true;
        }
        // FICHA DE CENA (S1): plano/luz/emoção → o engine compõe a cinematografia na geração (editar a
        // ficha muda a próxima imagem). Request > o spec guardado na cena (fallback).
        if ($spec = self::sanitizeSceneSpec($r->input('spec') ?? ($scenes[$i]['spec'] ?? null))) {
            $payload['spec'] = $spec;
        }
        // DIREÇÃO DE ARTE (S3): paleta do projeto (request > a guardada na história) → coesão de cor.
        if ($pal = mb_substr(trim((string) ($r->input('palette') ?? ($story['palette'] ?? ''))), 0, 200)) {
            $payload['palette'] = $pal;
        }
        // provider/model/spec explícitos TAMBÉM no i2i (antes ia só imageUrls e o engine caía no
        // roteamento default) — é o que permite aplicar o tier de resolução no i2i. O engine
        // mantém o fallback interno quando o caminho ancorado falha com refs (robustez preservada).
        $payload = array_merge($payload, GenPayload::imagePayloadBase($imgGm, $imgQ));
        GenerateStoryImageJob::dispatch($d->id, $t->id, $i, $payload, $style, $weight, null, $imgCost);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'index' => $i, 'message' => 'Imagem da cena em geração — aparece em alguns segundos.']);
    }

    /**
     * POST /api/studio/motion-join { draftId?, clipUrls[], aspect?, music? } — JUNTA os clipes de
     * motion já gerados num vídeo só e anexa à galeria.
     *
     * POR QUE EXISTE: o Motion gerava UMA tela e animava — uma peça de 4 a 15s. Peça de verdade
     * tem várias telas em sequência, e juntar exigia baixar cada clipe e montar num editor fora.
     * Aqui a montagem é a MESMA do filme contínuo (/concat-clips do ffmpeg-service, normalizando
     * resolução, fps e faixa de áudio) — reusar em vez de escrever outra concatenação evita duas
     * montagens divergindo no primeiro ajuste.
     *
     * NÃO gera nada e NÃO cobra crédito de IA: os clipes já foram pagos quando foram gerados.
     * É compute, igual à folha de storyboard.
     */
    public function motionJoin(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        // Só mídia NOSSA: o ffmpeg-service baixa cada URL, e aceitar link de fora seria SSRF.
        $clips = array_values(array_filter(
            (array) $r->input('clipUrls', []),
            fn ($u) => is_string($u) && self::isOwnMediaUrl($u),
        ));
        if (count($clips) < 2) {
            return response()->json(['ok' => false, 'error' => 'Junte pelo menos 2 clipes.'], 422);
        }
        $aspect = $r->input('aspect') === '16:9' ? '16:9' : '9:16';

        try {
            $res = Http::baseUrl(rtrim((string) config('services.ffmpeg.url'), '/'))
                ->withHeaders(['X-Service-Token' => (string) config('services.ffmpeg.token')])
                ->acceptJson()->timeout(600)
                ->post('/concat-clips', [
                    'clip_urls' => $clips,
                    'aspect' => $aspect,
                    // O motion carrega o próprio som quando tem; trilha nova por cima brigaria com
                    // o que já está nos clipes. Só entra se o operador pedir.
                    'music' => (bool) $r->input('music', false),
                    'musicVolume' => VolumeDaTrilha::valor($r),
                ]);
            // O /concat-clips responde `video_url` (não `url`): ler o campo errado fazia TODA junção
            // terminar em 502 com o vídeo já montado e órfão no storage (2026-12-11).
            $url = $res->successful() ? trim((string) ($res->json('video_url') ?: $res->json('url'))) : '';
            if ($url === '') {
                Log::warning('motion-join: concat falhou', ['status' => $res->status(), 'body' => mb_substr($res->body(), 0, 200)]);

                return response()->json(['ok' => false, 'error' => 'Não foi possível juntar os clipes.'], 502);
            }
        } catch (\Throwable $e) {
            Log::warning('motion-join: exception', ['error' => $e->getMessage()]);

            return response()->json(['ok' => false, 'error' => 'Não foi possível juntar os clipes.'], 502);
        }

        $d = $r->input('draftId')
            ? $this->draft($r, $r->input('draftId'))
            : Draft::create(['tenant_id' => $t->id, 'keyword' => 'motion (montagem)']);
        $item = ['id' => self::mediaId(), 'kind' => 'video', 'url' => $url, 'style' => 'motion',
            'platforms' => Networks::only($r->input('platforms', []))];
        Draft::anexarMidia($d->id, $item); // sobre a galeria atual: a junção leva tempo
        Audit::log('studio.motion_join', ['tenant_id' => $t->id, 'draft_id' => $d->id, 'clipes' => count($clips)]);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'url' => $url, 'clipes' => count($clips)]);
    }

    /** POST /api/studio/story-edit-image { draftId, index, imageUrl, prompt, refIndex?, aspect?, style? }
     *  → EDITA UMA imagem (i2i nano-banana) conforme a instrução. refIndex presente = edita a
     *  referência scenes[index].refs[refIndex] NO LUGAR; ausente = edita a IMAGEM da cena. Async
     *  (mesmo job da geração, com refIndex). A imagem editada é validada como mídia NOSSA (anti-SSRF). */
    public function storyEditImage(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $story = is_array($d->story) ? $d->story : [];
        $scenes = $story['scenes'] ?? [];
        $i = (int) $r->input('index', -1);
        if (! isset($scenes[$i])) {
            return response()->json(['ok' => false, 'error' => 'cena inexistente'], 422);
        }
        $imageUrl = (string) $r->input('imageUrl', '');
        if ($imageUrl === '' || ! self::isOwnMediaUrl($imageUrl)) {
            return response()->json(['ok' => false, 'error' => 'imagem inválida'], 422);
        }
        $prompt = trim((string) $r->input('prompt'));
        if ($prompt === '') {
            return response()->json(['ok' => false, 'error' => 'descreva o que alterar na imagem'], 422);
        }
        $refIndex = $r->has('refIndex') ? (int) $r->input('refIndex') : null;
        if ($refIndex !== null) {
            $refs = array_values(array_filter((array) ($scenes[$i]['refs'] ?? []), 'is_string'));
            if (! isset($refs[$refIndex])) {
                return response()->json(['ok' => false, 'error' => 'referência inexistente'], 422);
            }
        }
        $imgAspect = in_array($r->input('aspect'), ['9:16', '1:1', '16:9', '4:5'], true) ? (string) $r->input('aspect') : '9:16';
        $style = (string) $r->input('style', 'minimalista');

        $weight = $this->usage->weightFor('image');
        // Edição é sempre i2i nano-banana → custo do modelo i2i.
        $imgCost = GenModel::resolveSelectable('img-referencia', 'image', $t->plan)?->cost_credits;
        if (! $this->usage->tryConsume($t, 'image', $weight, $imgCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        // i2i: edita a imagem dada conforme a instrução (nano-banana edit). SCAFFOLD DE EDIÇÃO:
        // a instrução crua se diluía no prompt estilizado e o modelo devolvia a imagem quase igual
        // ("mandei editar e não aconteceu nada") — o comando explícito prioriza a MUDANÇA pedida e
        // congela o resto.
        $edit = GenPayload::editPrompt($prompt);
        $payload = ['prompt' => $edit, 'aspect' => $imgAspect, 'style' => $style, 'imageUrls' => [$imageUrl]];
        GenerateStoryImageJob::dispatch($d->id, $t->id, $i, $payload, $style, $weight, $refIndex, $imgCost);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'index' => $i, 'refIndex' => $refIndex, 'message' => 'Edição da imagem em andamento.']);
    }

    /**
     * POST /api/studio/image-variations { draftId?, prompt, aspect?, style?, model?, quality?,
     * imageUrls?, count? } → 🎲 gera N (2-4, padrão 3) imagens CANDIDATAS síncronas do mesmo
     * prompt/estilo, anexa cada uma como item comum da galeria (sem vínculo com cena/keyframe —
     * o cliente escolhe uma via story-scene-image-set ou film-keyframe-set, sem custo extra) e
     * devolve as URLs pro front mostrar lado a lado. Custo = N× o tier normal, transparente
     * (reserve-then-consume POR imagem; se uma falhar, as outras seguem — estorna só a que falhou).
     * Reusa a MESMA resolução de modelo/qualidade do storyImage/media (kind=image).
     *
     * SÍNCRONO de propósito (decisão 2026-07-04): o cliente precisa ver as N candidatas JUNTAS
     * pra comparar; um fluxo assíncrono (job + polling) só complica a UX aqui. Risco de timeout
     * descartado: N≤4 imagens × ~10-15s = ~40-60s, MUITO abaixo do teto do console
     * (php-fpm request_terminate_timeout=700, nginx fastcgi_read_timeout=600). Denial-of-wallet
     * coberto pelo throttle apertado (6/min → teto ~24 img/min) + cota por imagem.
     */
    public function imageVariations(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $prompt = trim((string) $r->input('prompt'));
        if ($prompt === '') {
            return response()->json(['ok' => false, 'error' => 'descreva o que gerar'], 422);
        }
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr($prompt, 0, 80)]);

        $imgAspect = in_array($r->input('aspect'), ['9:16', '1:1', '16:9', '4:5'], true) ? (string) $r->input('aspect') : '9:16';
        $style = (string) $r->input('style', 'realista');
        $imageUrls = array_slice(array_values(array_filter((array) $r->input('imageUrls', []), fn ($u) => is_string($u) && self::isOwnMediaUrl($u))), 0, 3);
        $count = max(2, min(4, (int) $r->input('count', 3)));

        $weight = $this->usage->weightFor('image');
        $imgGm = $imageUrls !== []
            ? GenModel::resolveSelectable('img-referencia', 'image', $t->plan)
            : $this->imageT2IModel($r, $t->plan, GenModel::DEFAULT_T2I);
        $imgQ = $this->videoQuality($imgGm, $r);
        $imgCost = ($imgQ['p'] ?? null) ?? $imgGm?->cost_credits;

        $payload = ['prompt' => $prompt, 'aspect' => $imgAspect, 'style' => $style];
        if ($imageUrls !== []) {
            $payload['imageUrls'] = $imageUrls;
            $payload['anchorIdentity'] = true; // variações ancoradas: preservam a identidade da ref (anti-drift)
        }
        // FICHA DE CENA (S1): plano/luz/emoção da cena → o engine compõe a cinematografia na geração.
        if ($spec = self::sanitizeSceneSpec($r->input('spec'))) {
            $payload['spec'] = $spec;
        }
        // DIREÇÃO DE ARTE (S3): paleta do projeto → coesão de cor entre as variações.
        if ($pal = mb_substr(trim((string) $r->input('palette')), 0, 200)) {
            $payload['palette'] = $pal;
        }
        $payload = array_merge($payload, GenPayload::imagePayloadBase($imgGm, $imgQ));

        $items = [];
        $failed = 0;
        for ($n = 0; $n < $count; $n++) {
            if (! $this->usage->tryConsume($t, 'image', $weight, $imgCost)) {
                break; // limite do plano atingido no meio do lote — devolve o que já foi gerado
            }
            $debitoVariacao = $this->usage->ultimoDebito();
            $url = $this->engine()->post('/v1/image', $payload)->json('url');
            if (! $url) {
                $this->usage->refund($t, 'image', $weight, $imgCost, $debitoVariacao);
                $failed++;

                continue;
            }
            $item = array_merge(['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => $style, 'platforms' => []], Draft::imageMeta($url));
            $this->attachImageLocked($d->id, $item, null); // sem storyIndex: item comum da galeria, não vira cena/keyframe sozinho
            $items[] = $item;
        }

        if ($items === []) {
            return response()->json(['ok' => false, 'error' => 'nenhuma variação foi gerada'], 502);
        }

        return response()->json(['ok' => true, 'draftId' => $d->id, 'items' => $items, 'failed' => $failed]);
    }

    /** POST /api/studio/image-filter { draftId?, imageUrl, grade, gradeStrength? } → 🎨 F2:
     *  filtro Instagram (color grade determinístico + intensidade) numa FOTO já gerada — o
     *  resultado vira um NOVO item da galeria (o original fica). Síncrono (ffmpeg, ~1s).
     *  Custo: 2 créd (bucket effect), estornado se o serviço falhar. */
    public function imageFilter(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $imageUrl = (string) $r->input('imageUrl', '');
        if ($imageUrl === '' || ! self::isOwnMediaUrl($imageUrl)) {
            return response()->json(['ok' => false, 'error' => 'imagem inválida'], 422);
        }
        $grade = self::gradeFrom($r);
        if ($grade === 'natural') {
            return response()->json(['ok' => false, 'error' => 'escolha um filtro'], 422);
        }
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'filtro']);
        if (! $this->usage->tryConsume($t, 'effect', 2)) {
            return response()->json(['ok' => false, 'error' => 'Créditos insuficientes para o filtro.'], 402);
        }
        $debitoFiltro = $this->usage->ultimoDebito();
        $url = $this->engine()->post('/v1/imagefilter', [
            'imageUrl' => $imageUrl, 'grade' => $grade, 'strength' => self::gradeStrengthFrom($r),
        ])->json('url');
        if (! $url) {
            $this->usage->refund($t, 'effect', 2, null, $debitoFiltro);

            return response()->json(['ok' => false, 'error' => 'não foi possível aplicar o filtro agora'], 502);
        }
        $item = array_merge(['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => 'filtro-'.$grade, 'platforms' => []], Draft::imageMeta($url));
        $this->attachImageLocked($d->id, $item, null);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'item' => $item, 'url' => $url]);
    }

    /** POST /api/studio/story-video { draftId, voice_id?, music? } → JUNTA as cenas num Short:
     *  cada cena entra como seu clipe i2v (video_url) ou, na falta dele, como slide da imagem;
     *  sobre tudo vai narração (TTS do voiceover) + legenda + música opcional. ASSÍNCRONO: o
     *  worker chama /v1/storyvideo e anexa o vídeo à galeria; o front faz polling. */
    public function storyVideo(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $story = is_array($d->story) ? $d->story : [];
        // 🎇 Efeitos POR CENA (F4): sfx[i] (prompt curto) e vfx[i] (kind allowlistado) chegam
        // alinhados às CENAS; como cenas sem mídia são puladas, o mapeamento é feito aqui dentro.
        $sfxIn = array_values((array) $r->input('sfx', []));
        $vfxIn = array_values((array) $r->input('vfx', []));
        $beats = [];
        foreach (array_values((array) ($story['scenes'] ?? [])) as $si => $sc) {
            $vid = (string) ($sc['video_url'] ?? '');
            $img = (string) ($sc['image_url'] ?? '');
            $script = (string) ($sc['voiceover'] ?? '');
            $b = null;
            if ($vid !== '' && self::isOwnMediaUrl($vid)) {
                $b = ['video_url' => $vid, 'script' => $script]; // preferido: clipe i2v da cena
            } elseif ($img !== '' && self::isOwnMediaUrl($img)) {
                $b = ['image_url' => $img, 'script' => $script]; // fallback: slide da imagem
            }
            if ($b === null) {
                continue;
            }
            $b['sfx'] = mb_substr(trim((string) ($sfxIn[$si] ?? '')), 0, 200);
            $b['vfx'] = in_array($vfxIn[$si] ?? '', self::VFX_KINDS, true) ? (string) $vfxIn[$si] : '';
            $beats[] = $b;
        }
        if ($beats === []) {
            return response()->json(['ok' => false, 'error' => 'Gere o vídeo (ou ao menos a imagem) das cenas antes de juntar.'], 422);
        }
        // RESERVE-THEN-CONSUME (AUD-002) bucket 'short' (vídeo produzido). Estornado no job se falhar.
        // 🖼️ Montagem SLIDES-ONLY (Quadrinhos / história sem nenhum clipe i2v): o custo real é só
        // TTS + CPU do ffmpeg — cobrar os 440 créd do Short com vídeo aqui mataria a promessa do
        // formato (episódio barato). Slides-only = 40 créd; com qualquer clipe = custo cheio.
        $slidesOnly = array_filter($beats, fn ($b) => isset($b['video_url'])) === [];
        $shortCost = $slidesOnly ? 40 : null;
        if (! $this->usage->tryConsume($t, 'short', 1, $shortCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite de vídeos do plano atingido.'], 402);
        }
        $debito = $this->usage->ultimoDebito();
        // 🎞️ Payload + efeitos: builder COMPARTILHADO com o Estúdio de Animação (modos narrados).
        [$payload, $fxCount, $platforms, $avisosVoz] = $this->buildShortMontage(
            $r, $t, $beats, (string) ($story['lang'] ?? ($t->content_lang ?? 'pt-BR'))
        );
        if ($fxCount > 0 && ! $this->usage->tryConsume($t, 'effect', $fxCount)) {
            $this->usage->refund($t, 'short', 1, $shortCost, $debito);

            return response()->json(['ok' => false, 'error' => 'Créditos insuficientes para os efeitos ('.$fxCount.').'], 402);
        }
        $debitoFx = $fxCount > 0 ? $this->usage->ultimoDebito() : null;
        GenerateVideoJob::dispatch($d->id, $t->id, '/v1/storyvideo', $payload, 'short', 1, 'historia', $platforms, $shortCost, 'video', $fxCount, debitoId: $debito, debitoEfeito: $debitoFx);

        // avisosVoz: o que a voz pode ler errado (sigla sem pronúncia, frase curta…). Não bloqueia.
        return response()->json(['ok' => true, 'draftId' => $d->id, 'avisosVoz' => $avisosVoz, 'message' => 'Vídeo da história em geração — aparece na galeria em alguns minutos.']);
    }

    /** POST /api/studio/story-review { draftId } → 🎬 SCRIPT DOCTOR (S2): critica o roteiro atual
     *  (títulos + voiceover das cenas) e devolve notas acionáveis por cena + veredito geral. Texto
     *  puro — NÃO regenera nada nem debita cota de mídia (só gate de assinatura). O operador lê e
     *  edita à mão. */
    public function storyReview(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $story = is_array($d->story) ? $d->story : [];
        $scenes = array_values((array) ($story['scenes'] ?? []));
        if ($scenes === []) {
            return response()->json(['ok' => false, 'error' => 'Gere a história antes de pedir a crítica.'], 422);
        }
        // Só título + voiceover pro engine (o script doctor julga o arco, não a mídia).
        $payload = [
            'theme' => (string) ($story['theme'] ?? $d->keyword),
            'lang' => (string) ($story['lang'] ?? $t->content_lang ?? 'pt-BR'),
            'scenes' => array_map(fn ($s) => [
                'title' => (string) ($s['title'] ?? ''),
                'voiceover' => (string) ($s['voiceover'] ?? ''),
            ], $scenes),
            // Idem storystructure: o engine aceita `gen_lines` em /v1/storyreview desde sempre e o
            // console nunca mandava — o script doctor ignorava o modelo de texto escolhido na UI.
            'gen_lines' => $this->textGenLines($tm = $this->textModelFor($r, $t->plan)),
        ];

        return $this->cobrandoTexto($t, 'padrao', $tm, function () use ($t, $tm, $payload) {
            $res = $this->engine()->post('/v1/storyreview', $payload);
            if (! $res->successful()) {
                return response()->json(['ok' => false, 'error' => 'não foi possível gerar a crítica agora'], 502);
            }
            $this->ajustaSeReserva($t, $tm, $res);

            return response()->json(['ok' => true, 'overall' => (string) $res->json('overall'), 'notes' => (array) $res->json('notes')]);
        });
    }

    /**
     * POST /api/studio/post-networks { draftId, platforms[] } → fixa as redes DEFINITIVAS do post.
     *
     * A escolha de redes (as badges do Estúdio de Animação / Movies) só mandava no que era GERADO —
     * desmarcar não desfazia nada. Como o Aprovar monta as abas a partir de `draft.texts` e o
     * PublishService itera sobre `draft.texts`, uma legenda antiga de rede desmarcada continuava
     * na tela E ia ao ar: o operador tirava o LinkedIn e ele "persistia". Aqui a seleção vira a
     * verdade — a legenda das redes de fora sai, e a mídia final passa a servir as que ficaram.
     *
     * Não gera nada e não gasta crédito: é só o estado do post.
     */
    public function postNetworks(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $platforms = Networks::only($r->input('platforms', []));
        if ($platforms === []) {
            return response()->json(['ok' => false, 'error' => 'Escolha ao menos uma rede.'], 422);
        }

        // Sobre os textos atuais: um texto que terminou de gerar agora não pode sumir.
        $removidas = [];
        $texts = [];
        Draft::mudar($d->id, function (Draft $x) use ($platforms, &$removidas, &$texts) {
            $texts = array_intersect_key((array) ($x->texts ?? []), array_flip($platforms));
            $removidas = array_values(array_diff(array_keys((array) ($x->texts ?? [])), $platforms));

            return ['texts' => $texts, 'texts_meta' => array_intersect_key((array) ($x->texts_meta ?? []), array_flip($platforms))];
        });
        self::servirRedesNaMidiaFinal($d, $platforms);

        return response()->json([
            'ok' => true,
            'platforms' => array_keys($texts),
            'removed' => $removidas, // redes cuja legenda saiu do post (a UI avisa)
        ]);
    }

    /** POST /api/studio/story-texts { draftId, platforms[] } → gera o TEXTO do post (título/
     *  descrição/caption) por rede a partir do tema + roteiro (voiceovers das cenas). Grava em
     *  draft.texts[rede] + texts_meta — é o que o fluxo Aprovar→Publicar consome (o publish só
     *  posta em rede COM texto). Gate de assinatura (geração de texto não debita cota de mídia). */
    public function storyTexts(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $story = is_array($d->story) ? $d->story : [];
        $scenes = $story['scenes'] ?? [];
        if (! is_array($scenes) || $scenes === []) {
            return response()->json(['ok' => false, 'error' => 'gere a história primeiro'], 422);
        }
        $platforms = Networks::only($r->input('platforms', []));
        if ($platforms === []) {
            $platforms = ['youtube', 'instagram', 'linkedin'];
        }
        $lang = (string) ($story['lang'] ?? ($t->content_lang ?? 'pt-BR'));
        $theme = (string) ($story['theme'] ?: $d->keyword);
        // Base factual do post = tema + roteiro (voiceovers das cenas concatenados).
        $script = trim(implode("\n", array_filter(array_map(fn ($s) => (string) ($s['voiceover'] ?? ''), $scenes))));
        $facts = trim($theme."\n\n".$script);

        // Só as redes geradas AQUI; gravadas no fim sobre os textos atuais (as N chamadas ao motor
        // levam tempo, e uma edição ou outra geração pode ter gravado outra rede nesse meio-tempo).
        $texts = [];
        $meta = [];
        // Conteúdo cobrado por MODELO e POR REDE (cada rede = 1 geração de texto). Sem saldo → para
        // nas redes restantes (as já geradas ficam). Falha do engine estorna a daquela rede.
        $tm = $this->textModelFor($r, $t->plan);
        $gerados = 0;    // redes que ganharam texto NESTA chamada
        $semSaldo = false;
        foreach ($platforms as $p) {
            if (! $this->usage->tryConsume($t, 'text', 1, $tm?->cost_credits)) {
                $semSaldo = true;
                break; // sem saldo: mantém o que já gerou
            }
            $debitoTexto = $this->usage->ultimoDebito();
            $res = $this->engine()->post('/v1/text', ['rules' => Aprendizados::paraOMotor((int) $t->id), 'keyword' => $theme, 'brief' => $theme, 'facts' => $facts, 'platform' => $p, 'lang' => $lang, 'persona' => self::textPersona($r, $t), 'gen_lines' => $this->textGenLines($tm)]);
            if (! $res->successful()) {
                $this->usage->refund($t, 'text', 1, $tm?->cost_credits, $debitoTexto);

                continue; // tolerante: uma rede que falha não derruba as outras
            }
            $post = (string) $res->json('post');
            if (trim($post) === '') {
                $this->usage->refund($t, 'text', 1, $tm?->cost_credits, $debitoTexto); // texto vazio não é entrega

                continue;
            }
            $this->ajustaSeReserva($t, $tm, $res, 1, $debitoTexto);
            $texts[$p] = $post;
            $meta[$p] = ['rank' => (float) $res->json('rank_summary'), 'grounding' => (float) $res->json('grounding'), 'flags' => $res->json('flags') ?? [], 'lang' => $lang];
            $gerados++;
        }
        $texts = (array) (Draft::gravarTextos($d->id, $texts, $meta)?->texts ?? $texts);
        self::servirRedesNaMidiaFinal($d, $platforms); // rede com legenda tem de ter a mídia junto

        // ZERO texto novo + rascunho ainda sem legenda nenhuma = FALHA, e tem que dizer isso. Antes
        // respondia ok:true com texts vazio, e a tela seguia pro Aprovar — que monta as abas de rede
        // (e o preview da mídia) a partir de texts. Resultado: página vazia, "sem vídeo e sem redes".
        $temAlgum = collect($texts)->contains(fn ($v, $k) => $k !== 'blog' && trim((string) $v) !== '');
        if ($gerados === 0 && ! $temAlgum) {
            return $semSaldo
                ? response()->json(['ok' => false, 'error' => 'Sem créditos para gerar os textos do post — recarregue o plano e tente de novo.'], 402)
                : response()->json(['ok' => false, 'error' => 'A geração dos textos do post falhou — tente de novo.'], 502);
        }

        return response()->json(['ok' => true, 'texts' => $texts, 'generated' => $gerados]);
    }

    /**
     * GET /api/studio/story-export?draftId=X → empacota num ZIP os arquivos brutos de TODAS as
     * cenas (imagem + narração + vídeo de cada cena) + o roteiro.txt + o Short final (se houver),
     * para o cliente montar o vídeo no editor dele (Final Cut Pro etc.).
     *
     * Só baixa mídia do NOSSO storage (isOwnMediaUrl) — URL externa/morta é ignorada. Cada arquivo
     * é puxado por STREAM pra um temp (sink, sem carregar em memória) e adicionado ao ZIP; os temps
     * são apagados após fechar o ZIP, e o próprio ZIP é apagado depois do envio (deleteFileAfterSend).
     * Tenant-scoped via draft() (404 se não for do tenant). Premium (gate no middleware).
     */
    public function storyExport(Request $r): BinaryFileResponse|JsonResponse
    {
        $draftId = (string) $r->input('draftId', '');
        if ($draftId === '') {
            return response()->json(['ok' => false, 'error' => 'rascunho não informado'], 422);
        }
        $d = $this->draft($r, $draftId);
        $story = is_array($d->story) ? $d->story : [];
        $scenes = is_array($story['scenes'] ?? null) ? $story['scenes'] : [];

        $tmp = sys_get_temp_dir();
        $zipPath = (string) tempnam($tmp, 'rxzip_');
        $zip = new \ZipArchive;
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return response()->json(['ok' => false, 'error' => 'não foi possível preparar o arquivo'], 500);
        }

        // roteiro.txt: tema + narração de cada cena (referência pra montagem/legendagem no editor).
        $linhas = ['HISTÓRIA: '.(string) (($story['theme'] ?? '') ?: $d->keyword), ''];
        foreach ($scenes as $i => $sc) {
            $n = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
            $linhas[] = "── CENA {$n} — ".(string) ($sc['title'] ?? '');
            $linhas[] = trim((string) ($sc['voiceover'] ?? ''));
            $linhas[] = '';
        }
        $zip->addFromString('roteiro.txt', implode("\n", $linhas));

        // Puxa um arquivo do nosso storage pra um temp e o adiciona ao ZIP com nome amigável.
        $temps = [];
        $count = 0;
        $add = function (string $url, string $entry) use ($zip, $tmp, &$temps, &$count) {
            if ($url === '' || ! self::isOwnMediaUrl($url)) {
                return;
            }
            $t = (string) tempnam($tmp, 'rxmed_');
            try {
                $resp = Http::timeout(180)->sink($t)->get($url);
                if ($resp->successful() && is_file($t) && filesize($t) > 0) {
                    $zip->addFile($t, $entry);
                    $temps[] = $t;
                    $count++;

                    return;
                }
            } catch (\Throwable $e) {
                // arquivo indisponível → ignora (não derruba o export inteiro)
            }
            @unlink($t);
        };

        foreach ($scenes as $i => $sc) {
            $n = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
            $add((string) ($sc['image_url'] ?? ''), "cena-{$n}-imagem.".self::extOf((string) ($sc['image_url'] ?? ''), 'jpg'));
            $add((string) ($sc['audio_url'] ?? ''), "cena-{$n}-narracao.".self::extOf((string) ($sc['audio_url'] ?? ''), 'mp3'));
            $add((string) ($sc['video_url'] ?? ''), "cena-{$n}-video.".self::extOf((string) ($sc['video_url'] ?? ''), 'mp4'));
        }

        // Short final (se já montado): último kind=video SEM scene e style=historia.
        $final = collect($d->media ?? [])
            ->filter(fn ($m) => ($m['kind'] ?? '') === 'video' && empty($m['scene']) && ($m['style'] ?? '') === 'historia')
            ->sortByDesc(fn ($m) => (int) ($m['id'] ?? 0))
            ->first();
        if ($final && ! empty($final['url'])) {
            $add((string) $final['url'], 'historia-final.'.self::extOf((string) $final['url'], 'mp4'));
        }

        $zip->close();
        foreach ($temps as $t) {
            @unlink($t); // os bytes já estão dentro do ZIP
        }

        if ($count === 0) {
            @unlink($zipPath);

            return response()->json(['ok' => false, 'error' => 'Gere as imagens, narrações ou vídeos das cenas antes de baixar.'], 422);
        }

        return response()->download($zipPath, 'historia-'.$d->id.'.zip', [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    /** Extensão (allowlist de mídia) derivada do path da URL; fallback informado. */
    private static function extOf(string $url, string $fallback): string
    {
        $ext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov', 'm4a', 'mp3'], true) ? $ext : $fallback;
    }

    /**
     * POST /api/studio/story-final-upload (multipart: file, draftId?, platforms[]) → recebe o vídeo
     * FINAL já montado pelo cliente (no Final Cut Pro etc.) e o grava como o Short final do rascunho
     * (kind=video, SEM scene, style=historia) — exatamente o formato que o fluxo Aprovar→Publicar
     * consome. Não gasta cota de IA (é upload, não geração). Premium (gate no middleware).
     */
    public function storyFinalUpload(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        // AUD-006/AUD-024: vídeo real (mp4/mov), teto de 200MB pro arquivo final montado.
        $r->validate(['file' => 'required|file|mimes:mp4,mov|max:204800']);
        $file = $r->file('file');
        if (! $file) {
            return response()->json(['ok' => false, 'error' => 'envie o arquivo de vídeo'], 400);
        }
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'historia']);

        $ext = strtolower((string) ($file->guessExtension() ?: 'mp4'));
        $url = self::storeUploadedFile($file, $ext, 'video');

        // Redes-alvo (publicação seletiva por rede) — mesmo contrato do Short gerado.
        $platforms = Networks::only($r->input('platforms', []));

        $item = ['id' => self::mediaId(), 'kind' => 'video', 'url' => $url, 'style' => 'historia', 'platforms' => $platforms];
        Draft::anexarMidia($d->id, $item); // sobre a galeria atual: jobs de cena podem ter gravado durante o upload

        Audit::log('studio.story_final_upload', ['tenant_id' => $t->id, 'draft_id' => $d->id]);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'id' => $item['id'], 'url' => $url]);
    }

    /** POST /api/studio/draft { keyword } → cria um rascunho EM BRANCO (sem pesquisa).
     *  Caminho "criar conteúdo sem pesquisa": o tema vira a referência e a geração de
     *  texto roda com brief/facts vazios — text() já trata research ausente. */
    public function createBlank(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $keyword = trim((string) $r->input('keyword'));
        if ($keyword === '') {
            return response()->json(['ok' => false, 'error' => 'informe um tema'], 400);
        }
        $draft = Draft::create(['tenant_id' => $t->id, 'keyword' => $keyword]);

        return response()->json(['ok' => true, 'draftId' => $draft->id]);
    }

    /**
     * Qual arquivo o post vai levar → [url, kind]. ESPELHA a escolha do PublishService
     * (`publishDraft`): vídeo tem precedência sobre imagem, clipes intermediários de história
     * (item com `scene`) ficam de fora, e vale o ÚLTIMO item de cada tipo.
     *
     * ⚠️ Lê `drafts.media[]`, não as colunas `image_url`/`video_url`: o `attach()` — usado pelo
     * upload e pelo adopt — grava SÓ em `media[]`. Descrever a partir das colunas devolveria vazio
     * justamente no upload manual, que é o caso que esta feature existe para consertar. As colunas
     * ficam como fallback pros rascunhos do fluxo gerado, que as preenchem.
     *
     * @return array{0: string, 1: string}
     */
    private function mediaQueVaiSerPublicada(Draft $d): array
    {
        $gallery = is_array($d->media) ? $d->media : [];
        $videos = array_values(array_filter($gallery, fn ($m) => ($m['kind'] ?? '') === 'video' && empty($m['scene'])));
        if ($videos !== []) {
            $ultimo = end($videos);
            if (trim((string) ($ultimo['url'] ?? '')) !== '') {
                return [trim((string) $ultimo['url']), 'video'];
            }
        }
        $imagens = array_values(array_filter($gallery, fn ($m) => ($m['kind'] ?? '') === 'image'));
        if ($imagens !== []) {
            $ultima = end($imagens);
            if (trim((string) ($ultima['url'] ?? '')) !== '') {
                return [trim((string) $ultima['url']), 'image'];
            }
        }
        // Fallback: fluxo gerado, que preenche as colunas do rascunho.
        if (trim((string) $d->video_url) !== '') {
            return [trim((string) $d->video_url), 'video'];
        }

        return [trim((string) $d->image_url), 'image'];
    }

    /**
     * 👁️ Descrição da MÍDIA do rascunho, pra ancorar o texto no arquivo que será publicado.
     *
     * MEMOIZADA em research['media_desc'] (chave própria, não colide com summary/brief): gerar o
     * texto de 4 redes dispara text() 4 vezes, e sem cache seriam 4 leituras de visão pagas pela
     * MESMA foto. A chave guarda junto a URL lida (`media_desc_url`) — trocou a mídia do rascunho,
     * a descrição é refeita; sem isso a legenda nova descreveria a foto velha, que é pior que não
     * descrever nada.
     *
     * Falha NÃO derruba a geração: sem descrição o texto volta ao comportamento antigo (só
     * keyword + pesquisa). Perder a âncora é degradação; recusar o post por causa dela seria
     * transformar um extra em bloqueio.
     */
    private function mediaDescription(Draft $d): string
    {
        [$url, $kind] = $this->mediaQueVaiSerPublicada($d);
        if ($url === '') {
            return '';
        }

        $research = $d->research ?? [];
        if (! empty($research['media_desc']) && ($research['media_desc_url'] ?? '') === $url) {
            return (string) $research['media_desc'];
        }

        try {
            $res = $this->engine()->post('/v1/describe', ['url' => $url, 'kind' => $kind]);
            $desc = $res->successful() ? trim((string) $res->json('description')) : '';
        } catch (\Throwable $e) {
            $desc = '';
        }
        if ($desc === '') {
            return '';
        }

        Draft::mudar($d->id, fn (Draft $x) => ['research' => array_merge(is_array($x->research) ? $x->research : [], ['media_desc' => $desc, 'media_desc_url' => $url])]);

        return $desc;
    }

    /**
     * Material das fontes do rascunho para o roteiro: o cru das fontes (`research.brief`) e, na
     * falta, o resumo. Mesma escolha do texto do post (ver text()). Vazio = sem pesquisa.
     */
    public static function materialDaPesquisa(?Draft $d): string
    {
        $r = $d?->research ?? [];

        return trim((string) ($r['brief'] ?? '')) !== '' ? (string) $r['brief'] : trim((string) ($r['summary'] ?? ''));
    }

    /** POST /api/studio/text { draftId, platform } → gera o texto da plataforma. */
    public function text(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $platform = (string) $r->input('platform');
        // #3 idioma por rede: 'pt-BR' ou 'en-US'; valor inválido/ausente → padrão da conta (tenant) ou pt-BR.
        $lang = (string) $r->input('lang');
        if (! in_array($lang, ['pt-BR', 'en-US'], true)) {
            $lang = MarcaAtiva::de($r)?->content_lang ?? 'pt-BR';
        }
        $brief = $d->research['summary'] ?? '';                            // resumo destilado (orientação)
        $facts = $d->research['brief'] ?? ($d->research['summary'] ?? ''); // material cru das fontes (base factual)
        // 🖼️ A MÍDIA do post entra como âncora do texto. Sem isto, o upload manual (compositor
        // "➕ Novo post") gerava a legenda só a partir do keyword — brief e facts chegam VAZIOS
        // quando não houve pesquisa —, então a IA escrevia sobre um arquivo que nunca viu e o
        // resultado parecia aleatório porque era.
        $visual = $this->mediaDescription($d);

        // Cobrado por MODELO (seletor textModel; default Equilibrado). Estornado se o engine falhar.
        $tm = $this->textModelFor($r, $t->plan);
        if (! $this->usage->tryConsume($t, 'text', 1, $tm?->cost_credits)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para geração de texto.'], 402);
        }
        $debitoTexto = $this->usage->ultimoDebito();
        $res = $this->engine()->post('/v1/text', ['rules' => Aprendizados::paraOMotor((int) $t->id), 'keyword' => $d->keyword, 'brief' => $brief, 'facts' => $facts, 'visual' => $visual, 'platform' => $platform, 'lang' => $lang, 'persona' => self::textPersona($r, $t), 'gen_lines' => $this->textGenLines($tm)]);
        if (! $res->successful()) {
            $this->usage->refund($t, 'text', 1, $tm?->cost_credits, $debitoTexto);

            return response()->json(['ok' => false, 'error' => 'geração de texto falhou'], 502);
        }
        $this->ajustaSeReserva($t, $tm, $res, 1, $debitoTexto);
        $post = (string) $res->json('post');
        $imagePrompt = (string) $res->json('image_prompt');
        $grounding = (float) $res->json('grounding');
        $rank = (float) $res->json('rank_summary');
        $flags = $res->json('flags') ?? [];

        // FIXA o metadado do texto por plataforma: rank vs resumo + grounding vs fontes + flags + idioma (#3).
        // `gerado` = hash do texto como saiu da IA: na publicação, comparar com o publicado diz se o
        // cliente editou (sinais de uso, plano Physia fase 0).
        // Grava só ESTA rede, sobre os textos atuais: redes geradas em paralelo (a tela pede uma por
        // rede ao mesmo tempo) apagavam umas às outras.
        Draft::mudar($d->id, fn (Draft $x) => [
            'texts' => array_merge($x->texts ?? [], [$platform => $post]),
            'texts_meta' => array_merge($x->texts_meta ?? [], [$platform => ['rank' => $rank, 'grounding' => $grounding, 'flags' => $flags, 'lang' => $lang, 'gerado' => md5(trim((string) $post))]]),
            'image_prompt' => $x->image_prompt ?: $imagePrompt,
        ]);

        SinalDeUso::registrar($t->id, $d->id, 'texto_gerado', [
            'rede' => $platform,
            'com_pesquisa' => trim((string) $facts) !== '',
            'aviso_fatos' => SinalDeUso::temAvisoDeFatos((array) $flags),
        ]);

        return response()->json(['ok' => true, 'platform' => $platform, 'post' => $post, 'image_prompt' => $imagePrompt, 'grounding' => $grounding, 'rank_summary' => $rank, 'flags' => $flags, 'lang' => $lang]);
    }

    /** PATCH /api/studio/text { draftId, platform, text } → salva o texto editado. */
    public function textUpdate(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        Draft::gravarTextos($d->id, [(string) $r->input('platform') => (string) $r->input('text')]);

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/studio/media { draftId?, kind, prompt, aspect, style, voice_id, ... } → gera e acumula.
     *
     * Fluxo de VÍDEO UNIFICADO (kind="video"): um único endpoint atende desde o clipe simples
     * (scenes=1, sem narração/legenda/música) até o short completo (multi-cena, voz, legenda,
     * trilha). As "flags" do contrato front→console:
     *   scenes(1..12) · narration(bool) · voice_id · lang(pt-BR|en-US) · subtitles(bool)
     *   music(bool) · premium(bool) · duration(6|10) · prompt/videoPrompt · style · imageUrl
     *
     * Roteamento por custo/destino:
     *   premium=true  → /v1/veo  (bucket 'veo',  peso weightFor('veo')=10) — mesmo que veo().
     *   premium=false → /v1/video (bucket 'video'); o PESO depende da complexidade:
     *       (scenes>1 || narration || music) → weightFor('short')=5  (vídeo "produzido")
     *       senão                            → weightFor('video')=3  (clipe simples)
     *
     * Retrocompat: kind="image" segue intacto; kind="video" sem flags = clipe simples
     * (scenes=1, tudo off); kind="shortvideo" é ALIAS de video com defaults narration/
     * subtitles/music = true.
     */
    public function media(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $kind = (string) $r->input('kind');
        $prompt = (string) $r->input('prompt');
        // 🎨 Catálogo único: a técnica (`style`) vem do estilo escolhido, não do que o front mandou.
        if (in_array($kind, ['image', 'video', 'shortvideo'], true)) {
            EstiloCatalogo::aplicarTecnica($r, $kind === 'image' ? 'image' : 'video');
        }

        // Imagem de input opcional (i2i/i2v/base do short). Vem de upload OU da galeria —
        // ambos geram URL do NOSSO S3. Validação anti-SSRF: se preenchida, EXIGE que seja
        // do nosso domínio de mídia (isOwnMediaUrl). URL externa arbitrária → 422.
        $imageUrl = (string) $r->input('imageUrl', '');
        if ($imageUrl !== '' && ! self::isOwnMediaUrl($imageUrl)) {
            return response()->json(['ok' => false, 'error' => 'URL de imagem inválida'], 422);
        }
        // Elenco de referências (i2i multi-personagem) p/ a geração de IMAGEM: array de URLs do
        // nosso S3. Cada uma é validada (anti-SSRF); cap em 3 (limite prático do nano-banana). Se
        // vazio, cai no imageUrl legado (1 referência). O caminho de VÍDEO segue usando $imageUrl.
        $imageUrls = array_values(array_filter(array_map('strval', (array) $r->input('imageUrls', []))));
        if ($imageUrls === [] && $imageUrl !== '') {
            $imageUrls = [$imageUrl];
        }
        foreach ($imageUrls as $u) {
            if (! self::isOwnMediaUrl($u)) {
                return response()->json(['ok' => false, 'error' => 'URL de imagem inválida'], 422);
            }
        }
        $imageUrls = array_slice($imageUrls, 0, 3);

        // PERSONAGENS da biblioteca (IDENTITY LOCK). O engine resolve o `lock` atual de cada id e
        // injeta no prompt — aqui só repassamos os ids, como as abas Imagem/Vídeo já faziam pelo
        // caminho direto. Sem isto, gerar "a Mel" na Mídia do post dependia de descrevê-la no
        // texto e sair parecida por sorte, enquanto o Estúdio travava a identidade de verdade.
        $charIds = array_values(array_filter(array_map('intval', (array) $r->input('charIds', []))));
        $charIds = array_slice($charIds, 0, 3);

        $draftId = $r->input('draftId');
        if ($draftId) {
            $d = $this->draft($r, $draftId);
        } else {
            $d = Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr($prompt ?: 'mídia avulsa', 0, 80)]);
        }

        // #2 mídia por plataforma: redes a que esta mídia se destina (vazio = serve todas, retrocompat).
        $platforms = Networks::only($r->input('platforms', []));

        // ── IMAGEM ─────────────────────────────────────────────────────────────
        if ($kind === 'image') {
            $weight = $this->usage->weightFor('image');
            // Modelo de imagem: i2i (com refs) = nano-banana (sem seletor); t2i (sem refs) =
            // modelo ESCOLHÍVEL pelo cliente (request `model`, slug) com fallback GenModel::DEFAULT_T2I (mmx).
            $modeloTrocado = null;
            $imgGm = $imageUrls !== []
                ? GenModel::resolveSelectable('img-referencia', 'image', $t->plan)
                : $this->imageT2IModel($r, $t->plan, GenModel::DEFAULT_T2I, $modeloTrocado);
            // Qualidade (resolução) escolhida — só no t2i (o i2i usa o roteamento default). Preço da
            // qualidade (`p`) tem precedência sobre o cost_credits do modelo.
            $imgQ = ($imageUrls === [] && $imgGm) ? $this->videoQuality($imgGm, $r) : null;
            $imgCost = ($imgQ['p'] ?? null) ?? $imgGm?->cost_credits;
            // RESERVE-THEN-CONSUME: reserva atômica ANTES de chamar o engine; estorna se falhar.
            if (! $this->usage->tryConsume($t, 'image', $weight, $imgCost)) {
                return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
            }
            $debito = $this->usage->ultimoDebito();
            // formato da imagem: 9:16 | 1:1 | 16:9 | 4:5 (default 9:16 — vertical é o formato
            // primário do produto, o mesmo do vídeo; ver storyImage/storyEditImage).
            $imgAspect = in_array($r->input('aspect'), ['9:16', '1:1', '16:9', '4:5'], true) ? (string) $r->input('aspect') : '9:16';
            // i2i: repassa imageUrl quando presente (imagem de referência/base da geração).
            $payload = ['prompt' => $prompt ?: $d->keyword, 'aspect' => $imgAspect, 'style' => $r->input('style', 'realista')];
            if ($persona = $this->resolvePersona($r, 'image')) {
                $payload['persona'] = $persona; // direção de estilo; o engine apensa no CompilePrompt
            }
            if ($refiner = $this->resolveRefiner($r)) {
                $payload['refiner'] = $refiner; // CLI que reescreve o pedido antes de gerar
            }
            if ($charIds !== []) {
                // O LOCK É RESOLVIDO AQUI, não no engine: quem sabe o `lock` atual de cada
                // personagem é o console (IdentityLock lê a tabela do tenant). Mandar `charIds`
                // no payload seria campo morto — o engine não conhece esse nome.
                $payload['prompt'] = IdentityLock::aplicar((string) $payload['prompt'], $t->id, $charIds);
            }
            if ($imageUrls !== []) {
                $payload['imageUrls'] = $imageUrls; // elenco (1+ refs) → i2i nano-banana multi-personagem
                // PAPÉIS das refs: com 2+ imagens, sem dizer o que cada uma É o modelo copia tudo
                // de todas e o resultado vira colagem. A instrução por papel diz o que aproveitar
                // (e o que ignorar) em cada uma. 1 ref sem papel declarado = identidade, como antes.
                $papeis = array_values(array_filter(array_map('strval', (array) $r->input('imageRoles', []))));
                if (count($imageUrls) > 1 || $papeis !== []) {
                    $payload['prompt'] = ($payload['prompt'] ?? '').self::refsRoleText($imageUrls, $papeis);
                }
            } elseif ($imgGm) {
                // t2i: provider/model escolhidos (i2i fica no roteamento i2i default do engine).
                $payload = array_merge($payload, GenPayload::imagePayloadBase($imgGm, $imgQ));
            }
            // storyIndex (opcional): quando a imagem é de uma CENA da história, grava o image_url
            // na cena no MESMO passo atômico — assim o front não precisa de um save à parte.
            $storyIndex = $r->has('storyIndex') ? (int) $r->input('storyIndex') : null;

            // MOTOR LENTO → ASSÍNCRONO. O `cursor` do CLI bridge leva 110-145s, e o Cloudflare
            // corta a requisição em ~100s com 524: a imagem era gerada e salva, mas o navegador
            // via erro. Enfileira e devolve o draftId na hora; o front faz polling do rascunho,
            // igual a vídeo/GIF/música. Gatilho é `capabilities.async` no catálogo, não o slug —
            // motor lento novo entra pelo Filament, sem deploy.
            if ($imgGm && ($imgGm->capabilities['async'] ?? false)) {
                GenerateImageJob::dispatch(
                    $d->id, $t->id, $payload, (string) $r->input('style', 'realista'),
                    $weight, $platforms, $imgCost, $storyIndex, $imgGm?->display_name,
                    self::gradeFrom($r), self::gradeStrengthFrom($r), $debito
                );

                // Sem `item` de propósito: é o que faz o front cair no polling (ver Studio.tsx).
                return response()->json(array_filter([
                    'ok' => true, 'draftId' => $d->id,
                    'message' => 'Gerando imagem… este motor leva ~2min; ela aparece na galeria quando ficar pronta.',
                    'aviso' => self::avisoModeloTrocado($modeloTrocado, $imgGm),
                ], fn ($v) => $v !== null));
            }

            $url = $this->engine()->post('/v1/image', $payload)->json('url');
            if (! $url) {
                $this->usage->refund($t, 'image', $weight, $imgCost, $debito); // geração falhou → estorna

                return response()->json(['ok' => false, 'error' => 'geração não retornou URL'], 502);
            }
            // 🎨 Cor (color grade) escolhida no card de Imagem: acabamento determinístico aplicado
            // por cima da geração, igual à montagem do vídeo — e igualmente embutido (sem cobrar
            // o bucket `effect`). 'natural' = no-op. Falha do filtro devolve a imagem original.
            $url = self::gradeGeneratedImage($url, self::gradeFrom($r), self::gradeStrengthFrom($r));
            // `model` + dimensões: é o que deixa a galeria organizável (qual motor fez o quê, em
            // que tamanho). Guarda o display_name, que é o nome que o usuário vê no seletor.
            $item = array_merge(
                ['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => (string) $r->input('style', 'realista'), 'platforms' => $platforms],
                $imgGm ? ['model' => $imgGm->display_name] : [],
                Draft::imageMeta($url)
            );
            // Imagem de CENA é intermediária: marca `scene` (igual aos clipes/áudios de cena) pra NÃO
            // vazar pra aba Aprovar/Publicar — de Histórias só o Short final é publicável.
            if ($storyIndex !== null) {
                $item['scene'] = $storyIndex + 1;
            }
            // APPEND ATÔMICO (lock): várias cenas podem gerar imagem em paralelo; sem o lock, o
            // read-modify-write do array `media` perdia itens (só o último sobrevivia). Bug corrigido.
            $media = $this->attachImageLocked($d->id, $item, $storyIndex);

            return response()->json(array_filter([
                'ok' => true, 'draftId' => $d->id, 'item' => $item, 'media' => $media,
                'aviso' => self::avisoModeloTrocado($modeloTrocado, $imgGm),
            ], fn ($v) => $v !== null));
        }

        // ── LOGO ───────────────────────────────────────────────────────────────
        // Logotipo = imagem t2i com um SCAFFOLD de logo (preset: minimalista/mascote/emblema/
        // moderno/lettering) + estilo 'logo' (tratamento vetorial genérico no engine). Síncrono
        // como a imagem. Texto em IA é fraco → presets priorizam ícone; o de lettering avisa.
        if ($kind === 'logo') {
            $weight = $this->usage->weightFor('image');
            $logoGm = $imageUrls !== []
                ? GenModel::resolveSelectable('img-referencia', 'image', $t->plan)
                : $this->imageT2IModel($r, $t->plan, GenModel::DEFAULT_T2I);
            $logoQ = ($imageUrls === [] && $logoGm) ? $this->videoQuality($logoGm, $r) : null; // qualidade (resolução)
            $logoCost = ($logoQ['p'] ?? null) ?? $logoGm?->cost_credits;
            if (! $this->usage->tryConsume($t, 'image', $weight, $logoCost)) {
                return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
            }
            $debitoLogo = $this->usage->ultimoDebito();
            $logoAspect = in_array($r->input('aspect'), ['1:1', '16:9', '9:16', '4:5'], true) ? (string) $r->input('aspect') : '1:1';
            $subject = $prompt !== '' ? $prompt : $d->keyword;
            $payload = ['prompt' => $this->logoPrompt((string) $r->input('preset', 'minimalista'), $subject), 'aspect' => $logoAspect, 'style' => 'logo'];
            if ($imageUrls !== []) {
                $payload['imageUrls'] = $imageUrls; // i2i: refina/estiliza um logo existente
            } elseif ($logoGm) {
                $payload = array_merge($payload, GenPayload::imagePayloadBase($logoGm, $logoQ));
            }
            $url = $this->engine()->post('/v1/image', $payload)->json('url');
            // Logo sai PNG transparente: o prompt pede fundo branco liso e ele é recortado.
            if (is_string($url) && $url !== '') {
                $url = self::semFundo($url);
            }
            if (! $url) {
                $this->usage->refund($t, 'image', $weight, $logoCost, $debitoLogo);

                return response()->json(['ok' => false, 'error' => 'geração não retornou URL'], 502);
            }
            $item = array_merge(['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => 'logo', 'platforms' => $platforms], $logoGm ? ['model' => $logoGm->display_name] : [], Draft::imageMeta($url));
            $media = $this->attachImageLocked($d->id, $item, null);

            return response()->json(['ok' => true, 'draftId' => $d->id, 'item' => $item, 'media' => $media]);
        }

        // ── GIF ────────────────────────────────────────────────────────────────
        // GIF animado = clipe CURTO em loop (i2v se houver imagem-base; senão t2v) convertido em
        // .gif no ffmpeg-service (/v1/gif no engine). Usa o pipeline de vídeo (lento) → ASSÍNCRONO
        // via GenerateVideoJob, anexado à galeria como IMAGEM (gif anima em <img>). Bucket 'video'.
        if ($kind === 'gif') {
            $weight = 1;
            $cost = null; // custo fixo do bucket 'video' (1 clipe curto + conversão)
            if (! $this->usage->tryConsume($t, 'video', $weight, $cost)) {
                return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
            }
            $debito = $this->usage->ultimoDebito();
            // Seedance (modelo de vídeo default) suporta 1:1; default gif = 1:1 (mais "gif").
            $gifAspect = in_array($r->input('aspect'), ['1:1', '16:9', '9:16'], true) ? (string) $r->input('aspect') : '1:1';
            $payload = ['prompt' => $prompt ?: $d->keyword, 'style' => (string) $r->input('style', 'realista'), 'aspect' => $gifAspect];
            // 🎞️ MOTOR DA ANIMAÇÃO escolhido na tela (2026-12-10). Sem escolha = Grok (default do engine).
            $gifVid = $r->filled('videoModel') ? GenModel::resolveSelectable($r->input('videoModel'), 'video', $t->plan) : null;
            if ($r->filled('videoModel') && ! $gifVid) {
                $this->usage->refund($t, 'video', $weight, $cost, $debito);

                return response()->json(['ok' => false, 'error' => 'Motor de animação indisponível.'], 422);
            }
            if ($gifVid) {
                $payload['gen_lines'] = GenPayload::videoGenLine($gifVid);
            }
            if ($imageUrl !== '') {
                $payload['imageUrl'] = $imageUrl; // i2v: anima a partir de uma imagem-base do nosso S3
            } else {
                // SEM imagem: primeiro o QUADRO com o modelo de imagem escolhido, depois a animação
                // dele (2026-12-10). Texto direto para vídeo saía torto e sem nexo ("carro sem nexo").
                // O job gera o quadro (/v1/image) antes de chamar o /v1/gif.
                $tmp = null;
                $quadroGm = $this->imageT2IModel($r, $t->plan, GenModel::DEFAULT_T2I, $tmp);
                $quadro = ['prompt' => $payload['prompt'], 'aspect' => $gifAspect, 'style' => $payload['style']];
                if ($persona = $this->resolvePersona($r, 'image')) {
                    $quadro['persona'] = $persona;
                }
                if ($quadroGm) {
                    $quadro = array_merge($quadro, GenPayload::imagePayloadBase($quadroGm, $this->videoQuality($quadroGm, $r)));
                }
                $payload['_quadro'] = $quadro;
            }
            // mediaKind='image' → o gif entra na galeria como imagem e anima nativamente no <img>.
            GenerateVideoJob::dispatch($d->id, $t->id, '/v1/gif', $payload, 'video', $weight, 'gif', $platforms, $cost, 'image', modelName: $gifVid?->display_name, debitoId: $debito);

            return response()->json(['ok' => true, 'draftId' => $d->id, 'message' => 'GIF em geração — aparece na galeria em alguns instantes.']);
        }

        // ── VÍDEO UNIFICADO ────────────────────────────────────────────────────
        // 'shortvideo' = alias de 'video' com defaults de short (narração/legenda/música ON).
        if (! in_array($kind, ['video', 'shortvideo'], true)) {
            return response()->json(['ok' => false, 'error' => 'tipo de mídia inválido'], 400);
        }
        $isShortAlias = $kind === 'shortvideo';

        // Validações das flags do contrato:
        // duração de cada clipe: '5' ou '10' (o provider gera 5s ou 10s; '6' legado vira 5). Default '5'.
        $duration = (string) $r->input('duration', '5');
        if (! in_array($duration, ['5', '6', '10'], true)) {
            $duration = '5';
        }
        // scenes: nº de cenas (cada cena = 1 clipe). TETO por DURAÇÃO TOTAL = 5 min (300s) — cada
        // cena custa geração de IA, então o limite barra gasto excessivo: 5s→50 cenas, 10s→30 cenas.
        $perScene = $duration === '10' ? 10 : 5;
        $maxScenes = intdiv(300, $perScene);
        $scenes = (int) $r->input('scenes', 1);
        $scenes = max(1, min($maxScenes, $scenes ?: 1));
        // bools via FILTER_VALIDATE_BOOLEAN (aceita "true"/"1"/"on"/etc.); alias liga os defaults.
        $bool = fn (string $field, bool $default) => $r->has($field)
            ? filter_var($r->input($field), FILTER_VALIDATE_BOOLEAN)
            : $default;
        $narration = $bool('narration', $isShortAlias);
        $subtitles = $bool('subtitles', $isShortAlias);
        $music = $bool('music', $isShortAlias);
        // Modelo de vídeo escolhido (opcional). Resolve server-side (ativo/kind/plano). provider
        // 'google' (Veo) = premium; senão modelo padrão. Sem modelo → cai no flag 'premium' legado.
        $videoModel = GenModel::resolveSelectable($r->input('model'), 'video', $t->plan);
        if ($r->filled('model') && ! $videoModel) {
            return response()->json(['ok' => false, 'error' => 'Modelo de vídeo indisponível no seu plano.'], 422);
        }
        // 📰 PRESET VOX: o formato tem MOTOR PRÓPRIO, escolhido por teste (Seedance 2 — o único
        // que manteve a câmera travada sobre a colagem; ver engine/internal/content/vox.go).
        // Sem isto, quem não escolhesse modelo ficava SEM gen_lines, o engine ficava sem provider
        // e TODOS os clipes falhavam com "poucos clipes ok (0/N)" — o preset conhecia o motor
        // dele e ninguém o selecionava. Escolha explícita do cliente continua ganhando.
        if ($r->input('preset') === 'vox' && ! $videoModel) {
            $videoModel = self::voxVideoModel($t->plan);
            if (! $videoModel) {
                return response()->json([
                    'ok' => false,
                    'error' => 'O motor do formato Vox não está disponível no seu plano.',
                ], 422);
            }
        }
        // Sem escolha (e sem o pedido legado de premium/Veo) → modelo PADRÃO de vídeo. Antes ia sem
        // gen_lines e o engine recusava o clipe com 422 — o mesmo defeito do preset Vox, acima.
        if (! $videoModel && ! $r->filled('model') && ! $bool('premium', false)) {
            $videoModel = GenModel::resolveSelectable(GenModel::DEFAULT_VIDEO, 'video', $t->plan)
                ?? GenModel::resolveSelectable(GenModel::DEFAULT_VIDEO_NUVEM, 'video', $t->plan);
        }
        $premium = $videoModel ? ($videoModel->provider === 'google') : $bool('premium', false);
        // 📰 O preset Vox e o caminho PREMIUM (Veo) são incompatíveis: o Veo sai por outro
        // endpoint, que não conhece preset nenhum. Sem esta guarda, pedir os dois devolvia um
        // vídeo COMUM e o cliente recebia a peça errada achando que era Vox — falha silenciosa,
        // do tipo que não aparece em log. Recusa explícita em vez de entrega errada.
        if ($premium && $r->input('preset') === 'vox') {
            return response()->json([
                'ok' => false,
                'error' => 'O formato Vox tem motor próprio e não usa o vídeo premium. Escolha um dos dois.',
            ], 422);
        }
        // 🎙️ NARRADOR: voz pedida no corpo (seletor da aba /video (estilo Vox) e do Studio) validada contra a
        // allowlist do provedor; vazio = a voz do tenant. Aqui, ANTES de reservar cota — id ruim
        // tem de virar 422 na hora, não um job cobrado que morre no provedor minutos depois.
        // idioma do vídeo: só 'pt-BR' ou 'en-US'; default 'pt-BR'.
        $lang = (string) $r->input('lang');
        if (! in_array($lang, ['pt-BR', 'en-US'], true)) {
            $lang = 'pt-BR';
        }
        $voiceId = $this->voiceIdEscolhida($r, $t, $lang);
        if ($voiceId === false) {
            return response()->json(['ok' => false, 'error' => 'Voz de narração inválida — escolha um narrador da lista.'], 422);
        }
        $style = (string) $r->input('style', 'realista');

        // ── PREMIUM → vídeo com áudio nativo (rota /v1/veo do engine) ──────────
        if ($premium) {
            // Pedido legado (premium=true sem modelo, o botão ⭐ do Estúdio): usa o modelo premium
            // ATIVO do catálogo. Sem ele, recusa ANTES de cobrar. Até 2026-12-10 caía no custo fixo
            // do bucket e chamava o Veo 3.1 preview, desligado pelo Google em 22/10/2026 — cobrava
            // e estornava a cada clique, sem nunca entregar.
            $videoModel ??= GenModel::premiumVideo($t->plan);
            if (! $videoModel) {
                return response()->json(['ok' => false, 'error' => 'O vídeo premium está indisponível no momento.'], 422);
            }
            $weight = $this->usage->weightFor('veo');
            // Preço por DURAÇÃO (o motor cobra por segundo): a faixa de qualidade traz p5/p10.
            // Modelo sem faixa (linha legada) → cost_credits.
            $premQ = $this->videoQuality($videoModel, $r);
            $cost = $premQ[$duration === '10' ? 'p10' : 'p5'] ?? $videoModel->cost_credits;
            // RESERVE-THEN-CONSUME (AUD-002), cobrando o custo do MODELO premium.
            if (! $this->usage->tryConsume($t, 'veo', $weight, $cost)) {
                return response()->json(['ok' => false, 'error' => 'Vídeo premium não está incluído no seu plano.'], 402);
            }
            $debito = $this->usage->ultimoDebito();
            $brief = $d->research['summary'] ?? $d->research['brief'] ?? '';
            $veoStyle = (string) $r->input('style', 'cinematografico'); // Veo usa default cinematográfico
            // ASSÍNCRONO (Veo leva ~5-11min → estourava o proxy). Worker gera; front faz polling.
            GenerateVideoJob::dispatch($d->id, $t->id, '/v1/veo', [
                'keyword' => $d->keyword,
                'brief' => $brief,
                'style' => $veoStyle,
                'lang' => $lang,
                // Veo + narração própria: voz do tenant por cima do Veo mudo + legenda.
                'narration' => $narration,
                'voiceId' => $narration ? $voiceId : '',
                // Qual motor e quantos segundos: o engine escolhe o caminho pelo model id e o
                // motor cobra por segundo. '6' (legado) vira 5, o mesmo preço cobrado acima.
                'model' => (string) $videoModel->provider_model_id,
                'duration' => $duration === '10' ? 10 : 5,
            ], 'veo', $weight, $veoStyle, $platforms, $cost, modelName: $videoModel->display_name, debitoId: $debito);

            return response()->json(['ok' => true, 'draftId' => $d->id, 'message' => 'Vídeo premium em geração — aparece na galeria em alguns minutos.']);
        }

        // ── NORMAL → /v1/video ─────────────────────────────────────────────────
        // BUCKET: short (multi-cena OU narração OU música) custa ~7× o clipe simples → bucket
        // próprio 'short', separado de 'video' (ver docs/custos-e-planos.md). 1 op = 1 unidade.
        // O premium (google/Veo) já foi tratado acima; aqui entra todo o resto do catálogo.
        // A guarda é por PROVIDER ROTEÁVEL, não por um provider específico: cobrar por um motor
        // que o engine não sabe chamar é cobrar e não entregar. Até 2026-08-04 esta linha exigia
        // provider==='kie' — e depois da saída do agregador NENHUM modelo de vídeo ativo é 'kie',
        // então TODA escolha de modelo caía neste 422 e quem não escolhia ia sem gen_lines.
        if ($videoModel && ! $videoModel->isClipCapable()) {
            return response()->json(['ok' => false, 'error' => 'Modelo de vídeo indisponível neste formato.'], 422);
        }
        $isProduced = $scenes > 1 || $narration || $music;
        $bucket = $isProduced ? 'short' : 'video';
        $weight = 1;
        // VÍDEO v2: preço por QUALIDADE (resolução) × DURAÇÃO. A qualidade escolhida traz o preço do
        // clipe pra 5s (p5) e 10s (p10) — já com margem; casa com a cobrança por segundo/vídeo da KIE.
        // Sem qualidades (legado) → cost_credits do modelo. Refund usa o MESMO $cost.
        $chosenQ = $this->videoQuality($videoModel, $r);
        $perClip = GenPayload::precoClipe($videoModel, $chosenQ, (int) $duration);
        // Clipe simples = 1 clipe. Short PRODUCED (N cenas) cobra POR CENA: cada clipe é uma
        // geração paga, e N clipes sob 1 unidade é denial-of-wallet (guideline #11). Isto valia só
        // pro provider 'kie' até 2026-08-04 — com o agregador fora, todo short multi-cena passava
        // a cair no `else` e era cobrado como UMA unidade, gerando N. Modelo sem preço unitário
        // (legado, $perClip null) segue no custo fixo do bucket.
        if (! $isProduced) {
            $cost = $perClip;
        } elseif ($videoModel) {
            $cost = $perClip !== null ? $perClip * max(1, $scenes) : null;
        } else {
            $cost = null;
        }
        // RESERVE-THEN-CONSUME (AUD-002): debita o bucket do tipo antes de chamar o engine.
        if (! $this->usage->tryConsume($t, $bucket, $weight, $cost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        // videoPrompt tem precedência sobre prompt; fallback final = keyword.
        $videoPrompt = (string) $r->input('videoPrompt');
        $effectivePrompt = $videoPrompt !== '' ? $videoPrompt : ($prompt !== '' ? $prompt : $d->keyword);

        $payload = [
            'prompt' => $effectivePrompt,
            'scenes' => $scenes,
            'narration' => $narration,
            // Voz JÁ resolvida (pedida ∈ allowlist, ou a do tenant). Até 2026-08-05 esta linha
            // repassava o corpo cru e, sem seletor, ia VAZIA — o engine narrava com a voz padrão
            // dele em vez da voz da conta.
            'voiceId' => $voiceId,
            'ttsModel' => (string) $this->modeloVozPedido($r, $t)?->provider_model_id, // vazio = voz padrão
            'lang' => $lang,
            'subtitles' => $subtitles,
            'music' => $music,
            'musicVolume' => VolumeDaTrilha::valor($r),
            'duration' => $duration,
            'style' => $style,
            // formato do vídeo: só 9:16 (vertical) ou 16:9 (horizontal); default 9:16.
            'aspect' => $r->input('aspect') === '16:9' ? '16:9' : '9:16',
            // Sprint B (acabamento Hollywood): color grade + grain — allowlist do grade.
            'grade' => self::gradeFrom($r),
            'gradeStrength' => self::gradeStrengthFrom($r),
            'grain' => filter_var($r->input('grain', false), FILTER_VALIDATE_BOOLEAN),
        ];
        if ($persona = $this->resolvePersona($r, 'video')) {
            $payload['persona'] = $persona; // direção de estilo do clipe (kind=video)
        }
        // 📰 PRESET editorial: "vox" (jornalismo explicativo animado) troca DE UMA VEZ a
        // segmentação, o motor de imagem, a linguagem visual (colagem de papel), o prompt de
        // movimento e o acabamento — o formato é um conjunto coerente, não opções soltas.
        // Allowlist: valor livre viraria campo morto no engine, sem erro nenhum e sem efeito.
        if ($r->input('preset') === 'vox') {
            $payload['preset'] = 'vox';
            // O `style` é o que a GALERIA usa pra classificar (catOf em galeria/page.tsx) — e o
            // default aqui é 'realista', que jogaria a peça no monte dos clipes simples. O Vox é
            // peça editorial ACABADA (voz conduzindo + colagem), não clipe solto: marcar no
            // SERVIDOR, e não confiar no front mandar, é o que garante que ela sempre caia na
            // aba certa, venha de onde vier a chamada.
            $style = 'vox';
            $payload['style'] = 'vox';
            // A peça é conduzida pela VOZ e o quadro é gráfico: legenda queimada por cima da
            // colagem briga com a arte, e o formato não a usa. Ligar continua sendo possível
            // explicitamente, mas o default do preset é sem.
            if (! $r->has('subtitles')) {
                $payload['subtitles'] = false;
            }
            // 🎨/🎥 Extras da aba /video (estilo Vox): direção de arte e direção de movimento LIVRES, que o
            // engine APENDA depois das direções padrão do formato (nunca no lugar delas — meia
            // direção Vox não é meio Vox). Saneados aqui (trim + teto) e de novo no engine
            // (voxExtra): o corpo vem do navegador. Vazios = padrão Vox intacto.
            if ($extra = mb_substr(trim((string) $r->input('vox_style_extra', '')), 0, 2000)) {
                $payload['vox_style_extra'] = $extra;
            }
            if ($extra = mb_substr(trim((string) $r->input('vox_direction_extra', '')), 0, 2000)) {
                $payload['vox_direction_extra'] = $extra;
            }
        }
        // ✅ ROTEIRO APROVADO: quando a tela mandou os beats que o cliente leu (e talvez editou),
        // eles vão inteiros pro engine, que PULA a segmentação. Sem isto o servidor reescreveria o
        // roteiro na hora de gerar e entregaria uma peça diferente da aprovada — e o cliente só
        // descobriria assistindo.
        //
        // ⚠️ Isto ficava DENTRO do `if preset === 'vox'` até a unificação Vídeo+Vox (2026-08-06).
        // Com o storyboard virando o layout de TODA a aba, um roteiro aprovado num estilo não-vox
        // seria descartado em silêncio e o engine re-segmentaria — a falha muda que a casa já
        // conhece. O engine aceita `beats` sem preset nenhum (ver longform.go: o ramo
        // `len(opt.Beats) > 0` é anterior a qualquer preset).
        if ($beats = self::voxBeatsFrom($r)) {
            $payload['beats'] = $beats;
        }
        // Legenda LIGADA → repassa o estilo escolhido (posição/fonte/cor/borda/caixa), pro vídeo já
        // sair com a legenda no visual certo (mesmo estilo das Histórias). Desligada → nem envia.
        if ($subtitles) {
            $payload = array_merge($payload, self::subtitleStyleFrom($r));
        }
        // base/i2v: repassa imageUrl quando presente (e já validada como nossa acima).
        if ($imageUrl !== '') {
            $payload['imageUrl'] = $imageUrl;
        }
        if ($charIds !== []) {
            // Mesmo motivo do card de Imagem: o lock se resolve AQUI (o engine não lê `charIds`).
            $payload['prompt'] = IdentityLock::aplicar((string) ($payload['prompt'] ?? ''), $t->id, $charIds);
        }
        // 🌊 Fluidez (48 fps) NÃO entra aqui: o /v1/video do engine não tem o campo `smooth` (só
        // /v1/storyvideo e /v1/filmassemble, que montam vários clipes). Mandar seria campo morto —
        // o toggle "Fluido" da aba Vídeo do Estúdio caía nesse buraco. Pra existir na Mídia, o
        // engine precisa aceitar smooth em /v1/video primeiro.
        // modelo escolhido → gen_lines.video (ver videoGenLine/GenPayload, que propaga o provider
        // e o spec do motor). Vale tanto pro clipe simples quanto pros clipes do short produzido.
        // Sem gen_lines o engine fica SEM provider e todo clipe morre em "erro de config" — era o
        // que acontecia com qualquer modelo não-'kie' desde a saída do agregador.
        if ($videoModel) {
            $payload['gen_lines'] = $this->videoGenLine($videoModel, $chosenQ); // mescla a resolução da qualidade escolhida
        }
        // ASSÍNCRONO: o worker chama o engine (minutos) e anexa o vídeo; o front faz polling.
        // Síncrono aqui estourava o timeout do proxy → resposta cortada → "undefined" na UI.
        GenerateVideoJob::dispatch($d->id, $t->id, '/v1/video', $payload, $bucket, $weight, $style, $platforms, $cost, modelName: $videoModel?->display_name, debitoId: $debito);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'message' => 'Vídeo em geração — aparece na galeria em alguns minutos.']);
    }

    /**
     * 🎞️ MOTION — anima uma TELA ESTÁTICA JÁ APROVADA num clipe de motion graphics (Fatia 2).
     *
     * O GATE DE APROVAÇÃO existe por dinheiro: a tela estática custa pouco (uma imagem), o vídeo
     * custa caro. Refazer a tela não passa por aqui e não cobra vídeo; só quando o usuário aprova
     * o quadro é que este endpoint enfileira o clipe. É o que evita queimar crédito num quadro
     * errado — e é por isso que ele é um endpoint separado do `media`, e não uma flag dele.
     *
     * O prompt NÃO vem do cliente: chega estrutura + duração + frases, e o MotionPrompt monta o
     * texto com a marcação de tempo e as duas regras fixas. Estrutura e técnica são allowlist
     * fechada porque viram texto no prompt.
     *
     * Roteia pelo MESMO caminho de vídeo que já funciona (/v1/video + modelo KIE) — o Higgsfield
     * ainda não é roteado pelo engine.
     */
    public function motionClip(Request $r): JsonResponse
    {
        $t = $this->tenant($r);

        // Anti-SSRF: a URL da tela vem do CLIENTE. Só mídia NOSSA vira referência do clipe.
        $tela = self::ownMediaUrl($r->input('imageUrl'));
        if ($tela === null) {
            return response()->json(['ok' => false, 'error' => 'Tela aprovada inválida — anime uma imagem gerada aqui.'], 422);
        }

        $estrutura = MotionPrompt::estrutura($r->input('structure'));
        $tecnica = MotionPrompt::tecnica($r->input('style'));
        $pedida = MotionPrompt::duracao($r->input('seconds'));
        $frases = MotionPrompt::frases($r->input('lines', []));
        if ($estrutura === 'cartelas' && $frases === []) {
            return response()->json(['ok' => false, 'error' => 'Escreva ao menos uma frase para as cartelas.'], 422);
        }

        // Modelo de vídeo: o engine não tem default (2026-07-22) — sem gen_lines a chamada falha.
        // Precisa ser um provider que o engine ROTEIA; qualquer outro seria cobrado e não aplicado.
        // (Até 2026-08-04 exigia provider==='kie' — sem nenhum kie ativo, o card Motion inteiro
        // ficou inalcançável: todo clique morria neste 422.)
        $videoModel = GenModel::resolveSelectable($r->input('model'), 'video', $t->plan);
        if (! $videoModel || ! $videoModel->isClipCapable()) {
            return response()->json(['ok' => false, 'error' => 'Escolha um modelo de vídeo disponível no seu plano.'], 422);
        }

        [$duration, $segundos] = MotionPrompt::clipe($pedida);
        $chosenQ = $this->videoQuality($videoModel, $r);
        $cost = GenPayload::precoClipe($videoModel, $chosenQ, $segundos); // duração EFETIVA (6 ou 10 s)

        $draftId = $r->input('draftId');
        $d = $draftId
            ? $this->draft($r, $draftId)
            : Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr((string) $r->input('description') ?: 'motion', 0, 80)]);

        // Clipe simples (1 cena, sem narração/música) → bucket 'video', 1 operação.
        // RESERVE-THEN-CONSUME: debita antes de enfileirar.
        if (! $this->usage->tryConsume($t, 'video', 1, $cost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para vídeo.'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        // Imagem TRAZIDA pelo usuário (foto, slide): anima no lugar, sem trava de técnica.
        $propria = $r->boolean('ownImage');
        $aspect = $r->input('aspect') === '16:9' ? '16:9' : '9:16';
        // O motor de vídeo devolve o clipe NA PROPORÇÃO DA IMAGEM: um slide 4:5 saía 4:5 e era
        // cortado nas laterais ao juntar. A tela entra já no formato pedido (inteira, fundo borrado).
        $tela = self::telaNoFormato($tela, $aspect);
        $prompt = MotionPrompt::build((string) $r->input('description', ''), $estrutura, $segundos, $frases, $tecnica, $propria);
        // TEXTO NA TELA por código: o modelo não escreve letra nenhuma; o título entra por cima do
        // clipe pronto, nítido (ver GenerateVideoJob, `_acabar`).
        $titulos = self::titulosDoMotion($r->input('titulos'), $segundos);
        if ($titulos !== null) {
            $prompt .= "\nDo NOT draw, add or animate any text, letters or numbers: a title is composited on top afterwards.";
        }

        $payload = [
            'prompt' => $prompt,
            'scenes' => 1,
            'narration' => false,   // motion não tem locução (regra fixa do prompt)
            'subtitles' => false,   // o texto já está na tela / nas cartelas
            'music' => false,
            'duration' => $duration,
            'style' => $tecnica,
            'aspect' => $aspect,
            'imageUrl' => $tela,    // ⬅️ o coração do card: anima A PARTIR do quadro aprovado
            'gen_lines' => $this->videoGenLine($videoModel, $chosenQ),
            // Acabamento depois do clipe: títulos por código (se houver) + volume normalizado
            // (o som do clipe saía quase mudo). Fica fora do corpo mandado ao engine.
            '_acabar' => ['titulos' => $titulos],
        ];

        GenerateVideoJob::dispatch(
            $d->id, $t->id, '/v1/video', $payload, 'video', 1, $tecnica,
            Networks::only($r->input('platforms', [])), $cost,
            modelName: $videoModel?->display_name, debitoId: $debito
        );

        return response()->json([
            'ok' => true,
            'draftId' => $d->id,
            'seconds' => $segundos,
            // O seletor oferece 4-15s (limite do modelo), mas o caminho roteado hoje só produz
            // clipe de 6s ou 10s. Devolver a duração efetiva evita prometer o que não sai.
            'message' => $segundos === $pedida
                ? 'Animando a tela aprovada — o clipe aparece na galeria em alguns minutos.'
                : "Animando a tela aprovada em {$segundos}s (a duração mais próxima que o motor de vídeo entrega) — o clipe aparece na galeria em alguns minutos.",
        ]);
    }

    /**
     * Devolve a tela no formato do clipe. Se a proporção já bate (até 3%), é a mesma URL; senão,
     * uma cópia 1080x1920 / 1920x1080 com a imagem INTEIRA sobre fundo borrado (FormatVariant).
     * Qualquer falha devolve a original: melhor um clipe na proporção da imagem do que clipe nenhum.
     */
    private static function telaNoFormato(string $url, string $aspect): string
    {
        [$w, $h] = $aspect === '16:9' ? [1920, 1080] : [1080, 1920];
        try {
            $raw = (string) Http::timeout(25)->get($url)->body();
            $dim = $raw !== '' ? @getimagesizefromstring($raw) : false;
            if (! $dim || $dim[0] < 1 || $dim[1] < 1) {
                return $url;
            }
            $alvo = $w / $h;
            if (abs(($dim[0] / $dim[1]) - $alvo) / $alvo <= 0.03) {
                return $url;
            }
            $bytes = FormatVariant::render($raw, $w, $h);

            return $bytes === null ? $url : self::storeMedia($bytes, 'jpg', 'image');
        } catch (\Throwable $e) {
            Log::warning('motion-clip: nao foi possivel ajustar a tela ao formato', ['error' => $e->getMessage()]);

            return $url;
        }
    }

    /** Scaffold de LOGOTIPO por preset. `$subject` é o conceito do usuário (ex: "uma raposa para
     *  marca de tecnologia"); o preset define o LOOK. Texto em IA é fraco → presets são icônicos
     *  (o de lettering pede letras curtas/nítidas). O estilo 'logo' (engine) faz o resto do tratamento. */
    private function logoPrompt(string $preset, string $subject): string
    {
        $subject = trim($subject) ?: 'a brand';
        $tpl = [
            'minimalista' => 'A minimalist flat vector logo of %s. Simple geometric icon, clean lines, minimal solid colors, generous negative space, modern and timeless brand mark.',
            'mascote' => 'A friendly mascot logo of %s. Bold cartoon character emblem, thick clean outlines, vibrant colors, expressive and memorable brand mascot.',
            'emblema' => 'A vintage emblem/badge logo of %s. Circular badge with fine linework, retro heritage crest style, symmetric, seal-like brand emblem.',
            'moderno' => 'A modern app-icon style logo of %s. Smooth gradient, rounded geometric icon, glossy premium tech look, bold and clean.',
            'lettering' => 'A clean lettermark/monogram logo of %s. Bold geometric letterforms, tight kerning, iconic wordmark; keep any letters short, crisp and correctly spelled.',
        ];

        return sprintf($tpl[$preset] ?? $tpl['minimalista'], $subject)
            .' Centered, isolated on a plain flat solid white background, no shadow, no texture, no mockup, no scenery.';
    }

    /**
     * Títulos do Motion (texto por código por cima do clipe). Aceita {linhas: [título, apoio?],
     * posicao}. Tempos: o título entra a 0,4 s e o apoio a 1 s; os dois saem 0,2 s antes do fim.
     *
     * @return array<string,mixed>|null
     */
    public static function titulosDoMotion(mixed $v, int|float $segundos): ?array
    {
        $linhas = is_array($v) ? (array) ($v['linhas'] ?? []) : [];
        $linhas = array_values(array_filter(array_map(
            fn ($l) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $l)), 0, 90),
            array_slice($linhas, 0, 2)
        ), fn ($l) => $l !== ''));
        if ($linhas === []) {
            return null;
        }
        $fim = max(1.0, (float) $segundos - 0.2);
        $itens = [];
        foreach ($linhas as $i => $texto) {
            $itens[] = ['texto' => $texto, 'inicio' => $i === 0 ? 0.4 : 1.0, 'fim' => $fim, 'papel' => $i === 0 ? 'titulo' : 'apoio'];
        }
        $pos = in_array($v['posicao'] ?? '', ['cima', 'meio', 'baixo'], true) ? $v['posicao'] : 'baixo';

        return ['itens' => $itens, 'posicao' => $pos, 'cor' => '#FFFFFF', 'destaque' => '#E8323C', 'faixa' => true];
    }

    /**
     * Recorta o fundo liso da imagem e grava como PNG transparente (FundoTransparente). Qualquer
     * falha devolve a URL original: melhor a peça com fundo do que perder uma geração paga.
     */
    public static function semFundo(string $url): string
    {
        try {
            $bytes = Http::timeout(30)->get($url)->body();
            $png = $bytes !== '' ? FundoTransparente::aplicar($bytes) : null;

            return $png !== null ? self::storeMedia($png, 'png', 'image') : $url;
        } catch (\Throwable $e) {
            Log::warning('semFundo: recorte falhou', ['error' => $e->getMessage()]);

            return $url;
        }
    }

    /** Transições entre cenas/trechos (F1) — kinds permitidos (espelha TRANSITIONS do
     *  ffmpeg-service). Duração-preservada (fadeblack/fadewhite) vale nas Histórias; xfade
     *  completo só no Filme (o serviço degrada sozinho quando não pode). */
    public const TRANSITION_KINDS = ['cut', 'fadeblack', 'fadewhite', 'fade', 'slideleft', 'slideright', 'wipeleft', 'wiperight', 'circleopen', 'zoomin'];

    /** Filtros de color grade (F2 — "filtros Instagram", allowlist compartilhada Histórias/Filme/
     *  Mídia). 'natural' = sem filtro (grátis); os demais cobram 2 créd (bucket effect). */
    public const GRADES = ['natural', 'cinema_quente', 'teal_orange', 'noir', 'vintage',
        'dourado', 'gelo', 'pastel', 'tropical', 'drama', 'pb_suave', 'retro_vhs'];

    /** VFX por cena/trecho (F4) — efeitos visuais determinísticos do ffmpeg-service. */
    /**
     * 🔉 Preço (créditos, bucket effect) do efeito sonoro por cena e da ambiência. Era 3 cada; desde
     * 2026-12-13 os dois saem primeiro do som local (custo ~zero) e só vão ao gerador pago quando o
     * local não tem o som pedido. 1 crédito cobre essa reserva paga ocasional.
     */
    public const CUSTO_SFX = 1;

    public const CUSTO_AMBIENCIA = 1;

    public const VFX_KINDS = ['shake', 'zoom_pulse', 'punch_in', 'glitch', 'vhs', 'freeze'];

    /** Sanitiza o grade do request (allowlist) — desconhecido/vazio cai em 'natural'. */
    public static function gradeFrom(Request $r): string
    {
        return in_array($r->input('grade'), self::GRADES, true) ? (string) $r->input('grade') : 'natural';
    }

    /** Intensidade do filtro (F2): 1..99 = blend com o original; 0/100/ausente = look cheio. */
    public static function gradeStrengthFrom(Request $r): int
    {
        $v = (int) $r->input('gradeStrength', 100);

        return ($v > 0 && $v < 100) ? $v : 0;
    }

    /** Papéis que uma imagem de referência pode ter numa geração i2i. Uma referência sem papel é
     *  ambígua: o modelo não sabe se deve copiar o ASSUNTO dela, o ENQUADRAMENTO ou só a paleta —
     *  e costuma copiar tudo, virando quase uma cópia da referência. Nomear o papel é o que torna
     *  útil mandar mais de uma. */
    public const REF_ROLES = ['identidade', 'composicao', 'estilo'];

    /** Instrução por papel, em inglês (o i2i entende melhor) — cada uma diz o que APROVEITAR
     *  daquela imagem e, tão importante quanto, o que IGNORAR. */
    /*  Redação POSITIVA de propósito ("take ONLY X from it"), sem "ignore o assunto"/"não copie".
     *  A versão com negativas fez o modelo devolver quase uma cópia da 2ª referência: citar o que
     *  NÃO fazer coloca aquilo no prompt e o modelo atende. Mesma lição já registrada na sessão de
     *  2026-07-16 (conflito positivo×negativo). Verificado: raposa+deserto virava só o deserto. */
    private const REF_ROLE_TEXT = [
        'identidade' => 'take the SUBJECT from it — reproduce that exact character/product, same design, colors, proportions and markings',
        'composicao' => 'take ONLY the framing from it — camera angle, subject placement and depth',
        'estilo' => 'take ONLY the look from it — color palette, lighting quality, texture and finish',
    ];

    /** Enumera as referências por PAPEL pro prompt ("image 1 = ..."). Espelha o refsEnumText do
     *  FilmController, mas ali toda ref é identidade; aqui cada uma tem função própria. */
    public static function refsRoleText(array $urls, array $roles): string
    {
        if ($urls === []) {
            return '';
        }
        $parts = [];
        foreach (array_values($urls) as $k => $_) {
            $papel = $roles[$k] ?? 'identidade';
            $papel = in_array($papel, self::REF_ROLES, true) ? $papel : 'identidade';
            $parts[] = 'from image '.($k + 1).', '.self::REF_ROLE_TEXT[$papel];
        }

        return ' USE THE REFERENCE IMAGES FOR DIFFERENT THINGS, in order: '.implode('; ', $parts)
            .'. The scene described above is what to render; the references only supply those specific aspects.';
    }

    /** Aviso de que a geração usou um motor DIFERENTE do escolhido (o pedido não resolveu pro
     *  plano ou saiu do catálogo, e o fallback assumiu). Trocar em silêncio era o problema: o
     *  cliente escolhia um motor, recebia outro e não tinha como saber. White-label: mostra o
     *  nome de exibição do catálogo, nunca o provedor. */
    public static function avisoModeloTrocado(?string $pedido, ?GenModel $usado): ?string
    {
        if (! $pedido || ! $usado || $usado->slug === $pedido) {
            return null;
        }

        return 'O modelo escolhido não está disponível no seu plano — geramos com o '
            .($usado->display_name ?: 'padrão').'.';
    }

    /** Proporção DA IMAGEM DE ORIGEM, encaixada na allowlist de aspect.
     *
     *  Existe porque toda operação de pós-processamento (tirar fundo, reiluminar, fundo novo…)
     *  caía num `1:1` fixo: uma foto 9:16 de Reels voltava QUADRADA, com o enquadramento
     *  destruído — e vertical é justamente o formato mais usado. Editar uma imagem não deve
     *  mudar o formato dela; quem quer outro formato tem o "Adaptar" na galeria.
     *  Se não der pra medir (imagem externa, arquivo grande), devolve o fallback. */
    public static function aspectOfImage(string $url, string $fallback = '1:1'): string
    {
        $m = Draft::imageMeta($url);
        $w = (int) ($m['w'] ?? 0);
        $h = (int) ($m['h'] ?? 0);
        if ($w <= 0 || $h <= 0) {
            return $fallback;
        }
        $ratio = $w / $h;
        $best = $fallback;
        $dist = PHP_FLOAT_MAX;
        foreach (['9:16' => 9 / 16, '4:5' => 4 / 5, '1:1' => 1.0, '16:9' => 16 / 9] as $k => $v) {
            $d = abs($ratio - $v);
            if ($d < $dist) {
                $dist = $d;
                $best = $k;
            }
        }

        return $best;
    }

    /** Aplica o color grade numa imagem RECÉM-GERADA (t2i/i2i), devolvendo a URL já tratada.
     *
     *  Diferente do `imageFilter()` avulso, aqui o filtro faz parte da geração e por isso é
     *  EMBUTIDO — não cobra o bucket `effect`. É o mesmo contrato do vídeo, onde escolher o
     *  grade na montagem não custa crédito à parte: a cor é parâmetro da peça, não um extra.
     *  Best-effort de propósito — se o ffmpeg-service falhar, devolve a imagem original em vez
     *  de derrubar (e desperdiçar) uma geração que já foi paga e deu certo. */
    public static function gradeGeneratedImage(string $url, string $grade, int $strength = 0): string
    {
        if ($url === '' || $grade === '' || $grade === 'natural') {
            return $url;
        }
        try {
            $res = EngineClient::make(60)
                ->post('/v1/imagefilter', ['imageUrl' => $url, 'grade' => $grade, 'strength' => $strength]);
            $out = $res->json('url');
            if (is_string($out) && $out !== '') {
                return $out;
            }
            // Silêncio aqui foi o que escondeu a falha: o filtro não aplicava e a imagem saía sem
            // cor nenhuma, sem erro em lugar nenhum. Best-effort NÃO pode ser indiagnosticável.
            Log::warning('gradeGeneratedImage: filtro não devolveu URL; imagem fica sem cor', [
                'grade' => $grade, 'strength' => $strength, 'status' => $res->status(),
                'body' => mb_substr((string) $res->body(), 0, 300), 'imageUrl' => $url,
            ]);

            return $url;
        } catch (\Throwable $e) {
            Log::warning('gradeGeneratedImage falhou; mantém a imagem sem filtro', [
                'grade' => $grade, 'erro' => $e->getMessage(),
            ]);

            return $url;
        }
    }

    /** Sanitiza transições do request -> [camposDePayload, nEfeitosCobraveis]. transitionCuts[i]
     *  = transição entre o segmento i e i+1 ('' = default). Cobrança: 1 créd (bucket effect) por
     *  corte com transição efetiva (diferente de cut). */
    public static function transitionParams(Request $r, int $nCuts): array
    {
        $default = in_array($r->input('transitionDefault'), self::TRANSITION_KINDS, true) ? (string) $r->input('transitionDefault') : 'cut';
        $dur = min(1.5, max(0.2, (float) $r->input('transitionDur', 0.5)));
        $cuts = [];
        foreach (array_values((array) $r->input('transitionCuts', [])) as $i => $k) {
            if ($i >= $nCuts) {
                break;
            }
            $cuts[] = in_array($k, self::TRANSITION_KINDS, true) ? (string) $k : '';
        }
        $count = 0;
        for ($i = 0; $i < $nCuts; $i++) {
            $k = ($cuts[$i] ?? '') !== '' ? $cuts[$i] : $default;
            if ($k !== 'cut') {
                $count++;
            }
        }

        return [[
            'transitionDefault' => $default === 'cut' ? '' : $default,
            'transitionDur' => $dur,
            'transitionCuts' => $cuts,
        ], $count];
    }

    /** Estilo da legenda QUEIMADA (posição/fonte/tamanho/cor/borda/caixa) sanitizado do request —
     *  MESMO contrato de /v1/storyvideo e /v1/video. Allowlist (posição/fonte) + clamps (tamanho/
     *  borda/opacidade) + validação de cor (#RRGGBB): protege o filtro do ffmpeg de valor arbitrário.
     *  Usado tanto na Mídia (vídeo já sai com a legenda no estilo) quanto nas Histórias. */
    public static function subtitleStyleFrom(Request $r): array
    {
        return [
            'subtitlePos' => in_array($r->input('subtitlePos'), ['top', 'middle'], true) ? $r->input('subtitlePos') : 'bottom',
            'subtitleSize' => max(0, min(72, (int) $r->input('subtitleSize', 0))),
            'subtitleColor' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $r->input('subtitleColor')) ? (string) $r->input('subtitleColor') : '',
            'subtitleBorder' => max(0, min(12, (int) $r->input('subtitleBorder', 0))),
            'subtitleBorderColor' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $r->input('subtitleBorderColor')) ? (string) $r->input('subtitleBorderColor') : '',
            'subtitleFont' => in_array($r->input('subtitleFont'), ['sans', 'serif', 'mono', 'dejavu', 'dejavu-serif', 'noto'], true) ? $r->input('subtitleFont') : '',
            'subtitleOpacity' => max(0, min(90, (int) $r->input('subtitleOpacity', 0))),
            'subtitleBg' => filter_var($r->input('subtitleBg', false), FILTER_VALIDATE_BOOLEAN),
            'subtitleBgColor' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $r->input('subtitleBgColor')) ? (string) $r->input('subtitleBgColor') : '',
            'subtitleBgOpacity' => max(0, min(100, (int) $r->input('subtitleBgOpacity', 60))),
            // 🎞️ Legenda ANIMADA (overlay Remotion no caption-service): preset allowlistado; vazio =
            // legenda queimada de sempre. accent = cor de realce da palavra ativa (só modo animado).
            'subtitleAnim' => in_array($r->input('subtitleAnim'), ['pop', 'karaoke', 'bounce', 'vox'], true) ? $r->input('subtitleAnim') : '',
            'subtitleAccentColor' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $r->input('subtitleAccentColor')) ? (string) $r->input('subtitleAccentColor') : '',
        ];
    }

    /** POST /api/studio/enhance { draftId?, imageUrl, op } — PÓS-PROCESSA uma imagem já existente da
     *  galeria (NÃO gera do zero): op=upscale (melhorar) | upscale_pro (melhorar Pro/mais nítido) |
     *  remove_bg (remover fundo). Cobra créditos (bucket 'image', reserve-then-consume, estorna se
     *  falhar) e ANEXA o resultado à galeria do rascunho. `imageUrl` DEVE ser do nosso S3 (anti-SSRF).
     *  Os modelos vivem no catálogo com kind='edit' (isolado dos seletores de geração de imagem/vídeo). */
    /**
     * POST /api/studio/reformat { imageUrl, formats[] } → 🖼️ mesma arte em VÁRIAS proporções.
     *
     * Custo ZERO de IA (GD puro): a peça já aprovada é reenquadrada, não regerada. Antes, publicar
     * a mesma arte no feed, no story e no YouTube custava 3 gerações — e as três saíam diferentes
     * entre si, porque cada geração é um sorteio. Aqui é literalmente a mesma imagem.
     *
     * Corte pequeno vira cover centrado; corte agressivo (1:1 → 9:16, ~44%) conteria o sujeito
     * fora do quadro, então a peça inteira entra sobre um fundo dela mesma borrado — a lição do
     * pad_fit do ffmpeg-service, sem a tarja preta.
     */
    /** Quem criou (`model`) e o estilo do item de ORIGEM de uma edição, para a cópia editada não
     *  perder isso na galeria. Procura a URL na mídia do rascunho; sem achar, devolve vazio. */
    private static function metaDaOrigem(Draft $d, string $url): array
    {
        foreach ((array) $d->media as $m) {
            if (is_array($m) && ($m['url'] ?? null) === $url) {
                return array_filter(['model' => $m['model'] ?? null, 'style' => $m['style'] ?? null], fn ($v) => $v !== null && $v !== '');
            }
        }

        return [];
    }

    public function reformat(Request $r): JsonResponse
    {
        $this->tenant($r); // escopo/plano do tenant (SSO)
        $imageUrl = trim((string) $r->input('imageUrl', ''));
        if (! self::isOwnMediaUrl($imageUrl)) {
            return response()->json(['ok' => false, 'error' => 'URL de imagem inválida'], 422); // anti-SSRF
        }
        $pedidos = array_values(array_unique(array_filter(
            (array) $r->input('formats', []),
            fn ($f) => is_string($f) && isset(FormatVariant::SIZES[$f])
        )));
        if ($pedidos === []) {
            return response()->json([
                'ok' => false, 'error' => 'Escolha ao menos um formato.',
                'supported' => array_keys(FormatVariant::SIZES),
            ], 422);
        }
        $raw = @file_get_contents($imageUrl);
        if ($raw === false || $raw === '') {
            return response()->json(['ok' => false, 'error' => 'Não deu pra ler a imagem.'], 502);
        }
        $variants = [];
        foreach ($pedidos as $f) {
            [$w, $h] = FormatVariant::SIZES[$f];
            $bytes = FormatVariant::render($raw, $w, $h);
            if ($bytes === null) {
                continue; // GD ausente ou imagem ilegível — o caller vê o que faltou pela lista
            }
            $variants[] = [
                'format' => $f,
                'url' => self::storeMedia($bytes, 'jpg', 'image'),
                'w' => $w,
                'h' => $h,
            ];
        }
        if ($variants === []) {
            return response()->json(['ok' => false, 'error' => 'Não foi possível reenquadrar esta imagem.'], 500);
        }
        // A variante entra na galeria com quem criou e o estilo da ORIGINAL (2026-12-07: antes ela só
        // existia na tela até recarregar e aparecia sem modelo nem tamanho).
        $draftId = $r->input('draftId');
        $d = $draftId ? Draft::where('tenant_id', $this->tenant($r)->id)->find($draftId) : null;
        if ($d) {
            $origem = self::metaDaOrigem($d, $imageUrl);
            foreach ($variants as &$v) {
                $v['item'] = array_merge(['id' => self::mediaId(), 'kind' => 'image', 'url' => $v['url'], 'platforms' => []],
                    $origem, ['formato' => $v['format'], 'w' => $v['w'], 'h' => $v['h']]);
                $this->attachImageLocked($d->id, $v['item'], null);
            }
            unset($v);
        }

        return response()->json(['ok' => true, 'variants' => $variants]);
    }

    /** ✨ Melhorar local: SeedVR2 2× no GPU pequena (catálogo, provider comfy, "seedvr2-2x"). */
    public const UPSCALE_LOCAL = 'edit-local-seedvr2';

    /** 🖐️ Rosto e mãos: SAM 3.1 acha a região, o Z-Image refaz só ela (catálogo, "rosto-mao"). */
    public const ROSTO_LOCAL = 'edit-local-rosto-mao';

    public function enhance(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $imageUrl = trim((string) $r->input('imageUrl', ''));
        if (! self::isOwnMediaUrl($imageUrl)) {
            return response()->json(['ok' => false, 'error' => 'URL de imagem inválida'], 422);
        }
        $op = (string) $r->input('op');
        if (! in_array($op, ['upscale', 'upscale_pro', 'remove_bg', 'relight', 'rosto_mao'], true)) {
            return response()->json(['ok' => false, 'error' => 'operação inválida'], 400);
        }
        // REILUMINAR: refaz a luz da foto sem trocar o assunto — a instrução são os params
        // (direção, dureza, temperatura, intensidade), não um prompt. Caminho próprio porque o
        // Magnific não tem equivalente; roda pelo bridge, no modelo hf-nano-banana-2-relight.
        if ($op === 'relight') {
            return $this->relight($r, $t, $imageUrl);
        }
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'mídia avulsa']);
        $weight = $this->usage->weightFor('image');
        // ⚠️ O recraft (edit-upscale / edit-remove-bg) está em OUTAGE no KIE ("internal error").
        // Rota pros modelos que funcionam: upscale → topaz (edit-upscale-pro); remover fundo →
        // i2i nano-banana-2 (troca por fundo cinza liso). Reduz a origem antes (pós-proc engasga com 4k).
        $src = self::downscaledImageUrl($imageUrl, 1536);
        $styleTag = match ($op) {
            'remove_bg' => 'sem-fundo', 'rosto_mao' => 'rosto-e-maos', default => 'melhorada'
        };
        $url = null;
        $cost = null;

        if ($op === 'remove_bg') {
            $cost = GenModel::resolveSelectable('img-referencia', 'image', $t->plan)?->cost_credits;
            if (! $this->usage->tryConsume($t, 'image', $weight, $cost)) {
                return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
            }
            $debitoOp = $this->usage->ultimoDebito();
            // 360 > 300 do engine > 280 do bridge (cursor): cada elo de fora dá folga pro de
            // dentro, pra que o erro venha explicado de quem sabe o motivo, não como timeout seco.
            $url = $this->engine()->timeout(360)->post('/v1/image', [
                // Isola SÓ o assunto principal: antes a mesa, a janela e os objetos ficavam, e sem fundo
                // liso não há o que recortar para a transparência (geral de 2026-12-11).
                'prompt' => 'Cut out ONLY the single main subject and keep it EXACTLY unchanged (same pose, '
                    .'face, clothing, colors and size). Remove EVERYTHING else: tables, desks, windows, walls, '
                    .'lamps, cups, plants, furniture, props and floor. Place the subject alone on a plain '
                    .'seamless solid light-gray background (#D6D6D8), flat and uniform to every edge of the '
                    .'frame. Even studio lighting, no cast shadows, no reflections, no vignette.',
                // Preserva o formato de quem entrou: tirar o fundo de uma foto 9:16 devolvia
                // quadrado e cortava o assunto. Ver aspectOfImage().
                'aspect' => self::aspectOfImage($src),
                'style' => 'realista',
                'imageUrls' => [$src],
                'anchorIdentity' => true,
            ])->json('url');
            // O modelo devolve o assunto sobre cinza liso, sem alfa: o cinza é recortado aqui e a
            // peça vira PNG transparente. Se o recorte não for possível, fica a versão em cinza.
            if (is_string($url) && $url !== '') {
                $url = self::semFundo($url);
            }
        } else { // upscale/upscale_pro → topaz (o recraft crisp-upscale também está fora)
            // ✨ Melhorar (op=upscale) vai primeiro para o SeedVR2 do GPU pequena (2×, grátis, ~4 min,
            // 2026-12-05). Entra em 1024 de propósito: 1024 → 2048 cabe no tempo; 1536 → 3072 no
            // GPU pequena passaria dos 10 min. Sem o modelo ativo, cai no caminho de nuvem de antes.
            // 🖐️ Rosto e mãos (op=rosto_mao) só existe local: SAM 3.1 + Z-Image no GPU pequena, em 1536.
            $gm = match ($op) {
                'upscale' => GenModel::resolveSelectable(self::UPSCALE_LOCAL, 'image', $t->plan),
                'rosto_mao' => GenModel::resolveSelectable(self::ROSTO_LOCAL, 'image', $t->plan),
                default => null,
            };
            $local = $gm !== null;
            if (! $local && $op === 'rosto_mao') {
                return response()->json(['ok' => false, 'error' => 'operação indisponível'], 404);
            }
            $gm ??= GenModel::resolveSelectable('edit-upscale-pro', 'edit', $t->plan);
            if (! $gm) {
                return response()->json(['ok' => false, 'error' => 'operação indisponível'], 404);
            }
            if ($local && $op === 'upscale') {
                $src = self::downscaledImageUrl($imageUrl, 1024);
            }
            $cost = $gm->cost_credits;
            if (! $this->usage->tryConsume($t, 'image', $weight, $cost)) {
                return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
            }
            $debitoOp = $this->usage->ultimoDebito();
            try {
                $url = $this->engine()->timeout($local ? 580 : 300)->post('/v1/enhance', GenPayload::enhancePayload($gm, $src, $local ? 'png' : 'jpg'))->json('url');
            } catch (\Throwable) {
                $url = null; // timeout/conexão: cai no estorno abaixo com a mensagem de sempre
            }
        }
        if (! $url) {
            $this->usage->refund($t, 'image', $weight, $cost, $debitoOp); // processamento falhou → estorna

            return response()->json(['ok' => false, 'error' => 'processamento não retornou imagem'], 502);
        }
        // Quem criou vem da imagem original; a etiqueta (style) diz a edição feita (2026-12-07).
        $item = array_merge(['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => $styleTag, 'platforms' => []],
            array_intersect_key(self::metaDaOrigem($d, $imageUrl), ['model' => 1]), Draft::imageMeta($url));
        $media = $this->attachImageLocked($d->id, $item, null);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'item' => $item, 'media' => $media]);
    }

    /**
     * Direção da luz, no código de 3 letras que o modelo publica: [profundidade][altura][lado].
     *   1ª  f = frente (front) · m = lateral (middle) · b = contraluz (back)
     *   2ª  u = alta (up) · m = na altura do rosto · d = baixa (down)
     *   3ª  l = esquerda · m = centro · r = direita
     * Ex.: "fdl" = de frente, baixa, pela esquerda. A allowlist é explícita porque valor fora do
     * enum é DESCARTADO em silêncio pelo bridge — a peça sairia com a luz padrão e o cliente
     * pagaria por um ajuste que não aconteceu.
     */
    private const LUZ_DIRECOES = [
        'mdl', 'mdr', 'mul', 'mur', 'bml', 'fml', 'fmr', 'bmm', 'mml', 'mmr', 'fmm', 'bmr', 'mdm',
        'mum', 'bdr', 'fdl', 'bur', 'ful', 'bdl', 'fdr', 'bul', 'fur', 'bdm', 'fdm', 'bum', 'fum',
    ];

    private const LUZ_QUALIDADES = ['hard', 'sharp', 'soft'];

    /**
     * REILUMINAR (op=relight): refaz a iluminação da foto mantendo o assunto.
     *
     * Diferente do relight do easyapp — que descreve a luz num prompt i2i e torce pelo resultado —
     * aqui o modelo é dedicado e recebe a direção como PARÂMETRO: dá para pedir contraluz alta
     * pela direita e receber exatamente isso, com a identidade preservada (verificado no par
     * antes/depois de 29/08).
     *
     * Cobra como as demais operações de imagem (reserve-then-consume, estorna se falhar).
     */
    private function relight(Request $r, $t, string $imageUrl): JsonResponse
    {
        $gm = GenModel::resolveSelectable('hf-nano-banana-2-relight', 'image', $t->plan);
        if (! $gm) {
            return response()->json(['ok' => false, 'error' => 'operação indisponível'], 404);
        }

        $direcao = (string) $r->input('light_source', 'fml');
        $qualidade = (string) $r->input('light_quality', 'soft');
        if (! in_array($direcao, self::LUZ_DIRECOES, true) || ! in_array($qualidade, self::LUZ_QUALIDADES, true)) {
            return response()->json(['ok' => false, 'error' => 'direção ou tipo de luz inválido'], 422);
        }
        // Intensidade 0-100: o schema declara integer sem faixa, e um valor absurdo faria o
        // upstream recusar o job DEPOIS de já termos reservado o crédito.
        $brilho = max(0, min(100, (int) $r->input('brightness', 50)));
        $cor = trim((string) $r->input('color', 'neutral'));
        if ($cor === '' || mb_strlen($cor) > 40) {
            $cor = 'neutral';
        }

        $weight = $this->usage->weightFor('image');
        $cost = $gm->cost_credits;
        if (! $this->usage->tryConsume($t, 'image', $weight, $cost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $debitoRelight = $this->usage->ultimoDebito();

        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'mídia avulsa']);
        // Reduz a origem como o resto da pós-produção: o modelo devolve em alta, e mandar 4k na
        // entrada só engorda o upload sem melhorar o resultado.
        $src = self::downscaledImageUrl($imageUrl, 1536);

        $url = $this->engine()->timeout(360)->post('/v1/enhance', [
            'imageUrl' => $src,
            'provider' => 'cli-bridge',
            'model' => $gm->provider_model_id,
            'ext' => 'png',
            'params' => [
                'light_source' => $direcao,
                'light_quality' => $qualidade,
                'brightness' => (string) $brilho,   // o bridge só aceita extras como string
                'color' => $cor,
                'remove_bg' => $r->boolean('remove_bg') ? 'true' : 'false',
            ],
        ])->json('url');

        if (! $url) {
            $this->usage->refund($t, 'image', $weight, $cost, $debitoRelight);

            return response()->json(['ok' => false, 'error' => 'a reiluminação não retornou imagem'], 502);
        }

        $item = array_merge(
            ['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => 'reiluminada', 'platforms' => []],
            Draft::imageMeta($url)
        );
        $media = $this->attachImageLocked($d->id, $item, null);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'item' => $item, 'media' => $media]);
    }

    /**
     * POST /api/studio/easyapp { kind, imageUrl, draftId?, aspect?, params? } — EasyApp 1-clique de
     * pós-produção de imagem (aba Rápido / painel Ajustes, benchmark Nordy). `kind`:
     *  - upscale     → delega ao enhance() (topaz/KIE-edit; melhora nitidez)
     *  - bg_remove   → delega ao enhance() (i2i fundo cinza liso)
     *  - relight     → i2i que troca SÓ a iluminação (params.mood opcional)
     *  - product_bg  → i2i que troca SÓ o fundo do produto (params.background opcional)
     *  - bg_change   → i2i que troca SÓ o fundo, sujeito intacto (params.background opcional)
     *  - cloth_change→ i2i que troca SÓ a roupa; EXIGE characterId da biblioteca (identidade travada; params.outfit)
     *  - face_detail → i2i que REFINA o rosto existente (nunca swap de terceiro — anti-deepfake)
     * Cobra créditos (bucket 'image', reserve-then-consume, estorna se falhar) e anexa o resultado à
     * galeria do rascunho. `imageUrl` DEVE ser do nosso S3 (anti-SSRF). Mesmo contrato de resposta do
     * enhance() ({ok, draftId, item, media}).
     */
    public function easyapp(Request $r): JsonResponse
    {
        $kind = (string) $r->input('kind');
        // upscale/bg_remove: REUSA o enhance() (mesmo modelo/engine/cobrança) — só traduz kind→op.
        if ($kind === 'upscale') {
            $r->merge(['op' => 'upscale']);

            return $this->enhance($r);
        }
        if ($kind === 'bg_remove') {
            $r->merge(['op' => 'remove_bg']);

            return $this->enhance($r);
        }
        // i2i via /v1/image (mesmo caminho i2i do remove_bg do enhance). relight/product_bg + os de
        // IDENTIDADE (P1, com guardrails anti-deepfake): cloth_change (SÓ com personagem da biblioteca),
        // face_detail (REFINO, nunca swap), bg_change (troca fundo, sujeito intacto).
        $imgKinds = ['relight', 'product_bg', 'cloth_change', 'face_detail', 'bg_change'];
        if (! in_array($kind, $imgKinds, true)) {
            return response()->json(['ok' => false, 'error' => 'operação inválida'], 400);
        }

        $t = $this->tenant($r);
        $imageUrl = trim((string) $r->input('imageUrl', ''));
        if (! self::isOwnMediaUrl($imageUrl)) {
            return response()->json(['ok' => false, 'error' => 'URL de imagem inválida'], 422);
        }

        // GUARDRAIL cloth_change: exige personagem da biblioteca do PRÓPRIO tenant (identidade âncora).
        // Proibido face-swap de terceiro — face_detail é refino, não troca de pessoa.
        $lock = '';
        if ($kind === 'cloth_change') {
            $c = $r->input('characterId') ? Character::where('tenant_id', $t->id)->find((int) $r->input('characterId')) : null;
            if (! $c) {
                return response()->json(['ok' => false, 'error' => 'Trocar a roupa exige um personagem da sua biblioteca (identidade travada).'], 422);
            }
            $lock = mb_substr(trim((string) $c->lock), 0, 1200);
        }

        // Sem `aspect` no request, herda o formato DA IMAGEM que está sendo editada — não um
        // 1:1 fixo. A grade da Mídia chama easyapp sem aspect (só o Rápido manda), então
        // "Reiluminar"/"Fundo novo" numa foto 9:16 devolviam quadrado. Ver aspectOfImage().
        $aspect = in_array($r->input('aspect'), ['1:1', '9:16', '16:9', '4:5'], true)
            ? (string) $r->input('aspect')
            : self::aspectOfImage($imageUrl);
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'mídia avulsa']);
        $weight = $this->usage->weightFor('image');
        $src = self::downscaledImageUrl($imageUrl, 1536); // pós-proc engasga com 4k; re-valida isOwnMediaUrl

        $mood = mb_substr(trim((string) ($r->input('params.mood') ?? $r->input('mood', ''))), 0, 120);
        $bg = mb_substr(trim((string) ($r->input('params.background') ?? $r->input('background', ''))), 0, 200);
        $outfit = mb_substr(trim((string) ($r->input('params.outfit') ?? $r->input('outfit', ''))), 0, 200);

        [$prompt, $styleTag] = match ($kind) {
            'relight' => [
                'Keep the EXACT same subject, framing and background unchanged. ONLY change the LIGHTING: '
                    .($mood !== '' ? "relight to this mood/lighting: {$mood}. " : 'relight with more cinematic, flattering studio lighting. ')
                    .'Adjust light direction, color temperature and shadows realistically. Do NOT alter identity, pose, composition or the background contents.',
                'relight',
            ],
            'product_bg' => [
                'Keep the EXACT same product completely unchanged (shape, label, text, colors, proportions). '
                    .'ONLY replace the background with: '.($bg !== '' ? $bg : 'a clean, tasteful studio backdrop that complements the product')
                    .'. Blend lighting and soft contact shadows realistically. Do NOT alter, distort or restyle the product itself.',
                'novo-fundo',
            ],
            'bg_change' => [
                'Keep the EXACT same subject completely unchanged (identity, face, body, pose, clothing, framing). '
                    .'ONLY replace the background with: '.($bg !== '' ? $bg : 'a clean, tasteful backdrop')
                    .'. Match lighting and perspective realistically. Do NOT alter the subject in any way.',
                'novo-fundo',
            ],
            'cloth_change' => [
                'Keep the EXACT same person and identity: '.($lock !== '' ? $lock.'. ' : '')
                    .'Preserve the face, hair, body proportions, pose, framing and background completely unchanged. '
                    .'ONLY change the OUTFIT/clothing to: '.($outfit !== '' ? $outfit : 'a different, tasteful outfit that fits the scene')
                    .'. Do NOT change the person, their face or the background.',
                'nova-roupa',
            ],
            'face_detail' => [
                'Refine and enhance the facial DETAIL and skin texture of the existing subject: sharpen eyes, '
                    .'natural skin pores and hair strands, remove blur and compression artifacts. '
                    .'This is a REFINEMENT only — keep the EXACT same identity, features, expression, pose and background. '
                    .'Do NOT replace the face with a different person, do NOT beautify beyond realism.',
                'rosto-detalhado',
            ],
        };

        $cost = GenModel::resolveSelectable('img-referencia', 'image', $t->plan)?->cost_credits;
        if (! $this->usage->tryConsume($t, 'image', $weight, $cost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $debitoOp = $this->usage->ultimoDebito();
        $url = $this->engine()->timeout(300)->post('/v1/image', [
            'prompt' => $prompt,
            'aspect' => $aspect,
            'style' => 'realista',
            'imageUrls' => [$src],
            'anchorIdentity' => true,
        ])->json('url');
        if (! $url) {
            $this->usage->refund($t, 'image', $weight, $cost, $debitoOp); // processamento falhou → estorna

            return response()->json(['ok' => false, 'error' => 'processamento não retornou imagem'], 502);
        }
        // Quem criou vem da imagem original; a etiqueta (style) diz a edição feita (2026-12-07).
        $item = array_merge(['id' => self::mediaId(), 'kind' => 'image', 'url' => $url, 'style' => $styleTag, 'platforms' => []],
            array_intersect_key(self::metaDaOrigem($d, $imageUrl), ['model' => 1]), Draft::imageMeta($url));
        $media = $this->attachImageLocked($d->id, $item, null);

        return response()->json(['ok' => true, 'draftId' => $d->id, 'item' => $item, 'media' => $media]);
    }

    /** DELETE /api/studio/media { draftId, id } → remove item da galeria. */
    public function mediaDelete(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $id = (string) $r->input('id');
        $media = Draft::mudar($d->id, fn (Draft $x) => ['media' => array_values(array_filter($x->media ?? [], fn ($m) => ($m['id'] ?? null) !== $id))])?->media ?? [];

        return response()->json(['ok' => true, 'media' => $media]);
    }

    /** POST /api/studio/media-clear { draftId } → LIMPA toda a mídia do rascunho atual (zera o
     *  array `media`). Só remove as referências deste rascunho — NÃO apaga objetos do S3 nem mídia
     *  já publicada. Serve pra desafogar a galeria da Mídia sem precisar trocar de rascunho. */
    public function mediaClear(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $d->update(['media' => []]);

        return response()->json(['ok' => true, 'media' => []]);
    }

    /**
     * DELETE /api/media/item { draft_id, id } → remove um item de mídia da GALERIA.
     *
     * Diferente do mediaDelete (que opera no rascunho "atual"), aqui o item pode estar
     * em QUALQUER rascunho do tenant — a galeria achata a mídia de todos. Por isso o
     * draft_id vem do front.
     *
     * Isolamento multi-tenant: o Draft é carregado escopado por tenant_id explícito
     * (defesa em profundidade) + global scope do trait BelongsToTenant; 404 se não for
     * do tenant logado. Só remove mídia de rascunho do próprio tenant.
     *
     * Se a URL for do nosso storage (s3.example.com / disco `media`), tenta apagar
     * o objeto no Scality/S3 também — em try/catch, pra não falhar se o objeto já sumiu.
     */
    public function mediaListDelete(Request $r): JsonResponse
    {
        $draftId = $r->input('draft_id', $r->input('draftId'));
        $d = $this->draft($r, $draftId); // escopado por tenant + firstOrFail (404)
        $id = (string) $r->input('id');

        // Item antigo sem `id` (gravado antes do mediaId, ou por integração) chega da listagem
        // com id sintético "url:<md5 da url>". Antes ele não casava com nada: a resposta era 200
        // e o item voltava na Galeria (2026-12-05).
        $casa = fn (array $m): bool => ($m['id'] ?? '') !== ''
            ? (string) $m['id'] === $id
            : 'url:'.md5((string) ($m['url'] ?? '')) === $id;
        $removed = collect($d->media ?? [])->first(fn ($m) => is_array($m) && $casa($m));
        if ($id === '' || ! $removed) {
            return response()->json(['ok' => false, 'error' => 'Item não encontrado na Galeria.'], 404);
        }
        // 🗑️ Vai para a lixeira, com o arquivo intacto (2026-12-13). Apagar na hora já custou cinco
        // filmes prontos; agora dá para restaurar por 30 dias. A galeria é relida com trava: tirar o
        // item da cópia lida antes devolvia o que um job anexou nesse meio-tempo... e o apagava.
        $media = [];
        $lixo = DB::transaction(function () use ($d, $casa, $removed, &$media) {
            $x = Draft::withoutGlobalScopes()->lockForUpdate()->find($d->id);
            $media = array_values(array_filter($x?->media ?? [], fn ($m) => ! (is_array($m) && $casa($m))));
            $x?->update(['media' => $media]);

            return MidiaApagada::create([
                'tenant_id' => $d->tenant_id, 'draft_id' => $d->id, 'keyword' => mb_substr((string) $d->keyword, 0, 200),
                'item' => $removed, 'apagado_em' => now(),
            ]);
        });

        return response()->json(['ok' => true, 'media' => $media, 'lixeira_id' => $lixo->id, 'dias' => MidiaApagada::DIAS]);
    }

    /** GET /api/media/lixeira → o que foi apagado da Galeria e ainda pode voltar. */
    public function lixeira(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $itens = MidiaApagada::where('tenant_id', $t->id)->orderByDesc('apagado_em')->limit(500)->get()->map(fn (MidiaApagada $x) => [
            'id' => $x->id,
            'kind' => (string) ($x->item['kind'] ?? ''),
            'url' => (string) ($x->item['url'] ?? ''),
            'scene' => $x->item['scene'] ?? null,
            'model' => $x->item['model'] ?? null,
            'draft_id' => $x->draft_id,
            'keyword' => $x->keyword,
            'apagado_em' => $x->apagado_em?->toIso8601String(),
            'some_em' => $x->apagado_em?->addDays(MidiaApagada::DIAS)->toIso8601String(),
        ]);

        return response()->json(['ok' => true, 'dias' => MidiaApagada::DIAS, 'items' => $itens]);
    }

    /** POST /api/media/lixeira/restaurar { id } → o item volta para o rascunho de onde saiu. */
    public function lixeiraRestaurar(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $x = MidiaApagada::where('tenant_id', $t->id)->findOrFail((int) $r->input('id'));
        $d = DB::transaction(function () use ($t, $x) {
            // O rascunho de origem pode ter sido apagado: o item volta num rascunho novo.
            $d = $x->draft_id ? Draft::where('tenant_id', $t->id)->lockForUpdate()->find($x->draft_id) : null;
            $d ??= Draft::create(['tenant_id' => $t->id, 'keyword' => mb_substr((string) ($x->keyword ?: 'recuperado da lixeira'), 0, 120)]);
            $media = (array) ($d->media ?? []);
            $url = (string) ($x->item['url'] ?? '');
            if ($url === '' || ! collect($media)->contains(fn ($m) => is_array($m) && ($m['url'] ?? '') === $url)) {
                $media[] = $x->item;
            }
            $d->update(['media' => array_values($media)]);
            $x->delete();

            return $d;
        });

        return response()->json(['ok' => true, 'draft_id' => $d->id]);
    }

    /** DELETE /api/media/lixeira { id? } → apaga de vez (registro + arquivo). Sem id, esvazia. */
    public function lixeiraApagar(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $q = MidiaApagada::where('tenant_id', $t->id);
        if ($r->filled('id')) {
            $q->where('id', (int) $r->input('id'));
        } elseif (! $r->boolean('todos')) {
            return response()->json(['ok' => false, 'error' => 'Diga qual item apagar.'], 422);
        }
        $n = 0;
        foreach ($q->get() as $x) {
            self::apagarArquivoDaMidia((string) ($x->item['url'] ?? ''));
            $x->delete();
            $n++;
        }
        if ($n === 0) {
            return response()->json(['ok' => false, 'error' => 'Item não encontrado na lixeira.'], 404);
        }

        return response()->json(['ok' => true, 'apagados' => $n]);
    }

    /** Apaga o objeto no nosso storage só se a URL for do nosso domínio de mídia; URL morta ou
     *  externa é ignorada, e storage fora do ar não derruba quem chamou. */
    public static function apagarArquivoDaMidia(string $url): void
    {
        if ($url === '' || ! self::isOwnMediaUrl($url)) {
            return;
        }
        try {
            $base = rtrim((string) config('filesystems.disks.media.url'), '/');
            $key = ltrim((string) parse_url(substr($url, 0, strlen($base)) === $base ? substr($url, strlen($base)) : $url, PHP_URL_PATH), '/');
            if ($key !== '') {
                Storage::disk('media')->delete($key);
            }
        } catch (\Throwable $e) {
            // objeto já não existe ou storage indisponível
        }
    }

    /**
     * Valida o alvo da publicação (redes com texto, perfis do tenant, subreddit) e devolve o
     * payload de `publish`. Compartilhado por submit (publicar agora) e schedule (agendar) — os
     * dois precisam exatamente das mesmas regras, e duplicá-las era garantir que divergissem.
     *
     * @return array{0: array<string,mixed>|null, 1: JsonResponse|null} [payload, erro]
     */
    private function publishTarget(Request $r, Draft $d, Tenant $t, string $state): array
    {
        $texts = $d->texts ?? [];
        $withText = array_keys(array_filter($texts, fn ($v) => trim((string) $v) !== ''));
        if ($withText === []) {
            return [null, response()->json(['ok' => false, 'error' => 'nada pra publicar (gere textos primeiro)'], 400)];
        }
        // #5 publicar em lote/seleção: `platforms` OMITIDO = todas as redes com texto (legado das
        // integrações). Lista vazia NÃO é "omitido": é uma escolha de nenhuma rede e dá erro 422 —
        // antes ela virava "todas as redes com texto" e o post saía onde ninguém pediu. A seleção
        // fica em publish.platforms e o PublishService a respeita no loop.
        $rawPlatforms = $r->input('platforms');
        if ($rawPlatforms === null) {
            $platforms = $withText;
        } else {
            $req = array_values(array_filter((array) $rawPlatforms, 'is_string'));
            if ($req === []) {
                return [null, response()->json(['ok' => false, 'error' => 'A lista de redes (platforms) está vazia. Escolha ao menos uma rede ou omita o campo para usar todas as redes com texto.'], 422)];
            }
            $platforms = array_values(array_intersect($withText, $req));
        }
        if ($platforms === []) {
            return [null, response()->json(['ok' => false, 'error' => 'selecione ao menos uma rede com texto'], 400)];
        }
        // Perfis-alvo (multi-perfil). `profiles` OMITIDO = perfil padrão (legado). Se o cliente
        // ESCOLHEU perfis, cada id tem de existir nesta marca: id sem correspondência é erro 422 —
        // antes sumia da lista, e uma escolha explícita que só tinha ids inválidos virava "perfil
        // padrão". Lista vazia também é escolha explícita (nenhum perfil) e não vira o padrão.
        $profileIds = [];
        $profileNames = [];
        $rawProfiles = $r->input('profiles');
        if ($rawProfiles !== null) {
            if (! is_array($rawProfiles) || $rawProfiles === []) {
                return [null, response()->json(['ok' => false, 'error' => 'Escolha ao menos um perfil (profiles) ou omita o campo para usar o perfil padrão.'], 422)];
            }
            $pedidos = [];
            foreach ($rawProfiles as $v) {
                if (! is_int($v) && ! (is_string($v) && ctype_digit($v))) {
                    return [null, response()->json(['ok' => false, 'error' => 'Perfil inválido na lista de perfis (profiles).'], 422)];
                }
                $pedidos[(int) $v] = (int) $v;
            }
            $achados = Profile::where('tenant_id', $t->id)->whereIn('id', array_values($pedidos))->pluck('name', 'id');
            $faltam = array_values(array_filter($pedidos, fn (int $id) => ! $achados->has($id)));
            if ($faltam !== []) {
                return [null, response()->json(['ok' => false, 'error' => 'Perfil não encontrado nesta marca: '.implode(', ', $faltam).'. Nada foi publicado nem agendado.'], 422)];
            }
            foreach ($pedidos as $id) {
                $profileIds[] = (string) $id;
                $profileNames[(string) $id] = (string) $achados->get($id);
            }
        }
        // ♻️ Destinos (perfil + rede) em que o cliente AUTORIZOU repetir o post. Só vale pra eles —
        // a tela manda os que já receberam a peça e que ele marcou; o resto continua protegido.
        $republicarDestinos = null;
        if ($r->has('republish_destinos')) {
            $republicarDestinos = [];
            $validos = Profile::where('tenant_id', $t->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
            foreach ((array) $r->input('republish_destinos') as $dest) {
                $pid = is_array($dest) ? ($dest['profile_id'] ?? null) : null;
                $rede = is_array($dest) ? ($dest['platform'] ?? null) : null;
                if (is_numeric($pid) && in_array((int) $pid, $validos, true) && is_string($rede) && $rede !== '') {
                    $republicarDestinos[] = PublishService::chaveFeito((int) $pid, '', $rede);
                }
            }
            $republicarDestinos = array_values(array_unique($republicarDestinos));
        }

        // 🎯 Destinos exatos (perfil + rede) de um reenvio de recuperação (revisão 7, A1/A2): só estes
        // pares são tentados. Cada perfil tem de existir nesta marca e estar entre `profiles`.
        $destinosExatos = null;
        if ($r->has('destinos')) {
            $destinosExatos = [];
            foreach ((array) $r->input('destinos') as $dest) {
                $pid = is_array($dest) ? ($dest['profile_id'] ?? null) : null;
                $rede = is_array($dest) ? ($dest['platform'] ?? null) : null;
                if (! is_numeric($pid) || ! in_array((string) (int) $pid, $profileIds, true) || ! is_string($rede) || ! in_array($rede, $platforms, true)) {
                    return [null, response()->json(['ok' => false, 'error' => 'Destino inválido: o perfil ou a rede não está na seleção deste envio.'], 422)];
                }
                $destinosExatos[] = PublishService::chaveFeito((int) $pid, '', $rede);
            }
            $destinosExatos = array_values(array_unique($destinosExatos));
        }

        // 👽 ALVO do Reddit: COMUNIDADE (`r/nome` ou só `nome`) ou o PRÓPRIO PERFIL (`u/nome`).
        // O prefixo é preservado aqui e traduzido na hora de publicar (PublishService::
        // redditSubreddit converte `u/x` no `u_x` que o protocolo do Reddit usa). Guardar o que o
        // cliente escreveu — e não o valor já traduzido — é o que deixa o repost repetir a MESMA
        // escolha e a tela mostrar de volta o que ele digitou.
        $alvo = ltrim(trim((string) $r->input('reddit_subreddit', '')), '/');
        if ($alvo !== '' && ! preg_match('#^(?:[ru]/)?[A-Za-z0-9_]{2,21}$#', $alvo)) {
            return [null, response()->json(['ok' => false, 'error' => 'alvo do Reddit inválido — use r/comunidade ou u/perfil (letras, números e _)'], 422)];
        }
        $subreddit = $alvo;
        // FORMATO do post no Reddit (texto | imagem) — ver PublishService::REDDIT_TEXTO pro que
        // cada um perde. Allowlist no serviço; valor desconhecido vira 'texto'.
        $redditFormato = PublishService::redditFormato($r->input('reddit_formato'));
        // Título do post no Reddit (opcional). Teto de 300 é o limite DURO da API — acima disso o
        // Reddit recusa o post inteiro. Corta aqui pra falha nunca chegar lá; vazio = 1ª linha.
        $redditTitulo = mb_substr(trim((string) $r->input('reddit_title', '')), 0, 300);
        // 👽 COMUNIDADE OBRIGATÓRIA quando o Reddit está na seleção. Antes, vazio significava
        // "subreddit padrão da conta" no provedor — e "padrão" é uma comunidade que o cliente não
        // escolheu: a peça saía publicada no lugar errado, com ok=true, sem nada no log (caso real
        // 2026-08-04, publicação 24). Publicar no alvo errado é pior que não publicar: não dá pra
        // despublicar da cabeça de quem viu. Pedir a comunidade é uma pergunta; o post errado é
        // um estrago.
        if (in_array('reddit', $platforms, true) && $subreddit === '') {
            return [null, response()->json(['ok' => false, 'error' => 'Escolha a comunidade do Reddit (subreddit) antes de publicar.'], 422)];
        }

        // ✅ Validação antes de publicar: texto acima do limite ou rede sem a mídia que exige não
        // entra na fila nem na Agenda. Vale para o piloto, que agenda por aqui.
        $problemas = ValidaPublicacao::doEnvio($d, $platforms);
        if ($problemas !== []) {
            return [null, response()->json(['ok' => false, 'error' => 'Corrija antes de publicar — '.ValidaPublicacao::frase($problemas).'.', 'problemas' => $problemas], 422)];
        }

        // 🎯 Título do YouTube escolhido pelo cliente (opcional). Vazio = a palavra-chave, como
        // sempre foi. O corte no limite da rede acontece na hora de publicar (TituloScore).
        $youtubeTitulo = mb_substr(trim((string) $r->input('youtube_title', '')), 0, 200);

        // Pares (perfil + rede) desta tentativa, gravados em TODOS os estados (revisão 8, B1): com a
        // lista exata são eles; sem ela, perfis × redes escolhidos; sem perfil (padrão), nada a gravar.
        $pares = null;
        if ($destinosExatos !== null) {
            $pares = PublishService::paresDasChaves($destinosExatos);
        } elseif ($profileIds !== []) {
            $pares = [];
            foreach ($profileIds as $pid) {
                foreach ($platforms as $rede) {
                    $pares[] = ['profile_id' => (int) $pid, 'platform' => (string) $rede];
                }
            }
        }

        return [[
            'state' => $state,
            'pares' => $pares,
            // ♻️ O que JÁ foi ao ar atravessa toda nova rodada: é o que impede a rede que deu
            // certo de receber o mesmo post de novo quando o cliente tenta outra vez as que
            // falharam. `republish` é o consentimento explícito para repetir.
            'done' => PublishService::feitos($d),
            'republish' => $r->boolean('republish'),
            'republish_destinos' => $republicarDestinos,
            'destinos' => $destinosExatos,
            'youtube_title' => $youtubeTitulo,
            // 🤖 Selo "gerado por IA" (PublishService::avisoIa). Ausente = automático pela origem da
            // mídia; true/false = escolha explícita do cliente na tela de publicar.
            'ai_label' => $r->has('ai_label') ? $r->boolean('ai_label') : null,
            'platforms' => array_values($platforms),
            'profile_ids' => $profileIds, // vazio = destino omitido = perfil padrão
            'profile_names' => $profileNames, // nome de cada perfil ao escolher (pra dizer qual sumiu)
            'reddit_subreddit' => $subreddit, // alvo do Reddit: r/comunidade ou u/perfil
            'reddit_formato' => $redditFormato, // texto (corpo completo) | imagem (foto no feed)
            'reddit_title' => $redditTitulo, // título escolhido; vazio = 1ª linha do texto da rede
            'started_at' => now()->toIso8601String(),
        ], null];
    }

    /** POST /api/studio/submit { draftId } → publica cada plataforma do rascunho (Zernio). */
    public function submit(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));

        // Identificador da tentativa (gerado pela tela a cada clique). Se a resposta se perdeu e a
        // tela reenvia o MESMO id, devolve o estado desta tentativa em vez de publicar de novo
        // (revisão de 2026-12-13: 429/503 na consulta liberavam um reenvio às cegas).
        $tentativa = (string) $r->input('attempt_id', '');
        if ($tentativa !== '' && ! preg_match('/^[A-Za-z0-9-]{8,64}$/', $tentativa)) {
            return response()->json(['ok' => false, 'error' => 'Identificador de envio inválido.'], 422);
        }
        // Resposta de "esta tentativa já foi tratada": o estado de AGORA do rascunho, sem publicar.
        $repetida = function () use ($d): JsonResponse {
            $agora = Draft::withoutGlobalScopes()->find($d->id)?->publish ?? [];

            return response()->json(['ok' => true, 'async' => true, 'repetida' => true, 'state' => $agora['state'] ?? null,
                'platforms' => array_values((array) ($agora['platforms'] ?? []))]);
        };
        if ($tentativa !== '' && ($d->publish['attempt_id'] ?? null) === $tentativa) {
            return $repetida();
        }

        // AUD-004: anti-duplo-publish. Bloqueia se já está rodando e transiciona o state
        // de forma ATÔMICA (só dispara o job se ESTE request foi quem marcou 'running').
        abort_if(($d->publish['state'] ?? null) === 'running', 409, 'Publicação já em andamento.');

        [$payload, $erro] = $this->publishTarget($r, $d, $t, 'running');
        if ($erro !== null) {
            return $erro;
        }
        if ($tentativa !== '') {
            $payload['attempt_id'] = $tentativa;
        }
        $platforms = $payload['platforms'];
        // UPDATE condicional (PostgreSQL): vence a corrida só quem encontrar
        // publish->>'state' != 'running'. O operador ->> extrai o campo como texto
        // (funciona em colunas json e jsonb). null/qualquer-coisa != "running" passa.
        // O estado 'running' e o job entram juntos (fila `database`, mesma conexão): se a criação
        // do job falhar, a troca de estado é desfeita e o rascunho continua podendo ser enviado.
        $claimed = DB::transaction(function () use ($d, $t, $payload, $tentativa): int {
            // O id da tentativa fica gravado de vez, único por rascunho, na MESMA transação que marca
            // 'running' (revisão 5, 2026-12-13): o agendamento sobrescreve drafts.publish, e um
            // reenvio antigo com o mesmo id apagava o agendamento novo e disparava outro job.
            // Já gravado = já tratado: -1 (nada muda). Se o envio não vencer, a transação desfaz
            // a gravação e o id continua livre para a mesma tentativa.
            if ($tentativa !== '' && DB::table('tentativas_de_envio')->insertOrIgnore([
                'tenant_id' => $t->id, 'draft_id' => $d->id, 'attempt_id' => $tentativa, 'created_at' => now(),
            ]) === 0) {
                return -1;
            }
            $payload = PublishService::comFeitosAtuais($d->id, $payload);
            $claimed = Draft::where('id', $d->id)
                ->where('tenant_id', $t->id)
                ->where(function ($q) {
                    $q->whereNull('publish')
                        ->orWhereRaw("publish->>'state' IS NULL")
                        ->orWhereRaw("publish->>'state' <> 'running'");
                })
                // scheduled_at sai junto: a peça deixou de estar agendada, e a tela usava a data
                // antiga para preencher o agendamento ao reabrir o rascunho.
                ->update(['publish' => json_encode($payload), 'scheduled_at' => null]);
            if ($claimed !== 1) {
                abort(409, 'Publicação já em andamento.'); // desfaz também a gravação do id
            }
            Bus::dispatch(new PublishDraftJob($d->id));

            return $claimed;
        });
        if ($claimed === -1) {
            return $repetida();
        }
        // Peça do piloto publicada na hora (inclusive depois de cancelada na Agenda): a rodada já sabe.
        PilotoMotor::aoMudarAgenda($t->id, $d->id);

        return response()->json(['ok' => true, 'async' => true, 'state' => 'running', 'platforms' => array_values($platforms)]);
    }

    /**
     * POST /api/studio/schedule { draftId, scheduledAt, platforms?, profiles?, reddit_subreddit? }
     * → AGENDA a publicação em vez de disparar agora.
     *
     * O estado vive no mesmo `publish` do submit (state='scheduled'), então o anti-duplo-publish
     * e o PublishService continuam valendo sem exceção nova. Só o gatilho muda: em vez de
     * despachar o job, grava o instante e deixa o `publish:due` (worker) despachar na hora.
     */
    public function schedule(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));

        abort_if(($d->publish['state'] ?? null) === 'running', 409, 'Publicação já em andamento.');

        $quando = trim((string) $r->input('scheduledAt', ''));
        try {
            // Sempre em UTC: o UPDATE do query builder grava o Carbon como 'Y-m-d H:i:s' SEM o fuso,
            // e a coluna é lida como UTC. O piloto manda "23:00-03:00", que virava 23:00 UTC = 20:00
            // em Brasília: publicação três horas antes (revisão de 2026-12-13).
            $at = $quando !== '' ? Carbon::parse($quando)->utc() : null;
        } catch (\Throwable $e) {
            $at = null;
        }
        if ($at === null) {
            return response()->json(['ok' => false, 'error' => 'Informe a data e a hora da publicação.'], 422);
        }
        // 60s de folga: o relógio do navegador costuma andar alguns segundos à frente/atrás, e
        // recusar "daqui a 10 segundos" por causa disso seria erro sem causa visível pro cliente.
        if ($at->lt(now()->subMinute())) {
            return response()->json(['ok' => false, 'error' => 'Essa data já passou.'], 422);
        }
        if ($at->gt(now()->addYear())) {
            return response()->json(['ok' => false, 'error' => 'Agende para no máximo um ano à frente.'], 422);
        }

        // Mesma trava de marca do lote (travarAgendaDaMarca): o agendamento individual e o em lote
        // se serializam. Sem ela, o individual podia confirmar depois de o lote reler as peças e
        // antes do UPDATE dele, e o lote passava por cima do que o cliente acabara de agendar.
        // Alvo e texto são relidos DEPOIS da trava, pra valer o que está gravado agora.
        [$claimed, $payload, $erro] = DB::transaction(function () use ($r, $t, $d, $at): array {
            self::travarAgendaDaMarca((int) $t->id);
            $atual = Draft::where('id', $d->id)->where('tenant_id', $t->id)->first();
            if (! $atual) {
                return [0, null, response()->json(['ok' => false, 'error' => 'Rascunho não encontrado.'], 404)];
            }
            [$payload, $erro] = $this->publishTarget($r, $atual, $t, 'scheduled');
            if ($erro !== null) {
                return [0, null, $erro];
            }
            $payload['scheduled_at'] = $at->toIso8601String();
            unset($payload['started_at']); // ainda não começou — started_at é do disparo real

            $payload = PublishService::comFeitosAtuais($atual->id, $payload);
            // Mesmo claim condicional do submit: quem estiver publicando agora não é reagendado.
            $claimed = Draft::where('id', $atual->id)
                ->where('tenant_id', $t->id)
                ->where(function ($q) {
                    $q->whereNull('publish')
                        ->orWhereRaw("publish->>'state' IS NULL")
                        ->orWhereRaw("publish->>'state' <> 'running'");
                })
                ->update(['publish' => json_encode($payload), 'scheduled_at' => $at]);

            return [$claimed, $payload, null];
        });
        if ($erro !== null) {
            return $erro;
        }

        abort_if($claimed !== 1, 409, 'Publicação já em andamento.');
        // Remarcação na Agenda de uma peça do piloto: a rodada passa a ter o horário novo já.
        PilotoMotor::aoMudarAgenda($t->id, $d->id);

        return response()->json([
            'ok' => true, 'state' => 'scheduled',
            'scheduled_at' => $at->toIso8601String(),
            'platforms' => $payload['platforms'],
        ]);
    }

    /**
     * Trava a agenda de uma marca até o fim da transação atual (PostgreSQL: trava consultiva por
     * marca, liberada sozinha no commit ou rollback). Em outro banco não faz nada.
     */
    public static function travarAgendaDaMarca(int $tenantId): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(?, ?)', [self::TRAVA_DA_AGENDA, $tenantId]);
        }
    }

    /** Primeira chave da trava consultiva da agenda (a segunda é o id da marca). */
    public const TRAVA_DA_AGENDA = 7301;

    /** POST /api/studio/unschedule { draftId } → cancela um agendamento que ainda não disparou. */
    public function unschedule(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));

        // Só desmarca o que está agendado: se já virou 'running' o job saiu, e cancelar aqui daria
        // a impressão falsa de ter impedido a publicação.
        // Cancelar o agendamento não pode apagar a memória do que JÁ foi ao ar: sem ela, a
        // próxima publicação repetiria o post nas redes que já o receberam.
        $feitos = PublishService::feitos($d);
        $limpo = Draft::where('id', $d->id)
            ->where('tenant_id', $t->id)
            ->whereRaw("publish->>'state' = 'scheduled'")
            ->update(['publish' => $feitos !== [] ? json_encode(['done' => $feitos]) : null, 'scheduled_at' => null]);

        if ($limpo !== 1) {
            return response()->json(['ok' => false, 'error' => 'Este rascunho não está agendado.'], 409);
        }
        // Peça do piloto cancelada na Agenda: a rodada deixa de esperar por ela (e de travar as novas).
        PilotoMotor::aoMudarAgenda($t->id, $d->id);

        return response()->json(['ok' => true, 'state' => null]);
    }

    /**
     * POST /api/studio/schedule-batch { draftIds[], profileId?, horarios?[], timezone?, platforms?, profiles?, reddit_subreddit? }
     * → 🗓️ distribui um LOTE de peças prontas nos horários fixos do perfil (padrão 12h e 19h).
     *
     * Cada peça vira um agendamento comum (o mesmo `publish.state = scheduled` do /schedule), então
     * o worker reachyn:publish-due, o anti-duplo-publish e o "cancelar agendamento" valem sem
     * exceção. O que é novo é só a escolha do horário (App\Support\AgendaEmLote): uma peça por
     * horário, sem repetir rede num horário já ocupado. Peça que não está pronta, que já está
     * agendada ou que falha na validação do /schedule (ex.: Reddit sem comunidade) é pulada e
     * volta com o motivo — o resto do lote segue.
     */
    public function scheduleBatch(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $ids = array_values(array_unique(array_map('intval', array_filter((array) $r->input('draftIds', []), 'is_numeric'))));
        if ($ids === [] || count($ids) > 30) {
            return response()->json(['ok' => false, 'error' => 'Escolha de 1 a 30 peças para agendar.'], 422);
        }
        $tz = (string) $r->input('timezone', 'America/Sao_Paulo');
        if (! in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $tz = 'America/Sao_Paulo';
        }
        $canal = CanalDoPerfil::de(CanalDoPerfil::perfil($t->id, $r->input('profileId')));
        $horarios = CanalDoPerfil::horarios($r->input('horarios')) ?: $canal['horarios'];

        $drafts = Draft::where('tenant_id', $t->id)->whereIn('id', $ids)->get()->keyBy('id');
        $pulados = [];
        $pecas = [];
        $payloads = [];
        foreach ($ids as $id) {
            $d = $drafts->get($id);
            if (! $d) {
                $pulados[] = ['draftId' => $id, 'motivo' => 'Peça não encontrada.'];

                continue;
            }
            $etapa = Esteira::etapa($d);
            if ($etapa !== Esteira::PRONTO) {
                $pulados[] = ['draftId' => $id, 'keyword' => $d->keyword, 'motivo' => 'Não está pronta para publicar ('.(Esteira::ETAPAS[$etapa] ?? $etapa).').'];

                continue;
            }
            [$payload, $erro] = $this->publishTarget($r, $d, $t, 'scheduled');
            if ($erro !== null) {
                $pulados[] = ['draftId' => $id, 'keyword' => $d->keyword, 'motivo' => (string) ($erro->getData(true)['error'] ?? 'não foi possível agendar')];

                continue;
            }
            unset($payload['started_at']);
            $payloads[$id] = $payload;
            $pecas[] = ['id' => $id, 'redes' => $payload['platforms']];
        }

        // Um lote por vez em cada marca: ler os horários ocupados, distribuir e gravar acontecem
        // dentro de uma transação com trava da marca. Sem isso, dois lotes simultâneos liam os
        // mesmos horários livres e reservavam o mesmo instante para a mesma rede.
        [$agendados, $pulados] = DB::transaction(function () use ($t, $pecas, $payloads, $drafts, $horarios, $tz, $pulados): array {
            self::travarAgendaDaMarca((int) $t->id);
            // A checagem de "pronta" lá em cima foi feita ANTES da trava. Outro lote pode ter
            // agendado a mesma peça nesse meio-tempo; relê agora e pula o que deixou de estar
            // pronto, senão este lote trocaria o horário que o outro já confirmou ao cliente.
            $drafts = Draft::where('tenant_id', $t->id)->whereIn('id', array_column($pecas, 'id'))->get()->keyBy('id');
            $pecas = array_values(array_filter($pecas, function (array $p) use ($drafts, &$pulados): bool {
                $d = $drafts->get($p['id']);
                $etapa = $d ? Esteira::etapa($d) : null;
                if ($etapa === Esteira::PRONTO) {
                    return true;
                }
                $pulados[] = ['draftId' => $p['id'], 'keyword' => $d?->keyword, 'motivo' => $d
                    ? 'Não está mais pronta para publicar ('.(Esteira::ETAPAS[$etapa] ?? $etapa).').'
                    : 'Peça não encontrada.'];

                return false;
            }));
            // Horários já tomados pela marca: a mesma rede não sai duas vezes no mesmo instante.
            $ocupados = Draft::where('tenant_id', $t->id)->whereNotNull('scheduled_at')
                ->whereRaw("publish->>'state' = 'scheduled'")->get(['id', 'scheduled_at', 'publish'])
                ->map(fn (Draft $o) => ['at' => CarbonImmutable::parse($o->scheduled_at), 'redes' => (array) ($o->publish['platforms'] ?? [])])
                ->all();
            $quando = AgendaEmLote::distribuir($pecas, $horarios, CarbonImmutable::now($tz), $ocupados);

            $agendados = [];
            foreach ($pecas as $p) {
                $at = $quando[$p['id']] ?? null;
                $d = $drafts->get($p['id']);
                if ($at === null || ! $d) {
                    $pulados[] = ['draftId' => $p['id'], 'keyword' => $d?->keyword, 'motivo' => 'Sem horário livre nos próximos '.AgendaEmLote::MAX_DIAS.' dias.'];

                    continue;
                }
                $payload = PublishService::comFeitosAtuais($d->id, $payloads[$p['id']] + ['scheduled_at' => $at->toIso8601String()]);
                // O lote só toma a peça que continua SEM estado de publicação. É mais estrito que o
                // claim do /schedule (que deixa reagendar): peça que mudou depois da releitura
                // (agendada por outro caminho, publicando, publicada) não é sobrescrita pelo lote.
                $claimed = Draft::where('id', $d->id)->where('tenant_id', $t->id)
                    ->where(function ($q) {
                        $q->whereNull('publish')->orWhereRaw("publish->>'state' IS NULL");
                    })
                    ->update(['publish' => json_encode($payload), 'scheduled_at' => $at]);
                if ($claimed !== 1) {
                    $pulados[] = ['draftId' => $d->id, 'keyword' => $d->keyword, 'motivo' => 'A peça mudou durante o agendamento (já agendada ou em publicação); nada foi alterado.'];

                    continue;
                }
                $agendados[] = ['draftId' => $d->id, 'keyword' => $d->keyword, 'scheduled_at' => $at->toIso8601String(), 'platforms' => $payload['platforms']];
            }

            return [$agendados, $pulados];
        });

        // Formatos do piloto reagendados em lote: cada rodada afetada sincroniza uma vez.
        PilotoMotor::aoMudarAgendaDe($t->id, array_map(fn ($a) => (int) $a['draftId'], $agendados));
        Audit::log('studio.schedule.batch', ['tenant_id' => $t->id, 'agendados' => count($agendados), 'pulados' => count($pulados)]);

        return response()->json(['ok' => $agendados !== [], 'agendados' => $agendados, 'pulados' => $pulados, 'horarios' => $horarios, 'timezone' => $tz]);
    }

    /** GET /api/studio/publish-status { draftId } → estado do publish assíncrono. */
    public function publishStatus(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));

        return response()->json([
            'ok' => true, 'publish' => $d->publish, 'status' => $d->status,
            'etapa' => Esteira::etapa($d),
            'published_platforms' => PublishService::redesFeitas($d),
            'published_deliveries' => PublishService::entregas($d),
        ]);
    }

    /**
     * GET /api/studio/pipeline?limit=&vazias= → 🧭 ESTEIRA: os rascunhos da marca com a etapa de cada um
     * e o próximo passo.
     *
     * É a lista que faltava: o rascunho corrente vivia só no navegador, então não havia como ver
     * o que está parado em quê nem reabrir uma peça antiga. A etapa é DERIVADA (ver Esteira) —
     * nada novo é gravado, e por isso a tela e o dado não têm como divergir.
     */
    public function pipeline(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $limit = max(1, min(300, (int) $r->query('limit', 150)));

        // 🧹 Arquivadas (botão "Limpar esteira") ficam fora; `?arquivadas=1` mostra SÓ elas.
        $soArquivadas = $r->boolean('arquivadas');
        $arquivadas = Draft::where('tenant_id', $t->id)->whereNotNull('arquivado_em')->count();
        $base = Draft::where('tenant_id', $t->id) // explícito + global scope do trait
            ->when($soArquivadas, fn ($q) => $q->whereNotNull('arquivado_em'), fn ($q) => $q->whereNull('arquivado_em'));
        $todos = (clone $base)->count();

        // 🧹 RASCUNHO VAZIO fica de fora por padrão. Na marca principal eram 328 de 438 — só o
        // tema, sem pesquisa, texto, mídia nem trabalho de estúdio (sobra de "+ Novo" e de
        // fluxos abandonados). Eles enchiam a lista de "Ideia" e empurravam pra fora do limite
        // as peças que têm algo. `?vazias=1` traz tudo; nada é apagado.
        $comAlgo = (clone $base)->where(function ($q) {
            $temJson = fn (string $col) => "coalesce(cast({$col} as text), '') not in ('', '{}', '[]', 'null')";
            $q->whereNotNull('research')->orWhereNotNull('story')->orWhereNotNull('film')
                ->orWhereNotNull('carousel')->orWhereNotNull('publish')
                ->orWhereRaw($temJson('texts'))->orWhereRaw($temJson('media'))
                ->orWhere(fn ($w) => $w->whereNotNull('image_url')->where('image_url', '<>', ''))
                ->orWhere(fn ($w) => $w->whereNotNull('video_url')->where('video_url', '<>', ''));
        });
        $vazias = $todos - (clone $comAlgo)->count();
        $mostrarVazias = $r->boolean('vazias');
        $lista = $mostrarVazias ? $base : $comAlgo;
        $total = $mostrarVazias ? $todos : $todos - $vazias;

        // story/film/carousel são os maiores JSONs do rascunho e a lista só precisa saber se
        // EXISTEM — vai um indicador por coluna, não o conteúdo (ver Esteira::estudio).
        $drafts = $lista->orderByDesc('updated_at')->orderByDesc('id')->limit($limit)
            ->select([
                'id', 'tenant_id', 'keyword', 'research', 'texts', 'media', 'image_url', 'video_url',
                'status', 'publish', 'scheduled_at', 'updated_at',
            ])
            ->selectRaw('(story is not null) as tem_story, (film is not null) as tem_film, (carousel is not null) as tem_carousel')
            ->get();

        $itens = $drafts->map(fn (Draft $d) => Esteira::linha($d))->values();
        $contagem = array_fill_keys(array_keys(Esteira::ETAPAS), 0);
        foreach ($itens as $i) {
            $contagem[$i['etapa']] = ($contagem[$i['etapa']] ?? 0) + 1;
        }

        return response()->json([
            'ok' => true,
            // Etapas NA ORDEM da esteira, com rótulo: a tela não repete esta lista.
            'etapas' => collect(Esteira::ETAPAS)->map(fn ($rotulo, $id) => ['id' => $id, 'rotulo' => $rotulo, 'total' => $contagem[$id]])->values(),
            'itens' => $itens,
            'total' => $total,
            'truncado' => $total > $itens->count(), // há rascunhos mais antigos fora da lista
            'vazias' => $vazias, // rascunhos só com o tema — fora da lista, a menos de ?vazias=1
            'mostrando_vazias' => $mostrarVazias,
            'arquivadas' => $arquivadas,
            'mostrando_arquivadas' => $soArquivadas,
        ]);
    }

    /** Etapas que NÃO saem da esteira no "Limpar tudo": a peça ainda vai (ou está indo) ao ar. */
    private const ESTEIRA_FICA = [Esteira::AGENDADO, Esteira::PUBLICANDO];

    /**
     * POST /api/studio/pipeline/limpar { ids?: int[] } → 🧹 tira peças da esteira (ARQUIVA).
     * Com `ids`: só essas. Sem `ids`: todas, menos agendadas e em publicação. Nada é apagado:
     * a mídia continua na Galeria e /pipeline/restaurar traz de volta.
     */
    public function pipelineLimpar(Request $r): JsonResponse
    {
        $data = $r->validate(['ids' => 'sometimes|array|max:500', 'ids.*' => 'integer']);
        $t = $this->tenant($r);
        $q = Draft::where('tenant_id', $t->id)->whereNull('arquivado_em')
            ->select(['id', 'tenant_id', 'keyword', 'research', 'texts', 'media', 'image_url', 'video_url', 'status', 'publish', 'scheduled_at']);
        if (isset($data['ids'])) {
            $q->whereIn('id', $data['ids']);
        }
        $ids = $q->get()
            ->reject(fn (Draft $d) => in_array(Esteira::etapa($d), self::ESTEIRA_FICA, true))
            ->pluck('id');
        // A etapa foi calculada numa leitura anterior: a gravação repete a condição, para não
        // arquivar uma peça que foi agendada ou começou a publicar nesse meio-tempo.
        $n = $ids->isEmpty() ? 0 : Draft::where('tenant_id', $t->id)->whereIn('id', $ids)->whereNull('arquivado_em')
            ->where(fn ($q) => $q->whereNull('publish->state')->orWhereNotIn('publish->state', ['running', 'scheduled']))
            ->update(['arquivado_em' => now()]);

        return response()->json(['ok' => true, 'arquivadas' => $n]);
    }

    /** POST /api/studio/pipeline/restaurar { ids?: int[] } → volta para a esteira (sem ids: todas). */
    public function pipelineRestaurar(Request $r): JsonResponse
    {
        $data = $r->validate(['ids' => 'sometimes|array|max:500', 'ids.*' => 'integer']);
        $t = $this->tenant($r);
        $n = Draft::where('tenant_id', $t->id)->whereNotNull('arquivado_em')
            ->when(isset($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']))
            ->update(['arquivado_em' => null]);

        return response()->json(['ok' => true, 'restauradas' => $n]);
    }

    /**
     * POST /api/studio/title-score { title, keyword?, draftId? } → 🎯 nota do título (0 a 100).
     * Régua fixa, sem IA e sem custo (ver TituloScore). Sem `keyword`, usa a do rascunho.
     */
    public function titleScore(Request $r): JsonResponse
    {
        $titulo = mb_substr((string) $r->input('title', ''), 0, 300);
        $chave = mb_substr(trim((string) $r->input('keyword', '')), 0, 200);
        if ($chave === '' && $r->filled('draftId')) {
            $chave = (string) $this->draft($r, $r->input('draftId'))->keyword;
        }

        return response()->json(['ok' => true, 'score' => TituloScore::avaliar($titulo, $chave), 'max' => TituloScore::MAX_YOUTUBE]);
    }

    /**
     * Sobe bytes no sistema de mídia (Scality/s3.example.com, mesmo storage do ffmpeg-service).
     * Fallback gracioso pro storage local do console se o Scality estiver indisponível.
     */
    /**
     * AUD-013/014: valida que a URL é http(s) e aponta para o nosso domínio de mídia
     * (MEDIA_S3_PUBLIC_BASE / s3.example.com). Bloqueia file://, IP interno e hosts externos.
     */
    /** ID único de um item de mídia na galeria. Antes era `(int)(microtime*1000)`, que podia
     *  colidir entre requests concorrentes no mesmo milissegundo (o `id` identifica o item pra
     *  excluir/fixar). Agora = timestamp-ms (mantém a ordenabilidade por tempo) + sufixo aleatório. */
    public static function mediaId(): string
    {
        return Draft::mediaId();
    }

    /**
     * Faz a MÍDIA FINAL do rascunho servir também as redes $platforms (união, atômica).
     *
     * Gerar legenda pra uma rede é declarar intenção de publicar nela — e o publish faz INTERSEÇÃO
     * entre as redes marcadas e `media[].platforms`. Um vídeo montado com [youtube,instagram,
     * linkedin] fazia a rede escolhida depois (TikTok, X, Threads…) aparecer no Aprovar com
     * "Nenhuma mídia destinada a esta rede" e ser PULADA no publish, em silêncio. Quem escolhe a
     * rede é o operador; a mídia final é uma só e tem de acompanhar.
     *
     * Não toca em: itens de CENA (`scene` — as intermediárias da história) nem em `platforms` vazio
     * (que já significa "serve todas as redes").
     */
    public static function servirRedesNaMidiaFinal(Draft $d, array $platforms): void
    {
        if ($platforms === []) {
            return;
        }
        // Calcula sobre a galeria relida com trava: quem chama leu o rascunho antes de N chamadas
        // de texto, e gravar a cópia dele apagava a mídia que um job anexou nesse tempo.
        $fresh = Draft::mudar($d->id, function (Draft $x) use ($platforms) {
            $media = $x->media ?? [];
            $mudou = false;
            foreach ($media as $i => $m) {
                if (! is_array($m) || isset($m['scene'])) {
                    continue; // cena intermediária não é o que se publica
                }
                $atual = array_values(array_filter((array) ($m['platforms'] ?? []), 'is_string'));
                if ($atual === []) {
                    continue; // já serve todas
                }
                $novo = array_values(array_unique(array_merge($atual, $platforms)));
                if (count($novo) !== count($atual)) {
                    $media[$i]['platforms'] = $novo;
                    $mudou = true;
                }
            }

            return $mudou ? ['media' => $media] : null;
        });
        if ($fresh) {
            $d->setRawAttributes($fresh->getAttributes(), true);
        }
    }

    /** Anexa um item de imagem à galeria do rascunho de forma ATÔMICA (transação + lock), e —
     *  quando $storyIndex é informado — grava o image_url na cena correspondente no mesmo passo.
     *  O lock evita lost-update do array JSON quando várias cenas geram imagem em paralelo. */
    private function attachImageLocked(int $draftId, array $item, ?int $storyIndex): array
    {
        return DB::transaction(function () use ($draftId, $item, $storyIndex) {
            $d = Draft::lockForUpdate()->find($draftId);
            if (! $d) {
                return [$item];
            }
            $media = array_merge($d->media ?? [], [$item]);
            $upd = ['media' => $media];
            if ($storyIndex !== null) {
                $story = is_array($d->story) ? $d->story : [];
                $scenes = $story['scenes'] ?? [];
                if (isset($scenes[$storyIndex])) {
                    $scenes[$storyIndex]['image_url'] = (string) $item['url'];
                    $story['scenes'] = $scenes;
                    $upd['story'] = $story;
                }
            }
            $d->update($upd);

            return $media;
        });
    }

    public static function isOwnMediaUrl(?string $url): bool
    {
        $url = trim((string) $url);
        if ($url === '') {
            return false;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        $allowed = ['s3.example.com'];
        if ($base = parse_url((string) config('filesystems.disks.media.url'), PHP_URL_HOST)) {
            $allowed[] = strtolower((string) $base);
        }

        foreach (array_unique(array_filter($allowed)) as $h) {
            if ($host === $h) {
                return true;
            }
        }

        return false;
    }

    /** Versão "normalizadora" de isOwnMediaUrl: devolve a URL (corrigida pro host ATUAL do bucket
     *  se vier com host velho — o storage já passou por proxy efêmero/nomeado/localhost) ou null
     *  se não for mídia nossa. Usada onde a URL vai ser reusada como referência (inpaint, refino,
     *  frame-to-base), não só validada. */
    public static function ownMediaUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (self::isOwnMediaUrl($url)) {
            return $url;
        }
        $base = rtrim((string) config('filesystems.disks.media.url'), '/');
        if ($base === '') {
            return null;
        }
        $prefixo = (string) parse_url($base, PHP_URL_PATH);   // ex.: /public
        $caminho = (string) parse_url($url, PHP_URL_PATH);
        if ($prefixo === '' || ! str_starts_with($caminho, $prefixo)) {
            return null;
        }

        return $base.substr($caminho, strlen($prefixo));
    }

    /** Sanitiza a FICHA DE CENA (spec — S1): allowlist de 4 chaves (shot/movement/light/emotion),
     *  strings curtas. Vindo do usuário (autosave) → não confia em chave/tamanho. Vazio = null (a
     *  geração/edição trata spec nulo como "sem ficha", retrocompatível). Estático: reusado no Filme. */
    public static function sanitizeSceneSpec($spec): ?array
    {
        if (! is_array($spec)) {
            return null;
        }
        $out = [];
        foreach (['shot', 'movement', 'light'] as $k) {
            if (($v = trim((string) ($spec[$k] ?? ''))) !== '') {
                $out[$k] = mb_substr($v, 0, 40); // keys do vocabulário (o engine ignora fora da lista)
            }
        }
        if (($e = trim((string) ($spec['emotion'] ?? ''))) !== '') {
            $out['emotion'] = mb_substr($e, 0, 120); // texto curto livre (direção de ator)
        }

        return $out === [] ? null : $out;
    }

    /** RBK-003/PUB-002: host é YouTube (clip/thumbnail aceitam ingest via yt-dlp). */
    public static function isYouTubeUrl(?string $url): bool
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        $host = (string) preg_replace('/^www\./', '', $host);

        return in_array($host, ['youtube.com', 'm.youtube.com', 'youtu.be'], true);
    }

    public static function storeMedia(string $contents, string $ext, string $kind): string
    {
        // AUD-006: nunca produzir extensão/Content-Type executável (svg/html/xml…).
        $ext = strtolower(trim($ext, '. '));
        // glb/fbx: malha 3D (binária, não executa no navegador). Sem elas o .glb animado da aba
        // Animação era guardado como .jpg e o programa de animação recusava o arquivo (2026-12-11).
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov', 'm4a', 'mp3', 'glb', 'fbx'];
        if (! in_array($ext, $allowed, true)) {
            $ext = in_array($kind, ['video', 'dub'], true) ? 'mp4' : 'jpg';
        }
        $name = "reachyn/uploads/{$kind}_".(int) (microtime(true) * 1000).'-'.bin2hex(random_bytes(3)).".{$ext}";
        try {
            Storage::disk('media')->put($name, $contents, 'public');

            return Storage::disk('media')->url($name);
        } catch (\Throwable $e) {
            // Fallback same-origin (app.example.com/storage): força download em vez de
            // render inline, p/ que um arquivo malicioso não execute na origem do app.
            $local = 'uploads/'.basename($name);
            Storage::disk('public')->put($local, $contents, [
                'ContentDisposition' => 'attachment; filename="'.basename($name).'"',
            ]);

            return rtrim((string) config('app.url'), '/').'/storage/'.$local;
        }
    }

    /**
     * AUD-024: salva um upload por STREAM (sem file_get_contents do arquivo inteiro),
     * usando o handle do arquivo temporário. Mesma allowlist de extensão do storeMedia.
     */
    public static function storeUploadedFile(UploadedFile $file, string $ext, string $kind): string
    {
        $ext = strtolower(trim($ext, '. '));
        // glb/fbx: malha 3D (binária, não executa no navegador). Sem elas o .glb animado da aba
        // Animação era guardado como .jpg e o programa de animação recusava o arquivo (2026-12-11).
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov', 'm4a', 'mp3', 'glb', 'fbx'];
        if (! in_array($ext, $allowed, true)) {
            $ext = in_array($kind, ['video', 'dub'], true) ? 'mp4' : 'jpg';
        }
        // 🧭 FOTO DE CELULAR DEITADA: JPEGs de câmera trazem a rotação só no EXIF (orientation).
        // O browser aplica na exibição, mas o modelo i2i recebe os pixels CRUS (deitados) → model
        // sheet/base saíam distorcidos e "de lado". Normaliza a orientação (assa a rotação nos pixels
        // e descarta o EXIF) ANTES de subir. Best-effort: qualquer falha cai no arquivo original.
        if (in_array($kind, ['image'], true) && in_array($ext, ['jpg', 'jpeg'], true)) {
            if ($rotated = self::normalizeImageOrientation($file->getRealPath())) {
                $name = "reachyn/uploads/{$kind}_".(int) (microtime(true) * 1000).'-'.bin2hex(random_bytes(3)).'.jpg';
                try {
                    Storage::disk('media')->put($name, file_get_contents($rotated), 'public');
                    @unlink($rotated);

                    return Storage::disk('media')->url($name);
                } catch (\Throwable $e) {
                    @unlink($rotated); // cai no fluxo padrão abaixo
                }
            }
        }
        $name = "reachyn/uploads/{$kind}_".(int) (microtime(true) * 1000).'-'.bin2hex(random_bytes(3)).".{$ext}";
        try {
            // putFileAs transmite o arquivo em stream para o disco de mídia (Scality/S3).
            Storage::disk('media')->putFileAs(dirname($name), $file, basename($name), 'public');

            return Storage::disk('media')->url($name);
        } catch (\Throwable $e) {
            // Fallback same-origin: força download (attachment) p/ não renderizar inline.
            $local = 'uploads/'.basename($name);
            $stream = fopen($file->getRealPath(), 'rb');
            Storage::disk('public')->put($local, $stream, [
                'ContentDisposition' => 'attachment; filename="'.basename($name).'"',
            ]);
            if (is_resource($stream)) {
                fclose($stream);
            }

            return rtrim((string) config('app.url'), '/').'/storage/'.$local;
        }
    }

    /**
     * Baixa uma imagem do NOSSO storage, REDUZ (lado maior ≤ $maxDim) e re-sobe; devolve a URL nova.
     * Usado antes de pós-processadores que engasgam com imagem gigante (recraft remove-bg falha em
     * foto de celular 4000px). Sem redução necessária / GD ausente / falha → devolve a URL original.
     */
    public static function downscaledImageUrl(string $url, int $maxDim = 1536): string
    {
        if (! function_exists('imagecreatefromstring') || ! self::isOwnMediaUrl($url)) {
            return $url;
        }
        try {
            $raw = @file_get_contents($url);
            if ($raw === false) {
                return $url;
            }
            $img = @imagecreatefromstring($raw);
            if (! $img) {
                return $url;
            }
            $w = imagesx($img);
            $h = imagesy($img);
            if (max($w, $h) <= $maxDim) {
                imagedestroy($img);

                return $url; // já é pequena o bastante
            }
            $scale = $maxDim / max($w, $h);
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $resized = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($img);
            $tmp = tempnam(sys_get_temp_dir(), 'dsc').'.jpg';
            imagejpeg($resized, $tmp, 92);
            imagedestroy($resized);
            $name = 'reachyn/uploads/image_'.(int) (microtime(true) * 1000).'-'.bin2hex(random_bytes(3)).'.jpg';
            Storage::disk('media')->put($name, file_get_contents($tmp), 'public');
            @unlink($tmp);

            return Storage::disk('media')->url($name);
        } catch (\Throwable $e) {
            return $url;
        }
    }

    /**
     * Data URL (JPEG) REDUZIDO p/ a IA de VISION — lado maior ≤ $maxDim, orientação EXIF aplicada.
     * O engine tem teto de 1MB por request: mandar a foto full-res (2-3MB → base64 ~4MB) dava 400
     * e o personagem ficava SEM lock. 1024px é de sobra pra descrever o personagem. Retorna a
     * string 'data:image/jpeg;base64,...' ou null (sem gd / decode falho → o chamador cai no cru).
     */
    public static function visionDataUrl(string $path, int $maxDim = 1024): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        try {
            $raw = @file_get_contents($path);
            if ($raw === false) {
                return null;
            }
            $img = @imagecreatefromstring($raw);
            if (! $img) {
                return null;
            }
            // orientação EXIF (só JPEG a carrega) — a vision precisa da imagem EM PÉ.
            if (function_exists('exif_read_data')) {
                $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
                if (in_array($o, [2, 4, 5, 7], true)) {
                    imageflip($img, IMG_FLIP_HORIZONTAL);
                }
                $angle = match ($o) {
                    3, 4 => 180, 5, 6 => -90, 7, 8 => 90, default => 0
                };
                if ($angle !== 0) {
                    $img = imagerotate($img, $angle, 0);
                }
            }
            $w = imagesx($img);
            $h = imagesy($img);
            $scale = min(1, $maxDim / max($w, $h));
            if ($scale < 1) {
                $nw = max(1, (int) round($w * $scale));
                $nh = max(1, (int) round($h * $scale));
                $resized = imagecreatetruecolor($nw, $nh);
                imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($img);
                $img = $resized;
            }
            ob_start();
            imagejpeg($img, null, 85);
            $jpeg = (string) ob_get_clean();
            imagedestroy($img);

            return $jpeg !== '' ? 'data:image/jpeg;base64,'.base64_encode($jpeg) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Assa a rotação EXIF nos pixels e devolve o caminho de um JPEG temporário UPRIGHT — ou null
     * se não há rotação a fazer (orientation 1/ausente), se falta gd/exif, ou se algo falha.
     * Nunca lança: o chamador cai no arquivo original.
     */
    private static function normalizeImageOrientation(string $path): ?string
    {
        if (! function_exists('exif_read_data') || ! function_exists('imagecreatefromjpeg')) {
            return null;
        }
        try {
            $exif = @exif_read_data($path);
            $orientation = (int) ($exif['Orientation'] ?? 1);
            if ($orientation <= 1) {
                return null; // já está em pé
            }
            $img = @imagecreatefromjpeg($path);
            if (! $img) {
                return null;
            }
            // Espelhamentos (2/4/5/7) + rotações. Cobre os 8 casos do EXIF.
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imageflip($img, IMG_FLIP_HORIZONTAL);
            }
            $angle = match ($orientation) {
                3, 4 => 180,
                5, 6 => -90,
                7, 8 => 90,
                default => 0,
            };
            if ($angle !== 0) {
                $img = imagerotate($img, $angle, 0);
            }
            $tmp = tempnam(sys_get_temp_dir(), 'ori').'.jpg';
            imagejpeg($img, $tmp, 92); // re-encoda SEM o bloco EXIF → orientação neutra
            imagedestroy($img);

            return is_file($tmp) ? $tmp : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function attach(Draft $d, string $kind, ?string $url, array $extra = []): array
    {
        if (! $url) {
            return $d->media ?? [];
        }
        $item = array_merge(['id' => self::mediaId(), 'kind' => $kind, 'url' => $url], $extra);
        // Sobre a galeria atual: quem chama costuma ter esperado uma chamada lenta (Veo, corte,
        // upload) com o rascunho lido antes, e um job pode ter anexado algo nesse tempo.
        $media = Draft::anexarMidia($d->id, $item);
        $d->setRawAttributes(array_merge($d->getAttributes(), ['media' => json_encode($media)]), true);

        return $media;
    }

    /** POST /api/studio/veo { draftId } → vídeo premium (Veo). */
    public function veo(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        // Sem rascunho ativo o Veo não tem keyword/contexto pra gerar — erro amigável (não 500).
        $draftId = $r->input('draftId');
        if (! $draftId) {
            return response()->json(['ok' => false, 'error' => 'Selecione ou crie um rascunho antes de gerar o Vídeo Premium.'], 422);
        }
        $d = $this->draft($r, $draftId);
        // Mesmo motor do premium da Mídia: o modelo premium ATIVO do catálogo. Sem ele, recusa
        // antes de cobrar (o Veo 3.1 preview saiu do ar em 22/10/2026).
        $vm = GenModel::premiumVideo($t->plan);
        if (! $vm) {
            return response()->json(['ok' => false, 'error' => 'O vídeo premium está indisponível no momento.'], 422);
        }
        $weight = $this->usage->weightFor('veo');
        // RESERVE-THEN-CONSUME (AUD-002), cobrando o preço do modelo (clipe padrão de 5 s).
        $q = GenPayload::quality($vm, null);
        $cost = $q['p5'] ?? $vm->cost_credits;
        if (! $this->usage->tryConsume($t, 'veo', $weight, $cost)) {
            return response()->json(['ok' => false, 'error' => 'Vídeo premium não está incluído no seu plano.'], 402);
        }
        $debitoVeo = $this->usage->ultimoDebito();
        $brief = $d->research['summary'] ?? $d->research['brief'] ?? '';
        $style = (string) $r->input('style', 'cinematografico');
        // idioma do vídeo: só 'pt-BR' ou 'en-US'; valor inválido/ausente → default 'pt-BR'.
        $lang = (string) $r->input('lang');
        if (! in_array($lang, ['pt-BR', 'en-US'], true)) {
            $lang = 'pt-BR';
        }
        $url = $this->engine()->post('/v1/veo', [
            'keyword' => $d->keyword, 'brief' => $brief, 'style' => $style, 'lang' => $lang,
            'model' => (string) $vm->provider_model_id, 'duration' => 5,
        ])->json('url');
        if (! $url) {
            $this->usage->refund($t, 'veo', $weight, $cost, $debitoVeo);

            return response()->json(['ok' => false, 'error' => 'geração não retornou URL'], 502);
        }

        return response()->json(['ok' => true, 'draftId' => $d->id, 'message' => 'Vídeo premium gerado.', 'media' => $this->attach($d, 'video', $url, ['style' => $style])]);
    }

    /** POST /api/studio/thumbnail { draftId, videoUrl } → thumbnail do vídeo. */
    public function thumbnail(Request $r): JsonResponse
    {
        $d = $this->draft($r, $r->input('draftId'));
        $videoUrl = (string) $r->input('videoUrl');
        // RBK-003: defesa-em-profundidade SSRF — só mídia própria ou YouTube.
        if (! self::isOwnMediaUrl($videoUrl) && ! self::isYouTubeUrl($videoUrl)) {
            return response()->json(['ok' => false, 'error' => 'URL de vídeo não permitida.'], 422);
        }
        $cores = $r->boolean('estilo_do_canal')
            ? CanalDoPerfil::coresDaCapa(CanalDoPerfil::perfil((int) $d->tenant_id, $r->input('profileId'))) : [];
        $url = $this->engine()->post('/v1/thumbnail', ['videoUrl' => $videoUrl, 'title' => $d->keyword] + ($cores !== [] ? ['cores' => $cores] : []))->json('url');
        if (! $url) {
            return response()->json(['ok' => false, 'error' => 'geração não retornou URL'], 502);
        }

        return response()->json(['ok' => true, 'media' => $this->attach($d, 'image', $url)]);
    }

    /** POST /api/studio/clip { draftId, videoUrl, n } → corta vídeo longo em N shorts (engine). */
    public function clip(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        // Aba Cortes (2026-12-05): sem post aberto, os shorts vão pra um rascunho próprio (galeria).
        $d = $r->input('draftId')
            ? $this->draft($r, $r->input('draftId'))
            : Draft::create(['tenant_id' => $this->tenant($r)->id, 'keyword' => 'cortes']);
        $videoUrl = (string) $r->input('videoUrl');
        if ($videoUrl === '') {
            return response()->json(['ok' => false, 'error' => 'informe a URL do vídeo longo'], 400);
        }
        // RBK-003: aceita mídia própria OU YouTube (ingest); bloqueia URL arbitrária (SSRF).
        if (! self::isOwnMediaUrl($videoUrl) && ! self::isYouTubeUrl($videoUrl)) {
            return response()->json(['ok' => false, 'error' => 'URL de vídeo não permitida (use um vídeo seu ou um link do YouTube).'], 422);
        }
        $n = max(1, min(5, (int) $r->input('n', 3)));
        // clip gera N vídeos → reserva N×peso(video) DE UMA VEZ (AUD-002). O que não for
        // gerado é estornado no fim, então o cliente nunca paga por clip que falhou.
        $unit = $this->usage->weightFor('video');
        if (! $this->usage->tryConsume($t, 'video', $n * $unit)) {
            return response()->json(['ok' => false, 'error' => 'Clipar vídeo não está incluído no seu plano (ou saldo insuficiente para a quantidade pedida).'], 402);
        }
        $debitoClip = $this->usage->ultimoDebito();
        $res = $this->engine()->post('/v1/clip', ['videoUrl' => $videoUrl, 'n' => $n]);
        $clips = $res->successful() ? ($res->json() ?? []) : [];
        if (! is_array($clips) || ! array_is_list($clips)) {
            $clips = [];
        }

        $novos = [];
        foreach ($clips as $c) {
            if (($c['ok'] ?? false) && ! empty($c['url'])) {
                $novos[] = ['id' => self::mediaId(), 'kind' => 'video', 'url' => $c['url']];
            }
        }
        $added = count($novos);
        // Sobre a galeria atual, não a lida antes do corte.
        $media = $added > 0 ? Draft::anexarMidia($d->id, ...$novos) : ($d->media ?? []);
        // Estorna a parte reservada que não virou clip ($n - $added).
        $notGenerated = $n - $added;
        if ($notGenerated > 0) {
            $this->usage->refund($t, 'video', $notGenerated * $unit, null, $debitoClip);
        }

        if ($added === 0) {
            // Nada saiu: dizer o motivo em vez de "0 short(s) gerado(s)" e a tela esperando à toa.
            $motivo = mb_strtolower((string) ($res->json('error') ?? ''));
            $erro = str_contains($motivo, 'transcri')
                ? 'Não encontramos fala neste vídeo. Os cortes são escolhidos pelo que é dito: use um vídeo com alguém falando.'
                : 'Não foi possível cortar este vídeo. Nada foi cobrado.';

            return response()->json(['ok' => false, 'error' => $erro, 'draftId' => $d->id], 422);
        }

        return response()->json(['ok' => true, 'message' => "{$added} short(s) gerado(s).", 'media' => $media, 'draftId' => $d->id]);
    }

    /** POST /api/studio/upload (multipart: file, draftId?, kind) → salva no storage e acumula. */
    public function upload(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        // AUD-006: allowlist de mídia real (sem svg/html/xml).
        // AUD-024 (DoS): limites de tamanho POR TIPO, bem abaixo dos 200MB anteriores —
        // imagem 10MB, áudio 50MB, vídeo 100MB. Reduz superfície de exaustão de memória/disco.
        // Tipo fechado: o valor entra no nome do arquivo gravado, não pode ser texto livre do cliente.
        $kind = (string) $r->input('kind', 'image');
        if (! in_array($kind, ['image', 'video', 'audio'], true)) {
            $kind = 'image';
        }
        $rules = match ($kind) {
            'video' => 'required|file|mimes:mp4,mov|max:102400',          // 100MB
            'audio' => 'required|file|mimes:m4a,mp3|max:51200',           // 50MB
            default => 'required|file|mimes:jpg,jpeg,png,webp,gif|max:10240', // 10MB
        };
        $r->validate(['file' => $rules]);
        $file = $r->file('file');
        if (! $file) {
            return response()->json(['ok' => false, 'error' => 'sem arquivo'], 400);
        }
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'upload']);

        // Deriva a extensão do MIME real (nunca confia no nome/extensão do cliente).
        $ext = strtolower((string) ($file->guessExtension() ?: ($kind === 'video' ? 'mp4' : 'jpg')));
        // AUD-024: streaming via Storage::putFileAs — não carrega o arquivo inteiro em memória.
        $url = self::storeUploadedFile($file, $ext, $kind);

        // Arquivo que chega pronto: mede (tamanho, duração, peso) e marca a origem — o motor não
        // existe aqui, e a galeria mostra "enviado" no lugar em vez de ficar sem nada.
        $ficha = ['origin' => 'upload'] + Draft::medidas($kind, $url);
        // Quem envia pode dizer que modelo gerou (ex.: o comfy-galeria, que traz as saídas do
        // ComfyUI: "z_image_turbo_bf16 (servidor remoto)"). É só rótulo de galeria: texto curto,
        // sem tag nem caractere de controle; vazio = segue aparecendo como "enviado".
        $modelo = trim((string) preg_replace('/[\x00-\x1F\x7F<>]/u', '', (string) $r->input('model', '')));
        if ($modelo !== '') {
            $ficha['model'] = mb_substr($modelo, 0, 80);
        }

        return response()->json(['ok' => true, 'draftId' => $d->id, 'media' => $this->attach($d, $kind, $url, $ficha)]);
    }

    /**
     * POST /api/studio/adopt { url, kind?, draftId? } — anexa ao rascunho uma mídia que JÁ está no
     * nosso storage (escolhida da galeria), sem passar bytes pelo navegador.
     *
     * 🐛 O que isto substitui: a tela de publicar baixava a mídia com `fetch()` e a reenviava como
     * upload. Só que o storage não devolve `Access-Control-Allow-Origin`, então o navegador
     * bloqueava a leitura cross-origin e o usuário via "Não foi possível carregar essa mídia da
     * galeria" — para QUALQUER item, imagem ou vídeo (relato 2026-08-04). Liberar CORS resolveria o
     * sintoma; o desperdício continuaria: baixar 5 MB e subir os mesmos 5 MB de volta pra um
     * arquivo que já é nosso.
     *
     * Anti-SSRF: `ownMediaUrl` já normaliza e recusa o que não for do nosso domínio de mídia — é a
     * MESMA trava usada nas referências de geração. URL de fora simplesmente não entra.
     */
    public function adopt(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $url = self::ownMediaUrl((string) $r->input('url'));
        if ($url === null) {
            return response()->json(['ok' => false, 'error' => 'Escolha uma mídia da sua galeria.'], 422);
        }
        // O tipo vem do cliente mas é conferido contra a EXTENSÃO real da URL: o que decide o
        // caminho de publicação é isto, e um mp4 rotulado como "image" quebraria a peça lá na frente.
        $ext = strtolower((string) pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
        $kind = match (true) {
            in_array($ext, ['mp4', 'mov', 'webm', 'm4v'], true) => 'video',
            in_array($ext, ['mp3', 'm4a', 'wav'], true) => 'audio',
            default => 'image',
        };
        $draftId = $r->input('draftId');
        $d = $draftId ? $this->draft($r, $draftId) : Draft::create(['tenant_id' => $t->id, 'keyword' => 'galeria']);

        // A cópia adotada leva a ficha do original (motor, medidas, origem): é a MESMA mídia, e
        // sem isto ela aparecia na galeria como um item sem dados ao lado do original completo.
        $ficha = array_intersect_key(Draft::itemPorUrl((int) $t->id, $url) ?? [], array_flip(
            ['model', 'model_slug', 'image_model', 'style', 'origin', 'w', 'h', 'bytes', 'dur', 'fps']));
        if (! isset($ficha['w']) && ! isset($ficha['bytes'])) {
            $ficha += Draft::medidas($kind, $url);
        }

        return response()->json(['ok' => true, 'draftId' => $d->id, 'kind' => $kind, 'media' => $this->attach($d, $kind, $url, $ficha)]);
    }

    /**
     * POST /api/studio/voice-clone (multipart: file, provider?) → { ok, voice_id, provider, pendente? }
     *
     * 🎙️ CLONA A VOZ a partir de um áudio enviado ou gravado na tela. `provider`:
     *  - `elevenlabs` (padrão): clonagem instantânea; a voz vira a voz padrão da conta (`voice_id`).
     *  - `heygen`: clonagem instantânea da HeyGen Voice (só do operador, como todo o provedor); a voz
     *    fica em `heygen_voice_id` e aparece no topo da lista dos modelos HeyGen Voice. A HeyGen
     *    prepara a voz em segundo plano: se não ficar pronta em ~1 min, volta `pendente: true`.
     */
    public function voiceClone(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        // AUD-024 (DoS) + AUD-006: amostra de voz = áudio real, máx 50MB (antes: sem limite).
        $r->validate([
            'file' => 'required|file|mimes:m4a,mp3,wav,ogg|max:51200',
            'provider' => 'nullable|string|in:elevenlabs,heygen',
        ]);
        $file = $r->file('file');
        if (! $file) {
            return response()->json(['ok' => false, 'error' => 'envie um arquivo de áudio (amostra da voz)'], 400);
        }
        if ($r->input('provider') === 'heygen') {
            return $this->clonarNaHeygen($r, $t, $file);
        }
        $key = (string) config('services.elevenlabs.key');
        if ($key === '') {
            return response()->json(['ok' => false, 'error' => 'Clonagem de voz indisponível no momento.'], 502);
        }

        $res = Http::withHeaders(['xi-api-key' => $key])->timeout(120)
            ->attach('files', file_get_contents($file->getRealPath()), $file->getClientOriginalName() ?: 'sample.mp3')
            ->post('https://api.elevenlabs.io/v1/voices/add', [
                'name' => "reachyn-{$t->id}-".time(),
                'description' => 'Voz do cliente (Reachyn)',
            ]);
        if (! $res->successful() || ! $res->json('voice_id')) {
            return response()->json(['ok' => false, 'error' => 'falha ao clonar a voz'], 502);
        }
        $voiceId = $res->json('voice_id');
        $t->update(['voice_id' => $voiceId]);

        // AUD-005: auditoria de consumo premium (sem expor a chave/áudio).
        Audit::log('studio.voice_clone', ['tenant_id' => $t->id, 'voice_id' => $voiceId]);

        return response()->json(['ok' => true, 'voice_id' => $voiceId, 'provider' => 'elevenlabs']);
    }

    /** Quanto esperar (em segundos) a HeyGen aprontar a voz antes de devolver `pendente`. */
    private const HEYGEN_CLONE_ESPERA = 60;

    /**
     * Clonagem instantânea na HeyGen (doc oficial lida em 2026-12-12:
     * developers.heygen.com/docs/voices/heygen-voice-instant-clone). POST /v3/models/audio/voices
     * { mode: instant, name, audio: [{ type: base64, media_type, data }] } → 202 com `voice_id`;
     * depois GET /v3/models/audio/voices/{id} até `status` ACTIVE ou FAILED. Em base64 só entra MP3
     * ou WAV, até 16 MB.
     */
    private function clonarNaHeygen(Request $r, Tenant $t, UploadedFile $file): JsonResponse
    {
        if (! $r->user()->isOperator()) {
            return response()->json(['ok' => false, 'error' => 'A clonagem na HeyGen não está disponível nesta conta.'], 403);
        }
        $key = (string) config('services.heygen.key');
        if ($key === '') {
            return response()->json(['ok' => false, 'error' => 'Clonagem de voz indisponível no momento.'], 502);
        }
        $ext = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension()));
        $tipo = ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav'][$ext] ?? null;
        if ($tipo === null) {
            return response()->json(['ok' => false, 'error' => 'Para clonar na HeyGen, envie MP3 ou WAV (ou grave aqui na tela).'], 422);
        }
        if ($file->getSize() > 16 * 1024 * 1024) {
            return response()->json(['ok' => false, 'error' => 'Áudio grande demais para a HeyGen (máximo de 16 MB). Um minuto de fala clara basta.'], 422);
        }

        $api = fn () => Http::withHeaders(['x-api-key' => $key])->acceptJson();
        $res = $api()->timeout(120)->post('https://api.heygen.com/v3/models/audio/voices', [
            'mode' => 'instant',
            'name' => "reachyn-{$t->id}-".time(),
            'audio' => [['type' => 'base64', 'media_type' => $tipo, 'data' => base64_encode((string) file_get_contents($file->getRealPath()))]],
        ]);
        $voiceId = trim((string) ($res->json('data.voice_id') ?? $res->json('voice_id') ?? ''));
        if (! $res->successful() || ! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $voiceId)) {
            Log::warning('heygen.voice_clone.falhou', ['tenant_id' => $t->id, 'status' => $res->status(), 'erro' => mb_substr((string) $res->body(), 0, 300)]);
            $msg = $res->status() === 403 ? 'A conta da HeyGen não tem clonagem de voz liberada.' : 'falha ao clonar a voz na HeyGen';

            return response()->json(['ok' => false, 'error' => $msg], 502);
        }

        // A voz é preparada em segundo plano; a tela espera um pouco por ela.
        $status = 'PENDING';
        $ate = time() + self::HEYGEN_CLONE_ESPERA;
        do {
            $s = $api()->timeout(20)->get("https://api.heygen.com/v3/models/audio/voices/{$voiceId}");
            $status = strtoupper((string) ($s->json('data.status') ?? $s->json('status') ?? 'PENDING'));
            if ($status === 'ACTIVE' || $status === 'FAILED') {
                break;
            }
            if (app()->runningUnitTests()) {
                break;
            }
            sleep(3);
        } while (time() < $ate);
        if ($status === 'FAILED') {
            $motivo = strtoupper((string) ($s->json('data.failure_reason') ?? $s->json('failure_reason') ?? ''));

            return response()->json(['ok' => false, 'error' => $motivo === 'INVALID_AUDIO'
                ? 'A HeyGen não aceitou o áudio. Grave de novo, em lugar silencioso, cerca de um minuto de fala.'
                : 'A HeyGen não conseguiu clonar esta voz. Tente com outra gravação.'], 502);
        }
        $t->update(['heygen_voice_id' => $voiceId]);
        Audit::log('studio.voice_clone', ['tenant_id' => $t->id, 'voice_id' => $voiceId, 'provider' => 'heygen']);

        return response()->json(['ok' => true, 'voice_id' => $voiceId, 'provider' => 'heygen', 'pendente' => $status !== 'ACTIVE']);
    }

    /** POST /api/studio/dub { draftId, videoUrl, lang } → dubla o vídeo (assíncrono).
     *  Sem gate de plano (2026-07-12: custo é por crédito — fala pra todos). */
    public function dub(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $r->input('draftId'));
        $videoUrl = (string) $r->input('videoUrl');
        $lang = (string) $r->input('lang');
        if ($videoUrl === '' || ! in_array($lang, ['en', 'es', 'fr', 'de', 'it', 'pt'], true)) {
            return response()->json(['ok' => false, 'error' => 'vídeo e idioma válido obrigatórios'], 400);
        }
        // AUD-014: só aceita URL http(s) do nosso domínio de mídia (anti-SSRF de 2ª ordem).
        if (! self::isOwnMediaUrl($videoUrl)) {
            return response()->json(['ok' => false, 'error' => 'URL de vídeo inválida'], 422);
        }

        DubVideo::dispatch($d->id, $videoUrl, $lang);

        // AUD-005: auditoria de consumo premium (dublagem).
        Audit::log('studio.dub', ['tenant_id' => $t->id, 'draft_id' => $d->id, 'lang' => $lang]);

        return response()->json(['ok' => true, 'status' => 'gerando', 'message' => 'Dublando para '.strtoupper($lang).' (~5-15 min). A versão aparece na galeria.']);
    }

    /**
     * GET /api/media/list → galeria de mídia do tenant logado.
     *
     * Isolamento multi-tenant: a query filtra por tenant_id explícito (defesa em
     * profundidade) E o trait BelongsToTenant do Draft já aplica um global scope por
     * tenant. O cliente logado NUNCA vê mídia de outro tenant — o filtro é 100% no
     * banco (tenant_id), pois o path no S3 não carrega o tenant.
     */
    public function mediaList(Request $r): JsonResponse
    {
        $t = $this->tenant($r);

        $drafts = Draft::where('tenant_id', $t->id) // explícito + global scope do trait
            ->whereNotNull('media')
            ->orderByDesc('updated_at')
            ->get();

        // Achata o array `media` de cada rascunho, anexando origem (draft_id/keyword/data).
        $items = $drafts->flatMap(function (Draft $d) {
            return collect($d->media ?? [])->map(fn (array $m) => [
                'id' => ($m['id'] ?? '') !== '' ? (string) $m['id'] : 'url:'.md5((string) ($m['url'] ?? '')),
                'kind' => (string) ($m['kind'] ?? ''),
                'url' => (string) ($m['url'] ?? ''),
                'style' => $m['style'] ?? null,
                // cena N de uma história = peça INTERMEDIÁRIA (clipe/imagem/narração de 5s, muda). A
                // galeria usa isso p/ NÃO confundir com a história FINAL (vídeo grande montado, com áudio).
                'scene' => $m['scene'] ?? null,
                // Ficha técnica: motor que gerou + dimensões. Itens antigos não têm (só passou a
                // ser gravado em 2026-07-20) — o front trata a ausência, não inventa valor.
                'model' => $m['model'] ?? null,
                // Filme montado: o `model` acima é o dos CLIPES; este é o dos quadros das cenas.
                'image_model' => $m['image_model'] ?? null,
                // 'upload' = arquivo enviado pronto (não tem motor nosso pra mostrar).
                'origin' => $m['origin'] ?? null,
                'w' => $m['w'] ?? null,
                'h' => $m['h'] ?? null,
                'bytes' => $m['bytes'] ?? null,
                'dur' => $m['dur'] ?? null,
                'fps' => $m['fps'] ?? null,
                // Acabamento que não terminou (GenerateVideoJob): a original está salva; a Galeria avisa.
                'pendente' => $m['pendente'] ?? null,
                'aviso' => $m['aviso'] ?? null,
                // Há um "refazer acabamento" na fila/rodando (a tela retoma o andamento ao recarregar).
                'refazendo' => ! empty($m['pendente']) && ! empty($m['id']) && RefazerAcabamentoJob::emAndamento($d->id, (string) $m['id']),
                'draft_id' => $d->id,
                'keyword' => $d->keyword,
                'date' => (string) $d->updated_at,
            ]);
        })->values();

        return response()->json(['ok' => true, 'items' => $items]);
    }

    /**
     * 🩹 INPAINT LOCAL — redesenha SÓ a área pintada da máscara (SetLatentNoiseMask no engine).
     *
     * Multipart: draftId + url (imagem NOSSA) + prompt + mask (PNG P&B que o front desenha).
     * A máscara vira arquivo no storage (URL pública) porque o engine baixa refs por URL.
     * Assíncrono; o resultado entra como NOVA mídia no mesmo draft (original preservado).
     *
     * Depende do motor `img-local-inpaint` no catálogo (ComfyUI local) — em ambiente sem esse
     * motor ativo (ex.: VPS sem ComfyUI), `GenModel::resolveSelectable` devolve null e a rota
     * responde 422 de forma limpa em vez de tentar gerar.
     */
    public function inpaint(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $data = $r->validate([
            'draftId' => 'required|integer',
            'url' => 'required|string|max:500',
            'prompt' => 'required|string|max:2000',
            'mask' => 'required|file|mimes:png|max:10240',
        ]);
        $alvo = self::ownMediaUrl($data['url']);
        if (! $alvo) {
            return response()->json(['ok' => false, 'error' => 'URL de imagem inválida'], 422);
        }
        $gm = GenModel::resolveSelectable('img-local-inpaint', 'image', $t->plan);
        if (! $gm) {
            return response()->json(['ok' => false, 'error' => 'O motor local de conserto não está ativo neste ambiente.'], 422);
        }
        $d = $this->draft($r, (int) $data['draftId']);
        $weight = $this->usage->weightFor('image');
        if (! $this->usage->tryConsume($t, 'image', $weight, $gm->cost_credits)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para geração de imagem.'], 402);
        }
        $debito = $this->usage->ultimoDebito();
        $maskUrl = self::storeUploadedFile($r->file('mask'), 'png', 'image');
        $payload = array_merge([
            'prompt' => (string) $data['prompt'],
            'aspect' => self::aspectOfImage($alvo), // informativo — o inpaint preserva a resolução da ref
            'imageUrls' => [$alvo],
            'maskUrl' => $maskUrl,
        ], GenPayload::imagePayloadBase($gm, GenPayload::quality($gm, null)));
        GenerateImageJob::dispatch(
            $d->id, $t->id, $payload, 'realista', $weight, [], $gm->cost_credits,
            null, $gm->display_name, 'natural', 0, $debito
        );

        return response()->json(['ok' => true, 'draftId' => $d->id, 'message' => 'Conserto na fila — a imagem corrigida aparece na galeria em ~2 minutos.']);
    }

    /**
     * 🎨 REFINO LOCAL — i2i de baixa denoise no motor local: poli o "quase bom" SEM trocar
     * identidade, sem crédito de nuvem e sem limite. Irmão do inpaint: mesma fila serial do
     * ComfyUI, mesmo caminho assíncrono; o resultado entra como NOVA mídia no mesmo draft.
     */
    public function refineLocal(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $data = $r->validate([
            'draftId' => 'required|integer',
            'url' => 'required|string|max:500',
            'prompt' => 'sometimes|string|max:2000',
        ]);
        $alvo = self::ownMediaUrl($data['url']);
        if (! $alvo) {
            return response()->json(['ok' => false, 'error' => 'URL de imagem inválida'], 422);
        }
        $gm = GenModel::resolveSelectable('img-local-refino', 'image', $t->plan);
        if (! $gm) {
            return response()->json(['ok' => false, 'error' => 'O motor local de refino não está ativo neste ambiente.'], 422);
        }
        $d = $this->draft($r, (int) $data['draftId']);
        $weight = $this->usage->weightFor('image');
        if (! $this->usage->tryConsume($t, 'image', $weight, $gm->cost_credits)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para geração de imagem.'], 402);
        }
        $debito = $this->usage->ultimoDebito();
        // Sem prompt do usuário → polimento padrão: mais detalhe/nitidez, MESMO sujeito e cor
        // (denoise baixo no engine garante; o prompt só orienta o pouco que muda).
        $prompt = trim((string) ($data['prompt'] ?? ''))
            ?: 'enhance fine details, texture and sharpness; keep the exact same subject, composition, colors and lighting';
        $payload = array_merge([
            'prompt' => $prompt,
            'aspect' => self::aspectOfImage($alvo),
            'imageUrls' => [$alvo],
        ], GenPayload::imagePayloadBase($gm, GenPayload::quality($gm, null)));
        GenerateImageJob::dispatch(
            $d->id, $t->id, $payload, 'realista', $weight, [], $gm->cost_credits,
            null, $gm->display_name, 'natural', 0, $debito
        );

        return response()->json(['ok' => true, 'draftId' => $d->id, 'message' => 'Refino na fila — a versão polida aparece na galeria em ~2 minutos.']);
    }

    /**
     * POST /api/media/frame-to-base { url, at, target: character|scenario, id?, name? }
     * → congela UM quadro de um clipe do acervo e o adota como base de personagem/cenário.
     *
     * SEGURANÇA: só mídia NOSSA (ownMediaUrl normaliza host velho e barra URL de terceiro antes
     * de chegar no ffmpeg), `at` preso em [0,1), nome limitado, e a entidade alvo é sempre
     * resolvida DENTRO do tenant.
     */
    public function frameToBase(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $data = $r->validate([
            'url' => 'required|string|max:1000',
            'at' => 'nullable|numeric|min:0|max:0.999',
            'target' => 'required|in:character,scenario',
            'id' => 'nullable|integer',           // vazio = cria uma ficha nova
            'name' => 'nullable|string|max:120',
        ]);

        $video = self::ownMediaUrl($data['url']);
        if (! $video) {
            return response()->json(['ok' => false, 'error' => 'Só dá pra usar quadro de vídeo do seu acervo.'], 422);
        }

        try {
            $res = Http::baseUrl(rtrim((string) config('services.ffmpeg.url'), '/'))
                ->withHeaders(['X-Service-Token' => (string) config('services.ffmpeg.token')])
                ->timeout(120)
                ->post('/frames-at', ['video_url' => $video, 'fractions' => [(float) ($data['at'] ?? 0)]]);
            $frame = (string) ($res->json('urls')[0] ?? '');
        } catch (\Throwable $e) {
            Log::warning('[frame-to-base] extração falhou', ['error' => $e->getMessage()]);
            $frame = '';
        }
        if ($frame === '') {
            return response()->json(['ok' => false, 'error' => 'Não foi possível congelar o quadro.'], 502);
        }

        $nome = trim((string) ($data['name'] ?? '')) ?: 'Do vídeo';
        if ($data['target'] === 'character') {
            $c = ! empty($data['id'])
                ? Character::where('tenant_id', $t->id)->find((int) $data['id'])
                : Character::create(['tenant_id' => $t->id, 'name' => $nome]);
            if (! $c) {
                return response()->json(['ok' => false, 'error' => 'Personagem não encontrado.'], 404);
            }
            $c->update(['base_url' => $frame]);

            return response()->json(['ok' => true, 'url' => $frame, 'target' => 'character', 'id' => $c->id, 'name' => $c->name]);
        }

        $s = ! empty($data['id'])
            ? Scenario::where('tenant_id', $t->id)->find((int) $data['id'])
            : Scenario::create(['tenant_id' => $t->id, 'name' => $nome]);
        if (! $s) {
            return response()->json(['ok' => false, 'error' => 'Cenário não encontrado.'], 404);
        }
        $s->update(['image_url' => $frame]);

        return response()->json(['ok' => true, 'url' => $frame, 'target' => 'scenario', 'id' => $s->id, 'name' => $s->name]);
    }

    /**
     * POST /api/media/ultimo-quadro { url, draft_id } → guarda na Galeria o ÚLTIMO quadro de um
     * vídeo do acervo, para continuar a cena a partir dele (o clipe novo começa onde o anterior
     * parou). Não gasta crédito: só extrai o quadro.
     */
    public function ultimoQuadro(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $data = $r->validate(['url' => 'required|string|max:1000', 'draft_id' => 'required|integer']);
        $video = self::ownMediaUrl($data['url']);
        $d = Draft::where('tenant_id', $t->id)->find((int) $data['draft_id']);
        $doRascunho = $d && collect((array) ($d->media ?? []))->contains(fn ($m) => is_array($m) && ($m['url'] ?? '') === $data['url'] && ($m['kind'] ?? '') === 'video');
        if (! $video || ! $doRascunho) {
            return response()->json(['ok' => false, 'error' => 'Só dá para continuar um vídeo do seu acervo.'], 422);
        }
        try {
            $res = Http::baseUrl(rtrim((string) config('services.ffmpeg.url'), '/'))
                ->withHeaders(['X-Service-Token' => (string) config('services.ffmpeg.token')])
                ->timeout(120)
                ->post('/last-frame', ['video_url' => $video]);
            $frame = (string) ($res->json('url') ?? '');
        } catch (\Throwable $e) {
            Log::warning('[ultimo-quadro] extração falhou', ['error' => $e->getMessage()]);
            $frame = '';
        }
        if ($frame === '') {
            return response()->json(['ok' => false, 'error' => 'Não foi possível pegar o último quadro deste vídeo.'], 502);
        }
        $item = ['id' => self::mediaId(), 'kind' => 'image', 'url' => $frame, 'origem' => 'ultimo-quadro'];
        $this->attachImageLocked($d->id, $item, null);

        return response()->json(['ok' => true, 'url' => $frame, 'draft_id' => $d->id]);
    }

    /**
     * POST /api/media/clean-broken → remove de uma vez todas as mídias MORTAS do tenant.
     * "Morta/quebrada" = URL que não é do nosso storage (fal.media expirado, storage antigo):
     * !isOwnMediaUrl($url). Não há objeto nosso pra apagar no S3, então só limpamos o array
     * `media` de cada rascunho. Multi-tenant: só drafts do tenant logado (explícito + global scope).
     */
    public function mediaCleanBroken(Request $r): JsonResponse
    {
        $t = $this->tenant($r);

        $drafts = Draft::where('tenant_id', $t->id) // explícito + global scope do trait (defesa dupla)
            ->whereNotNull('media')
            ->get();

        $removed = 0;
        foreach ($drafts as $d) {
            if (count(array_filter($d->media ?? [], fn ($m) => ! self::isOwnMediaUrl($m['url'] ?? ''))) === 0) {
                continue;
            }
            // Filtra a galeria relida com trava, não a lida na listagem de todos os rascunhos.
            Draft::mudar($d->id, function (Draft $x) use (&$removed) {
                $media = $x->media ?? [];
                $kept = array_values(array_filter($media, fn ($m) => self::isOwnMediaUrl($m['url'] ?? '')));
                $removed += count($media) - count($kept);

                return count($kept) !== count($media) ? ['media' => $kept] : null;
            });
        }

        return response()->json(['ok' => true, 'removed' => $removed]);
    }
}
