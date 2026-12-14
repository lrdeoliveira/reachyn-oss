<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Profile;
use App\Models\Publication;
use App\Services\PublishService;
use App\Services\UsageService;
use App\Services\ZernioService;
use App\Support\EngineClient;
use App\Support\MarcaAtiva;
use App\Support\Networks;
use App\Support\Piloto\Aprendizados;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Arquivo de publicações — o que o cliente já publicou (snapshot permanente).
 *
 * Multi-tenant: TODA query filtra por tenant_id explícito (defesa em profundidade)
 * E o model Publication aplica o global scope do trait BelongsToTenant. O cliente
 * logado NUNCA enxerga publicação de outro tenant.
 */
class PublicationController extends Controller
{
    // Filtro da LISTA de publicações: aceita o legado 'blog' (publicações antigas gravadas assim),
    // que NÃO é rede publicável. Para publicar, o filtro é Networks::only().

    /** GET /api/publications?q=&network=&status=&page= → lista do tenant (mais recentes primeiro),
     *  com busca por tema, filtro por rede/status e paginação (24 por página). */
    public function index(Request $request): JsonResponse
    {
        $tenantId = MarcaAtiva::id($request);
        $per = 24;
        $page = max(1, (int) $request->query('page', 1));

        $query = Publication::where('tenant_id', $tenantId); // explícito + global scope do trait
        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $query->where('keyword', 'ilike', '%'.$q.'%');
        }
        if (in_array($status = (string) $request->query('status', ''), ['publicado', 'parcial', 'falhou'], true)) {
            $query->where('status', $status);
        }
        if (in_array($network = (string) $request->query('network', ''), Networks::filterable(), true)) {
            // networks é json (não jsonb) — cast pro operador de containment do Postgres.
            $query->whereRaw('networks::jsonb @> ?', [json_encode([['platform' => $network]])]);
        }

        $total = (clone $query)->count();
        $items = $query->orderByDesc('published_at')
            ->offset(($page - 1) * $per)
            ->limit($per)
            ->get()
            ->map(function (Publication $p) {
                $media = $p->media ?? [];

                return [
                    'id' => $p->id,
                    'keyword' => $p->keyword,
                    'status' => $p->status,
                    // Lista devolve só platform+ok por rede — o snapshot completo (texto/mídia
                    // por rede) fica no detalhe; com paginação isso corta o payload da grade.
                    'networks' => array_values(array_map(fn ($n) => [
                        'platform' => $n['platform'] ?? '',
                        'ok' => (bool) ($n['ok'] ?? false),
                        'profile_id' => $n['profile_id'] ?? null,
                        'profile' => $n['profile'] ?? null,
                    ], (array) ($p->networks ?? []))),
                    'thumb' => $media[0] ?? null,      // 1ª mídia como capa
                    'media_count' => count($media),
                    'published_at' => optional($p->published_at)->toIso8601String(),
                ];
            });

        // no-store: snapshot dinâmico do tenant — o browser NUNCA deve servir versão cacheada
        // (evita mostrar redes/itens desatualizados após republicar).
        return response()->json([
            'ok' => true,
            'items' => $items,
            'page' => $page,
            'per_page' => $per,
            'total' => $total,
            'has_more' => $page * $per < $total,
        ])->header('Cache-Control', 'no-store');
    }

    /** GET /api/publications/{publication} → detalhe completo. */
    public function show(Request $request, Publication $publication): JsonResponse
    {
        // Isolamento por tenant (além do global scope): 403 se for de outro tenant.
        abort_unless($publication->tenant_id === MarcaAtiva::id($request), 403, 'Publicação de outro tenant.');

        return response()->json(['ok' => true, 'item' => [
            'id' => $publication->id,
            'keyword' => $publication->keyword,
            'status' => $publication->status,
            'content_text' => $publication->content_text,
            'media' => $publication->media ?? [],
            'networks' => $publication->networks ?? [],
            'published_at' => optional($publication->published_at)->toIso8601String(),
            // Perfis da marca e se algum registro é antigo demais para dizer em qual perfil foi ao ar
            // (nesse caso a tela pede o perfil de destino: nunca se assume o padrão).
            'perfis' => Profile::where('tenant_id', $publication->tenant_id)->orderBy('id')->get(['id', 'name'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values(),
            'precisa_escolher_perfil' => $this->precisaEscolherPerfil($publication),
        ]])->header('Cache-Control', 'no-store'); // dado dinâmico: sem cache no browser
    }

    /**
     * DELETE /api/publications/{publication} → remove SÓ o registro local no Reachyn.
     * NÃO despublica das redes sociais: os posts continuam no ar (o snapshot some daqui).
     * Tenant-scoped (403 se for de outro tenant, além do global scope BelongsToTenant).
     */
    public function destroy(Request $request, Publication $publication): JsonResponse
    {
        abort_unless($publication->tenant_id === MarcaAtiva::id($request), 403, 'Publicação de outro tenant.');

        $publication->delete();

        return response()->json(['ok' => true]);
    }

    /** POST /api/publications/bulk-delete { ids[] } → remove VÁRIOS registros locais de uma vez
     *  (mesmo contrato do destroy: não despublica das redes). Só apaga o que for do tenant. */
    public function bulkDestroy(Request $request): JsonResponse
    {
        $ids = array_slice(array_values(array_filter(array_map('intval', (array) $request->input('ids', [])))), 0, 100);
        if ($ids === []) {
            return response()->json(['ok' => false, 'error' => 'nenhuma publicação selecionada'], 422);
        }
        $deleted = Publication::where('tenant_id', MarcaAtiva::id($request))
            ->whereIn('id', $ids)
            ->delete();

        return response()->json(['ok' => true, 'deleted' => $deleted]);
    }

    /**
     * POST /api/publications/{publication}/retry → 🔁 reposta SÓ as redes que FALHARAM,
     * usando o snapshot salvo por rede (texto + mídia daquela rede). Não repete as que já
     * publicaram OK. O resultado volta pro mesmo registro via Publication::record (merge
     * por plataforma), atualizando o status (falhou→parcial→publicado).
     */
    public function retry(Request $request, Publication $publication, ZernioService $zernio): JsonResponse
    {
        abort_unless($publication->tenant_id === MarcaAtiva::id($request), 403, 'Publicação de outro tenant.');

        $failed = array_values(array_filter((array) ($publication->networks ?? []), fn ($n) => empty($n['ok'])));
        if ($failed === []) {
            return response()->json(['ok' => false, 'error' => 'todas as redes desta publicação já estão no ar'], 422);
        }

        // reportUnconnected=true: a rede JÁ estava falha, então reportar "conta não conectada"
        // é o estado real (não rebaixa nada). Anti-regressão só importa no republish.
        [$destinos, $erro] = $this->destinosDoRegistro($publication, $failed, $this->perfilEscolhido($request));
        if ($erro !== null) {
            return response()->json(['ok' => false] + $erro, 422);
        }
        $contasLidas = [];
        if ($troca = $this->contaTrocada($request, $publication, $destinos, $zernio, $contasLidas)) {
            return $troca;
        }
        $results = $this->repostNetworks($publication, $destinos, $zernio, true, $contasLidas);
        if ($results === []) {
            return response()->json(['ok' => false, 'error' => 'as redes que falharam não têm texto salvo para repostar'], 422);
        }

        return $this->recordAndRespond($publication, $results);
    }

    /**
     * POST /api/publications/{publication}/republish → ♻️ reposta TODAS as redes de novo
     * (mesmo as que já estavam no ar), com o snapshot salvo por rede. Cria posts NOVOS nas
     * redes — não remove os antigos. Útil pra republicar um conteúdo ou depois de reconectar
     * contas. Redes sem conta conectada são PULADAS (não rebaixam uma rede que já estava OK).
     */
    public function republish(Request $request, Publication $publication, ZernioService $zernio): JsonResponse
    {
        abort_unless($publication->tenant_id === MarcaAtiva::id($request), 403, 'Publicação de outro tenant.');

        $all = array_values((array) ($publication->networks ?? []));
        if ($all === []) {
            return response()->json(['ok' => false, 'error' => 'esta publicação não tem redes para republicar'], 422);
        }

        // reportUnconnected=false: pula redes sem conta conectada — não rebaixa (ok=false/url=null)
        // uma rede que já estava publicada. Só sobrescreve o que realmente for repostado.
        [$destinos, $erro] = $this->destinosDoRegistro($publication, $all, $this->perfilEscolhido($request));
        if ($erro !== null) {
            return response()->json(['ok' => false] + $erro, 422);
        }
        $contasLidas = [];
        if ($troca = $this->contaTrocada($request, $publication, $destinos, $zernio, $contasLidas)) {
            return $troca;
        }
        $results = $this->repostNetworks($publication, $destinos, $zernio, false, $contasLidas);
        if ($results === []) {
            return response()->json(['ok' => false, 'error' => 'nenhuma rede conectada com texto salvo para republicar'], 422);
        }

        return $this->recordAndRespond($publication, $results);
    }

    /**
     * POST /api/publications/{publication}/repost { platforms[] } → publica esta publicação nas
     * REDES ESCOLHIDAS, incluindo redes NOVAS que não estavam no post original. Redes já usadas
     * reusam o texto+mídia daquela rede (snapshot); redes novas caem no conteúdo geral do registro.
     * Redes sem conta conectada são reportadas (não publicam). Cria posts NOVOS.
     */
    public function repost(Request $request, Publication $publication, ZernioService $zernio): JsonResponse
    {
        abort_unless($publication->tenant_id === MarcaAtiva::id($request), 403, 'Publicação de outro tenant.');

        $platforms = Networks::only(array_map('strval', (array) $request->input('platforms', [])));
        if ($platforms === []) {
            return response()->json(['ok' => false, 'error' => 'Selecione ao menos uma rede.'], 422);
        }

        // snapshot por rede (texto+mídia daquela rede). Com vários perfis, uma rede pode ter uma
        // entrada por perfil (revisão 7, A2); todas voltam ao seu próprio perfil, ou só ao escolhido.
        $escolhido = $this->perfilEscolhido($request);
        $snap = [];
        foreach ((array) ($publication->networks ?? []) as $n) {
            if (! empty($n['platform'])) {
                $snap[(string) $n['platform']][] = $n;
            }
        }

        $t = $publication->tenant;
        $lang = $t?->content_lang ?? 'pt-BR';
        $persona = trim((string) ($t?->brand_voice ?? ''));
        // Base pra GERAR a legenda das redes novas: o texto geral do registro OU o 1º texto por rede salvo.
        $base = trim((string) ($publication->content_text ?? ''));
        if ($base === '') {
            foreach ($snap as $entradas) {
                foreach ($entradas as $n) {
                    if (! empty($n['text'])) {
                        $base = trim((string) $n['text']);
                        break 2;
                    }
                }
            }
        }

        $networks = [];
        foreach ($platforms as $p) {
            $usadas = array_values(array_filter($snap[$p] ?? [], fn ($n) => $escolhido === null || empty($n['profile_id']) || (int) $n['profile_id'] === $escolhido));
            $comTexto = array_values(array_filter($usadas, fn ($n) => trim((string) ($n['text'] ?? '')) !== ''));
            // Rede já usada COM texto → reusa o texto+mídia daquela rede.
            if ($comTexto !== []) {
                foreach ($comTexto as $n) {
                    $networks[] = $n;
                }

                continue;
            }
            // Rede NOVA (ou sem texto) → GERA a legenda dela (per-network, via engine); fallback = texto base.
            $entry = $usadas[0] ?? ['platform' => $p];
            $gen = $this->generatePostText($publication, $p, $base, $lang, $persona, $tm ??= GenModel::resolveSelectable($request->input('textModel'), 'text', $publication->tenant?->plan));
            $entry['text'] = $gen !== '' ? $gen : $base;
            if (empty($entry['media'])) {
                $entry['media'] = $publication->media ?? [];
            }
            $networks[] = $entry;
        }

        [$destinos, $erro] = $this->destinosDoRegistro($publication, $networks, $escolhido);
        if ($erro !== null) {
            return response()->json(['ok' => false] + $erro, 422);
        }
        $contasLidas = [];
        if ($troca = $this->contaTrocada($request, $publication, $destinos, $zernio, $contasLidas)) {
            return $troca;
        }
        $results = $this->repostNetworks($publication, $destinos, $zernio, true, $contasLidas);
        if ($results === []) {
            return response()->json(['ok' => false, 'error' => 'sem texto para publicar nas redes escolhidas'], 422);
        }

        return $this->recordAndRespond($publication, $results);
    }

    /**
     * Gera a legenda de UMA rede a partir do tema + do texto existente da publicação (via engine /v1/text,
     * respeitando a Voz da Marca e o idioma da conta). Best-effort: falha → devolve '' (cai no texto base).
     */
    private function generatePostText(Publication $publication, string $platform, string $base, string $lang, string $persona, ?GenModel $tm = null): string
    {
        $keyword = trim((string) $publication->keyword);
        if ($keyword === '' && $base === '') {
            return '';
        }
        try {
            // Legenda de rede NOVA no repost: cobrada como texto, no preço do modelo escolhido na
            // tela (`textModel`) ou do padrão. Sem saldo → devolve '' (cai no texto base, sem gerar).
            $t = $publication->tenant;
            $usage = app(UsageService::class);
            $tmCost = ($tm ?? GenModel::resolveSelectable('txt-equilibrado', 'text', $t?->plan))?->cost_credits;
            if (! $t || ! $usage->tryConsume($t, 'text', 1, $tmCost)) {
                return '';
            }
            $res = EngineClient::make(120)
                ->post('/v1/text', ['rules' => $t ? Aprendizados::paraOMotor((int) $t->id) : '',
                    'keyword' => $keyword !== '' ? $keyword : mb_substr($base, 0, 80),
                    'brief' => $base,
                    'facts' => $base,
                    'platform' => $platform,
                    'lang' => $lang,
                    'persona' => $persona,
                ] + ($tm ? ['gen_lines' => ['text' => array_filter(['model' => (string) $tm->provider_model_id, 'primary' => (string) $tm->provider])]] : []));

            return $res->successful() ? trim((string) $res->json('post')) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Revisão 8, B2 + revisão 9, C5: a conta externa em que a entrega saiu pode ter sido trocada (o
     * perfil foi reconectado a outra identidade na rede). Republicar então postaria numa conta que
     * ninguém escolheu para esta peça: pede confirmação antes de enviar qualquer coisa, com a conta
     * antiga e a nova (id e nome). Só dá para comparar quando o registro guardou `account_id`
     * (registros anteriores não guardaram: sem dado, não há como saber e segue como antes).
     *
     * - `confirmar_conta` é o id EXATO da conta nova que a pessoa viu (string, ou lista de ids quando
     *   vários destinos trocaram). `true` não vale. O servidor revalida: se a conta de agora não for a
     *   confirmada (virou outra enquanto o diálogo estava aberto), devolve 422 de novo com os dados novos.
     * - Consulta de contas que falha = inconclusiva: não envia (503 `conta_inconclusiva`).
     * - `$cache` leva as contas lidas aqui até o envio (repostNetworks): a conta conferida é a mesma
     *   que recebe o post, sem uma segunda consulta que poderia divergir.
     *
     * @param  array<int,array{n:array<string,mixed>,perfil:?Profile,legado:bool}>  $destinos
     * @param  array<string,array{ids:array<string,string>,nomes:array<string,string>}>  $cache
     */
    private function contaTrocada(Request $request, Publication $publication, array $destinos, ZernioService $zernio, array &$cache): ?JsonResponse
    {
        $confirmadas = array_values(array_filter(Arr::wrap($request->input('confirmar_conta')), fn ($v) => is_string($v) && $v !== ''));
        $trocas = [];
        foreach ($destinos as ['n' => $n, 'perfil' => $perfil]) {
            $rede = (string) ($n['platform'] ?? '');
            $antiga = (string) ($n['account_id'] ?? '');
            if ($antiga === '' || $rede === '' || $perfil === null) {
                continue;
            }
            try {
                $contas = $this->contasDoDestino($perfil, $publication, $zernio, $cache);
            } catch (\Throwable $e) {
                return response()->json(['ok' => false, 'conta_inconclusiva' => true,
                    'error' => 'Não deu para conferir a conta agora; tente de novo. Nada foi enviado.'], 503);
            }
            $nova = (string) ($contas['ids'][$rede] ?? '');
            if ($nova !== '' && $nova !== $antiga && ! in_array($nova, $confirmadas, true)) {
                $trocas[] = ['platform' => $rede, 'profile_id' => (int) $perfil->id, 'profile' => (string) $perfil->name,
                    'conta_anterior' => $antiga, 'conta_nova' => $nova, 'conta_nova_nome' => (string) ($contas['nomes'][$rede] ?? '')];
            }
        }
        if ($trocas === []) {
            return null;
        }

        return response()->json(['ok' => false,
            'error' => 'A conta conectada a '.count($trocas).' destino(s) mudou desde a publicação original. Confirme antes de publicar na conta nova; nada foi enviado.',
            'precisa_confirmar_conta' => true, 'contas' => $trocas], 422);
    }

    /**
     * Contas conectadas do perfil de destino (id e nome por rede), lidas uma vez por requisição.
     * A falha da consulta sobe: quem chama decide (conferir = recusar; enviar = erro).
     *
     * @param  array<string,array{ids:array<string,string>,nomes:array<string,string>}>  $cache
     * @return array{ids:array<string,string>,nomes:array<string,string>}
     */
    private function contasDoDestino(?Profile $perfil, Publication $publication, ZernioService $zernio, array &$cache): array
    {
        $zid = $perfil?->zernio_profile_id ?? $publication->tenant?->zernio_profile_id;
        $k = (string) $zid;
        if (! isset($cache[$k])) {
            $ids = $nomes = [];
            foreach ($zernio->listAccounts($zid) as $acc) {
                $plat = (string) ($acc['platform'] ?? '');
                $ids[$plat] = (string) ($acc['_id'] ?? '');
                $nomes[$plat] = (string) ($acc['name'] ?? $acc['username'] ?? '');
            }
            $cache[$k] = ['ids' => $ids, 'nomes' => $nomes];
        }

        return $cache[$k];
    }

    /** Perfil que o cliente escolheu na tela (`profile_id`), ou null. */
    private function perfilEscolhido(Request $request): ?int
    {
        $v = $request->input('profile_id');

        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    /** O registro tem entrada sem perfil gravado e a marca tem mais de um perfil: o destino é ambíguo. */
    private function precisaEscolherPerfil(Publication $publication): bool
    {
        $semPerfil = array_filter((array) ($publication->networks ?? []), fn ($n) => empty($n['profile_id']));

        return $semPerfil !== [] && Profile::where('tenant_id', $publication->tenant_id)->count() > 1;
    }

    /**
     * Revisão 7, A2: resolve, ANTES de enviar qualquer coisa, o perfil de cada entrada. O destino é
     * o perfil gravado no histórico, nunca o padrão da marca:
     * - entrada com perfil: vai para ele; se o perfil foi apagado, 422 até o cliente escolher outro;
     * - entrada antiga, sem perfil: exige `profile_id` explícito; só dispensa a escolha quando a
     *   marca tem um único perfil (não há ambiguidade) ou nenhum (Zernio direto da marca).
     *
     * @param  array<int,array<string,mixed>>  $networks
     * @return array{0: array<int,array{n:array<string,mixed>,perfil:?Profile,legado:bool}>, 1: array<string,mixed>|null}
     */
    private function destinosDoRegistro(Publication $publication, array $networks, ?int $escolhido): array
    {
        $perfis = Profile::where('tenant_id', $publication->tenant_id)->orderBy('id')->get()->keyBy('id');
        $lista = $perfis->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()->all();
        if ($escolhido !== null && ! $perfis->has($escolhido)) {
            return [[], ['error' => 'O perfil escolhido não existe nesta marca.', 'precisa_perfil' => true, 'perfis' => $lista]];
        }
        $destinos = [];
        foreach ($networks as $n) {
            $rede = (string) ($n['platform'] ?? '');
            if ($rede === '' || $rede === 'blog') {
                $destinos[] = ['n' => $n, 'perfil' => null, 'legado' => false];

                continue;
            }
            $pid = ! empty($n['profile_id']) ? (int) $n['profile_id'] : null;
            if ($pid !== null && $perfis->has($pid)) {
                $destinos[] = ['n' => $n, 'perfil' => $perfis->get($pid), 'legado' => false];
            } elseif ($pid !== null) {
                if ($escolhido === null) {
                    $nome = (string) ($n['profile'] ?? '') !== '' ? "«{$n['profile']}»" : "id {$pid}";

                    return [[], ['error' => "O perfil {$nome} em que isto foi publicado não existe mais. Escolha o perfil de destino; nada foi enviado.",
                        'precisa_perfil' => true, 'perfis' => $lista]];
                }
                $destinos[] = ['n' => $n, 'perfil' => $perfis->get($escolhido), 'legado' => false];
            } elseif ($escolhido !== null) {
                $destinos[] = ['n' => $n, 'perfil' => $perfis->get($escolhido), 'legado' => true];
            } elseif ($perfis->count() === 1) {
                $destinos[] = ['n' => $n, 'perfil' => $perfis->first(), 'legado' => true];
            } elseif ($perfis->isEmpty()) {
                $destinos[] = ['n' => $n, 'perfil' => null, 'legado' => false];
            } else {
                return [[], ['error' => 'Este registro não guardou em qual perfil foi publicado e a marca tem mais de um. Escolha o perfil de destino; nada foi enviado.',
                    'precisa_perfil' => true, 'perfis' => $lista]];
            }
        }

        return [$destinos, null];
    }

    /**
     * Reposta uma lista de redes (snapshot texto+mídia por rede) no PERFIL de cada entrada (ver
     * destinosDoRegistro). Compartilhado por retry (só falhas) e republish (todas). Blog é
     * ignorado (rede descontinuada).
     *
     * @param  array<int,array{n:array<string,mixed>,perfil:?Profile,legado:bool}>  $destinos  entradas do snapshot a repostar, com o perfil de cada uma
     * @param  bool  $reportUnconnected  true = inclui um resultado ok=false p/ rede sem conta;
     *                                   false = pula (não rebaixa uma rede já publicada)
     * @return array<int,array{platform:string,ok?:bool,text:string,media:array}>
     */
    private function repostNetworks(Publication $publication, array $destinos, ZernioService $zernio, bool $reportUnconnected, array $contasLidas = []): array
    {
        // Contas conectadas de cada perfil de destino (uma consulta por perfil). As que a conferência
        // de troca de conta já leu são reaproveitadas: a conta conferida é a que recebe o post.
        $contas = $contasLidas;
        $contasDe = function (?Profile $perfil) use (&$contas, $publication, $zernio): array {
            return $this->contasDoDestino($perfil, $publication, $zernio, $contas)['ids'];
        };

        $results = [];
        foreach ($destinos as ['n' => $n, 'perfil' => $perfil, 'legado' => $legado]) {
            $platform = (string) ($n['platform'] ?? '');
            if ($platform === '' || $platform === 'blog') {
                continue; // sem plataforma, ou blog (rede descontinuada)
            }
            $text = trim((string) ($n['text'] ?? $publication->content_text ?? ''));
            if ($text === '') {
                continue;
            }
            // Mídia do snapshot DESTA rede; publicações antigas (sem snapshot por rede) caem
            // na mídia geral do registro. Anti-SSRF: revalida CADA URL contra o nosso storage
            // (isOwnMediaUrl) — snapshot antigo/adulterado com URL externa NÃO é repostado.
            $mediaSnap = array_values(array_filter(
                is_array($n['media'] ?? null) && ($n['media'] ?? []) !== [] ? $n['media'] : ($publication->media ?? []),
                fn ($m) => ! empty($m['url']) && StudioController::isOwnMediaUrl((string) $m['url']),
            ));
            // Imagens webp → JPEG (Instagram/TikTok só aceitam JPG/PNG; detecção por magic bytes).
            $media = PublishService::normalizeMediaForPublish(
                array_map(fn ($m) => ['type' => (string) ($m['kind'] ?? 'image'), 'url' => (string) $m['url']], $mediaSnap)
            );
            $snap = ['text' => $text, 'media' => $mediaSnap];
            if ($perfil) {
                // De qual perfil é esta entrega: o histórico guarda um resultado por perfil + rede.
                $snap += ['profile_id' => (int) $perfil->id, 'profile' => (string) $perfil->name];
                if ($legado) {
                    $snap['resolve_legado'] = true;
                }
            }

            $accountId = $contasDe($perfil)[$platform] ?? null;
            if (! $accountId) {
                if ($reportUnconnected) {
                    $results[] = array_merge(['platform' => $platform, 'ok' => false, 'detail' => 'conta não conectada'], $snap);
                }

                continue; // republish: pula sem tocar no registro (não rebaixa)
            }
            $title = $platform === 'youtube' ? mb_substr($publication->keyword ?: 'Vídeo', 0, 95) : null;
            // Reddit: reusa o alvo (comunidade r/ ou perfil u/) salvo no snapshot da rede, com o
            // MESMO contrato do PublishService (título + forceSelf quando há corpo e mídia).
            $platformData = [];
            if ($platform === 'reddit' && ! empty($n['subreddit'])) {
                $formato = PublishService::redditFormato($n['reddit_formato'] ?? null);
                $platformData = PublishService::redditPlatformData((string) $n['subreddit'], $text, $media !== [], $formato, (string) ($n['reddit_title'] ?? ''));
                $snap['subreddit'] = (string) $n['subreddit'];
                $snap['reddit_formato'] = $formato;
                $snap['reddit_title'] = $platformData['title'];
            } elseif ($platform === 'reddit') {
                // Snapshot antigo (anterior a 2026-08-04) não guardou comunidade porque ela era
                // opcional. Repostar assim mandaria de novo pro "padrão da conta" — o mesmo alvo
                // errado, agora repetido. Falha explícita: o cliente republica pelo Estúdio,
                // onde escolhe a comunidade.
                $results[] = array_merge(['platform' => $platform, 'ok' => false,
                    'detail' => 'sem comunidade (subreddit) no registro — republique pelo Estúdio escolhendo a comunidade'], $snap);

                continue;
            }
            // TikTok FOTO-POST (sem vídeo na mídia): o texto vira o TÍTULO do slideshow (teto 90).
            $isPhotoPost = ! array_filter($media, fn ($m) => ($m['type'] ?? '') === 'video');
            $postText = match (true) {
                $platform === 'tiktok' && $isPhotoPost => PublishService::tiktokPhotoTitle($text),
                $platform === 'reddit' => PublishService::redditContent($text, $media, (bool) ($platformData['forceSelf'] ?? false)),
                default => $text,
            };
            $res = $zernio->createPost($platform, $accountId, $postText, $title, $media, true, $platformData);
            // Reddit no formato imagem: o corpo entra como 1º comentário (ver PublishService —
            // post de imagem não tem corpo). Best-effort: falha aqui não invalida a republicação.
            if ($platform === 'reddit' && ($res['ok'] ?? false) && ! empty($res['id'])
                && empty($platformData['forceSelf']) && $media !== []
                && ($corpo = PublishService::redditBody($text)) !== '') {
                $c = $zernio->commentOnPost((string) $res['id'], $accountId, $corpo);
                $res = array_merge($res, $c['ok'] ? ['comment_id' => $c['commentId'] ?? null] : ['comment_error' => $c['detail'] ?? 'falhou']);
            }
            $results[] = array_merge(['platform' => $platform], $res, $snap);
        }

        return $results;
    }

    /** Grava o resultado do repost no mesmo registro (merge por rede) e devolve o status atualizado. */
    private function recordAndRespond(Publication $publication, array $results): JsonResponse
    {
        // A rede que foi ao ar por aqui também fica anotada no rascunho de origem (publish.done):
        // sem isso, um envio seguinte pelo Estúdio ou pelo piloto publicava nela de novo.
        if ($publication->source_type === 'draft' && ($d = Draft::where('tenant_id', $publication->tenant_id)->find((int) $publication->source_id))) {
            foreach ($results as $res) {
                if (! empty($res['ok']) && ($rede = (string) ($res['platform'] ?? '')) !== '') {
                    // Marca no perfil EM QUE foi ao ar (o do histórico), nunca no padrão da marca.
                    $pid = isset($res['profile_id']) ? (int) $res['profile_id'] : null;
                    $nome = (string) ($res['profile'] ?? '');
                    PublishService::marcaFeito($d, PublishService::chaveFeito($pid, $nome, $rede), $res, $pid, $nome, $rede);
                }
            }
        }

        $updated = Publication::record(
            $publication->tenant_id,
            $publication->source_type,
            (string) $publication->source_id,
            (string) $publication->keyword,
            $publication->content_text,
            $publication->media ?? [],
            $results,
        );

        $okNow = count(array_filter($results, fn ($r) => ! empty($r['ok'])));

        return response()->json([
            'ok' => true,
            'reposted_ok' => $okNow,
            'reposted_fail' => count($results) - $okNow,
            'status' => $updated?->status ?? $publication->fresh()?->status,
            'networks' => $updated?->networks ?? [],
        ]);
    }
}
