<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GenModel;
use App\Models\Profile;
use App\Models\Pronuncia;
use App\Models\Tenant;
use App\Services\UsageService;
use App\Support\EngineClient;
use App\Support\GenPayload;
use App\Support\MarcaAtiva;
use App\Support\TextoFalado;
use App\Support\VelocidadeNarracao;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 🗣️ PRONÚNCIA E VOZ do canal (live do Antares, 2026-12-10):
 *   - dicionário "palavra escrita → como falar" por marca ou por perfil;
 *   - prévia do texto que vai para a voz (números por extenso, siglas, avisos);
 *   - velocidade da narração por formato (curto/longo) por perfil.
 *
 * Dicionário, prévia e velocidade são só texto/configuração (sem crédito). O teste A/B (testar-ab)
 * CHAMA a voz de verdade: consome 1 unidade do bucket de áudio por rodada, como a narração avulsa.
 */
class PronunciaController extends Controller
{
    private function tenant(Request $r): Tenant
    {
        $t = MarcaAtiva::obrigatoria($r);

        return $t;
    }

    /** Perfil da marca (404 se for de outra), ou null quando não informado. */
    private function perfil(Request $r, mixed $id): ?Profile
    {
        if ($id === null || $id === '' || $id === 0 || $id === '0') {
            return null;
        }

        return Profile::where('tenant_id', $this->tenant($r)->id)->where('id', (int) $id)->firstOrFail();
    }

    private function entrada(Request $r, string $id): Pronuncia
    {
        return Pronuncia::where('tenant_id', $this->tenant($r)->id)->where('id', (int) $id)->firstOrFail();
    }

    /** GET /api/pronuncias → dicionário inteiro da marca + perfis (com a velocidade de cada um). */
    public function index(Request $r): JsonResponse
    {
        $t = $this->tenant($r);

        return response()->json([
            'ok' => true,
            'pronuncias' => Pronuncia::where('tenant_id', $t->id)->orderBy('palavra')->limit(500)
                ->get(['id', 'profile_id', 'palavra', 'fala']),
            'perfis' => Profile::where('tenant_id', $t->id)->orderByDesc('is_default')->orderBy('id')
                ->get(['id', 'name', 'is_default', 'narracao_vel_curto', 'narracao_vel_longo'])
                ->map(fn (Profile $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'is_default' => (bool) $p->is_default,
                    'curto' => VelocidadeNarracao::para('9:16', $p),
                    'longo' => VelocidadeNarracao::para('16:9', $p),
                    'curtoProprio' => $p->narracao_vel_curto !== null,
                    'longoProprio' => $p->narracao_vel_longo !== null,
                ]),
            'velocidadePadrao' => ['curto' => VelocidadeNarracao::para('9:16'), 'longo' => VelocidadeNarracao::para('16:9')],
            'limites' => ['min' => VelocidadeNarracao::MIN, 'max' => VelocidadeNarracao::MAX],
        ]);
    }

    public function store(Request $r): JsonResponse
    {
        $data = $r->validate([
            'palavra' => ['required', 'string', 'max:80'],
            'fala' => ['required', 'string', 'max:160'],
            'profileId' => ['nullable', 'integer'],
        ]);
        $t = $this->tenant($r);
        $perfil = $this->perfil($r, $data['profileId'] ?? null);
        $palavra = trim($data['palavra']);
        $fala = trim($data['fala']);
        if ($erro = TextoFalado::motivoInvalido($palavra, $fala)) {
            return response()->json(['ok' => false, 'error' => $erro], 422);
        }
        if ($this->repetida($t->id, $perfil?->id, $palavra)) {
            return response()->json(['ok' => false, 'error' => "\"{$palavra}\" já está no dicionário deste escopo."], 422);
        }
        $p = Pronuncia::create(['tenant_id' => $t->id, 'profile_id' => $perfil?->id, 'palavra' => $palavra, 'fala' => $fala]);

        return response()->json(['ok' => true, 'pronuncia' => $p->only(['id', 'profile_id', 'palavra', 'fala'])], 201);
    }

    public function update(Request $r, string $id): JsonResponse
    {
        $p = $this->entrada($r, $id);
        $data = $r->validate([
            'palavra' => ['sometimes', 'string', 'max:80'],
            'fala' => ['sometimes', 'string', 'max:160'],
        ]);
        $palavra = trim($data['palavra'] ?? $p->palavra);
        $fala = trim($data['fala'] ?? $p->fala);
        if ($erro = TextoFalado::motivoInvalido($palavra, $fala)) {
            return response()->json(['ok' => false, 'error' => $erro], 422);
        }
        if (mb_strtolower($palavra) !== mb_strtolower($p->palavra) && $this->repetida($p->tenant_id, $p->profile_id, $palavra)) {
            return response()->json(['ok' => false, 'error' => "\"{$palavra}\" já está no dicionário deste escopo."], 422);
        }
        $p->update(['palavra' => $palavra, 'fala' => $fala]);

        return response()->json(['ok' => true, 'pronuncia' => $p->only(['id', 'profile_id', 'palavra', 'fala'])]);
    }

    public function destroy(Request $r, string $id): JsonResponse
    {
        $this->entrada($r, $id)->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/pronuncias/previa { texto, profileId?, lang? } → como a voz vai receber o texto e
     * o que conferir antes de gerar. A legenda continua com `texto` (a grafia original).
     */
    public function previa(Request $r): JsonResponse
    {
        $data = $r->validate([
            'texto' => ['required', 'string', 'max:5000'],
            'profileId' => ['nullable', 'integer'],
            'lang' => ['nullable', 'string', 'max:10'],
        ]);
        $t = $this->tenant($r);
        $perfil = $this->perfil($r, $data['profileId'] ?? null) ?? self::perfilPadrao($t);
        $res = TextoFalado::preparar($data['texto'], Pronuncia::dicionario($t->id, $perfil?->id), (string) ($data['lang'] ?? ($t->content_lang ?? 'pt-BR')));

        return response()->json(['ok' => true, 'falado' => $res['texto'], 'avisos' => $res['avisos'], 'segmentos' => $res['segmentos']]);
    }

    /**
     * POST /api/pronuncias/testar-ab { palavra, fala?, variantes?: string[], profileId?, lang? }
     * Gera até 3 áudios curtos de variantes fonéticas para o criador ouvir lado a lado e salvar
     * a vencedora no dicionário em 1 clique.
     */
    public function testarAb(Request $r): JsonResponse
    {
        $data = $r->validate([
            'palavra' => ['required', 'string', 'max:80'],
            'fala' => ['nullable', 'string', 'max:160'],
            'variantes' => ['nullable', 'array', 'max:3'],
            'variantes.*' => ['string', 'max:160'],
            'profileId' => ['nullable', 'integer'],
            'lang' => ['nullable', 'string', 'max:10'],
        ]);
        $t = $this->tenant($r);
        $this->perfil($r, $data['profileId'] ?? null);
        $palavra = trim($data['palavra']);
        if ($palavra === '') {
            return response()->json(['ok' => false, 'error' => 'Informe a palavra para testar.'], 422);
        }

        $variantes = $this->montarVariantesAb(
            $palavra,
            isset($data['fala']) ? trim((string) $data['fala']) : null,
            is_array($data['variantes'] ?? null) ? $data['variantes'] : [],
        );

        $lang = trim((string) ($data['lang'] ?? ($t->content_lang ?? 'pt-BR'))) ?: 'pt-BR';

        // 💳 Cada variante é uma síntese paga: reserva ANTES (mesmo bucket 'audio' da narração avulsa)
        // e estorna se nenhuma sair. Custo = a rodada inteira (todas as variantes).
        $am = GenModel::active()->kind('audio')->forPlan($t->plan)->orderBy('sort_order')->first();
        $aq = GenPayload::quality($am, null);
        $aCost = GenPayload::custoNarracao($am, $aq, implode(' ', $variantes));
        $usage = app(UsageService::class);
        if (! $usage->tryConsume($t, 'audio', 1, $aCost)) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para este tipo de mídia.'], 402);
        }
        $debito = $usage->ultimoDebito();

        $voiceId = GenPayload::vozParaModelo($am, trim((string) ($t->voice_id ?? '')), $lang, (string) ($t->heygen_voice_id ?? ''));
        $extra = $am ? ['ttsModel' => $am->provider_model_id] : [];
        if (! empty($aq['extra']['output_format'])) {
            $extra['ttsFormat'] = (string) $aq['extra']['output_format'];
        }
        $engine = EngineClient::make(25);

        $opcoes = [];
        foreach ($variantes as $var) {
            try {
                $res = $engine->post('/v1/tts', array_merge([
                    'text' => $var,
                    'voiceId' => $voiceId,
                    'lang' => $lang,
                    'conferir' => false, // prévia de pronúncia: a grafia falada difere de propósito
                ], $extra));
                if ($res->successful() && is_string($res->json('url')) && $res->json('url') !== '') {
                    $opcoes[] = [
                        'fala' => $var,
                        'audioUrl' => (string) $res->json('url'),
                    ];
                } else {
                    $opcoes[] = [
                        'fala' => $var,
                        'audioUrl' => null,
                        'erro' => (string) ($res->json('error') ?? 'Falha ao sintetizar áudio.'),
                    ];
                }
            } catch (\Throwable $e) {
                $opcoes[] = [
                    'fala' => $var,
                    'audioUrl' => null,
                    'erro' => 'Serviço de voz indisponível.',
                ];
            }
        }

        if (! array_filter($opcoes, fn (array $o) => $o['audioUrl'] !== null)) {
            $usage->refund($t, 'audio', 1, $aCost, $debito); // nada saiu → devolve a cota
        }

        return response()->json([
            'ok' => true,
            'palavra' => $palavra,
            'opcoes' => $opcoes,
        ]);
    }

    /**
     * Monta até 3 variantes distintas para o teste A/B de pronúncia.
     *
     * @param  array<int, string>  $custom
     * @return array<int, string>
     */
    private function montarVariantesAb(string $palavra, ?string $fala, array $custom): array
    {
        $lista = [];
        $add = static function (string $s) use (&$lista): void {
            $t = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
            if ($t === '' || mb_strlen($t) > 160) {
                return;
            }
            foreach ($lista as $ja) {
                if (mb_strtolower($ja) === mb_strtolower($t)) {
                    return;
                }
            }
            $lista[] = $t;
        };

        foreach ($custom as $c) {
            $add((string) $c);
        }
        if ($fala !== null && $fala !== '') {
            $add($fala);
        }
        $add($palavra);

        // Se for sigla (2-6 letras maiúsculas), sugere soletrado em PT-BR e hifenizado.
        if (preg_match('/^[A-Z]{2,6}$/', $palavra) === 1) {
            $mapa = [
                'A' => 'á', 'B' => 'bê', 'C' => 'cê', 'D' => 'dê', 'E' => 'é',
                'F' => 'éfe', 'G' => 'gê', 'H' => 'agá', 'I' => 'i', 'J' => 'jóta',
                'K' => 'cá', 'L' => 'éle', 'M' => 'ême', 'N' => 'êne', 'O' => 'ó',
                'P' => 'pê', 'Q' => 'quê', 'R' => 'érre', 'S' => 'ésse', 'T' => 'tê',
                'U' => 'u', 'V' => 'vê', 'W' => 'dáblio', 'X' => 'xis', 'Y' => 'ípsilon', 'Z' => 'zê',
            ];
            $soletrado = implode(' ', array_map(static fn (string $ch): string => $mapa[$ch] ?? $ch, str_split($palavra)));
            $add($soletrado);
            $add(implode('-', str_split(mb_strtolower($palavra))));
        } else {
            // Variantes úteis para palavras estrangeiras ou nomes próprios:
            // 1) versão em minúsculas (evita que TTS soletre por causa de maiúsculas)
            // 2) versão com pausa curta por hífen entre blocos
            $add(mb_strtolower($palavra));
            if (! str_contains($palavra, ' ') && mb_strlen($palavra) >= 4) {
                $meio = (int) floor(mb_strlen($palavra) / 2);
                $add(mb_substr($palavra, 0, $meio).'-'.mb_substr($palavra, $meio));
            }
            if (count($lista) < 3) {
                $add($palavra.'.');
            }
        }

        return array_slice($lista, 0, 3);
    }

    /** PATCH /api/pronuncias/perfis/{id}/velocidade { curto?, longo? } — null volta ao padrão. */
    public function velocidade(Request $r, string $id): JsonResponse
    {
        $perfil = $this->perfil($r, $id);
        abort_unless($perfil, 404);
        $data = $r->validate([
            'curto' => ['nullable', 'numeric'],
            'longo' => ['nullable', 'numeric'],
        ]);
        foreach (['curto' => 'narracao_vel_curto', 'longo' => 'narracao_vel_longo'] as $k => $col) {
            if (array_key_exists($k, $data)) {
                $perfil->{$col} = $data[$k] === null ? null : VelocidadeNarracao::limitar((float) $data[$k]);
            }
        }
        $perfil->save();

        return response()->json(['ok' => true, 'curto' => VelocidadeNarracao::para('9:16', $perfil), 'longo' => VelocidadeNarracao::para('16:9', $perfil)]);
    }

    /** Perfil padrão da marca (o que a narração usa quando a tela não diz qual). */
    public static function perfilPadrao(Tenant $t): ?Profile
    {
        return Profile::where('tenant_id', $t->id)->orderByDesc('is_default')->orderBy('id')->first();
    }

    private function repetida(int $tenantId, ?int $profileId, string $palavra): bool
    {
        return Pronuncia::where('tenant_id', $tenantId)
            ->where(fn ($q) => $profileId ? $q->where('profile_id', $profileId) : $q->whereNull('profile_id'))
            ->whereRaw('lower(palavra) = ?', [mb_strtolower($palavra)])
            ->exists();
    }
}
