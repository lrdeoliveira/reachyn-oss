<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Piloto;
use App\Models\PilotoRodada;
use App\Models\Profile;
use App\Services\Piloto\EstudioInterno;
use App\Services\Piloto\PilotoMotor;
use App\Services\ZernioService;
use App\Support\CanalDoPerfil;
use App\Support\CancelaGeracao;
use App\Support\MarcaAtiva;
use App\Support\Networks;
use App\Support\Piloto\AgendamentosDaPeca;
use App\Support\Piloto\Aprendizados;
use App\Support\Piloto\DestinosAprovados;
use App\Support\Piloto\Estados;
use App\Support\Piloto\EstiloDaPeca;
use App\Support\Piloto\EstilosDeTrilha;
use App\Support\Piloto\OrcamentoDoPiloto;
use App\Support\Piloto\PacoteRecusado;
use App\Support\Piloto\PadraoDaSemana;
use App\Support\Piloto\PrevisaoDeCusto;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 🤖 Piloto automático do perfil — telas "Piloto automático" e "Para aprovar".
 * Só para operadores (decisão de 2026-12-12: uso interno até a Fase 5).
 */
class PilotoController extends Controller
{
    public function __construct(private PilotoMotor $motor, private EstudioInterno $estudio) {}

    private function tenantId(Request $r): int
    {
        abort_unless($r->user()?->isOperator(), 403, 'Restrito a operadores.');
        $t = MarcaAtiva::obrigatoria($r);

        return (int) $t->id;
    }

    private function piloto(Request $r, int $id): Piloto
    {
        return Piloto::where('tenant_id', $this->tenantId($r))->findOrFail($id);
    }

    private function rodada(Request $r, int $id): PilotoRodada
    {
        return PilotoRodada::where('tenant_id', $this->tenantId($r))->with('piloto')->findOrFail($id);
    }

    /** GET /api/piloto/trilhas → estilos prontos de trilha (nome na tela + pedido que vai para a IA). */
    public function trilhas(Request $r): JsonResponse
    {
        $this->tenantId($r);

        return response()->json(['ok' => true, 'estilos' => EstilosDeTrilha::paraTela()]);
    }

    /**
     * POST /api/piloto/trilha-amostra { estilo, modelo } → amostra de 15 s de um estilo pronto
     * numa IA de música do catálogo. A primeira escuta gera a faixa (custa uma música) e ela fica
     * guardada num rascunho próprio, na galeria; as seguintes só devolvem o endereço.
     * Resposta: { url } pronta, ou { pendente: true } enquanto gera (a tela pergunta de novo).
     */
    public function amostraDaTrilha(Request $r): JsonResponse
    {
        $tid = $this->tenantId($r);
        $data = $r->validate(['estilo' => 'required|string|max:40', 'modelo' => 'required|string|max:80']);
        $pedido = EstilosDeTrilha::pedido($data['estilo']);
        $gm = GenModel::resolveSelectable($data['modelo'], 'audio', MarcaAtiva::de($r)?->plan);
        if ($pedido === null || ! $gm || $gm->slug !== $data['modelo'] || ($gm->subtype ?? '') !== 'music') {
            return response()->json(['ok' => false, 'error' => 'Esta combinação de estilo e IA não tem amostra.'], 422);
        }
        $nome = mb_substr('amostra de trilha · '.EstilosDeTrilha::LISTA[$data['estilo']]['nome'].' · '.$gm->display_name, 0, 190);
        $d = Draft::where('tenant_id', $tid)->where('keyword', $nome)->orderByDesc('id')->first();
        foreach ((array) ($d?->media ?? []) as $m) {
            if (is_array($m) && ($m['kind'] ?? '') === 'audio' && ! empty($m['url'])) {
                return response()->json(['ok' => true, 'url' => (string) $m['url']]);
            }
        }
        // Já pedida há pouco: só espera. Pedido velho sem faixa = falhou; pede outra.
        if ($d && $d->created_at && $d->created_at->gt(now()->subMinutes(10))) {
            return response()->json(['ok' => true, 'pendente' => true]);
        }
        $d = Draft::create(['tenant_id' => $tid, 'keyword' => $nome]);
        $res = $this->estudio->naMarca(MarcaAtiva::idObrigatorio($r))->chamar($r->user(), StudioController::class, 'studioMusic', [
            'draftId' => $d->id, 'prompt' => $pedido, 'instrumental' => true, 'seconds' => 15, 'model' => $gm->slug,
        ]);
        if (! $res['ok']) {
            $d->delete();

            return response()->json(['ok' => false, 'error' => $res['erro'] ?: 'Não deu para gerar a amostra agora.'], $res['status'] >= 400 ? $res['status'] : 502);
        }

        return response()->json(['ok' => true, 'pendente' => true]);
    }

    /** GET /api/piloto → pilotos da marca com o resumo de cada um. */
    public function index(Request $r): JsonResponse
    {
        $tid = $this->tenantId($r);
        $pilotos = Piloto::where('tenant_id', $tid)->orderBy('id')->get()->map(fn (Piloto $p) => $this->resumo($p));

        return response()->json([
            'ok' => true,
            'ligado_no_servidor' => (bool) config('piloto.ativo'),
            'pilotos' => $pilotos,
            'perfis' => Profile::where('tenant_id', $tid)->orderByDesc('is_default')->orderBy('id')->get(['id', 'name', 'is_default']),
        ]);
    }

    /**
     * GET /api/piloto/central → só o que a Central de Tarefas mostra: peças trabalhando (com o
     * piloto ligado) e peças esperando o dono. A Central consultava /api/piloto inteiro a cada 30 s
     * (configuração, histórico, aprendizados, estilo) e decidia sozinha quais estados contavam,
     * deixando de fora "aguardando quadros" (revisão de 2026-12-13). A lista é a de Estados.
     */
    public function central(Request $r): JsonResponse
    {
        $tid = $this->tenantId($r);
        $trabalhando = array_values(array_diff(Estados::AUTOMATICOS, [Estados::AGENDADA]));
        $ativos = Piloto::where('tenant_id', $tid)->where('ativo', true)->pluck('id')->all();
        $rodadas = PilotoRodada::where('tenant_id', $tid)->visiveis()
            ->where(fn ($q) => $q->whereIn('estado', Estados::ESPERAM)
                ->orWhere(fn ($q2) => $q2->whereIn('estado', $trabalhando)->whereIn('piloto_id', $ativos)))
            ->with('piloto')->orderBy('id')->limit(50)->get();

        return response()->json([
            'ok' => true,
            'esperam' => Estados::ESPERAM,
            'trabalhando' => $trabalhando,
            'rodadas' => $rodadas->map(fn (PilotoRodada $x) => [
                'id' => $x->id, 'tema' => $x->tema, 'estado' => $x->estado,
                'estado_nome' => Estados::NOMES[$x->estado] ?? $x->estado,
                'andamento' => $this->andamento($x),
            ])->values(),
        ]);
    }

    /** POST /api/piloto → cria ou atualiza a configuração (nasce desligado). */
    public function store(Request $r): JsonResponse
    {
        $tid = $this->tenantId($r);
        // Campos de cada dia do padrão: valem para `config.semana` (formato antigo) e para cada dia de
        // cada variação em `config.semanas`.
        $camposDoDia = [
            'estilo' => 'nullable|string|max:60', 'legendas' => 'nullable|boolean', 'musica' => 'nullable|boolean',
            'narracao' => 'nullable|boolean', 'idioma' => 'nullable|string|in:pt-BR,en-US', 'assunto' => 'nullable|string|max:200',
            'publico' => 'nullable|string|max:200', 'tom' => 'nullable|string|max:200', 'perfis' => 'nullable|array|max:10',
            'perfis.*' => 'integer', 'voz' => 'nullable|string|max:120', 'voz_modelo' => 'nullable|string|max:80',
            'legenda' => 'nullable|array|max:12', 'trilha' => 'nullable|array|max:6', 'trilha.fonte' => 'nullable|string|in:ia,faixa',
            'trilha.modelo' => 'nullable|string|max:80', 'trilha.estilo' => 'nullable|string|max:300',
            'trilha.url' => 'nullable|string|max:2048', 'trilha.volume' => 'nullable|integer|min:0|max:100',
        ];
        $regrasDoDia = [];
        foreach ($camposDoDia as $campo => $regra) {
            $regrasDoDia["config.semana.*.$campo"] = $regra;
            $regrasDoDia["config.semanas.*.*.$campo"] = $regra;
        }
        $data = $r->validate([
            'id' => 'nullable|integer',
            // Em branco = sem nome: o piloto aparece só como "Piloto automático".
            'nome' => 'nullable|string|max:80',
            // Em branco = automático: o motor escolhe a partir do que a marca já tem.
            'assunto' => 'nullable|string|min:3|max:120',
            'videos_por_semana' => 'required|integer|min:1|max:7',
            'formatos' => 'required|array|min:1|max:2',
            'formatos.*' => 'string|in:9:16,16:9',
            'profile_ids' => 'required|array|min:1|max:10',
            'profile_ids.*' => 'integer',
            'teto_semanal' => 'nullable|integer|min:0|max:1000000',
            'config' => 'nullable|array',
            'config.cenas' => 'nullable|integer|min:2|max:12',
            'config.duracao' => 'nullable|string|in:5,6,8,10',
            'config.filme' => 'nullable|integer|in:0,15,30,45,60,90',
            'config.estilo' => 'nullable|string|max:40',
            'config.modelo' => 'nullable|string|max:80',
            'config.voz' => 'nullable|string|max:64',
            'config.publico' => 'nullable|string|max:200',
            'config.tom' => 'nullable|string|max:120',
            'config.evitar' => 'nullable|array|max:20',
            'config.evitar.*' => 'string|max:60',
            'config.pesquisar' => 'nullable|boolean',
            'config.estilos' => 'nullable|array|max:8',
            'config.estilos.*' => 'string|max:60',
            'config.legendas' => 'nullable|boolean',
            'config.musica' => 'nullable|boolean',
            'config.musica_fonte' => 'nullable|string|in:ia,faixa',
            'config.musica_url' => 'nullable|string|max:2048',
            'config.musica_modelo' => 'nullable|string|max:80',
            'config.musica_estilo' => 'nullable|string|max:300',
            'config.musica_volume' => 'nullable|integer|min:0|max:100',
            'config.legenda_tamanho' => 'nullable|string|in:pequena,media,grande',
            'config.semana' => 'nullable|array|max:7',
            'config.semanas' => 'nullable|array|max:'.PadraoDaSemana::MAX_VARIACOES,
            'config.semanas.*' => 'array|max:7',
            ...$regrasDoDia,
            'config.redes' => 'nullable|array',
            'config.conferir_quadros' => 'nullable|boolean',
            'config.estilo_do_canal' => 'nullable|boolean',
            'aplicar_em_aprovadas' => 'nullable|boolean',
        ], ['config.semanas.max' => 'Use no máximo '.PadraoDaSemana::MAX_VARIACOES.' variações de semana.']);
        // O que o piloto aprendeu só muda pela rota própria (aprendizados), nunca pelo formulário.
        unset($data['config']['aprendizados']);
        $aplicarNasAprovadas = (bool) ($data['aplicar_em_aprovadas'] ?? false);
        unset($data['aplicar_em_aprovadas']);
        // Variações da semana: `config.semanas` (lista de 1 a 4); `config.semana` sozinho, de cliente antigo,
        // é uma variação. Cada uma só guarda dias 1..7. `config.semana` salvo espelha a primeira.
        $atual = ! empty($data['id']) ? $this->piloto($r, (int) $data['id']) : null;
        $variacoes = null;
        $entrada = $data['config']['semanas'] ?? (isset($data['config']['semana']) ? [$data['config']['semana']] : null);
        unset($data['config']['semana'], $data['config']['semanas'], $data['config']['semanas_inicio']);
        if ($entrada !== null) {
            // validated() devolve as chaves fora de ordem (as vazias primeiro): a ordem das variações é a do cliente.
            $entrada = (array) $entrada;
            ksort($entrada);
            $variacoes = array_values(array_map(fn ($v) => array_intersect_key((array) $v, PadraoDaSemana::NOMES), $entrada));
            foreach ($variacoes as $i => $v) {
                if ($v === []) {
                    return response()->json(['ok' => false, 'error' => count($variacoes) > 1 ? 'Marque ao menos um dia na '.PadraoDaSemana::nomeDaVariacao($i).'.' : 'Marque ao menos um dia da semana.'], 422);
                }
            }
            if ($variacoes === []) {
                return response()->json(['ok' => false, 'error' => 'Marque ao menos um dia da semana.'], 422);
            }
        } elseif (! $atual?->temPadraoSalvo()) {
            // Piloto novo (ou nunca salvo com padrão) sem nenhum dia: o servidor não inventa dias.
            return response()->json(['ok' => false, 'error' => 'Marque ao menos um dia da semana.'], 422);
        }
        $rotuloDoDia = fn (int $i, int|string $dia): string => (PadraoDaSemana::NOMES[(int) $dia] ?? 'dia').(count($variacoes ?? []) > 1 ? ', '.PadraoDaSemana::nomeDaVariacao($i) : '');
        // Trilha (a geral e a de cada dia): a IA tem de ser um modelo de música do catálogo que este
        // plano pode usar, e a faixa pronta, um áudio do nosso acervo. Conferido aqui para o erro
        // aparecer ao salvar, e não dias depois, no meio de uma montagem.
        $plano = MarcaAtiva::de($r)?->plan;
        $confere = function (string $modelo, string $fonte, string $url) use ($plano): array|string {
            if ($modelo !== '') {
                $gm = GenModel::resolveSelectable($modelo, 'audio', $plano);
                if (! $gm || $gm->slug !== $modelo || ($gm->subtype ?? '') !== 'music') {
                    return 'Escolha uma IA de música da lista.';
                }
            }
            if ($fonte !== 'faixa') {
                return ['url' => $url];
            }
            $faixa = StudioController::ownMediaUrl($url);
            $ext = strtolower((string) pathinfo((string) parse_url((string) $faixa, PHP_URL_PATH), PATHINFO_EXTENSION));
            if ($faixa === null || ! in_array($ext, ['mp3', 'm4a', 'aac', 'wav', 'ogg', 'opus', 'flac'], true)) {
                return 'Escolha uma faixa de áudio do seu acervo para a trilha.';
            }

            return ['url' => $faixa];
        };
        $geral = $confere(trim((string) ($data['config']['musica_modelo'] ?? '')), (string) ($data['config']['musica_fonte'] ?? ''), (string) ($data['config']['musica_url'] ?? ''));
        if (is_string($geral)) {
            return response()->json(['ok' => false, 'error' => $geral], 422);
        }
        if (($data['config']['musica_fonte'] ?? '') === 'faixa') {
            $data['config']['musica_url'] = $geral['url'];
        }
        foreach ($variacoes ?? [] as $i => $semanaDaVariacao) {
            foreach ($semanaDaVariacao as $dia => $doDia) {
                $t = is_array($doDia) ? ($doDia['trilha'] ?? null) : null;
                if (! is_array($t) || $t === []) {
                    continue;
                }
                $ok = $confere(trim((string) ($t['modelo'] ?? '')), (string) ($t['fonte'] ?? ''), (string) ($t['url'] ?? ''));
                if (is_string($ok)) {
                    return response()->json(['ok' => false, 'error' => $ok.' ('.$rotuloDoDia($i, $dia).')'], 422);
                }
                if (($t['fonte'] ?? '') === 'faixa') {
                    $variacoes[$i][$dia]['trilha']['url'] = $ok['url'];
                }
            }
        }
        $perfis = Profile::where('tenant_id', $tid)->whereIn('id', $data['profile_ids'])->pluck('id')->map(fn ($i) => (int) $i)->values()->all();
        if ($perfis === []) {
            return response()->json(['ok' => false, 'error' => 'Escolha ao menos um perfil de publicação desta marca.'], 422);
        }
        // Padrão da semana: os dias marcados são a cadência (um vídeo por dia marcado).
        if ($variacoes !== null) {
            // Perfis do dia: só os que o piloto publica (e, por isso, só desta marca).
            foreach ($variacoes as $i => $semanaDaVariacao) {
                foreach ($semanaDaVariacao as $dia => $doDia) {
                    $fora = array_diff(PadraoDaSemana::ids($doDia['perfis'] ?? null), $perfis);
                    if ($fora !== []) {
                        return response()->json(['ok' => false, 'error' => 'Os perfis de '.mb_strtolower($rotuloDoDia($i, $dia)).' precisam estar entre os perfis de publicação do piloto desta marca.'], 422);
                    }
                }
            }
            // Dia que repete o geral fica em branco (herda): assunto, público, tom e perfis.
            $geral = $this->geral($data, $atual);
            $variacoes = array_map(fn (array $v) => PadraoDaSemana::semHerdado($v, $geral['assunto'], $geral['publico'], $geral['tom'], $perfis), $variacoes);
            $data['config']['semanas'] = $variacoes;
            $data['config']['semana'] = $variacoes[0];
            // O rodízio conta semanas a partir da segunda em que as variações foram salvas pela primeira
            // vez ou mudaram de quantidade.
            $antigo = (array) ($atual?->config ?? []);
            $antes = is_array($antigo['semanas'] ?? null) && $antigo['semanas'] !== [] ? count($antigo['semanas']) : (is_array($antigo['semana'] ?? null) && $antigo['semana'] !== [] ? 1 : 0);
            $inicio = $antigo['semanas_inicio'] ?? null;
            $data['config']['semanas_inicio'] = $antes === count($variacoes) && is_string($inicio) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $inicio)
                ? $inicio : PadraoDaSemana::segundaDa(CarbonImmutable::now(PadraoDaSemana::FUSO))->format('Y-m-d');
            // "Vídeos por semana" = o MAIOR número de dias entre as variações: é o teto de peças vivas
            // (estoque) do piloto, igual em toda semana do rodízio.
            $data['videos_por_semana'] = max(array_map('count', $variacoes));
        }
        $campos = [
            'nome' => trim((string) ($data['nome'] ?? '')), 'assunto' => trim((string) ($data['assunto'] ?? '')),
            'videos_por_semana' => (int) $data['videos_por_semana'],
            'formatos' => array_values(array_unique($data['formatos'])),
            'profile_ids' => $perfis,
            'teto_semanal' => (int) ($data['teto_semanal'] ?? 0),
            'config' => $data['config'] ?? [],
        ];
        if (! empty($data['id'])) {
            $p = $atual;
            $campos['config'] = array_merge((array) $p->config, $campos['config']); // o que a tela não manda fica como está
            // Peça aprovada antes de existir a gravação: grava os destinos de ANTES da mudança.
            $this->gravarDestinosAprovados($p);
            $p->update($campos);
            $this->alinharEstiloDasPecas($p->fresh());
        } else {
            $p = Piloto::create($campos + ['tenant_id' => $tid, 'user_id' => $r->user()->id, 'ativo' => false]);
        }
        $p = $p->fresh();
        // Peças aprovadas e ainda não publicadas mantêm os destinos aprovados (revisão 8, B2): a
        // resposta lista as que a nova semana mudaria; aplicar nelas é decisão explícita.
        $afetadas = $this->afetadasPelaConfig($p);
        if ($aplicarNasAprovadas && $afetadas !== []) {
            // Dia que saiu da semana e formato novo não entram por este atalho: pedem a confirmação própria.
            $semDia = array_column(array_filter($afetadas, fn (array $a) => ! $a['dia_saiu']), 'id');
            $this->aplicarNasAprovadas($p, $semDia, (string) ($r->user()?->name ?? 'você'), ['distribuir' => true, 'formatos' => false]);
            $afetadas = $this->afetadasPelaConfig($p);
        }

        return response()->json(['ok' => true, 'piloto' => $this->resumo($p->fresh()), 'afetadas' => $afetadas, 'versao' => DestinosAprovados::versao($p, $afetadas)]);
    }

    /** Peças aprovadas que ainda não foram à Agenda: é nelas que os destinos aprovados valem. */
    private function aprovadasNaoAgendadas(Piloto $p)
    {
        return $p->rodadas()->visiveis()->whereIn('estado', PilotoMotor::ESTADOS_DESTINO_FIXO)->get();
    }

    /** Grava os destinos aprovados nas peças que passaram do roteiro sem que eles tenham sido gravados. */
    private function gravarDestinosAprovados(Piloto $p): void
    {
        foreach ($this->aprovadasNaoAgendadas($p) as $x) {
            $dados = (array) ($x->dados ?? []);
            if (PilotoMotor::aprovado($dados) === null) {
                PilotoRodada::where('id', $x->id)->where('estado', $x->estado)->update(['dados' => json_encode(PilotoMotor::comAprovacao($p, $dados))]);
            }
        }
    }

    /**
     * Peças aprovadas cujos destinos gravados diferem do que a configuração de agora daria (perfis,
     * redes, formato acrescentado ou dia que saiu da semana). Elas continuam com o que foi aprovado.
     *
     * @return list<array<string,mixed>>
     */
    private function afetadasPelaConfig(Piloto $p): array
    {
        return DestinosAprovados::afetadas($p, $this->aprovadasNaoAgendadas($p));
    }

    /**
     * Aplica a configuração de agora às peças `$ids` com as confirmações dadas (ver PilotoMotor::comAprovacao).
     *
     * @param  array<int,int>  $ids
     * @param  array{formatos?:bool,distribuir?:bool}  $confirmado
     * @param  array<int|string,int|string>  $dias  rodada => novo dia (int) ou 'manter'
     */
    private function aplicarNasAprovadas(Piloto $p, array $ids, string $quem, array $confirmado = ['distribuir' => true, 'formatos' => true], array $dias = []): int
    {
        $n = 0;
        foreach ($this->aprovadasNaoAgendadas($p) as $x) {
            if (! in_array($x->id, $ids, true)) {
                continue;
            }
            $escolha = $dias[$x->id] ?? null;
            $produz = in_array($x->estado, DestinosAprovados::ESTADOS_PRODUZ, true);
            $opcoes = [
                'distribuir' => (bool) ($confirmado['distribuir'] ?? false),
                'formatos' => (bool) ($confirmado['formatos'] ?? false) && $produz,
                'dia' => is_numeric($escolha) ? (int) $escolha : null,
            ];
            $dados = PilotoMotor::comAprovacao($p, (array) ($x->dados ?? []), true, $opcoes);
            if (PilotoRodada::where('id', $x->id)->where('estado', $x->estado)->update(['dados' => json_encode($dados)]) === 1) {
                $texto = array_filter([
                    $opcoes['distribuir'] ? 'Destinos atualizados para a configuração nova do piloto' : null,
                    $opcoes['formatos'] ? 'Formato novo liberado para produzir' : null,
                    $opcoes['distribuir'] && $escolha === 'manter' ? 'data mantida' : null,
                    $opcoes['distribuir'] && is_numeric($escolha) ? 'novo dia: '.(PadraoDaSemana::NOMES[(int) $escolha] ?? $escolha) : null,
                ]);
                PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'texto' => implode('; ', $texto), 'quem' => $quem]);
                $n++;
            }
        }

        return $n;
    }

    /**
     * POST /api/piloto/{id}/aplicar-em-aprovadas {confirmar?, produzir_formatos?, versao, rodadas?: [ids], dias?: {rodada: dia|"manter"}}
     *
     * Aplica a configuração ATUAL às peças aprovadas que ainda não foram à Agenda e que a mudança
     * afetaria. Duas confirmações separadas (revisão 9, C2): `confirmar` libera a DISTRIBUIÇÃO (perfis,
     * redes, dia) e `produzir_formatos` libera RENDERIZAR um formato acrescentado depois da aprovação
     * (custo adicional na lista). Sem nenhuma = 422 com a lista (nada muda). `versao` é a da lista que a
     * tela mostrou: se a configuração ou as peças mudaram desde então = 409 com a lista nova. Peça cujo
     * dia saiu da semana exige, ao confirmar a distribuição, `dias[id]` = novo dia da semana ou "manter"
     * (a data fica de propósito); sem isso = 422 `precisa_dia`. `rodadas` limita a quais peças.
     */
    public function aplicarEmAprovadas(Request $r, int $id): JsonResponse
    {
        $p = $this->piloto($r, $id);
        $data = $r->validate([
            'confirmar' => 'nullable|boolean', 'produzir_formatos' => 'nullable|boolean', 'versao' => 'nullable|string|max:64',
            'rodadas' => 'nullable|array|max:100', 'rodadas.*' => 'integer',
            'dias' => 'nullable|array|max:100', 'dias.*' => 'nullable',
        ]);
        $afetadas = $this->afetadasPelaConfig($p);
        $versao = DestinosAprovados::versao($p, $afetadas);
        $distribuir = (bool) ($data['confirmar'] ?? false);
        $formatos = (bool) ($data['produzir_formatos'] ?? false);
        if (! $distribuir && ! $formatos) {
            return response()->json(['ok' => false, 'error' => 'Confirme para aplicar a configuração nova às peças aprovadas.', 'precisa_confirmar' => true, 'afetadas' => $afetadas, 'versao' => $versao], 422);
        }
        if (($data['versao'] ?? null) !== $versao) {
            $msg = isset($data['versao']) ? 'A configuração mudou desde que você abriu esta lista (talvez em outra aba). Revise e confirme de novo.' : 'Falta a versão da lista exibida. Reabra a lista e confirme de novo.';

            return response()->json(['ok' => false, 'error' => $msg, 'desatualizada' => true, 'afetadas' => $afetadas, 'versao' => $versao], isset($data['versao']) ? 409 : 422);
        }
        $ids = array_column($afetadas, 'id');
        if (isset($data['rodadas'])) {
            $ids = array_values(array_intersect($ids, array_map('intval', $data['rodadas'])));
        }
        $dias = [];
        if ($distribuir) {
            $faltam = [];
            foreach ($afetadas as $a) {
                if (! in_array($a['id'], $ids, true) || ! $a['dia_saiu']) {
                    continue;
                }
                $escolha = ((array) ($data['dias'] ?? []))[$a['id']] ?? null;
                // O novo dia tem de ser um dia da variação da própria peça (`dias_disponiveis`).
                if ($escolha === 'manter' || (is_numeric($escolha) && in_array((int) $escolha, array_column($a['dias_disponiveis'], 'dia'), true))) {
                    $dias[$a['id']] = $escolha === 'manter' ? 'manter' : (int) $escolha;
                } else {
                    $faltam[] = $a;
                }
            }
            if ($faltam !== []) {
                return response()->json(['ok' => false, 'error' => 'O dia aprovado saiu da semana: escolha o novo dia ou confirme que a data fica.', 'precisa_dia' => true,
                    'afetadas' => $afetadas, 'versao' => $versao, 'rodadas_sem_dia' => array_column($faltam, 'id')], 422);
            }
        }
        $n = $this->aplicarNasAprovadas($p, $ids, (string) ($r->user()?->name ?? 'você'), ['distribuir' => $distribuir, 'formatos' => $formatos], $dias);
        $restantes = $this->afetadasPelaConfig($p);

        return response()->json(['ok' => true, 'aplicadas' => $n, 'afetadas' => $restantes, 'versao' => DestinosAprovados::versao($p, $restantes), 'piloto' => $this->resumo($p->fresh())]);
    }

    /**
     * Assunto, público e tom gerais que valem para o piloto depois deste salvamento (o que a tela
     * não manda continua o que está salvo).
     *
     * @return array{assunto:string,publico:string,tom:string}
     */
    private function geral(array $data, ?Piloto $atual): array
    {
        $antigo = $atual ? (array) $atual->config : [];

        return [
            'assunto' => trim((string) ($data['assunto'] ?? '')),
            'publico' => trim((string) ($data['config']['publico'] ?? $antigo['publico'] ?? '')),
            'tom' => trim((string) ($data['config']['tom'] ?? $antigo['tom'] ?? '')),
        ];
    }

    /**
     * O estilo é definido só aqui, no padrão da semana. Peça que ainda não entrou em produção
     * (escolhendo tema, pesquisando, roteirizando ou esperando o sim do roteiro) passa a seguir o
     * estilo do dia dela assim que o padrão é salvo. Se a troca é entre Vox e outro estilo e o
     * roteiro já existe, ele é reescrito no estilo novo (as cenas são descritas de outro jeito).
     */
    private function alinharEstiloDasPecas(Piloto $p): void
    {
        $cfg = $p->cfg();
        $antes = [Estados::TEMA, Estados::FONTES, Estados::ROTEIRO, Estados::AGUARDANDO_ROTEIRO];
        foreach ($p->rodadas()->whereIn('estado', $antes)->get() as $x) {
            $dados = $x->dados ?? [];
            $novo = (string) (PadraoDaSemana::semanaDaPeca($cfg, $dados)[(int) ($dados['dia'] ?? 0)]['estilo'] ?? '');
            if ($novo === '' || ! isset($dados['estilo']) || $dados['estilo'] === $novo) {
                continue;
            }
            $mudouDeFamilia = EstiloDaPeca::resolver($dados['estilo'])['vox'] !== EstiloDaPeca::resolver($novo)['vox'];
            $dados['estilo'] = EstiloDaPeca::validos([$novo])[0];
            $campos = ['dados' => json_encode($dados)];
            if ($mudouDeFamilia && $x->estado === Estados::AGUARDANDO_ROTEIRO) {
                $campos += ['estado' => Estados::ROTEIRO, 'tentativas' => 0, 'erro' => null, 'roteiro' => json_encode([])];
            }
            // Só mexe se a peça continua onde estava: o tique pode tê-la avançado neste instante.
            PilotoRodada::where('id', $x->id)->where('estado', $x->estado)->update($campos);
        }
    }

    /** POST /api/piloto/{id}/ligar {ligado: bool} */
    public function ligar(Request $r, int $id): JsonResponse
    {
        $p = $this->piloto($r, $id);
        $ligado = $r->boolean('ligado');
        // Ligar exige o estilo de cada dia escolhido e SALVO (o que está só na tela não conta).
        if ($ligado && ($aviso = $p->avisoDeEstilo()) !== null) {
            return response()->json(['ok' => false, 'error' => $aviso, 'estilos_faltando' => $p->estilosFaltando()], 422);
        }
        $p->update(['ativo' => $ligado, 'user_id' => $r->user()->id, 'aviso' => null]);

        return response()->json(['ok' => true, 'piloto' => $this->resumo($p->fresh())]);
    }

    /** GET /api/piloto/aprovar → o que espera o sim do dono (os dois portões). */
    public function fila(Request $r): JsonResponse
    {
        $tid = $this->tenantId($r);
        $itens = PilotoRodada::where('tenant_id', $tid)->visiveis()->whereIn('estado', Estados::ESPERAM)
            ->orderBy('id')->get()->map(fn (PilotoRodada $x) => $this->rodadaJson($x));

        return response()->json(['ok' => true, 'itens' => $itens]);
    }

    /** POST /api/piloto/rodadas/{id}/aprovar-roteiro {beats?} → libera a produção. */
    public function aprovarRoteiro(Request $r, int $id): JsonResponse
    {
        $x = $this->rodada($r, $id);
        if ($x->estado !== Estados::AGUARDANDO_ROTEIRO) {
            return response()->json(['ok' => false, 'error' => 'Este roteiro não está esperando aprovação.'], 409);
        }
        $data = $r->validate([
            'tema' => 'nullable|string|max:300',
            'beats' => 'nullable|array|min:2|max:12',
            'beats.*.caption' => 'nullable|string|max:200',
            'beats.*.script' => 'required_with:beats|string|max:600',
            'beats.*.image_prompt' => 'nullable|string|max:1200',
            'estilo' => 'nullable|string|max:60',
        ]);
        if (! empty($data['estilo'])) {
            // Troca de estilo no portão: só vale estilo do catálogo que exista para vídeo.
            $dados = $x->dados ?? [];
            $antes = EstiloDaPeca::resolver($dados['estilo'] ?? null);
            $dados['estilo'] = EstiloDaPeca::validos([$data['estilo']])[0];
            $x->dados = $dados;
            $depois = EstiloDaPeca::resolver($dados['estilo']);
            // O roteiro do Vox descreve cada cena como colagem de papel; o dos outros estilos, como
            // cena filmável. Trocar entre os dois e seguir com o mesmo roteiro misturava os estilos
            // (colagem pintada de realismo, 2026-12-12). Por isso a peça volta a ser roteirizada no
            // estilo novo e passa de novo pelo portão.
            if ($antes['vox'] !== $depois['vox']) {
                $voltou = PilotoRodada::where('id', $x->id)->where('estado', Estados::AGUARDANDO_ROTEIRO)
                    ->update(['estado' => Estados::ROTEIRO, 'tentativas' => 0, 'erro' => null, 'roteiro' => json_encode([]), 'dados' => json_encode($dados)]);
                if ($voltou !== 1) {
                    return response()->json(['ok' => false, 'error' => 'Este roteiro já foi decidido.'], 409);
                }
                PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'de' => Estados::AGUARDANDO_ROTEIRO, 'para' => Estados::ROTEIRO,
                    'texto' => 'Estilo trocado para '.$depois['nome'].': roteiro reescrito', 'quem' => (string) ($r->user()?->name ?? 'você')]);

                return response()->json(['ok' => true, 'reescrever' => true, 'estilo' => $depois['nome'], 'rodada' => $this->rodadaJson($x->fresh())]);
            }
        }
        $edicao = '';
        if (! empty($data['beats'])) {
            // Edição do dono: troca só os campos da tela; o resto do beat (arte B, efeito) fica.
            $antigos = (array) $x->roteiro;
            $edicao = Aprendizados::daEdicao($antigos, $data['beats']);
            $novos = [];
            foreach ($data['beats'] as $i => $b) {
                $novos[] = array_merge(is_array($antigos[$i] ?? null) ? $antigos[$i] : [], array_filter($b, fn ($v) => $v !== null));
            }
            $x->roteiro = $novos;
        }
        if (! empty($data['tema'])) {
            $x->tema = $data['tema'];
        }
        $claimed = PilotoRodada::where('id', $x->id)->where('estado', Estados::AGUARDANDO_ROTEIRO)
            ->update(['estado' => Estados::PRODUCAO, 'tentativas' => 0, 'erro' => null, 'tema' => $x->tema, 'roteiro' => json_encode($x->roteiro),
                // A aprovação grava perfis, redes, formatos e dia: mudar a semana depois não os altera.
                'dados' => json_encode($x->piloto ? PilotoMotor::comAprovacao($x->piloto, (array) ($x->dados ?? []), true) : ($x->dados ?? []))]);
        if ($claimed !== 1) {
            return response()->json(['ok' => false, 'error' => 'Este roteiro já foi decidido.'], 409);
        }
        PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'de' => Estados::AGUARDANDO_ROTEIRO, 'para' => Estados::PRODUCAO,
            'texto' => $edicao !== '' ? 'Roteiro aprovado com edição' : 'Roteiro aprovado', 'quem' => (string) ($r->user()?->name ?? 'você')]);
        if ($edicao !== '' && $x->piloto) {
            Aprendizados::anotar((int) $x->tenant_id, 'roteiro_editado', $edicao, (string) $x->tema);
        }

        return response()->json(['ok' => true, 'rodada' => $this->rodadaJson($x->fresh())]);
    }

    /**
     * POST /api/piloto/rodadas/{id}/aprovar-pacote {pacotes?: {formato: {titulo_escolhido, descricao, tags, hashtags}}, versao}
     *
     * Revisão 8, B4: a decisão é atômica. Dentro de UMA transação, com a rodada travada: confere o
     * estado e a versão do pacote que a tela mostrou, valida o conjunto inteiro (nada é gravado
     * antes), grava os pacotes de todos os formatos e só então a decisão. Qualquer falha desfaz
     * tudo; a aprovação que perde a disputa não altera nenhum texto de nenhum formato.
     * `versao` é obrigatória: sem ela, 422 `precisa_versao` com a versão atual e o `material_pacote`.
     */
    public function aprovarPacote(Request $r, int $id): JsonResponse
    {
        $x = $this->rodada($r, $id);
        if ($x->estado !== Estados::AGUARDANDO_PACOTE) {
            return response()->json(['ok' => false, 'error' => 'Este vídeo não está esperando aprovação.'], 409);
        }
        $marca = MarcaAtiva::idObrigatorio($r);
        $editados = (array) $r->input('pacotes', []);
        $versao = $r->filled('versao') ? (string) $r->input('versao') : null;
        $usuario = $r->user();
        try {
            $erro = DB::transaction(function () use ($x, $marca, $editados, $versao, $usuario): ?JsonResponse {
                $atual = PilotoRodada::withoutGlobalScopes()->lockForUpdate()->find($x->id);
                if (! $atual || $atual->estado !== Estados::AGUARDANDO_PACOTE) {
                    return response()->json(['ok' => false, 'error' => 'Este vídeo já foi decidido.'], 409);
                }
                if ($versao === null) {
                    // Sem a versão que a tela mostrou não há como saber o que foi aprovado: a tela revisa e manda de novo.
                    return response()->json([
                        'ok' => false, 'error' => 'Falta a versão do pacote que a tela mostrou. Recarregue, confira e aprove de novo.',
                        'precisa_versao' => true, 'versao_pacote' => self::versaoDoPacote($atual), 'material_pacote' => self::materialDoPacote($atual),
                    ], 422);
                }
                if (! hash_equals(self::versaoDoPacote($atual), $versao)) {
                    return response()->json(['ok' => false, 'error' => 'O pacote mudou desde que a tela abriu. Recarregue e confira antes de aprovar.'], 409);
                }
                if ($fora = PilotoMotor::filmesSumidos($atual)) {
                    return response()->json(['ok' => false, 'error' => 'O filme '.implode(' e ', $fora).' '.PilotoMotor::AVISO_FILME_SUMIU], 409);
                }
                $dados = $atual->dados ?? [];
                // 1) Valida o conjunto inteiro, sem gravar nada.
                $plano = [];
                foreach ((array) ($dados['pecas'] ?? []) as $formato => $peca) {
                    $pacote = array_merge((array) ($peca['pacote'] ?? []), is_array($editados[$formato] ?? null) ? $editados[$formato] : []);
                    $draftId = (int) ($peca['draft_id'] ?? 0);
                    $d = $draftId > 0 ? Draft::where('tenant_id', $atual->tenant_id)->find($draftId) : null;
                    if (! $d) {
                        return response()->json(['ok' => false, 'error' => "Pacote {$formato}: a peça sumiu da galeria."], 422);
                    }
                    $plano[$formato] = ['draftId' => $draftId, 'pacote' => $pacote, 'youtube' => array_key_exists('youtube', (array) ($d->texts ?? []))];
                }
                // 2) Grava todos os pacotes (mesma rota da tela; a descrição vai para o texto do YouTube
                // quando ele é rede da peça). Falha em qualquer formato desfaz a transação inteira.
                foreach ($plano as $formato => $item) {
                    $pacote = $item['pacote'];
                    $res = $this->estudio->naMarca($marca)->chamar($usuario, PacoteController::class, 'update', [
                        'draftId' => $item['draftId'],
                        'titulos' => (array) ($pacote['titulos'] ?? []),
                        'titulo_escolhido' => (string) ($pacote['titulo_escolhido'] ?? ''),
                        'descricao' => (string) ($pacote['descricao'] ?? ''),
                        'tags' => (array) ($pacote['tags'] ?? []),
                        'hashtags' => (array) ($pacote['hashtags'] ?? []),
                        'aplicar_youtube' => $item['youtube'],
                    ], 'PATCH');
                    if (! $res['ok']) {
                        throw new PacoteRecusado("Pacote {$formato}: ".$res['erro']);
                    }
                    $dados['pecas'][$formato]['pacote'] = (array) ($res['dados']['pacote'] ?? $pacote);
                }
                // 3) A decisão, na mesma transação.
                $claimed = PilotoRodada::where('id', $atual->id)->where('estado', Estados::AGUARDANDO_PACOTE)
                    ->update(['estado' => Estados::ESTOQUE, 'tentativas' => 0, 'erro' => null, 'dados' => json_encode($dados)]);
                if ($claimed !== 1) {
                    throw new PacoteRecusado('Este vídeo já foi decidido.', 409);
                }
                PilotoRodada::registrar($atual->id, ['tipo' => 'decisao', 'de' => Estados::AGUARDANDO_PACOTE, 'para' => Estados::ESTOQUE,
                    'texto' => 'Vídeo aprovado para publicar', 'quem' => (string) ($usuario?->name ?? 'você')]);

                return null;
            });
        } catch (PacoteRecusado $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], $e->status);
        }
        if ($erro !== null) {
            return $erro;
        }

        return response()->json(['ok' => true, 'rodada' => $this->rodadaJson($x->fresh())]);
    }

    /**
     * Versão do pacote que a tela mostra: muda se qualquer formato teve o pacote regravado, a peça
     * trocou de rascunho, o FILME trocou (url da mídia) ou os destinos aprovados mudaram (perfis e
     * redes de cada formato). Revisão 9, C4: antes só valia o rascunho e o texto, e trocar o filme
     * ou o perfil mantinha a mesma versão. A tela devolve este valor ao aprovar (`versao`).
     */
    public static function versaoDoPacote(PilotoRodada $x): string
    {
        $itens = [];
        foreach ((array) ($x->dados['pecas'] ?? []) as $formato => $peca) {
            $itens[$formato] = [(int) ($peca['draft_id'] ?? 0), $peca['pacote'] ?? null];
        }
        $m = self::materialDoPacote($x, []); // sem nomes: a versão só usa ids
        $material = ['filmes' => $m['filmes'], 'perfis' => array_column($m['perfis'], 'id'), 'redes' => $m['redes']];

        return substr(sha1((string) json_encode([$itens, $material])), 0, 16);
    }

    /**
     * O que, além do texto, a pessoa aprova no portão do vídeo: o filme de cada formato e os
     * destinos gravados (perfis e redes por formato). Entra na versão do pacote e vai para a tela,
     * que mostra o que mudou quando a leitura traz outra versão.
     *
     * @return array{filmes:array<string,string>,perfis:array<int,array{id:int,nome:string}>,redes:array<string,array<int,string>>}
     */
    public static function materialDoPacote(PilotoRodada $x, ?array $nomes = null): array
    {
        $dados = (array) ($x->dados ?? []);
        $filmes = [];
        foreach ((array) ($dados['pecas'] ?? []) as $formato => $peca) {
            $filmes[(string) $formato] = (string) ($peca['filme_url'] ?? '');
        }
        $ids = $x->piloto ? PilotoMotor::perfisDaPeca($x->piloto, $dados) : array_map('intval', (array) (PilotoMotor::aprovado($dados)['perfis'] ?? []));
        sort($ids);
        $nomes ??= Profile::withoutGlobalScopes()->where('tenant_id', $x->tenant_id)->pluck('name', 'id')->all();
        $redes = [];
        foreach (array_keys($filmes) as $formato) {
            $lista = $x->piloto
                ? PilotoMotor::redesDoFormato($x->piloto, $dados, $formato)
                : array_map('strval', (array) (PilotoMotor::aprovado($dados)['redes'][$formato] ?? []));
            sort($lista);
            $redes[$formato] = array_values($lista);
        }

        return ['filmes' => $filmes,
            'perfis' => array_map(fn (int $i) => ['id' => $i, 'nome' => (string) ($nomes[$i] ?? '')], array_values($ids)),
            'redes' => $redes];
    }

    /**
     * POST /api/piloto/rodadas/{id}/aprovar-quadros → aprova os quadros parados de todas as cenas
     * e libera os clipes. Quadro que o dono quer outro é refeito antes, pelo botão da cena (mesma
     * rota do estúdio); aqui só se aprova o que está na tela.
     */
    public function aprovarQuadros(Request $r, int $id): JsonResponse
    {
        $x = $this->rodada($r, $id);
        if ($x->estado !== Estados::AGUARDANDO_QUADROS) {
            return response()->json(['ok' => false, 'error' => 'Estes quadros não estão esperando aprovação.'], 409);
        }
        // O que a tela mostrou: [{draft_id, index, frame_url, frame_fim_url}]. Opcional, para
        // telas antigas; quando vem, tem de bater com o que está gravado agora.
        $vistos = $r->validate(['vistos' => 'nullable|array|max:100', 'vistos.*.draft_id' => 'required|integer',
            'vistos.*.index' => 'required|integer|min:0', 'vistos.*.frame_url' => 'nullable|string|max:2000',
            'vistos.*.frame_fim_url' => 'nullable|string|max:2000'])['vistos'] ?? null;
        $dados = $x->dados ?? [];
        $vistosNaTela = [];
        foreach ((array) ($dados['pecas'] ?? []) as $formato => $peca) {
            // Só os formatos parados no portão. Um formato já pronto não volta a produzir.
            if (($peca['fase'] ?? '') !== 'conferir') {
                continue;
            }
            $d = Draft::where('tenant_id', $x->tenant_id)->find((int) ($peca['draft_id'] ?? 0));
            if (! $d) {
                return response()->json(['ok' => false, 'error' => "A peça {$formato} sumiu da galeria."], 409);
            }
            $faltam = array_filter(CenaController::quadrosDasCenas((array) ($d->story['vox'] ?? [])), fn ($q) => ! $q['pronto'] || $q['pendente']);
            if ($faltam !== []) {
                return response()->json(['ok' => false, 'error' => 'Ainda há quadro sendo refeito ('.implode(', ', array_map(fn ($i) => 'cena '.($i + 1), array_keys($faltam))).'). Espere terminar.'], 409);
            }
            $retrato = PilotoMotor::retratoDosQuadros($d);
            if ($vistos !== null) {
                $daTela = [];
                foreach ($vistos as $v) {
                    if ((int) $v['draft_id'] === $d->id) {
                        $daTela[(int) $v['index']] = [(string) ($v['frame_url'] ?? ''), (string) ($v['frame_fim_url'] ?? '')];
                    }
                }
                ksort($daTela);
                if ($daTela !== $retrato) {
                    return response()->json(['ok' => false, 'error' => 'Um quadro mudou desde que a tela abriu. Confira as imagens de novo antes de aprovar.'], 409);
                }
            }
            // Nada é gravado aqui: primeiro confere TODOS os formatos. Quem marca os quadros como
            // aprovados é o motor, na fase `aprovar_quadros`, e só se as imagens ainda forem estas.
            $dados['pecas'][$formato]['fase'] = 'aprovar_quadros';
            $dados['pecas'][$formato]['quadros_aprovados'] = $retrato;
            unset($dados['pecas'][$formato]['quadro_mudou']);
            $vistosNaTela[] = $formato;
        }
        if ($vistosNaTela === []) {
            return response()->json(['ok' => false, 'error' => 'Nenhum formato está esperando a conferência.'], 409);
        }
        $claimed = PilotoRodada::where('id', $x->id)->where('estado', Estados::AGUARDANDO_QUADROS)
            ->update(['estado' => Estados::PRODUCAO, 'tentativas' => 0, 'erro' => null, 'dados' => json_encode($dados), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return response()->json(['ok' => false, 'error' => 'Estes quadros já foram decididos.'], 409);
        }
        PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'de' => Estados::AGUARDANDO_QUADROS, 'para' => Estados::PRODUCAO,
            'texto' => 'Quadros aprovados', 'quem' => (string) ($r->user()?->name ?? 'você')]);

        return response()->json(['ok' => true, 'rodada' => $this->rodadaJson($x->fresh())]);
    }

    /**
     * POST /api/piloto/rodadas/{id}/recusar {motivo?} → vale em todos os portões. O motivo vira
     * uma nota na lista do que o piloto aprendeu; o dono decide se ela vira regra.
     */
    public function recusar(Request $r, int $id): JsonResponse
    {
        $x = $this->rodada($r, $id);
        if (! in_array($x->estado, Estados::ESPERAM, true)) {
            return response()->json(['ok' => false, 'error' => 'Só dá para recusar o que está esperando aprovação.'], 409);
        }
        $motivo = mb_substr(trim((string) $r->input('motivo', '')), 0, 300);
        $estado = $x->estado;
        // Revisão 8, B3: recusar também confere cada rascunho da peça. Horário ativo não é arquivado
        // em silêncio: a resposta lista os formatos e só segue com a confirmação explícita.
        $res = $this->fecharConferindoAgenda($x, [$estado], ['estado' => Estados::RECUSADA, 'erro' => $motivo ?: null, 'updated_at' => now()], $r->boolean('cancelar_agendamentos'));
        if ($res['pede'] !== null) {
            return $res['pede'];
        }
        if (! $res['mudou']) {
            return response()->json(['ok' => false, 'error' => 'Esta peça já foi decidida.'], 409);
        }
        OrcamentoDoPiloto::liberar((int) $x->id);
        PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'de' => $estado, 'para' => Estados::RECUSADA,
            'texto' => $motivo !== '' ? 'Recusada: '.mb_substr($motivo, 0, 200) : 'Recusada', 'quem' => (string) ($r->user()?->name ?? 'você')]);
        if ($motivo !== '' && $x->piloto) {
            $origem = match ($estado) {
                Estados::AGUARDANDO_ROTEIRO => 'roteiro_recusado',
                Estados::AGUARDANDO_QUADROS => 'quadros_recusados',
                default => 'video_recusado',
            };
            Aprendizados::anotar((int) $x->tenant_id, $origem, $motivo, (string) $x->tema);
        }

        return response()->json(['ok' => true, 'agendamentos_cancelados' => $res['cancelados']]);
    }

    /**
     * Fecha a peça (UPDATE condicional ao estado) conferindo CADA rascunho dela com trava, na mesma
     * transação. Com horário ativo e sem `$confirmar`, não muda nada e devolve a resposta 409 que
     * lista os formatos agendados; com confirmação, desmarca os agendamentos (a mesma regra do
     * cancelar da Agenda) e fecha. Revisão 8, B3.
     *
     * @param  list<string>  $estados  estados em que a peça ainda pode ser fechada
     * @param  array<string,mixed>  $campos
     * @return array{pede:?JsonResponse,mudou:bool,cancelados:list<array<string,mixed>>,ativos:list<array<string,mixed>>}
     */
    private function fecharConferindoAgenda(PilotoRodada $x, array $estados, array $campos, bool $confirmar): array
    {
        try {
            $saida = DB::transaction(function () use ($x, $estados, $campos, $confirmar) {
                $atual = PilotoRodada::withoutGlobalScopes()->lockForUpdate()->find($x->id);
                if (! $atual || ! in_array($atual->estado, $estados, true) || $atual->arquivada_em !== null) {
                    return ['ativos' => [], 'pede' => false, 'mudou' => false];
                }
                $ativos = AgendamentosDaPeca::ativos($atual, true);
                if ($ativos !== [] && ! $confirmar) {
                    return ['ativos' => $ativos, 'pede' => true, 'mudou' => false];
                }
                AgendamentosDaPeca::cancelar($atual, $ativos);
                if (PilotoRodada::where('id', $atual->id)->where('estado', $atual->estado)->update($campos) !== 1) {
                    // Nada fica pela metade: o agendamento só sai junto com o fechamento.
                    throw new \RuntimeException('peca-mudou');
                }

                return ['ativos' => $ativos, 'pede' => false, 'mudou' => true];
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'peca-mudou') {
                throw $e;
            }
            $saida = ['ativos' => [], 'pede' => false, 'mudou' => false];
        }

        return [
            'pede' => $saida['pede'] ? $this->pedeConfirmarAgenda($saida['ativos']) : null,
            'mudou' => $saida['mudou'],
            'cancelados' => $saida['mudou'] ? $saida['ativos'] : [],
            'ativos' => $saida['ativos'],
        ];
    }

    /** @param  list<array<string,mixed>>  $ativos */
    private function pedeConfirmarAgenda(array $ativos): JsonResponse
    {
        return response()->json([
            'ok' => false, 'precisa_confirmar' => true, 'agendados' => $ativos,
            'error' => 'Esta peça ainda tem publicação marcada na Agenda ('.AgendamentosDaPeca::texto($ativos).'). Veja na Agenda ou cancele também os agendamentos.',
        ], 409);
    }

    /**
     * GET|POST /api/canal/aprendizados → as notas da MARCA, com ou sem piloto (mesmas ações da
     * rota do piloto). É o que a tela Paleta de cores usa.
     */
    public function aprendizadosDaMarca(Request $r): JsonResponse
    {
        $tid = (int) MarcaAtiva::id($r);
        abort_unless($tid > 0, 404, 'Usuário sem marca.');
        if ($r->isMethod('get')) {
            return response()->json(['ok' => true, 'aprendizados' => Aprendizados::daMarca($tid)]);
        }
        $data = $r->validate([
            'acao' => 'required|string|in:regra,editar,apagar,criar',
            'id' => 'nullable|string|max:40',
            'texto' => 'nullable|string|max:'.Aprendizados::MAX_TEXTO,
            'regra' => 'nullable|boolean',
        ]);
        $erro = Aprendizados::agir($tid, $data['acao'], $data['id'] ?? null, $data['texto'] ?? null, isset($data['regra']) ? (bool) $data['regra'] : null);
        if ($erro !== null) {
            return response()->json(['ok' => false, 'error' => $erro], 422);
        }

        return response()->json(['ok' => true, 'aprendizados' => Aprendizados::daMarca($tid)]);
    }

    /**
     * POST /api/piloto/{id}/aprendizados {acao: regra|editar|apagar|criar, id?, texto?, regra?}
     * → muda uma nota do que o piloto aprendeu e devolve a lista.
     */
    public function aprendizados(Request $r, int $id): JsonResponse
    {
        $p = $this->piloto($r, $id);
        $data = $r->validate([
            'acao' => 'required|string|in:regra,editar,apagar,criar',
            'id' => 'nullable|string|max:32',
            'texto' => 'nullable|string|max:'.Aprendizados::MAX_TEXTO,
            'regra' => 'nullable|boolean',
        ]);
        $erro = Aprendizados::agir((int) $p->tenant_id, $data['acao'], $data['id'] ?? null, $data['texto'] ?? null, isset($data['regra']) ? (bool) $data['regra'] : null);
        if ($erro !== null) {
            return response()->json(['ok' => false, 'error' => $erro], 422);
        }

        return response()->json(['ok' => true, 'aprendizados' => Aprendizados::daMarca((int) $p->tenant_id)]);
    }

    /**
     * POST /api/piloto/rodadas/{id}/cancelar → o dono desiste da peça em qualquer ponto antes da
     * agenda. Para a geração em curso dos rascunhos dela (mesma marca do botão Cancelar da Central
     * de tarefas) e fecha a peça como recusada, então o tema não volta.
     */
    public function cancelar(Request $r, int $id): JsonResponse
    {
        $x = $this->rodada($r, $id);
        if (! in_array($x->estado, Estados::CANCELAVEIS, true)) {
            $msg = $x->estado === Estados::AGENDADA
                ? 'Esta peça já está agendada. Cancele a publicação na Agenda.'
                : 'Esta peça já foi encerrada.';

            return response()->json(['ok' => false, 'error' => $msg], 409);
        }
        // Revisão 8, B3: confere cada rascunho da peça com trava. Horário ativo não some em silêncio.
        $res = $this->fecharConferindoAgenda($x, Estados::CANCELAVEIS, ['estado' => Estados::RECUSADA, 'erro' => 'Cancelada por você.', 'updated_at' => now()], $r->boolean('cancelar_agendamentos'));
        if ($res['pede'] !== null) {
            return $res['pede'];
        }
        if (! $res['mudou']) {
            return response()->json(['ok' => false, 'error' => 'Esta peça mudou de etapa agora. Recarregue a tela.'], 409);
        }
        OrcamentoDoPiloto::liberar((int) $x->id);
        PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'de' => $x->estado, 'para' => Estados::RECUSADA,
            'texto' => $res['cancelados'] === [] ? 'Cancelada' : 'Cancelada, com os agendamentos ('.AgendamentosDaPeca::texto($res['cancelados']).')',
            'quem' => (string) ($r->user()?->name ?? 'você')]);
        foreach ((array) ($x->dados['pecas'] ?? []) as $peca) {
            if (($draft = (int) ($peca['draft_id'] ?? 0)) > 0) {
                CancelaGeracao::marcar((int) $x->tenant_id, $draft);
            }
        }

        return response()->json(['ok' => true, 'agendamentos_cancelados' => $res['cancelados']]);
    }

    /**
     * POST /api/piloto/{id}/limpar {incluir_em_andamento?} → "Limpar peças": ARQUIVA as peças
     * encerradas (recusadas, publicadas, paradas com erro). Arquivar não apaga: a peça sai da lista
     * e dos contadores, mas a rodada fica no banco (o tema feito continua sem se repetir e o gasto
     * da semana continua contando). Com incluir_em_andamento, também cancela as peças ainda não
     * agendadas (recusada + para a geração em curso + arquivada). Peça AGENDADA nunca é tocada:
     * ela tem publicação marcada na Agenda, e cancelar é lá.
     */
    public function limpar(Request $r, int $id): JsonResponse
    {
        $p = $this->piloto($r, $id);
        $r->validate(['incluir_em_andamento' => 'nullable|boolean', 'cancelar_agendamentos' => 'nullable|boolean']);
        $incluir = $r->boolean('incluir_em_andamento');
        $confirmar = $r->boolean('cancelar_agendamentos');
        $quem = (string) ($r->user()?->name ?? 'você');
        $canceladas = 0;
        $arquivadas = 0;
        // Revisão 8, B3: peça com horário ativo em algum formato NÃO é arquivada em silêncio.
        // Fica de fora e volta na resposta; só a confirmação explícita cancela os agendamentos.
        $comAgendamento = [];
        $agendamentosCancelados = 0;

        if ($incluir) {
            foreach ($p->rodadas()->visiveis()->whereIn('estado', $this->emAndamentoLimpavel())->get() as $x) {
                // Só fecha se a peça continua onde estava: o tique pode tê-la avançado neste instante.
                $res = $this->fecharConferindoAgenda($x, [$x->estado], ['estado' => Estados::RECUSADA, 'erro' => 'Limpa por você.', 'arquivada_em' => now(), 'updated_at' => now()], $confirmar);
                if ($res['pede'] !== null) {
                    $comAgendamento[] = ['id' => $x->id, 'tema' => (string) $x->tema, 'agendados' => $res['ativos']];

                    continue;
                }
                if (! $res['mudou']) {
                    continue;
                }
                $agendamentosCancelados += count($res['cancelados']);
                OrcamentoDoPiloto::liberar((int) $x->id);
                PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'de' => $x->estado, 'para' => Estados::RECUSADA, 'texto' => 'Cancelada e arquivada (limpa pelo operador)', 'quem' => $quem]);
                foreach ((array) ($x->dados['pecas'] ?? []) as $peca) {
                    if (($draft = (int) ($peca['draft_id'] ?? 0)) > 0) {
                        CancelaGeracao::marcar((int) $x->tenant_id, $draft);
                    }
                }
                $canceladas++;
            }
        }
        foreach ($p->rodadas()->visiveis()->whereIn('estado', self::ENCERRADAS)->get() as $x) {
            $res = $this->fecharConferindoAgenda($x, [$x->estado], ['arquivada_em' => now()], $confirmar);
            if ($res['pede'] !== null) {
                $comAgendamento[] = ['id' => $x->id, 'tema' => (string) $x->tema, 'agendados' => $res['ativos']];

                continue;
            }
            if ($res['mudou']) {
                $agendamentosCancelados += count($res['cancelados']);
                PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'texto' => 'Arquivada (limpa pelo operador)', 'quem' => $quem]);
                $arquivadas++;
            }
        }

        return response()->json(['ok' => true, 'arquivadas' => $arquivadas, 'canceladas' => $canceladas,
            'com_agendamento' => $comAgendamento, 'agendamentos_cancelados' => $agendamentosCancelados,
            'piloto' => $this->resumo($p->fresh())]);
    }

    /** Peças encerradas: o "Limpar peças" arquiva. */
    private const ENCERRADAS = [Estados::RECUSADA, Estados::PUBLICADA, Estados::FALHOU];

    /** @return list<string> estados em andamento (ainda não agendados) que o "Limpar peças" pode cancelar */
    private function emAndamentoLimpavel(): array
    {
        return array_values(array_diff(Estados::CANCELAVEIS, self::ENCERRADAS));
    }

    /** @return array{encerradas:int,em_andamento:int} */
    private function paraLimpar(Piloto $p): array
    {
        return [
            'encerradas' => $p->rodadas()->visiveis()->whereIn('estado', self::ENCERRADAS)->count(),
            'em_andamento' => $p->rodadas()->visiveis()->whereIn('estado', $this->emAndamentoLimpavel())->count(),
        ];
    }

    /** POST /api/piloto/rodadas/{id}/tentar-de-novo → destrava uma peça que parou com erro. */
    /** GET /api/piloto/rodadas/{id}/historico → linha do tempo da peça (mais recente por último). */
    public function historico(Request $r, int $id): JsonResponse
    {
        $x = $this->rodada($r, $id);

        return response()->json(['ok' => true, 'id' => $x->id, 'tema' => $x->tema, 'historico' => array_values((array) ($x->historico ?? [])),
            'nomes' => Estados::NOMES]);
    }

    /**
     * POST /api/piloto/rodadas/{id}/republicar {formato, redes?, trocar?} → tenta de novo SÓ os
     * destinos (perfil + rede) que não foram ao ar neste formato (todos os que falharam, ou os das
     * redes escolhidas). Passa pelo mesmo envio do Estúdio: validação, anti-repetição por destino
     * (`publish.done`) e a volta da rodada para AGENDADA até o novo desfecho.
     *
     * Revisão 7, A1: o destino é o que ficou GRAVADO na tentativa que falhou, não a configuração de
     * hoje. Perfil trocado na configuração não recebe nada. Perfil apagado ou rede desconectada
     * devolve 422 pedindo reconexão ou a confirmação de outro destino (`trocar`: {"referência do
     * destino": id do perfil que o cliente escolheu no lugar}). A referência é o id do perfil original
     * ou, em registro antigo sem perfil gravado, `rede:<rede>`; o 422 lista cada destino em
     * `destinos_confirmar` ([{ref, platform, rede, profile_id, profile, motivo}]) e os perfis válidos
     * da marca em `perfis`. Revisão 8, B8.
     */
    public function republicar(Request $r, int $id): JsonResponse
    {
        $data = $r->validate([
            'formato' => 'required|string|in:9:16,16:9',
            'redes' => 'nullable|array|max:11',
            'redes.*' => 'string|max:30',
            'trocar' => 'nullable|array|max:20',
            'trocar.*' => 'integer',
        ]);
        $x = $this->rodada($r, $id);
        $peca = ((array) ($x->dados['pecas'] ?? []))[$data['formato']] ?? null;
        if (! is_array($peca) || ! in_array($peca['situacao'] ?? null, [PilotoMotor::SIT_PARCIAL, PilotoMotor::SIT_FALHOU], true)) {
            return response()->json(['ok' => false, 'error' => 'Este formato não tem rede com falha para tentar de novo.'], 409);
        }
        $d = Draft::where('tenant_id', $x->tenant_id)->find((int) ($peca['draft_id'] ?? 0));
        $falhos = PilotoMotor::destinosFalhos($d);
        if (isset($data['redes'])) {
            $falhos = array_values(array_filter($falhos, fn ($t) => in_array($t['platform'], $data['redes'], true)));
        }
        if (! $d || $falhos === []) {
            return response()->json(['ok' => false, 'error' => 'Nenhuma das redes escolhidas falhou neste formato.'], 409);
        }

        [$alvos, $erro] = $this->alvosDoReenvio((int) $x->tenant_id, $falhos, (array) ($data['trocar'] ?? []), fn (?int $perfil, string $rede) => self::refDoDestino($x, $d, $data['formato'], $perfil, $rede));
        if ($erro !== null) {
            return response()->json(['ok' => false] + $erro, 422);
        }
        $redes = array_values(array_unique(array_column($alvos, 'platform')));
        $perfis = array_values(array_unique(array_filter(array_column($alvos, 'profile_id'), fn ($v) => $v !== null)));
        $payload = [
            'draftId' => $d->id,
            'platforms' => $redes,
            'youtube_title' => (string) ($peca['pacote']['titulo_escolhido'] ?? ''),
            'ai_label' => true,
            'attempt_id' => (string) Str::uuid(),
        ];
        if ($perfis !== []) {
            // Só os pares que falharam: o perfil que já recebeu a peça numa rede não a recebe de novo.
            $payload['profiles'] = $perfis;
            $payload['destinos'] = array_values(array_map(fn ($a) => ['profile_id' => $a['profile_id'], 'platform' => $a['platform']], $alvos));
        }
        $res = $this->estudio->naMarca(MarcaAtiva::idObrigatorio($r))->chamar($r->user(), StudioController::class, 'submit', $payload);
        if (! $res['ok']) {
            return response()->json(['ok' => false, 'error' => $res['erro'] ?: 'Não foi possível enviar de novo.'], $res['status'] >= 400 ? $res['status'] : 422);
        }
        $nomes = array_column(Networks::ALL, 'label', 'key');
        $muitosPerfis = Profile::where('tenant_id', $x->tenant_id)->count() > 1;
        $texto = "Nova tentativa no {$data['formato']}: ".implode(', ', array_map(
            fn ($a) => ($nomes[$a['platform']] ?? $a['platform']).($muitosPerfis && $a['profile'] ? " ({$a['profile']})" : ''),
            $alvos,
        ));
        PilotoRodada::registrar($x->id, ['tipo' => 'decisao', 'formato' => $data['formato'], 'texto' => $texto, 'quem' => (string) ($r->user()?->name ?? 'você')]);

        return response()->json(['ok' => true, 'redes' => $redes, 'destinos' => $alvos, 'rodada' => $this->rodadaJson($x->fresh())]);
    }

    /**
     * Resolve, para cada destino que falhou, o perfil que vai receber o reenvio e confere antes de
     * enviar qualquer coisa (tudo ou nada): perfil apagado, rede desconectada e destino antigo sem
     * perfil viram 422 com o motivo. `trocar` é a confirmação do cliente de enviar a outro perfil; a
     * chave é a referência do destino (`$refDe`: uma por tentativa, formato, perfil e rede, revisão 9 C1),
     * então trocar o Instagram do perfil 7 não leva o YouTube do 7 junto. Referência desconhecida
     * (diálogo de outra tentativa) = 422 sem enviar nada.
     *
     * @param  list<array{profile_id:int|null,profile:string|null,platform:string,detail:string,perfil_removido:bool}>  $falhos
     * @param  array<int|string,mixed>  $trocar
     * @param  \Closure(int|null,string):string  $refDe
     * @return array{0: list<array{profile_id:int|null,profile:string|null,platform:string}>, 1: array<string,mixed>|null}
     */
    private function alvosDoReenvio(int $tenantId, array $falhos, array $trocar, \Closure $refDe): array
    {
        $perfis = Profile::where('tenant_id', $tenantId)->get()->keyBy('id');
        $lista = $perfis->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()->all();
        $nomes = array_column(Networks::ALL, 'label', 'key');
        $contas = [];
        $alvos = [];
        // Cada destino da tentativa, com a referência (`ref`) que o cliente manda de volta em `trocar`;
        // os que pedem decisão vão também em `destinos_confirmar`.
        $todos = [];
        $pendentes = [];
        $desconectadas = [];
        $erro = null;
        $conhecidas = [];
        foreach ($falhos as $t) {
            $conhecidas[$refDe($t['profile_id'], $t['platform'])] = true;
        }
        foreach (array_keys($trocar) as $chave) {
            if (! isset($conhecidas[(string) $chave])) {
                return [[], ['error' => 'A lista de destinos mudou desde que o diálogo abriu (outra tentativa ou outra aba). Abra Recuperar de novo. Nada foi enviado.', 'desatualizada' => true]];
            }
        }
        foreach ($falhos as $t) {
            $origem = $t['profile_id'];
            $rede = $t['platform'];
            $rotulo = $nomes[$rede] ?? $rede;
            $ref = $refDe($origem, $rede);
            $alvoId = $origem;
            if (isset($trocar[$ref])) {
                $alvoId = (int) $trocar[$ref];
                if (! $perfis->has($alvoId)) {
                    return [[], ['error' => 'O perfil escolhido para receber o reenvio não existe nesta marca.']];
                }
            }
            $item = ['ref' => $ref, 'platform' => $rede, 'rede' => $rotulo, 'profile_id' => $origem, 'profile' => $t['profile'] ?? null];
            if ($alvoId === null) {
                if ($perfis->isNotEmpty()) {
                    $erro ??= "Este envio antigo não registrou o perfil de destino do {$rotulo}. Escolha o perfil que deve receber a peça antes de tentar de novo.";
                    $pendentes[] = $item + ['motivo' => 'sem_perfil'];
                    $todos[] = $item + ['pendente' => true, 'motivo' => 'sem_perfil', 'final_id' => null, 'final' => null];

                    continue;
                }
                $alvos[] = ['profile_id' => null, 'profile' => null, 'platform' => $rede];
                $todos[] = $item + ['pendente' => false, 'final_id' => null, 'final' => null];

                continue;
            }
            $perfil = $perfis->get($alvoId);
            if (! $perfil) {
                $quem = $t['profile'] ?: "id {$alvoId}";
                $erro ??= "O perfil «{$quem}» não existe mais, então o {$rotulo} não foi reenviado. Reconecte o perfil ou confirme outro perfil de destino.";
                $pendentes[] = $item + ['motivo' => 'perfil_removido'];
                $todos[] = $item + ['pendente' => true, 'motivo' => 'perfil_removido', 'final_id' => null, 'final' => null];

                continue;
            }
            if (! array_key_exists($perfil->id, $contas)) {
                try {
                    $contas[$perfil->id] = array_column(app(ZernioService::class)->listAccounts($perfil->zernio_profile_id), 'platform');
                } catch (\Throwable $e) {
                    $contas[$perfil->id] = null; // consulta fora do ar: não bloqueia, o envio diz o que houver
                }
            }
            $desconectada = $contas[$perfil->id] !== null && ! in_array($rede, $contas[$perfil->id], true);
            if ($desconectada) {
                $desconectadas[] = "{$rotulo} do perfil «{$perfil->name}»";
                $pendentes[] = ['profile_id' => (int) $perfil->id, 'profile' => (string) $perfil->name] + $item + ['motivo' => 'desconectada'];
            }
            $todos[] = $item + ['pendente' => $desconectada, 'motivo' => $desconectada ? 'desconectada' : null, 'final_id' => (int) $perfil->id, 'final' => (string) $perfil->name];
            $alvos[] = ['profile_id' => (int) $perfil->id, 'profile' => (string) $perfil->name, 'platform' => $rede];
        }
        if ($pendentes !== []) {
            if ($erro === null) {
                $erro = 'Conta desconectada: '.implode(', ', $desconectadas).'. Reconecte em Conexões antes de tentar de novo, ou confirme outro perfil de destino. Nada foi enviado.';
            }

            return [[], ['error' => $erro, 'precisa_confirmar' => true, 'perfis' => $lista, 'destinos_confirmar' => $pendentes, 'destinos' => $todos]];
        }

        return [array_values(array_reduce($alvos, function (array $c, array $a) {
            $c[($a['profile_id'] ?? '-').'|'.$a['platform']] = $a; // o mesmo par nunca entra duas vezes

            return $c;
        }, [])), null];
    }

    /**
     * Referência de um destino: uma por rodada, rascunho, tentativa, formato, perfil e rede. Assinada no
     * servidor, então o cliente só repete o que recebeu e a de uma tentativa antiga não vale na nova.
     */
    private static function refDoDestino(PilotoRodada $x, Draft $d, string $formato, ?int $perfil, string $rede): string
    {
        $pub = is_array($d->publish) ? $d->publish : [];
        $tentativa = (string) ($pub['attempt_id'] ?? '');
        if ($tentativa === '') {
            $tentativa = sha1((string) json_encode([$pub['state'] ?? '', $pub['pares'] ?? $pub['destinos'] ?? [], $pub['results'] ?? [], $pub['error'] ?? '']));
        }

        return 'd'.substr(hash_hmac('sha256', implode('|', [$x->id, $d->id, $tentativa, $formato, $perfil ?? '-', $rede]), (string) config('app.key')), 0, 20);
    }

    public function tentarDeNovo(Request $r, int $id): JsonResponse
    {
        $x = $this->rodada($r, $id);
        if (! $this->motor->retomar($x)) {
            return response()->json(['ok' => false, 'error' => 'Esta peça não está parada com erro.'], 409);
        }

        return response()->json(['ok' => true, 'rodada' => $this->rodadaJson($x->fresh())]);
    }

    /** @return array<string,mixed> */
    private function resumo(Piloto $p): array
    {
        $rodadas = $p->rodadas()->visiveis()->orderByDesc('id')->limit(30)->get();
        // A peça já tem o piloto na mão: sem isso `andamento()` busca o piloto de cada rodada.
        $rodadas->each(fn (PilotoRodada $x) => $x->setRelation('piloto', $p));
        $rascunhos = $this->rascunhosComFalha($rodadas);
        $nomes = Profile::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->pluck('name', 'id')->all();
        $dias = $this->motor->diasDeEstoque($p);
        $minimo = (int) config('piloto.estoque_minimo_dias', 3);

        return [
            'id' => $p->id, 'nome' => $p->nome, 'assunto' => $p->assunto, 'ativo' => (bool) $p->ativo,
            'videos_por_semana' => (int) $p->videos_por_semana,
            'formatos' => (array) $p->formatos, 'profile_ids' => (array) $p->profile_ids,
            'teto_semanal' => (int) $p->teto_semanal, 'gasto_semana' => $this->motor->gastoDaSemana($p), 'reservado_agora' => $this->motor->reservadoAgora($p),
            // Estornos da marca na semana que não citam o débito que desfazem: não entram no gasto do piloto (revisão).
            'estornos_sem_vinculo' => OrcamentoDoPiloto::estornosSemVinculo($p),
            'config' => $p->cfgParaTela(), 'aviso' => $p->aviso,
            'estilos_faltando' => $p->estilosFaltando(),
            'aprendizados' => Aprendizados::daMarca((int) $p->tenant_id),
            // Estilo extraído de vídeos de referência no perfil principal (tela Paleta de cores).
            'estilo_do_canal' => (fn ($spec) => is_array($spec) ? ['tem' => true, 'resumo' => mb_substr((string) ($spec['diretriz_imagem'] ?? $spec['iluminacao_textura'] ?? ''), 0, 200)] : ['tem' => false, 'resumo' => ''])(
                CanalDoPerfil::de(CanalDoPerfil::perfil((int) $p->tenant_id, ((array) $p->profile_ids)[0] ?? null))['style_spec'] ?? null
            ),
            'estoque_dias' => $dias,
            'estoque_baixo' => (bool) $p->ativo && $dias < $minimo,
            'estoque_minimo_dias' => $minimo,
            // Contagem própria, fora do recorte das 30 últimas: uma aprovação antiga também conta.
            'esperando' => $p->rodadas()->visiveis()->whereIn('estado', Estados::ESPERAM)->count(),
            // O que o "Limpar peças" arquivaria agora: encerradas e, à parte, as em andamento ainda não agendadas.
            'para_limpar' => $this->paraLimpar($p),
            'rodadas' => $rodadas->map(fn (PilotoRodada $x) => $this->rodadaJson($x, false, $rascunhos, $nomes))->values(),
        ];
    }

    /**
     * Rascunhos dos formatos com falha na Agenda, buscados de uma vez (um por formato era N+1).
     *
     * @param  Collection<int,PilotoRodada>  $rodadas
     * @return array<int,Draft>
     */
    private function rascunhosComFalha($rodadas): array
    {
        $ids = [];
        foreach ($rodadas as $x) {
            foreach ((array) ($x->dados['pecas'] ?? []) as $peca) {
                if (in_array($peca['situacao'] ?? null, [PilotoMotor::SIT_PARCIAL, PilotoMotor::SIT_FALHOU], true) && (int) ($peca['draft_id'] ?? 0) > 0) {
                    $ids[(int) $x->tenant_id][] = (int) $peca['draft_id'];
                }
            }
        }
        $mapa = [];
        foreach ($ids as $tenantId => $lista) {
            foreach (Draft::where('tenant_id', $tenantId)->whereIn('id', array_values(array_unique($lista)))->get() as $d) {
                $mapa[(int) $d->id] = $d;
            }
        }

        return $mapa;
    }

    /** @return array<string,mixed> */
    private function rodadaJson(PilotoRodada $x, bool $completa = true, ?array $rascunhos = null, ?array $nomes = null): array
    {
        $nomes ??= Profile::withoutGlobalScopes()->where('tenant_id', $x->tenant_id)->pluck('name', 'id')->all();
        $pecas = [];
        $sumidos = $completa ? PilotoMotor::filmesSumidos($x) : [];
        foreach ((array) ($x->dados['pecas'] ?? []) as $formato => $peca) {
            // Rascunho só dos formatos com falha; na lista vem do lote (sem uma consulta por formato).
            $idRascunho = (int) ($peca['draft_id'] ?? 0);
            $rascunho = in_array($peca['situacao'] ?? null, [PilotoMotor::SIT_PARCIAL, PilotoMotor::SIT_FALHOU], true)
                ? ($rascunhos !== null ? ($rascunhos[$idRascunho] ?? null) : Draft::where('tenant_id', $x->tenant_id)->find($idRascunho))
                : null;
            $pecas[] = [
                'filme_sumiu' => in_array((string) $formato, $sumidos, true),
                'formato' => (string) $formato,
                'draft_id' => (int) ($peca['draft_id'] ?? 0),
                'fase' => (string) ($peca['fase'] ?? ''),
                'filme_url' => (string) ($peca['filme_url'] ?? ''),
                'agendada_para' => $peca['agendada_para'] ?? null,
                // Situação do formato na Agenda (PilotoMotor::sincronizarAgenda) e as redes que falharam.
                'situacao' => $peca['situacao'] ?? null,
                'redes_falhas' => array_values((array) ($peca['redes_falhas'] ?? [])),
                // Motivo de cada rede que não foi ao ar (só nos formatos com falha: poucos, mesmo na lista).
                'falhas' => in_array($peca['situacao'] ?? null, [PilotoMotor::SIT_PARCIAL, PilotoMotor::SIT_FALHOU], true)
                    ? PilotoMotor::falhasDoRascunho($rascunho) : [],
                // O mesmo, por destino (perfil + rede): é o que a tela mostra e o que o reenvio recupera.
                'falhas_destinos' => in_array($peca['situacao'] ?? null, [PilotoMotor::SIT_PARCIAL, PilotoMotor::SIT_FALHOU], true)
                    ? PilotoMotor::destinosFalhos($rascunho) : [],
                'pacote' => $completa ? ($peca['pacote'] ?? null) : null,
                'avisos' => $completa ? array_values((array) ($peca['avisos'] ?? [])) : [],
                'quadros' => $completa && $x->estado === Estados::AGUARDANDO_QUADROS && ($peca['fase'] ?? '') === 'conferir' ? $this->quadrosDaPeca((int) $x->tenant_id, (int) ($peca['draft_id'] ?? 0)) : [],
            ];
        }

        return [
            'id' => $x->id, 'piloto_id' => $x->piloto_id, 'estado' => $x->estado,
            'estado_nome' => Estados::NOMES[$x->estado] ?? $x->estado,
            'tema' => $x->tema,
            'versao_pacote' => $x->estado === Estados::AGUARDANDO_PACOTE ? self::versaoDoPacote($x) : null,
            // O que a versão cobre além do texto (filme e destinos), para a tela mostrar o que mudou (revisão 9, C4).
            'material_pacote' => $x->estado === Estados::AGUARDANDO_PACOTE ? self::materialDoPacote($x, $nomes) : null,
            // Aviso do portão dos quadros (quadro trocado depois do sim) vale enquanto a peça espera.
            'erro' => $x->erro ?: ($x->estado === Estados::AGUARDANDO_QUADROS && collect((array) ($x->dados['pecas'] ?? []))->contains(fn ($pc) => ! empty($pc['quadro_mudou'])) ? PilotoMotor::AVISO_QUADRO_MUDOU : null),
            'gasto' => (int) $x->gasto,
            // Peça parada pelo teto da semana (motivo em texto) ou null.
            'pausa' => $x->dados['pausa']['motivo'] ?? null,
            // Previsão de créditos para produzir (só antes da produção: depois vale o gasto real).
            'previsao' => $completa && $x->piloto && in_array($x->estado, [Estados::TEMA, Estados::FONTES, Estados::ROTEIRO, Estados::AGUARDANDO_ROTEIRO], true)
                ? PrevisaoDeCusto::daRodada($x->piloto, $x) : null,
            'roteiro' => $completa ? array_map(fn ($b) => [
                'caption' => (string) ($b['caption'] ?? ''), 'script' => (string) ($b['script'] ?? ''),
                'image_prompt' => (string) ($b['image_prompt'] ?? ''),
            ], array_values(array_filter((array) $x->roteiro, 'is_array'))) : null,
            'nota' => $x->dados['tema_nota'] ?? null,
            'videos' => $completa ? array_values((array) ($x->dados['videos'] ?? [])) : [],
            'noticias' => $completa ? array_values((array) ($x->dados['noticias'] ?? [])) : [],
            'fontes' => $completa ? array_values((array) ($x->dados['fontes'] ?? [])) : [],
            'sem_fontes' => (bool) ($x->dados['sem_fontes'] ?? false),
            'sem_lastro' => $completa ? array_values((array) ($x->dados['sem_lastro'] ?? [])) : [],
            'estilo' => (fn ($e) => ['id' => $e['id'], 'nome' => $e['nome']])(EstiloDaPeca::resolver($x->dados['estilo'] ?? null)),
            'andamento' => $this->andamento($x),
            'dia' => PadraoDaSemana::NOMES[(int) ($x->dados['dia'] ?? 0)] ?? null,
            // Variação da semana em que a peça nasceu ("A"…"D"); null = peça de antes das variações.
            'variacao' => isset($x->dados['variacao']['letra']) ? (string) $x->dados['variacao']['letra'] : null,
            // Para onde a peça vai: perfis (os do dia dela ou todos os do piloto) e as redes de cada formato.
            'destino' => $x->piloto ? [
                'perfis' => array_map(fn (int $i) => ['id' => $i, 'nome' => (string) ($nomes[$i] ?? '')], PilotoMotor::perfisDaPeca($x->piloto, (array) $x->dados)),
                'redes' => array_map(fn ($f) => ['formato' => (string) $f, 'redes' => PilotoMotor::redesDoFormato($x->piloto, (array) $x->dados, (string) $f)], PilotoMotor::formatosDaPeca($x->piloto, (array) $x->dados)),
            ] : null,
            'assunto_automatico' => (bool) ($x->dados['assunto_automatico'] ?? false),
            // Assunto do dia com que o tema desta peça foi buscado (null = peça de antes do assunto por dia).
            'assunto' => ($a = trim((string) ($x->dados['assunto_usado'] ?? ''))) !== '' ? $a : null,
            'pode_cancelar' => in_array($x->estado, Estados::CANCELAVEIS, true),
            'pecas' => $pecas,
            'agendada_para' => $x->agendada_para?->toIso8601String(),
            // Publicada: 'completa' ou 'parcial' (alguma rede falhou; o Estúdio repete só essas).
            'publicacao' => $x->dados['publicacao'] ?? null,
            'redes_falhas' => array_values((array) ($x->dados['redes_falhas'] ?? [])),
            'atualizada_em' => $x->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Quadros de cada cena para o portão: imagem inicial e final, a fala da cena e se está sendo
     * refeito agora.
     *
     * @return array<int,array{index:int,frame_url:string,frame_fim_url:string,fala:string,pendente:bool}>
     */
    private function quadrosDaPeca(int $tenantId, int $draftId): array
    {
        $d = Draft::where('tenant_id', $tenantId)->find($draftId);
        $vox = (array) ($d?->story['vox'] ?? []);
        $beats = array_values((array) ($vox['beats'] ?? []));
        $out = [];
        foreach (CenaController::quadrosDasCenas($vox) as $i => $q) {
            if (! empty($q['card'])) {
                continue; // card animado: não tem quadro para conferir
            }
            $out[] = [
                'index' => $i, 'frame_url' => $q['frame_url'], 'frame_fim_url' => $q['frame_fim_url'],
                'fala' => (string) ($beats[$i]['script'] ?? ''), 'pendente' => $q['pendente'],
            ];
        }

        return $out;
    }

    /** Frase curta do que a peça está fazendo agora (central de tarefas e lista de peças). */
    private function andamento(PilotoRodada $x): string
    {
        if ($x->estado !== Estados::PRODUCAO) {
            return Estados::NOMES[$x->estado] ?? $x->estado;
        }
        $fases = [
            'storyboard' => 'preparando as cenas', 'quadros' => 'gerando os quadros das cenas', 'conferir' => 'quadros prontos', 'aprovar_quadros' => 'quadros aprovados, pedindo os vídeos',
            'pedir_cenas' => 'preparando as cenas', 'cenas' => 'gerando as cenas',
            'montar' => 'montando o filme', 'montando' => 'montando o filme', 'textos' => 'escrevendo título e descrição', 'pronta' => 'pronto',
        ];
        $nomes = ['9:16' => 'Vertical', '16:9' => 'Horizontal'];
        $partes = [];
        foreach ($x->piloto ? PilotoMotor::formatosDaPeca($x->piloto, (array) $x->dados) : [] as $f) {
            $fase = (string) ($x->dados['pecas'][$f]['fase'] ?? '');
            $partes[] = ($nomes[$f] ?? $f).': '.($fase === '' ? 'na fila' : ($fases[$fase] ?? $fase));
        }

        return $partes === [] ? 'Produzindo o vídeo' : implode(' · ', $partes);
    }
}
