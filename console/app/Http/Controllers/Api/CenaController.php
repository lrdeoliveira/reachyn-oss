<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InsufficientCreditsException;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateCenaQuadroJob;
use App\Jobs\GenerateVoxSceneJob;
use App\Models\Character;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Tenant;
use App\Services\CreditWallet;
use App\Services\UsageService;
use App\Support\CanalDoPerfil;
use App\Support\EstiloCatalogo;
use App\Support\GenPayload;
use App\Support\IdentityLock;
use App\Support\MarcaAtiva;
use App\Support\Skills;
use App\Support\VistaDaCena;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 🎬 GERADOR ÚNICO DE CENA da aba Vídeo (Storyboard → Montar vídeo).
 *
 * Antes havia DOIS caminhos que divergiam depois do storyboard aprovado: "Gerar Filme Completo"
 * (pipeline do engine, identidade só no prompt geral, sem refs por cena) e "Gerar cena" (voxCena:
 * clipe de uma imagem gerada por dentro, sem refs nem personagem no estilo genérico). Agora a
 * cena é a unidade e só existe UM caminho, em três passos que o próprio cliente enxerga:
 *
 *   1. QUADRO  (`quadro`)  — a imagem da cena, com refs (imagem base + personagens da biblioteca),
 *                            trava de identidade e a direção do estilo. Barato.
 *   2. APROVAR (`aprovar`) — checkpoint obrigatório: sem quadro aprovado a animação não liga.
 *   3. ANIMAR  (`animar`)  — o clipe sai DO QUADRO APROVADO (i2v). É o caro.
 *
 * "Gerar tudo" (`gerarTudo`) NÃO é outro pipeline: enfileira exatamente esses três passos para as
 * cenas pendentes (o job do quadro aprova e dispara a animação), com pré-voo de crédito do
 * conjunto antes de reservar qualquer coisa. Montagem: sempre /v1/filmassemble (voxMontar).
 *
 * 🎞️ PAR DE QUADROS (estilo genérico): a cena tem quadro INICIAL (`frame_url`, como ela começa) e quadro
 * FINAL (`frame_fim_url`, como ela termina), e o clipe é o MOVIMENTO ENTRE ELES. O roteirizador escreve os dois
 * (`image_prompt` e `image_prompt_fim`); roteiro antigo sem fim segue pelo caminho de um quadro só. Aprovar
 * aprova o par. Animar manda o par ao motor que aceita quadro final (`GenModel::aceitaQuadroFinal`, via
 * /v1/filmclip, com o movimento escrito pelo /v1/transition); motor que não aceita anima só do inicial e a
 * tela avisa. CONTINUIDADE (`vox.encadear`, padrão ligado): o inicial da cena N+1 é o final da N — sem
 * imagem extra, plano-sequência; por isso no lote essas cenas geram EM ORDEM (cadeia no job do quadro).
 * O Vox não muda (formato próprio, duas artes de metades da frase).
 *
 * 🧊 CENA DE CARD (estilo genérico, 2026-12-13): beat com `motion_dsl` ("grafico3d: ...", "globo: A > B",
 * "vidro: ...") não tem quadro nem aprovação — o clipe é o card animado nas cores do canal, renderizado
 * pelo /v1/motioncard (sem IA de vídeo, sem cobrança e sem cota). `animar` e `gerarTudo` mandam o card
 * direto; `quadro` recusa. Uma cena encadeada depois de um card gera o próprio início.
 *
 * Estado por cena em `drafts.story.vox.beats[i]` (chave própria dentro do json `story`, a mesma do
 * storyboard): frame_url, frame_fim_url, frame_encadeado, frame_ok, clip_url e `pendente` {tipo, em}. Texto da cena vem SEMPRE do
 * rascunho salvo, nunca do corpo (corpo livre = prompt injection com cobrança).
 */
class CenaController extends Controller
{
    /** Régua de locução (12,2 c/s menos 0,6s de respiro) — as mesmas três metades da verdade. */
    private const CHARS_POR_SEG = 12.2;

    private const RESPIRO_SEG = 0.6;

    /** Depois disto uma marca `pendente` é considerada órfã (worker morto) e deixa de travar a cena. */
    private const PENDENTE_TTL = 1500;

    private const AVISO_MOTOR_SEM_FIM = 'Este motor não usa o quadro final — o clipe parte só do quadro inicial. Escolha um motor que use para o movimento chegar ao final.';

    /** Regra do quadro FINAL: mesma cena do inicial (referência anexada), só muda o resultado da ação. */
    private const REGRA_QUADRO_FIM = ' This is the SAME shot as the reference image, a moment later: keep the exact setting, framing, characters, outfits, lighting and art style; change only what the action changes.';

    /** Técnica de VÍDEO → estilo de IMAGEM do engine (o quadro herda a cara do estilo). */
    private const IMAGEM_DA_TECNICA = [
        '3d' => '3d', 'anime' => 'anime', 'cyberpunk' => 'cyberpunk',
    ];

    public function __construct(private UsageService $usage, private CreditWallet $wallet) {}

    // ───────────────────────── 1. QUADRO ─────────────────────────

    /** POST /api/studio/cena-quadro {draftId, index} → gera (ou REGERA) o quadro da cena. */
    public function quadro(Request $r): JsonResponse
    {
        [$t, $d, $vox, $i, $beat] = $this->carregar($r);
        if (($erro = $this->cenaTravada($beat)) !== null) {
            return $erro;
        }
        if (self::ehCard($vox, $beat)) {
            return response()->json(['ok' => false, 'etapa' => 'card', 'error' => 'Esta cena é um card animado: não tem quadro. Use "Gerar card".'], 422);
        }
        // 🔗 Continuidade: o início desta cena é o final da anterior (nada de imagem extra).
        // Depois de um card não há final para herdar: a cena gera o próprio início.
        $inicial = null;
        if ($this->temPar($vox, $beat) && $this->encadear($vox) && $i > 0 && ! self::ehCard($vox, (array) ($vox['beats'][$i - 1] ?? []))) {
            $inicial = StudioController::ownMediaUrl((string) ($vox['beats'][$i - 1]['frame_fim_url'] ?? ''));
            if ($inicial === null) {
                return response()->json(['ok' => false, 'etapa' => 'anterior', 'error' => 'Gere o quadro da cena anterior primeiro — esta cena continua do quadro final dela. (Ou desligue "Continuidade entre cenas".)'], 422);
            }
        }
        $plano = $this->planoQuadro($t, $vox, $beat, $inicial);
        if (isset($plano['erro'])) {
            return response()->json(['ok' => false, 'error' => $plano['erro']], 422);
        }
        if (! $this->usage->tryConsume($t, 'image', $plano['imagens'], $plano['cost'])) {
            return response()->json(['ok' => false, 'error' => 'Limite do plano atingido para geração de imagem.'], 402);
        }
        $debito = $this->usage->ultimoDebito();
        $this->marcar($d->id, $i, 'quadro');
        GenerateCenaQuadroJob::dispatch($d->id, $t->id, $i, $plano['endpoint'], $plano['payload'], $plano['model'], $plano['cost'], null, $plano['fim'], $plano['inicial'], $plano['imagens'], [], $plano['inicial'] !== null, $debito);

        // 🧠 Skill "ficha antes do filme": personagem escolhido sem imagem-base só vai por texto
        // (trava de identidade) — a referência anexada é o que segura o rosto. Avisa, não bloqueia.
        $avisos = [];
        $ids = array_values(array_filter(array_map('intval', (array) ($vox['char_ids'] ?? []))));
        if ($ids !== [] && ($vox['style'] ?? 'vox') !== 'vox') {
            foreach (Character::where('tenant_id', $t->id)->whereIn('id', $ids)->get() as $c) {
                if (trim((string) $c->base_url) === '') {
                    $avisos[] = "{$c->name} ainda não tem imagem-base — a identidade vai só por texto. Gere a ficha na Biblioteca para o rosto não variar entre cenas.";
                }
            }
        }

        return response()->json(['ok' => true, 'draftId' => $d->id, 'index' => $i, 'avisos' => $avisos, 'message' => 'Quadro em geração — aparece no storyboard em instantes.']);
    }

    // ───────────────────────── 2. APROVAR ─────────────────────────

    /** POST /api/studio/cena-aprovar {draftId, index, approved?} → liga/desliga o checkpoint. */
    public function aprovar(Request $r): JsonResponse
    {
        $this->tenant($r);
        $r->validate(['draftId' => 'required', 'index' => 'required|integer|min:0|max:11', 'approved' => 'nullable']);
        $d = $this->draft($r);
        $i = (int) $r->input('index');
        $ok = filter_var($r->input('approved', true), FILTER_VALIDATE_BOOLEAN);
        $achou = false;
        DB::transaction(function () use ($d, $i, $ok, &$achou) {
            $l = Draft::lockForUpdate()->find($d->id);
            $story = is_array($l?->story) ? $l->story : [];
            $b = $story['vox']['beats'][$i] ?? null;
            if (! is_array($b) || trim((string) ($b['frame_url'] ?? '')) === '') {
                return;
            }
            // A aprovação é do PAR: cena com quadro final pedido no roteiro só aprova com o final gerado.
            if ($ok && $this->temPar((array) ($story['vox'] ?? []), $b) && trim((string) ($b['frame_fim_url'] ?? '')) === '') {
                return;
            }
            $story['vox']['beats'][$i]['frame_ok'] = $ok;
            $l->update(['story' => $story]);
            $achou = true;
        });
        if (! $achou) {
            return response()->json(['ok' => false, 'error' => 'Gere o quadro desta cena (início e fim) antes de aprová-lo.'], 422);
        }

        return response()->json(['ok' => true, 'index' => $i, 'approved' => $ok]);
    }

    // ───────────────────────── 3. ANIMAR ─────────────────────────

    /** POST /api/studio/vox-cena {draftId, index} → anima o quadro APROVADO (checkpoint obrigatório). */
    public function animar(Request $r): JsonResponse
    {
        [$t, $d, $vox, $i, $beat] = $this->carregar($r);
        if (($erro = $this->cenaTravada($beat)) !== null) {
            return $erro;
        }
        if (self::ehCard($vox, $beat)) {
            $this->marcar($d->id, $i, 'clip');
            $this->despacharCard($d, $t, $vox, $i, $beat);

            return response()->json(['ok' => true, 'draftId' => $d->id, 'index' => $i, 'avisos' => [], 'message' => 'Card em renderização — aparece no storyboard em menos de um minuto.']);
        }
        // 🎭 Clipe direto do personagem: sem quadro não há o que aprovar — o vídeo sai das referências.
        $direto = trim((string) ($beat['frame_url'] ?? '')) === '' && $this->clipeDireto($t, $vox);
        if (! $direto && trim((string) ($beat['frame_url'] ?? '')) === '') {
            return response()->json(['ok' => false, 'error' => 'Gere o quadro desta cena antes de animar — a animação parte dele.', 'etapa' => 'quadro'], 422);
        }
        if (! $direto && $this->temPar($vox, $beat) && trim((string) ($beat['frame_fim_url'] ?? '')) === '') {
            return response()->json(['ok' => false, 'error' => 'Esta cena precisa do quadro final — refaça o quadro (início e fim) antes de animar.', 'etapa' => 'quadro'], 422);
        }
        if (! $direto && empty($beat['frame_ok'])) {
            return response()->json(['ok' => false, 'error' => 'Aprove o quadro desta cena antes de animar (é o checkpoint barato que evita pagar um clipe de quadro errado).', 'etapa' => 'aprovar'], 422);
        }
        $plano = $this->planoClipe($t, $vox, $beat);
        if (isset($plano['erro'])) {
            return response()->json(['ok' => false, 'error' => $plano['erro']], 422);
        }
        if (! $this->usage->tryConsume($t, 'video', 1, $plano['cost'])) {
            return response()->json(['ok' => false, 'error' => 'Limite de vídeos do plano atingido.'], 402);
        }
        $debito = $this->usage->ultimoDebito();
        $this->marcar($d->id, $i, 'clip');
        GenerateVoxSceneJob::dispatch($d->id, $t->id, $i, $plano['payload'], 'video', 1, $plano['cost'], $plano['endpoint'], $plano['style'], $debito);

        // Motor sem quadro final: anima só do inicial — e diz isso, em vez de calar.
        $avisos = ! empty($plano['sem_fim_no_motor']) ? [self::AVISO_MOTOR_SEM_FIM] : [];

        return response()->json(['ok' => true, 'draftId' => $d->id, 'index' => $i, 'avisos' => $avisos, 'message' => 'Cena em geração — aparece no storyboard em alguns minutos.']);
    }

    // ───────────────────────── GERAR TUDO ─────────────────────────

    /**
     * POST /api/studio/cena-gerar-tudo {draftId} → enfileira as MESMAS etapas, cena a cena.
     *
     * Por cena pendente: sem quadro → quadro + (aprovação automática pelo lote) + animação;
     * quadro aprovado sem clipe → só a animação. Quadro gerado mas ainda não aprovado fica de
     * fora (o cliente decidiu olhar aquele). PRÉ-VOO: soma o custo do conjunto e recusa ANTES de
     * reservar qualquer coisa se o saldo não cobre — peça pela metade foi o incidente de 2026-08-04.
     *
     * 🔗 Com continuidade ligada, o inicial da cena N+1 é o final da N: as cenas encadeadas geram EM
     * ORDEM (o job do quadro dispara o seguinte com o final que acabou de sair) e o pré-voo conta
     * 1 imagem (só o final) para elas e 2 (inicial + final) para a primeira de cada cadeia.
     */
    public function gerarTudo(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $r->validate(['draftId' => 'required']);
        $d = $this->draft($r);
        $vox = is_array($d->story) ? ($d->story['vox'] ?? null) : null;
        $beats = is_array($vox) ? array_values((array) ($vox['beats'] ?? [])) : [];
        if ($beats === []) {
            return response()->json(['ok' => false, 'error' => 'Gere e salve o storyboard antes.'], 422);
        }

        $itens = [];   // [{i, clipe, quadro?, espera}]
        $comQuadro = []; // cenas que geram quadro NESTE lote (as seguintes podem depender do final delas)
        $avisos = [];
        $custoTotal = 0;
        foreach ($beats as $i => $b) {
            if (trim((string) ($b['clip_url'] ?? '')) !== '' || $this->pendente($b)) {
                continue;
            }
            if ($msg = $this->falaMaiorQueCena((string) ($b['script'] ?? ''), $vox)) {
                $avisos[] = 'Cena '.($i + 1).': '.$msg;

                continue;
            }
            if (self::ehCard($vox, $b)) {
                $itens[] = ['i' => $i, 'card' => true]; // sem quadro e sem custo

                continue;
            }
            $temFrame = trim((string) ($b['frame_url'] ?? '')) !== '';
            if ($temFrame && empty($b['frame_ok'])) {
                $avisos[] = 'Cena '.($i + 1).': '.($this->temPar($vox, $b) && trim((string) ($b['frame_fim_url'] ?? '')) === ''
                    ? 'falta o quadro final — use "Refazer quadro" nesta cena; fica de fora do lote.'
                    : 'quadro aguardando a sua aprovação — fica de fora do lote.');

                continue;
            }
            if ($temFrame && $this->temPar($vox, $b) && trim((string) ($b['frame_fim_url'] ?? '')) === '') {
                $avisos[] = 'Cena '.($i + 1).': aprovada sem o quadro final — refaça o quadro; fica de fora do lote.';

                continue;
            }
            $clipe = $this->planoClipe($t, $vox, $b, true);
            if (isset($clipe['erro'])) {
                return response()->json(['ok' => false, 'error' => $clipe['erro']], 422);
            }
            $item = ['i' => $i, 'clipe' => $clipe, 'quadro' => null, 'espera' => false];
            $custoTotal += (int) ($clipe['cost'] ?? 0);
            if (! $temFrame && empty($clipe['direto'])) {
                // 🔗 Continuidade: o início vem do final da cena anterior — já pronto, ou gerado antes neste lote.
                $inicial = null;
                if ($i > 0 && $this->temPar($vox, $b) && $this->encadear($vox)) {
                    if (isset($comQuadro[$i - 1])) {
                        $item['espera'] = true;
                    } else {
                        $inicial = StudioController::ownMediaUrl((string) ($beats[$i - 1]['frame_fim_url'] ?? ''));
                    }
                }
                $q = $this->planoQuadro($t, $vox, $b, $inicial, $item['espera']);
                if (isset($q['erro'])) {
                    return response()->json(['ok' => false, 'error' => $q['erro']], 422);
                }
                $item['quadro'] = $q;
                $comQuadro[$i] = true;
                $custoTotal += (int) ($q['cost'] ?? 0) * (int) $q['imagens'];
            }
            if (! empty($clipe['sem_fim_no_motor']) && ! in_array(self::AVISO_MOTOR_SEM_FIM, $avisos, true)) {
                $avisos[] = self::AVISO_MOTOR_SEM_FIM;
            }
            $itens[] = $item;
        }
        if ($itens === []) {
            return response()->json(['ok' => true, 'enfileiradas' => 0, 'avisos' => $avisos, 'message' => 'Nada pendente para gerar.']);
        }

        // 💳 PRÉ-VOO do conjunto (antes de reservar qualquer coisa).
        $org = $t->organization;
        if ($org && ($org->billing_status ?? null) !== 'exempt') {
            $saldo = $this->wallet->balance($org);
            if ($custoTotal > $saldo) {
                return response()->json([
                    'ok' => false,
                    'error' => sprintf('O lote custa cerca de %d créditos e o saldo é %d. Recarregue ou gere cena a cena.', $custoTotal, $saldo),
                    'required' => $custoTotal, 'balance' => $saldo,
                ], 402);
            }
        }

        $fila = 0;
        $enfileirada = [];  // cenas com quadro reservado NESTE lote
        $cadeias = [];      // [indiceDaCabeca => [args do job da cabeça, ...args dos seguintes]]
        $cabeca = null;     // cadeia aberta (índice da cabeça)
        foreach ($itens as $it) {
            $i = $it['i'];
            if (! empty($it['card'])) {
                $this->marcar($d->id, $i, 'clip');
                $this->despacharCard($d, $t, $vox, $i, $beats[$i]);
                $fila++;

                continue;
            }
            try {
                if ($it['quadro'] === null) {
                    $c = $it['clipe'];
                    if (! $this->usage->tryConsume($t, 'video', 1, $c['cost'])) {
                        $avisos[] = 'Cena '.($i + 1).': limite de vídeos do plano atingido.';

                        continue;
                    }
                    // quadro já aprovado: o plano do clipe foi montado com o frame_url (e o fim) da cena.
                    $debitoClipe = $this->usage->ultimoDebito();
                    $this->marcar($d->id, $i, 'clip');
                    GenerateVoxSceneJob::dispatch($d->id, $t->id, $i, $c['payload'], 'video', 1, $c['cost'], $c['endpoint'], $c['style'], $debitoClipe);
                    $fila++;

                    continue;
                }
                $q = $it['quadro'];
                $c = $it['clipe'];
                if ($it['espera'] && ! isset($enfileirada[$i - 1])) {
                    $avisos[] = 'Cena '.($i + 1).': depende do quadro final da cena anterior, que não foi enfileirada.';

                    continue;
                }
                if (! $this->usage->tryConsume($t, 'image', $q['imagens'], $q['cost'])) {
                    $avisos[] = 'Cena '.($i + 1).': limite de imagens do plano atingido.';

                    continue;
                }
                $debitoQuadro = $this->usage->ultimoDebito();
                if (! $this->usage->tryConsume($t, 'video', 1, $c['cost'])) {
                    $this->usage->refund($t, 'image', $q['imagens'], $q['cost'], $debitoQuadro);
                    $avisos[] = 'Cena '.($i + 1).': limite de vídeos do plano atingido.';

                    continue;
                }
                $c['debito'] = $this->usage->ultimoDebito(); // débito individual do clipe desta cena (C6)
                $this->marcar($d->id, $i, 'quadro');
                $enfileirada[$i] = true;
                $args = [
                    'draftId' => $d->id, 'tenantId' => $t->id, 'index' => $i, 'endpoint' => $q['endpoint'], 'payload' => $q['payload'],
                    'modelSlug' => $q['model'], 'costCredits' => $q['cost'], 'animar' => $c, 'fim' => $q['fim'],
                    'inicialUrl' => $q['inicial'], 'imagens' => $q['imagens'], 'depois' => [], 'encadeado' => $it['espera'] || $q['inicial'] !== null,
                    'debitoQuadro' => $debitoQuadro,
                ];
                if ($it['espera'] && $cabeca !== null) {
                    $cadeias[$cabeca][] = $args; // roda DEPOIS da anterior, com o final dela como início
                } else {
                    $cabeca = $i;
                    $cadeias[$cabeca] = [$args];
                }
                $fila++;
            } catch (InsufficientCreditsException) {
                $avisos[] = 'Cena '.($i + 1).': saldo acabou — o resto do lote não foi enfileirado.';
                break;
            }
        }
        foreach ($cadeias as $cadeia) {
            $primeiro = array_shift($cadeia);
            $primeiro['depois'] = $cadeia;
            GenerateCenaQuadroJob::dispatch(...$primeiro);
        }

        return response()->json([
            'ok' => true, 'draftId' => $d->id, 'enfileiradas' => $fila, 'custo_estimado' => $custoTotal, 'avisos' => $avisos,
            'message' => $fila > 0 ? "Gerando {$fila} cena(s) — quadro, aprovação do lote e animação, uma a uma." : 'Nenhuma cena foi enfileirada.',
        ]);
    }

    // ───────────────────────── planos (payload + custo) ─────────────────────────

    /**
     * Plano do QUADRO: endpoint, payload e custo. Vox → /v1/voximage (colagem, custo 0 aqui: o
     * valor da arte já mora no preço do clipe, como sempre foi). Genérico → /v1/image com as refs
     * da cena (imagem base + personagens), IDENTITY LOCK por cena e a direção do estilo.
     *
     * 🎞️ Genérico com `image_prompt_fim`: PAR de quadros. `fim` leva o payload do quadro final (o job
     * injeta o inicial como 1ª referência). `$inicial` = início reaproveitado do final da cena
     * anterior; `$esperaAnterior` = o início só existirá quando a anterior terminar (cadeia do lote).
     * Nos dois casos o inicial NÃO é gerado — `imagens` = 1 (só o final); senão 2. `cost` é o de UMA imagem.
     *
     * @return array{endpoint:string,payload:array,model:?string,cost:?int,imagens:int,fim:?array,inicial:?string}|array{erro:string}
     */
    private function planoQuadro(Tenant $t, array $vox, array $beat, ?string $inicial = null, bool $esperaAnterior = false): array
    {
        $prompt = mb_substr(trim((string) (($beat['image_prompt'] ?? '') ?: ($beat['script'] ?? ''))), 0, 1200);
        if ($prompt === '') {
            return ['erro' => 'Cena sem descrição de imagem — escreva o que aparece nela.'];
        }
        $aspect = $this->aspect($vox);
        $charIds = array_slice(array_values(array_filter(array_map('intval', (array) ($vox['char_ids'] ?? [])))), 0, 3);
        $prompt = IdentityLock::aplicar($prompt, $t->id, $charIds);
        $estilo = (string) ($vox['style'] ?? 'vox') ?: 'vox';

        if ($estilo === 'vox') {
            $payload = ['image_prompt' => $prompt, 'aspect' => $aspect];
            // 2ª arte da cena (narra a 2ª metade da frase): sai junto com o quadro e é aprovada com ele.
            $promptB = mb_substr(trim((string) ($beat['image_prompt_b'] ?? '')), 0, 1200);
            if ($promptB !== '') {
                $payload['image_prompt_b'] = IdentityLock::aplicar($promptB, $t->id, $charIds);
            }
            if (($extra = (string) ($vox['style_extra'] ?? '')) !== '') {
                $payload['vox_style_extra'] = $extra;
            }

            return ['endpoint' => '/v1/voximage', 'payload' => $payload, 'model' => null, 'cost' => 0, 'imagens' => 1, 'fim' => null, 'inicial' => null];
        }

        $par = $this->temPar($vox, $beat);
        // A vista é escolhida pelo texto CRU da cena (antes do lock: o lock descreve o personagem
        // e pode ter "hair tied back", que não é pedido de ângulo).
        $textoDaCena = trim((string) (($beat['image_prompt'] ?? '') ?: ($beat['script'] ?? '')));
        [$refs, $papeis] = $this->refsComVistas($t, $vox, $textoDaCena);
        $gm = null;
        if (($slug = (string) ($vox['image_model'] ?? '')) !== '') {
            $gm = GenModel::resolveSelectable($slug, 'image', $t->plan);
        }
        // O quadro final usa o inicial como referência: o motor PRECISA aceitar imagem de referência.
        $gm ??= GenerateController::maisBaratoComRefs('image', $refs !== [] || $par);
        if (! $gm) {
            return ['erro' => 'Nenhum modelo de imagem disponível no seu plano.'];
        }
        if ($par && $gm->refsMax() < 1) {
            return ['erro' => 'O motor de quadro escolhido não aceita imagem de referência — escolha outro para o quadro final manter o cenário e o personagem do inicial.'];
        }
        $refs = array_slice($refs, 0, max(0, $gm->refsMax()));
        $persona = EstiloCatalogo::compor((string) (EstiloCatalogo::direcao((string) ($vox['estilo_id'] ?? ''), 'image') ?? ''), (string) ($vox['style_extra'] ?? ''));
        $base = array_merge([
            'aspect' => $aspect,
            'style' => self::IMAGEM_DA_TECNICA[$estilo] ?? 'realista',
        ], GenPayload::imagePayloadBase($gm, GenPayload::quality($gm, null)));
        if ($persona !== '') {
            $base['persona'] = $persona;
        }
        // Papel de cada vista extra que coube no limite de refs do motor (sem isso ele cola as duas).
        $papel = implode('', array_map(fn ($u) => $papeis[$u] ?? '', $refs));
        $payload = array_merge($base, ['prompt' => $prompt.$papel.Skills::regraDoQuadro()]);
        if ($refs !== []) {
            $payload['imageUrl'] = $refs[0];
            $payload['imageUrls'] = $refs;
            $payload['anchorIdentity'] = true;
        }

        $fim = null;
        if ($par) {
            $promptFim = IdentityLock::aplicar(mb_substr(trim((string) $beat['image_prompt_fim']), 0, 1200), $t->id, $charIds);
            $fim = [
                'payload' => array_merge($base, ['prompt' => $promptFim.$papel.Skills::regraDoQuadro().self::REGRA_QUADRO_FIM]),
                'refs_extra' => $refs,
                'refs_max' => $gm->refsMax(),
            ];
        }
        $reusa = $par && ($inicial !== null || $esperaAnterior);

        return [
            'endpoint' => '/v1/image', 'payload' => $payload, 'model' => $gm->slug,
            'cost' => $gm->cost_credits !== null ? (int) $gm->cost_credits : null,
            'imagens' => $par ? ($reusa ? 1 : 2) : 1, 'fim' => $fim, 'inicial' => $reusa ? $inicial : null,
        ];
    }

    /**
     * Plano do CLIPE, a partir do quadro. `$aposQuadro` = o quadro ainda não existe (lote): o job
     * do quadro injeta a URL no payload antes de disparar; aqui só se monta o resto.
     *
     * 🎞️ Cena com PAR de quadros e motor que aceita quadro final (`aceitaQuadroFinal`): /v1/filmclip com
     * `imageUrl` + `endImageUrl`; o prompt de movimento é escrito pelo /v1/transition no job (peça
     * `transicao`: a frase da cena como dica + texto de reserva). Motor que NÃO aceita: segue o caminho de
     * sempre (/v1/video do quadro inicial) e o plano devolve `sem_fim_no_motor` para a tela avisar.
     *
     * @return array{endpoint:string,payload:array,cost:?int,style:string,sem_fim_no_motor?:bool}|array{erro:string}
     */
    private function planoClipe(Tenant $t, array $vox, array $beat, bool $aposQuadro = false): array
    {
        $estilo = (string) ($vox['style'] ?? 'vox') ?: 'vox';
        $ehVox = $estilo === 'vox';
        $slug = $ehVox ? StudioController::VOX_VIDEO_SLUG : (string) ($vox['model'] ?? '');
        $vm = $ehVox ? StudioController::voxVideoModel($t->plan)
            : ($slug !== '' ? GenModel::resolveSelectable($slug, 'video', $t->plan) : null);
        if (! $vm) {
            return ['erro' => $ehVox
                ? 'O motor do formato Vox não está disponível no seu plano.'
                : 'O motor de vídeo escolhido não está disponível no seu plano — escolha outro e salve o storyboard.'];
        }
        if (! $ehVox && ! $vm->isClipCapable()) {
            return ['erro' => 'Modelo de vídeo indisponível neste formato.'];
        }
        $q = GenPayload::quality($vm, null);
        $cost = ($q['p5'] ?? null) ?? $vm->cost_credits;
        $cost = $cost !== null ? (int) $cost : null;
        $aspect = $this->aspect($vox);
        $frame = trim((string) ($beat['frame_url'] ?? ''));
        // 🎭 Sem quadro: o clipe sai direto das referências (quadro já gerado continua valendo).
        if (! $ehVox && $frame === '' && $this->semQuadro($vox, $vm)) {
            $duracao = in_array($vox['duration'] ?? '', ['5', '10'], true) ? (string) $vox['duration'] : '5';

            return $this->planoClipeReferencia($t, $vm, $q, $vox, $beat, $estilo, $aspect, $duracao);
        }
        $img = $frame !== '' ? (StudioController::ownMediaUrl($frame) ?? '') : '';
        if (! $aposQuadro && $img === '') {
            return ['erro' => 'O quadro desta cena não está no seu acervo — gere de novo.'];
        }

        if ($ehVox) {
            $payload = [
                'image_prompt' => mb_substr(trim((string) $beat['image_prompt']), 0, 1200),
                'aspect' => $aspect,
                // A duração vem do STORYBOARD: o teto de caracteres foi medido com ela.
                'duration' => in_array($vox['duration'] ?? '', ['6', '8'], true) ? (string) $vox['duration'] : '6',
                'gen_lines' => GenPayload::videoGenLine($vm, $q),
            ];
            if ($img !== '') {
                $payload['image_url'] = $img;
            }
            if (($extra = (string) ($vox['style_extra'] ?? '')) !== '') {
                $payload['vox_style_extra'] = $extra;
            }
            if (($extra = (string) ($vox['direction_extra'] ?? '')) !== '') {
                $payload['vox_direction_extra'] = $extra;
            }

            return ['endpoint' => '/v1/voxscene', 'payload' => $payload, 'cost' => $cost, 'style' => 'vox'];
        }

        $duracao = in_array($vox['duration'] ?? '', ['5', '10'], true) ? (string) $vox['duration'] : '5';

        // 🎞️ PAR de quadros: o clipe é o movimento ENTRE os dois — se o motor sabe terminar no quadro final.
        if ($this->temPar($vox, $beat)) {
            if (! $vm->aceitaQuadroFinal()) {
                $plano = $this->planoClipeGenerico($vm, $q, $vox, $beat, $estilo, $aspect, $duracao, $img);
                $plano['sem_fim_no_motor'] = true;

                return $plano;
            }
            $fimUrl = StudioController::ownMediaUrl(trim((string) ($beat['frame_fim_url'] ?? ''))) ?? '';
            if (! $aposQuadro && $fimUrl === '') {
                return ['erro' => 'O quadro final desta cena não está no seu acervo — refaça o quadro.'];
            }
            $payload = [
                'prompt' => '', // o job escreve o movimento (/v1/transition) a partir dos dois quadros
                'duration' => $duracao,
                'aspect' => $aspect,
                'gen_lines' => GenPayload::videoGenLine($vm, $q),
                'transicao' => [
                    'contexto' => mb_substr(trim((string) ($beat['script'] ?? '')), 0, 400),
                    'reserva' => mb_substr('The shot starts as: '.trim((string) ($beat['image_prompt'] ?? '')).' It ends as: '.trim((string) ($beat['image_prompt_fim'] ?? '')).' One continuous, smooth movement and action between the two frames.', 0, 900),
                ],
            ];
            if ($img !== '') {
                $payload['imageUrl'] = $img;
            }
            if ($fimUrl !== '') {
                $payload['endImageUrl'] = $fimUrl;
            }

            return ['endpoint' => '/v1/filmclip', 'payload' => $payload, 'cost' => $cost, 'style' => $estilo];
        }

        return $this->planoClipeGenerico($vm, $q, $vox, $beat, $estilo, $aspect, $duracao, $img);
    }

    /** Genérico de UM quadro: /v1/video de uma cena, i2v DO QUADRO aprovado (+ as mesmas refs de identidade). */
    private function planoClipeGenerico(GenModel $vm, ?array $q, array $vox, array $beat, string $estilo, string $aspect, string $duracao, string $img): array
    {
        $cost = ($q['p5'] ?? null) ?? $vm->cost_credits;
        $cost = $cost !== null ? (int) $cost : null;
        $persona = EstiloCatalogo::compor((string) (EstiloCatalogo::direcao((string) ($vox['estilo_id'] ?? ''), 'video') ?? ''), (string) ($vox['style_extra'] ?? ''));
        $payload = [
            'prompt' => mb_substr(trim((string) (($beat['image_prompt'] ?? '') ?: ($beat['script'] ?? ''))), 0, 1200).Skills::regraDeCamera($estilo),
            'scenes' => 1,
            'aspect' => $aspect,
            'duration' => $duracao,
            'style' => $estilo,
            'narration' => false,
            'subtitles' => false,
            'music' => false,
            'gen_lines' => GenPayload::videoGenLine($vm, $q),
        ];
        if ($persona !== '') {
            $payload['persona'] = $persona;
        }
        if ($img !== '') {
            $payload['imageUrl'] = $img;
            $payload['imageUrls'] = [$img];
        }

        return ['endpoint' => '/v1/video', 'payload' => $payload, 'cost' => $cost, 'style' => $estilo];
    }

    /**
     * 🎭 Clipe DIRETO do personagem (2026-12-12): sem gerar a imagem da cena. As imagens do
     * personagem (base + vista do ângulo) e a imagem-base da peça vão como REFERÊNCIA ao motor, que
     * compõe a cena sozinho. Economiza a imagem do quadro e a etapa de aprovação. Só motor com
     * `ref_video` no catálogo (o GenerateVideo do Grok aceita até 14 referências).
     */
    private function planoClipeReferencia(Tenant $t, GenModel $vm, ?array $q, array $vox, array $beat, string $estilo, string $aspect, string $duracao): array
    {
        $texto = trim((string) (($beat['image_prompt'] ?? '') ?: ($beat['script'] ?? '')));
        [$refs, $papeis] = $this->refsComVistas($t, $vox, $texto);
        $refs = array_slice($refs, 0, max(0, $vm->refsMax()));
        if ($refs === []) {
            return ['erro' => 'Para gerar sem quadro, escolha ao menos um personagem com imagem-base (ou uma imagem-base da peça).'];
        }
        $plano = $this->planoClipeGenerico($vm, $q, $vox, $beat, $estilo, $aspect, $duracao, '');
        $charIds = array_slice(array_values(array_filter(array_map('intval', (array) ($vox['char_ids'] ?? [])))), 0, 3);
        $papel = implode('', array_map(fn ($u) => $papeis[$u] ?? '', $refs));
        $plano['payload']['prompt'] = mb_substr(IdentityLock::aplicar(mb_substr($texto, 0, 1200), $t->id, $charIds).$papel, 0, 3500).Skills::regraDeCamera($estilo);
        $plano['payload']['imageUrls'] = $refs;
        $plano['payload']['refMode'] = 'reference';
        $plano['direto'] = true;

        return $plano;
    }

    /** O storyboard pediu clipe sem quadro E o motor sabe fazer (capability `ref_video`). */
    private function semQuadro(array $vox, GenModel $vm): bool
    {
        return ! empty($vox['sem_quadro']) && ($vm->capabilities['ref_video'] ?? false) === true;
    }

    /** semQuadro() resolvendo o motor do storyboard (para as travas de quadro do animar). */
    private function clipeDireto(Tenant $t, array $vox): bool
    {
        if ((($vox['style'] ?? 'vox') ?: 'vox') === 'vox' || empty($vox['sem_quadro'])) {
            return false;
        }
        $vm = GenModel::resolveSelectable((string) ($vox['model'] ?? ''), 'video', $t->plan);

        return $vm !== null && $this->semQuadro($vox, $vm);
    }

    // ───────────────────────── utilitários ─────────────────────────

    /**
     * Refs do quadro + a VISTA do ângulo que a cena pede (costas, perfil, 3/4) de cada personagem
     * que tem as vistas do turnaround guardadas. As vistas entram DEPOIS de todas as bases: quando
     * o motor aceita poucas refs, o corte leva a vista e preserva a identidade de frente.
     * Devolve [refs, papeis] — papeis = [url da vista => frase que explica a imagem ao gerador].
     *
     * @return array{0: list<string>, 1: array<string,string>}
     */
    private function refsComVistas(Tenant $t, array $vox, string $textoDaCena): array
    {
        $refs = $this->refs($t, $vox);
        $papeis = [];
        $ids = array_slice(array_values(array_filter(array_map('intval', (array) ($vox['char_ids'] ?? [])))), 0, 3);
        if ($ids === [] || VistaDaCena::pedido($textoDaCena) === null) {
            return [$refs, $papeis];
        }
        foreach (Character::where('tenant_id', $t->id)->whereIn('id', $ids)->get() as $c) {
            // Sem base a vista não entra: ela só completa a identidade que a base ancora.
            if (! StudioController::ownMediaUrl((string) $c->base_url)) {
                continue;
            }
            if (($u = StudioController::ownMediaUrl((string) $c->vistaPara($textoDaCena))) && ! in_array($u, $refs, true)) {
                $refs[] = $u;
                $papeis[$u] = VistaDaCena::papel((string) $c->name);
            }
        }

        return [$refs, $papeis];
    }

    /** Refs do estilo genérico: imagem base da peça + base de cada personagem escolhido (só mídia nossa). */
    private function refs(Tenant $t, array $vox): array
    {
        $out = [];
        if ($u = StudioController::ownMediaUrl((string) ($vox['img_base'] ?? ''))) {
            $out[] = $u;
        }
        $ids = array_slice(array_values(array_filter(array_map('intval', (array) ($vox['char_ids'] ?? [])))), 0, 3);
        if ($ids !== []) {
            foreach (Character::where('tenant_id', $t->id)->whereIn('id', $ids)->get() as $c) {
                if ($u = StudioController::ownMediaUrl((string) $c->base_url)) {
                    $out[] = $u;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** A cena tem PAR de quadros? Só no genérico, só quando o roteiro trouxe como ela termina
     *  (`image_prompt_fim`) e só quando o MOTOR DE VÍDEO escolhido usa o quadro final — gerar um fim
     *  que o motor ignora seria cobrar imagem à toa (2026-12-08). */
    /**
     * Situação dos quadros de cada cena, para o piloto saber se já pode mostrar ao dono.
     * pronto = tem o quadro (e o final, quando o roteiro pediu um); pendente = gerando agora;
     * card = cena de card animado (sem quadro: sai como pronta e aprovada).
     *
     * @param  array<string,mixed>  $vox
     * @return array<int,array{pronto:bool,pendente:bool,frame_url:string,frame_fim_url:string,aprovado:bool,card?:bool}>
     */
    public static function quadrosDasCenas(array $vox): array
    {
        $eu = app(self::class);
        $out = [];
        foreach (array_values((array) ($vox['beats'] ?? [])) as $i => $b) {
            $b = is_array($b) ? $b : [];
            $ini = trim((string) ($b['frame_url'] ?? ''));
            $fim = trim((string) ($b['frame_fim_url'] ?? ''));
            if (self::ehCard($vox, $b)) {
                // Card não tem quadro: conta como pronto e aprovado (nada a conferir no portão).
                $out[$i] = ['pronto' => true, 'pendente' => $eu->pendente($b), 'frame_url' => '', 'frame_fim_url' => '', 'aprovado' => true, 'card' => true];

                continue;
            }
            $out[$i] = [
                'pronto' => $ini !== '' && (! $eu->temPar($vox, $b) || $fim !== ''),
                'pendente' => $eu->pendente($b),
                'frame_url' => $ini,
                'frame_fim_url' => $fim,
                'aprovado' => ! empty($b['frame_ok']),
            ];
        }

        return $out;
    }

    /** Cena de card animado: estilo genérico com diretiva do motion-renderer. */
    public static function ehCard(array $vox, array $beat): bool
    {
        return (($vox['style'] ?? 'vox') ?: 'vox') !== 'vox' && trim((string) ($beat['motion_dsl'] ?? '')) !== '';
    }

    /**
     * Enfileira o render do card da cena (/v1/motioncard). Sem cota e sem crédito: é CPU nossa, sem
     * IA de vídeo; o freio é a trava `pendente` da cena e o limite da rota. Peso 0 = o job não estorna.
     */
    private function despacharCard(Draft $d, Tenant $t, array $vox, int $i, array $beat): void
    {
        $duracao = (float) ((string) ($vox['duration'] ?? '6') ?: '6');
        $payload = array_filter([
            'motion_dsl' => (string) $beat['motion_dsl'],
            'caption' => mb_substr((string) ($beat['caption'] ?? ''), 0, 120),
            'aspect' => $this->aspect($vox),
            'duration' => $duracao,
            'theme' => CanalDoPerfil::temaDoCard(CanalDoPerfil::perfil($t->id)),
        ], fn ($v) => $v !== null && $v !== '');
        GenerateVoxSceneJob::dispatch($d->id, $t->id, $i, $payload, 'video', 0, 0, '/v1/motioncard', (string) ($vox['style'] ?? 'card'));
    }

    private function temPar(array $vox, array $beat): bool
    {
        return (($vox['style'] ?? 'vox') ?: 'vox') !== 'vox'
            && trim((string) ($beat['image_prompt_fim'] ?? '')) !== ''
            && self::motorUsaFim((string) ($vox['model'] ?? ''));
    }

    /** @var array<string,bool> */
    private static array $usaFim = [];

    private static function motorUsaFim(string $slug): bool
    {
        if ($slug === '') {
            return false;
        }

        return self::$usaFim[$slug] ??= (bool) GenModel::where('slug', $slug)->first()?->aceitaQuadroFinal();
    }

    /** Continuidade entre cenas (plano-sequência): padrão LIGADO no genérico; no Vox não existe. */
    private function encadear(array $vox): bool
    {
        return (($vox['style'] ?? 'vox') ?: 'vox') !== 'vox' && ($vox['encadear'] ?? true) !== false;
    }

    private function aspect(array $vox): string
    {
        return in_array($vox['aspect'] ?? '', ['9:16', '16:9'], true) ? (string) $vox['aspect'] : '9:16';
    }

    /** @return array{0:Tenant,1:Draft,2:array,3:int,4:array} */
    private function carregar(Request $r): array
    {
        $t = $this->tenant($r);
        $r->validate(['draftId' => 'required', 'index' => 'required|integer|min:0|max:11']);
        $d = $this->draft($r);
        $vox = is_array($d->story) ? ($d->story['vox'] ?? null) : null;
        $i = (int) $r->input('index');
        $beat = is_array($vox) ? ($vox['beats'][$i] ?? null) : null;
        if (! is_array($beat) || trim((string) ($beat['image_prompt'] ?? '')) === '') {
            abort(response()->json(['ok' => false, 'error' => 'Cena sem storyboard salvo — gere e salve o storyboard antes.'], 422));
        }

        return [$t, $d, $vox, $i, $beat];
    }

    private function cenaTravada(array $beat): ?JsonResponse
    {
        if ($this->pendente($beat)) {
            return response()->json(['ok' => false, 'error' => 'Esta cena já está sendo gerada — aguarde terminar.'], 409);
        }

        return null;
    }

    private function pendente(array $beat): bool
    {
        $p = $beat['pendente'] ?? null;

        return is_array($p) && (time() - (int) ($p['em'] ?? 0)) < self::PENDENTE_TTL;
    }

    /** Marca a cena como em geração (sob lock) — é o que impede o duplo clique e o lote de colidirem. */
    private function marcar(int $draftId, int $i, string $tipo): void
    {
        DB::transaction(function () use ($draftId, $i, $tipo) {
            $l = Draft::lockForUpdate()->find($draftId);
            $story = is_array($l?->story) ? $l->story : [];
            if (! isset($story['vox']['beats'][$i])) {
                return;
            }
            $story['vox']['beats'][$i]['pendente'] = ['tipo' => $tipo, 'em' => time()];
            $l->update(['story' => $story]);
        });
    }

    private function falaMaiorQueCena(string $script, array $vox): ?string
    {
        $dur = (float) ($vox['duration'] ?? 6);
        $teto = (int) floor(max(0.0, $dur - self::RESPIRO_SEG) * self::CHARS_POR_SEG);
        $tam = mb_strlen(trim($script));

        return $teto > 0 && $tam > $teto
            ? "a frase tem {$tam} caracteres e só cabem {$teto} nos {$dur}s da cena — encurte antes."
            : null;
    }

    private function tenant(Request $r): Tenant
    {
        $t = MarcaAtiva::obrigatoria($r);

        return $t;
    }

    private function draft(Request $r): Draft
    {
        return Draft::where('id', $r->input('draftId'))->where('tenant_id', $this->tenant($r)->id)->firstOrFail();
    }
}
