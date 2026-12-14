<?php

namespace App\Services\Piloto;

use App\Http\Controllers\Api\CenaController;
use App\Http\Controllers\Api\PacoteController;
use App\Http\Controllers\Api\StudioController;
use App\Mail\DailyNotice;
use App\Models\Draft;
use App\Models\Piloto;
use App\Models\PilotoRodada;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CreditWallet;
use App\Services\Notifier;
use App\Services\PublishService;
use App\Support\CanalDoPerfil;
use App\Support\DebitosDoContexto;
use App\Support\EngineClient;
use App\Support\Esteira;
use App\Support\Pauta;
use App\Support\Piloto\Agenda;
use App\Support\Piloto\Estados;
use App\Support\Piloto\EstiloDaPeca;
use App\Support\Piloto\NotaDoTema;
use App\Support\Piloto\OrcamentoDoPiloto;
use App\Support\Piloto\PadraoDaSemana;
use App\Support\Piloto\RegrasDoCanal;
use App\Support\Piloto\SementeAutomatica;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 🤖 Motor do piloto automático: a cada tique, cada peça anda NO MÁXIMO um passo.
 *
 * Regras:
 *  - dois portões humanos (roteiro e pacote) — o motor nunca passa deles sozinho;
 *  - um passo que falha é tentado de novo até `piloto.tentativas_max`; depois a peça para em
 *    "falhou" e só volta com um clique;
 *  - nada de gasto acima do teto semanal: antes de CADA etapa que gasta, gasto da semana + reservas
 *    abertas + custo previsto da etapa precisa caber no teto, e o previsto é reservado até a etapa
 *    terminar (OrcamentoDoPiloto), sob trava por marca;
 *  - tudo o que gera passa pelos mesmos controllers da tela (EstudioInterno).
 */
class PilotoMotor
{
    /** Marca de "gerando" mais velha que isto é órfã (mesmo prazo do CenaController). */
    private const PENDENTE_TTL = 1500;

    public function __construct(private EstudioInterno $estudio) {}

    /**
     * Um tique do piloto: anda as peças em andamento e abre uma nova se a cadência pedir.
     *
     * @return array<int,string> o que aconteceu, para o log do comando
     */
    public function tique(Piloto $p): array
    {
        $log = [];
        if (! $p->ativo) {
            return $log;
        }
        $user = $p->user;
        if (! $user || ! $user->isOperator() || ! $this->donoPodeNaMarca($user, $p)) {
            $p->update(['ativo' => false, 'aviso' => 'Piloto desligado: o dono precisa ser operador desta marca.']);

            return ["piloto {$p->id}: desligado (dono sem permissão)"];
        }

        $semTeto = $this->dentroDoTeto($p);
        // Piloto ligado antes da regra (ou com um estilo que saiu do catálogo): as peças que já
        // existem seguem, mas peça NOVA só nasce com o estilo de cada dia escolhido e salvo.
        $avisoEstilo = $p->avisoDeEstilo();
        $p->update(['aviso' => $avisoEstilo ?? ($semTeto ? null : 'Teto de gasto da semana atingido: o piloto espera a próxima semana ou um teto maior.')]);

        // Em produção, só a peça mais antiga anda (uma produção por vez segura o gasto).
        $produzindo = false;
        $rodadas = $p->rodadas()->visiveis()->whereIn('estado', Estados::AUTOMATICOS)->orderBy('id')->get();
        foreach ($rodadas as $r) {
            if ($r->estado === Estados::PRODUCAO) {
                if ($produzindo) {
                    continue;
                }
                $produzindo = true;
            }
            $antes = $r->estado;
            $this->avancar($p, $user, $r);
            if ($pausa = (string) ($r->dados['pausa']['motivo'] ?? '')) {
                $log[] = "peça {$r->id}: {$antes} pausada ({$pausa})";
                $semTeto = false;
                if ($avisoEstilo === null) {
                    $p->update(['aviso' => $pausa]);
                }

                continue;
            }
            $log[] = "peça {$r->id}: {$antes} → {$r->estado}".($r->erro ? " ({$r->erro})" : '');
        }

        if ($semTeto && $avisoEstilo === null && $this->precisaDeNova($p)) {
            $nova = $p->rodadas()->create(['tenant_id' => $p->tenant_id, 'estado' => Estados::TEMA]);
            $log[] = "peça {$nova->id}: aberta";
        }
        if ($avisadas = $this->avisarQuemEspera($p)) {
            $log[] = "aviso: {$avisadas} peça(s) esperando o sim";
        }

        return $log;
    }

    /** Por quanto tempo uma peça+etapa já avisada não é avisada de novo (o resumo diário cobre o resto). */
    public const AVISO_ESPERA_TTL = 30 * 86400;

    /**
     * O dono pode operar a marca do piloto: ela é a marca padrão dele OU é da mesma organização
     * (o piloto pode ter sido criado com outra marca da org ativa; a marca vem do piloto, nunca
     * da marca padrão do usuário).
     */
    private function donoPodeNaMarca(User $user, Piloto $p): bool
    {
        if ((int) $user->tenant_id === (int) $p->tenant_id) {
            return true;
        }
        if (! $user->organization_id) {
            return false;
        }

        return Tenant::withoutGlobalScopes()->whereKey($p->tenant_id)
            ->where('organization_id', $user->organization_id)->exists();
    }

    /**
     * Melhoria 5 (revisão de 2026-12-13): peça que passou a esperar o sim do dono (roteiro,
     * quadros ou vídeo pronto) gera UM e-mail listando o que espera, para a produção não ficar
     * parada sem ninguém saber. Vários avisos no mesmo tique saem num e-mail só; no máximo um
     * e-mail a cada 30 min por marca. Opt-out por usuário na chave `piloto_aprovar`.
     *
     * Revisão 6 (2026-12-13):
     * - vai SÓ para operadores (o piloto é restrito a eles; cliente comum não pode ver o tema);
     * - a peça só é marcada como avisada DEPOIS que o e-mail entrou na fila. Peça que chega
     *   durante a janela de 30 min fica pendente e sai no próximo e-mail permitido, junto com
     *   as outras; falha ao enfileirar deixa tudo pendente para o tique seguinte.
     *
     * @return int quantas peças entraram no aviso
     */
    public function avisarQuemEspera(Piloto $p): int
    {
        $org = $p->tenant?->organization;
        if (! $org) {
            return 0;
        }
        $notifier = app(Notifier::class);
        $janela = 'piloto_aprovar:tenant:'.$p->tenant_id;
        if ($notifier->naJanela($janela)) {
            return 0; // as novas ficam pendentes para o próximo e-mail
        }
        // Um tique por marca de cada vez: dois tiques juntos não mandam o mesmo aviso duas vezes.
        $trava = Cache::lock('piloto:avisando:'.$p->tenant_id, 60);
        if (! $trava->get()) {
            return 0;
        }
        try {
            $esperam = $p->rodadas()->visiveis()->whereIn('estado', Estados::ESPERAM)->orderBy('id')->get();
            $novas = $esperam->filter(fn (PilotoRodada $r) => ! Cache::has(self::chaveAvisado($r)))->values()->all();
            if ($novas === []) {
                return 0;
            }
            $o_que = [Estados::AGUARDANDO_ROTEIRO => 'roteiro', Estados::AGUARDANDO_QUADROS => 'quadros', Estados::AGUARDANDO_PACOTE => 'vídeo pronto'];
            $linhas = array_map(fn (PilotoRodada $r) => '- '.($o_que[$r->estado] ?? 'decisão').': '.($r->tema ?: 'peça '.$r->id), $novas);
            $total = $esperam->count();
            $studio = rtrim((string) config('services.studio.url'), '/');
            $enviados = $notifier->send($org, 'piloto_aprovar', new DailyNotice(
                "🤖 Piloto automático: {$total} peça(s) esperando o seu sim",
                'O piloto parou esperando você',
                ($p->nome !== '' ? "O piloto \"{$p->nome}\"" : 'O piloto automático')." só continua depois da sua decisão.\n\n".implode("\n", $linhas),
                $studio.'/piloto?aba=aprovar',
                'Ver e decidir',
            ), $janela, 1800, fn (User $u) => $u->isOperator());
            if ($enviados === 0) {
                return 0; // ninguém recebeu: nada é marcado, tenta de novo no próximo tique
            }
            foreach ($novas as $r) {
                Cache::put(self::chaveAvisado($r), 1, self::AVISO_ESPERA_TTL);
            }

            return count($novas);
        } finally {
            $trava->release();
        }
    }

    private static function chaveAvisado(PilotoRodada $r): string
    {
        return "piloto:avisado:{$r->id}:{$r->estado}";
    }

    /** Abre peça nova quando há menos peças vivas que vídeos por semana e nenhuma antes do roteiro. */
    public function precisaDeNova(Piloto $p): bool
    {
        $vivas = $p->rodadas()->visiveis()->whereIn('estado', Estados::VIVOS)->pluck('estado');
        if ($vivas->intersect(Estados::ANTES_DO_ROTEIRO)->isNotEmpty()) {
            return false;
        }

        return $vivas->count() < max(1, (int) $p->videos_por_semana);
    }

    /** O teto da semana ainda não foi atingido (0 = sem teto)? */
    public function dentroDoTeto(Piloto $p): bool
    {
        return ! OrcamentoDoPiloto::atingido($p);
    }

    /** Créditos reservados agora por etapas em andamento (previsto, ainda sem lançamento no extrato). */
    public function reservadoAgora(Piloto $p): int
    {
        return OrcamentoDoPiloto::reservadoAgora($p);
    }

    /** Gasto da semana pela data de cada operação (inclui o custo teórico de conta isenta). */
    public function gastoDaSemana(Piloto $p): int
    {
        return OrcamentoDoPiloto::gastoDaSemana($p);
    }

    /** Dias cobertos por vídeo já agendado, a partir de agora. */
    public function diasDeEstoque(Piloto $p): float
    {
        // Só publicações FUTURAS contam: formato já publicado (ou cancelado) com data antiga não
        // estica nem encolhe o estoque (revisão de 2026-12-13).
        $ultimo = null;
        foreach ($p->rodadas()->where('estado', Estados::AGENDADA)->get() as $r) {
            foreach (self::horariosPendentes($r) as $h) {
                if ($h->isFuture() && ($ultimo === null || $h->gt($ultimo))) {
                    $ultimo = $h;
                }
            }
        }
        if ($ultimo === null) {
            return 0.0;
        }

        return max(0.0, round(now()->diffInHours($ultimo, false) / 24, 1));
    }

    /** Executa o passo do estado atual. Público para os testes e para o "tentar de novo". */
    public function avancar(Piloto $p, User $user, PilotoRodada $r): void
    {
        // Uma etapa por marca de cada vez: sem isso, dois ciclos simultâneos conferem o mesmo gasto
        // e passam juntos do teto, e o extrato da marca misturaria o gasto de duas etapas.
        $trava = Cache::lock('piloto:orcamento:'.$p->tenant_id, 900);
        if (! $trava->get()) {
            return; // outra etapa desta marca está rodando; esta peça anda no próximo tique
        }
        try {
            $this->avancarComTrava($p, $user, $r);
        } finally {
            $trava->release();
        }
    }

    private function avancarComTrava(Piloto $p, User $user, PilotoRodada $r): void
    {
        // Interrupção entre o débito e o fechamento (C7): apropria o que a rodada já gastou ANTES de
        // liberar a reserva órfã, e, se a etapa já foi paga, não a contrata outra vez.
        $recuperado = OrcamentoDoPiloto::reconciliarInterrompida($p, $r);
        $r->gasto = OrcamentoDoPiloto::gastoDaRodada((int) $r->id);
        // Peça limpa ou cancelada pelo dono enquanto esperava a vez: não gasta mais nada nela.
        $atual = PilotoRodada::withoutGlobalScopes()->where('id', $r->id)->first(['estado', 'arquivada_em']);
        if ($atual && ($atual->estado === Estados::RECUSADA || $atual->arquivada_em !== null)) {
            OrcamentoDoPiloto::liberar((int) $r->id);

            return;
        }
        // Peça aprovada produz e distribui só o que foi aprovado: formato acrescentado ao piloto depois
        // não entra até a confirmação (revisão 9, C2). A previsão de custo e a reserva leem a mesma cópia.
        $p = self::pilotoDaPeca($p, $r->dados);
        // Com a trava na mão, reserva aberta desta peça é de um ciclo que morreu: não conta em dobro.
        OrcamentoDoPiloto::liberar((int) $r->id);
        if ($recuperado['debitos'] !== [] && in_array($r->estado, Estados::AUTOMATICOS, true)) {
            $this->pararEtapaJaPaga($r, $recuperado);

            return;
        }
        $previsto = 0;
        $motivo = OrcamentoDoPiloto::confere($p, $r, $previsto);
        $dados = $r->dados ?? [];
        if ($motivo !== null) {
            // Pausada: a peça fica no estado, sem tentativa gasta, com o motivo à vista.
            if (($dados['pausa']['motivo'] ?? null) !== $motivo) {
                $dados['pausa'] = ['motivo' => $motivo, 'etapa' => $r->estado, 'desde' => now()->utc()->toIso8601String()];
                $r->dados = $dados;
                $r->save();
            }

            return;
        }
        if (isset($dados['pausa'])) {
            unset($dados['pausa']);
            $r->dados = $dados;
        }

        $etapa = (string) $r->estado;
        $formato = $etapa === Estados::PRODUCAO ? OrcamentoDoPiloto::formatoDaVez($p, $r) : null;
        $marca = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        // Reserva o custo previsto antes de disparar: a próxima conferência (de qualquer processo)
        // já enxerga este valor como comprometido. Sai no finally, qualquer que seja o desfecho.
        OrcamentoDoPiloto::reservar($p, $r, $formato, $previsto);
        try {
            // Tudo que a etapa debitar leva o carimbo da peça (gasto manual simultâneo fica de fora).
            // Contexto de débitos limpo por etapa: os jobs despachados aqui só enxergam os débitos desta etapa.
            $erro = app(DebitosDoContexto::class)->escopo(fn () => CreditWallet::comMeta(['piloto_rodada' => (int) $r->id, 'piloto_etapa' => $etapa], fn () => match ($r->estado) {
                Estados::TEMA => $this->passoTema($p, $user, $r),
                Estados::FONTES => $this->passoFontes($p, $user, $r),
                Estados::ROTEIRO => $this->passoRoteiro($p, $user, $r),
                Estados::PRODUCAO => $this->passoProducao($p, $user, $r),
                Estados::VITRINE => $this->passoVitrine($p, $user, $r),
                Estados::ESTOQUE => $this->passoEstoque($p, $user, $r),
                Estados::AGENDADA => $this->passoAgendada($r),
                default => null,
            }));
            // Gasto por operação (extrato da marca, custo teórico em conta isenta) e estornos já
            // feitos, numa transação: o gasto da rodada é DERIVADO das linhas (B6), sem acumulador.
            OrcamentoDoPiloto::fechar($p, $r, $etapa, $formato, $marca);
        } finally {
            OrcamentoDoPiloto::liberar((int) $r->id); // o gasto real ocupa o lugar da reserva
        }
        $r->gasto = OrcamentoDoPiloto::gastoDaRodada((int) $r->id);
        // O dono cancelou a peça enquanto o passo rodava: não escreve o estado por cima.
        $depois = PilotoRodada::withoutGlobalScopes()->where('id', $r->id)->first(['estado', 'arquivada_em']);
        if ($depois && ($depois->estado === Estados::RECUSADA || $depois->arquivada_em !== null)) {
            return; // o gasto já foi gravado por fechar()
        }

        if ($erro === null) {
            // A sincronização da Agenda pode ter parado a rodada com o motivo da falha: fica.
            if ($r->estado !== Estados::FALHOU) {
                $r->erro = null;
            }
            $r->save();

            return;
        }
        $r->tentativas = (int) $r->tentativas + 1;
        $r->erro = mb_substr($erro, 0, 500);
        if ($r->tentativas >= (int) config('piloto.tentativas_max', 2)) {
            $dados = $r->dados ?? [];
            $dados['parou_em'] = $r->estado;
            $r->dados = $dados;
            $r->estado = Estados::FALHOU;
        }
        $r->save();
    }

    /**
     * A etapa gastou créditos e o processo caiu antes de fechar: os débitos já estão apropriados, mas
     * o resultado da etapa se perdeu. Repetir geraria um segundo débito; a peça para com o motivo à
     * vista e só segue por "tentar de novo", decisão do dono (que limpa a marca `interrompida`).
     *
     * @param  array{creditos:int,debitos:list<int>,etapa:?string,formato:?string}  $recuperado
     */
    private function pararEtapaJaPaga(PilotoRodada $r, array $recuperado): void
    {
        $dados = $r->dados ?? [];
        $dados['interrompida'] = ['etapa' => $r->estado, 'formato' => $recuperado['formato'], 'creditos' => $recuperado['creditos'],
            'debitos' => $recuperado['debitos'], 'em' => now()->utc()->toIso8601String()];
        $dados['parou_em'] = $r->estado;
        unset($dados['pausa']);
        $r->dados = $dados;
        $r->estado = Estados::FALHOU;
        $r->erro = "A etapa foi interrompida depois de gastar {$recuperado['creditos']} créditos. O gasto já foi contado no teto; confira a peça e use \"Tentar de novo\" para continuar sem contratar tudo em dobro por engano.";
        $r->save();
    }

    /** "Tentar de novo" de uma peça parada: volta ao estado em que caiu, com as tentativas zeradas. */
    public function retomar(PilotoRodada $r): bool
    {
        $volta = (string) ($r->dados['parou_em'] ?? '');
        if ($r->estado !== Estados::FALHOU || ! in_array($volta, Estados::AUTOMATICOS, true)) {
            return false;
        }
        $dados = $r->dados ?? [];
        unset($dados['interrompida']); // o dono decidiu seguir: a etapa pode ser refeita
        $r->update(['estado' => $volta, 'tentativas' => 0, 'erro' => null, 'dados' => $dados]);

        return true;
    }

    private function passar(PilotoRodada $r, string $para): void
    {
        if (Estados::pode($r->estado, $para)) {
            $r->estado = $para;
            $r->tentativas = 0;
        }
    }

    /** Perfil principal da peça: o primeiro dos perfis de destino dela (sem dados, o primeiro do piloto). */
    private function perfilPrincipal(Piloto $p, ?array $dados = null): ?int
    {
        $id = (int) (self::perfisDaPeca($p, $dados)[0] ?? 0);

        return $id > 0 ? $id : null;
    }

    /**
     * Perfis de publicação da peça. Peça já aprovada usa SEMPRE os perfis gravados na aprovação
     * (`dados.aprovado.perfis`); mudar a semana depois não os amplia nem os troca (revisão 8, B2).
     * Peça ainda não aprovada herda a configuração de agora: os do dia dela, limitados aos do piloto;
     * dia sem perfis (ou só com perfis que saíram do piloto) usa todos os do piloto.
     *
     * @return array<int,int>
     */
    public static function perfisDaPeca(Piloto $p, ?array $dados): array
    {
        $gravados = self::aprovado($dados)['perfis'] ?? null;
        if (is_array($gravados)) {
            return array_values(array_filter(array_map('intval', $gravados), fn (int $i) => $i > 0));
        }

        return self::perfisDaConfig($p, $dados);
    }

    /** @return array<int,int> */
    private static function perfisDaConfig(Piloto $p, ?array $dados): array
    {
        $gerais = array_values(array_filter(array_map('intval', (array) $p->profile_ids), fn (int $i) => $i > 0));
        $dia = (int) ($dados['dia'] ?? 0);
        $semana = PadraoDaSemana::semanaCruaDaPeca((array) $p->config, $dados);
        $doDia = PadraoDaSemana::ids(($semana[$dia] ?? $semana[(string) $dia] ?? [])['perfis'] ?? null);
        $uso = array_values(array_intersect($gerais, $doDia));

        return $uso !== [] ? $uso : $gerais;
    }

    /** Estados em que a peça já foi aprovada (roteiro) e ainda não está na Agenda: os destinos gravados valem aqui. */
    public const ESTADOS_DESTINO_FIXO = [Estados::PRODUCAO, Estados::AGUARDANDO_QUADROS, Estados::VITRINE, Estados::AGUARDANDO_PACOTE, Estados::ESTOQUE];

    /** Os destinos gravados quando a peça foi aprovada (perfis, redes por formato, formatos, dia), ou null. */
    public static function aprovado(?array $dados): ?array
    {
        $a = $dados['aprovado'] ?? null;

        return is_array($a) && is_array($a['perfis'] ?? null) ? $a : null;
    }

    /**
     * Redes do formato. Peça aprovada: SÓ as gravadas na aprovação (formato ou rede que a aprovação
     * não conhece não tem destino até ser confirmado, revisão 9 C2). Peça ainda não aprovada: as da configuração.
     *
     * @return array<int,string>
     */
    public static function redesDoFormato(Piloto $p, ?array $dados, string $formato): array
    {
        $aprovado = self::aprovado($dados);
        if ($aprovado !== null) {
            return array_values(array_map('strval', (array) ($aprovado['redes'][$formato] ?? [])));
        }

        return array_values(array_map('strval', (array) ($p->redesPorFormato()[$formato] ?? [])));
    }

    /**
     * Formatos que a peça produz e distribui: os aprovados (revisão 9, C2) ou, antes da aprovação,
     * os do piloto de agora. Formato acrescentado ao piloto depois só entra por confirmação.
     *
     * @return array<int,string>
     */
    public static function formatosDaPeca(Piloto $p, ?array $dados): array
    {
        $gravados = self::aprovado($dados)['formatos'] ?? null;

        return array_values(array_map('strval', is_array($gravados) ? $gravados : (array) $p->formatos));
    }

    /**
     * Cópia (só em memória, sem sujar o modelo) do piloto com os formatos da peça: é com ela que a
     * produção e a conferência de orçamento enxergam apenas o que foi aprovado.
     */
    public static function pilotoDaPeca(Piloto $p, ?array $dados): Piloto
    {
        $formatos = self::formatosDaPeca($p, $dados);
        if ($formatos === array_values(array_map('strval', (array) $p->formatos))) {
            return $p;
        }
        $c = clone $p;
        $c->setRawAttributes(array_merge($p->getAttributes(), ['formatos' => json_encode($formatos)]), true);

        return $c;
    }

    /**
     * O que a configuração de AGORA daria a esta peça, ignorando o que foi gravado. `$dia` troca o dia
     * da peça (perfis do dia novo); sem ele vale o dia dela.
     *
     * @return array{perfis:array<int,int>,redes:array<string,array<int,string>>,formatos:array<int,string>,dia:int}
     */
    public static function destinosDaConfig(Piloto $p, ?array $dados, ?int $dia = null): array
    {
        $cfg = $p->cfg();
        $formatos = array_values(array_map('strval', (array) $p->formatos));
        $redes = [];
        foreach ($formatos as $f) {
            $redes[$f] = array_values(array_map('strval', (array) ($cfg['redes'][$f] ?? [])));
        }
        $dados = (array) $dados;
        if ($dia !== null && $dia > 0) {
            $dados['dia'] = $dia;
        }

        return ['perfis' => self::perfisDaConfig($p, $dados), 'redes' => $redes, 'formatos' => $formatos, 'dia' => (int) ($dados['dia'] ?? 0)];
    }

    /**
     * `dados` com os destinos aprovados gravados (`dados.aprovado`). Já gravado = não muda, a menos
     * que `$refazer` (o dono pediu para aplicar a configuração nova a esta peça).
     *
     * Ao refazer, o que a aprovação não conhecia só entra com a confirmação certa (revisão 9, C2/C3):
     *  - `formatos`: permite PRODUZIR os formatos da configuração que a peça não tinha (as redes deles
     *    só entram com `distribuir`);
     *  - `distribuir`: aplica perfis e redes da configuração aos formatos aprovados;
     *  - `dia`: o dia novo escolhido; sem ele, o dia gravado fica.
     * `$opcoes` omitido = tudo confirmado (aprovação do roteiro, primeira gravação).
     *
     * @param  array<string,mixed>  $dados
     * @param  array{formatos?:bool,distribuir?:bool,dia?:int|null}|null  $opcoes
     * @return array<string,mixed>
     */
    public static function comAprovacao(Piloto $p, array $dados, bool $refazer = false, ?array $opcoes = null): array
    {
        $atual = self::aprovado($dados);
        if (! $refazer && $atual !== null) {
            return $dados;
        }
        $dia = isset($opcoes['dia']) && (int) $opcoes['dia'] > 0 ? (int) $opcoes['dia'] : null;
        if ($atual !== null && $opcoes !== null && $dia === null) {
            $dia = (int) ($atual['dia'] ?? 0) ?: null; // o dia só muda por escolha explícita
        }
        $novo = self::destinosDaConfig($p, $dados, $dia);
        if ($atual === null || $opcoes === null) {
            $dados['aprovado'] = $novo + ['em' => now()->utc()->toIso8601String()];

            return $dados;
        }
        $distribuir = (bool) ($opcoes['distribuir'] ?? false);
        $antigos = array_values(array_map('strval', (array) ($atual['formatos'] ?? $novo['formatos'])));
        $iniciados = array_keys(array_filter((array) ($dados['pecas'] ?? []), 'is_array'));
        $formatos = ! empty($opcoes['formatos']) ? $novo['formatos'] : $antigos;
        // Formato que já tem peça em andamento não sai da aprovação por mudança da configuração.
        $formatos = array_values(array_unique(array_merge($formatos, array_intersect($antigos, array_map('strval', $iniciados)))));
        $redes = [];
        foreach ($formatos as $f) {
            $redes[$f] = $distribuir
                ? ($novo['redes'][$f] ?? array_values(array_map('strval', (array) ($atual['redes'][$f] ?? []))))
                : array_values(array_map('strval', (array) ($atual['redes'][$f] ?? [])));
        }
        $dados['aprovado'] = [
            'perfis' => $distribuir ? $novo['perfis'] : array_values(array_map('intval', (array) $atual['perfis'])),
            'redes' => $redes, 'formatos' => $formatos, 'dia' => $distribuir ? $novo['dia'] : (int) ($atual['dia'] ?? $novo['dia']),
            'em' => now()->utc()->toIso8601String(),
        ];

        return $dados;
    }

    // ───────────────────────── passos ─────────────────────────

    /**
     * Tema: busca o assunto em várias formas de pergunta, dá nota a cada sugestão (procura,
     * posição e distância do que a marca já fez) e fica com a melhor.
     */
    private function passoTema(Piloto $p, User $user, PilotoRodada $r): ?string
    {
        $cfg = $p->cfg();
        // O dia da peça vem ANTES do tema: o padrão da semana diz sobre o que é o vídeo de cada dia.
        // Dia e estilo da peça: o padrão da semana diz como é o vídeo de cada dia.
        $dados = $r->dados ?? [];
        if (! isset($dados['dia'])) {
            $vivas = $p->rodadas()->where('id', '<>', $r->id)->whereNull('arquivada_em')
                ->whereNotIn('estado', [Estados::RECUSADA, Estados::PUBLICADA, Estados::AGENDADA])->get(['dados']);
            $emAndamento = $vivas->map(fn (PilotoRodada $x) => (int) ($x->dados['dia'] ?? 0))->filter()->all();
            // Datas já tomadas: as peças agendadas e a data prevista das que ainda estão em andamento.
            $tz = PadraoDaSemana::FUSO;
            $ocupadas = [];
            foreach ($p->rodadas()->where('estado', Estados::AGENDADA)->get() as $o) {
                array_push($ocupadas, ...self::horariosPendentes($o));
            }
            foreach ($vivas as $x) {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($x->dados['data_prevista'] ?? ''))) {
                    $ocupadas[] = CarbonImmutable::parse((string) $x->dados['data_prevista'], $tz);
                }
            }
            $perfil = Profile::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->find($this->perfilPrincipal($p) ?? 0);
            $vez = PadraoDaSemana::daVez($cfg, $emAndamento, CarbonImmutable::now($tz), (string) ((CanalDoPerfil::de($perfil)['horarios'] ?? [])[0] ?? '12:00'), $ocupadas, (int) config('piloto.antecedencia_min', 120));
            // A peça nasce com a variação da semana em que vai ao ar (a data prevista é só desta conta).
            $dados['dia'] = $vez['dia'];
            $dados['variacao'] = ['indice' => $vez['indice'], 'letra' => $vez['letra']];
            $dados['data_prevista'] = $vez['data'];
            $r->dados = $dados;
        }
        // Assunto da peça: o do dia, senão o geral do piloto, senão AUTOMÁTICO (semente tirada do que a marca já tem).
        $assunto = PadraoDaSemana::daPeca($cfg, $dados)['assunto'];
        $automatico = $assunto === '';
        if ($automatico) {
            $assunto = (string) SementeAutomatica::de($p, $this->perfilPrincipal($p, $dados), $p->rodadas()->count());
            if ($assunto === '') {
                return SementeAutomatica::SEM_SEMENTE;
            }
        }
        $listas = [];
        $erro = '';
        foreach (NotaDoTema::buscas($assunto, $automatico) as $busca) {
            $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, StudioController::class, 'sugerirTemas', [
                'seed' => mb_substr($busca, 0, 120), 'lang' => 'pt', 'profileId' => $this->perfilPrincipal($p, $dados), 'limit' => 20,
            ]);
            if ($res['ok']) {
                $listas[] = array_values(array_filter((array) ($res['dados']['topics'] ?? []), 'is_string'));
            } else {
                $erro = $res['erro'];
            }
        }
        if ($listas === []) {
            return 'Não consegui buscar temas: '.$erro;
        }
        $feitos = Pauta::produzidos((int) $p->tenant_id);
        foreach (PilotoRodada::where('tenant_id', $p->tenant_id)->whereNotNull('tema')->orderByDesc('id')->limit(300)->get(['id', 'tema']) as $o) {
            $feitos[] = ['id' => 'piloto-'.$o->id, 'tema' => (string) $o->tema];
        }
        $ordem = NotaDoTema::classificar($listas, $feitos, $cfg['evitar']);
        if ($ordem === []) {
            return 'Nenhum tema novo para "'.$assunto.'": todos os sugeridos já foram feitos. Troque o assunto de '
                .(isset(PadraoDaSemana::NOMES[(int) $dados['dia']]) ? mb_strtolower(PadraoDaSemana::NOMES[(int) $dados['dia']]) : 'este dia').' na configuração do piloto.';
        }
        // Sinais medidos fora da busca, só para os 5 melhores: vídeos fora da curva e notícias
        // do último mês. Medida fora do ar não trava: a nota fica só com a procura.
        $alta = EngineClient::make(90)->post('/v1/topics/trend', array_filter([
            'topics' => array_column(array_slice($ordem, 0, 5), 'tema'), 'country' => 'BR', 'lang' => 'pt',
            'keys' => array_filter((array) ($p->tenant?->search_keys ?? []), fn ($v) => trim((string) $v) !== ''),
        ]));
        $recentes = $multiplicadores = $noticias = $videos = [];
        $curto = fn (array $a, string $t) => ['titulo' => mb_substr((string) ($a[$t] ?? ''), 0, 160), 'url' => mb_substr((string) ($a['url'] ?? ''), 0, 500)];
        if ($alta->successful()) {
            foreach ((array) $alta->json('trend') as $e) {
                if (! is_array($e)) {
                    continue;
                }
                $chave = mb_strtolower((string) ($e['topic'] ?? ''));
                if ($e['medido'] ?? false) {
                    $recentes[$chave] = (int) ($e['recentes'] ?? 0);
                    $noticias[$chave] = array_slice(array_map(fn ($a) => $curto($a, 'title'), array_filter((array) ($e['amostra'] ?? []), 'is_array')), 0, 3);
                }
                if ($e['medido_videos'] ?? false) {
                    $vs = array_values(array_filter((array) ($e['videos'] ?? []), 'is_array'));
                    $multiplicadores[$chave] = (float) ($vs[0]['multiplicador'] ?? 0);
                    $videos[$chave] = array_slice(array_map(fn ($a) => $curto($a, 'title') + [
                        'canal' => mb_substr((string) ($a['channel'] ?? ''), 0, 80), 'views' => (int) ($a['views'] ?? 0),
                        'multiplicador' => round((float) ($a['multiplicador'] ?? 0), 1),
                    ], $vs), 0, 3);
                }
            }
        }
        $ordem = NotaDoTema::comAlta($ordem, $recentes, $multiplicadores);
        $r->tema = mb_substr($ordem[0]['tema'], 0, 300);
        $dados = $r->dados ?? [];
        $dados['tema_nota'] = $ordem[0];
        // O assunto com que o tema foi buscado (aparece na lista de peças); no automático, marcado como tal.
        $dados['assunto_usado'] = $automatico ? SementeAutomatica::PREFIXO.$assunto : $assunto;
        $dados['assunto_automatico'] = $automatico;
        $dados['assunto_semente'] = $assunto; // o assunto que o roteiro usa quando o dia e o piloto não têm
        $dados['estilo'] ??= PadraoDaSemana::semanaDaPeca($cfg, $dados)[$dados['dia']]['estilo'] ?? EstiloDaPeca::VOX;
        $dados['noticias'] = $noticias[mb_strtolower($ordem[0]['tema'])] ?? [];
        $dados['videos'] = $videos[mb_strtolower($ordem[0]['tema'])] ?? [];
        $dados['candidatos'] = array_slice($ordem, 0, 5);
        $r->dados = $dados;
        $this->passar($r, $cfg['pesquisar'] ? Estados::FONTES : Estados::ROTEIRO);

        return null;
    }

    /**
     * Fontes: pesquisa o tema pela rota da tela. O rascunho da pesquisa vira a peça do primeiro
     * formato, então o roteiro e os textos saem do mesmo material. Pesquisa fora do ar não trava
     * o piloto: na segunda falha a peça segue sem fontes, e isso aparece na hora de aprovar.
     */
    private function passoFontes(Piloto $p, User $user, PilotoRodada $r): ?string
    {
        $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, StudioController::class, 'research', ['keyword' => (string) $r->tema]);
        $dados = $r->dados ?? [];
        $id = (int) ($res['dados']['draftId'] ?? 0);
        if (! $res['ok'] || $id <= 0) {
            if ((int) $r->tentativas + 1 < (int) config('piloto.tentativas_max', 2)) {
                return 'Pesquisa: '.($res['erro'] ?: 'não respondeu');
            }
            $dados['sem_fontes'] = true;
            $r->dados = $dados;
            $this->passar($r, Estados::ROTEIRO);

            return null;
        }
        $fontes = [];
        foreach (array_slice((array) ($res['dados']['research']['results'] ?? []), 0, 5) as $f) {
            if (is_array($f)) {
                $fontes[] = ['titulo' => mb_substr((string) ($f['title'] ?? ''), 0, 160), 'url' => mb_substr((string) ($f['url'] ?? ''), 0, 500)];
            }
        }
        $resumo = trim((string) ($res['dados']['research']['brief'] ?? '')) ?: trim((string) ($res['dados']['research']['summary'] ?? ''));
        $dados['pesquisa_draft_id'] = $id;
        $dados['fontes'] = $fontes;
        $dados['sem_fontes'] = $resumo === '';
        $r->dados = $dados;
        $this->passar($r, Estados::ROTEIRO);

        return null;
    }

    /** Roteiro: uma chamada de texto, e a peça para no primeiro portão. */
    private function passoRoteiro(Piloto $p, User $user, PilotoRodada $r): ?string
    {
        $cfg = $p->cfg();
        $dados = $r->dados ?? [];
        $pesquisa = empty($dados['sem_fontes']) ? (int) ($dados['pesquisa_draft_id'] ?? 0) : 0;
        $doDia = PadraoDaSemana::daPeca($cfg, $dados);
        $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, StudioController::class, 'voxRoteiro', array_filter([
            'prompt' => (string) $r->tema, 'scenes' => $cfg['cenas'], 'aspect' => (string) ($p->formatos[0] ?? '9:16'),
            'style' => EstiloDaPeca::resolver($dados['estilo'] ?? null)['style'], 'duration' => $cfg['duracao'],
            // Assunto, público e tom do dia da peça (vazio = o geral do piloto).
            'script_rules' => RegrasDoCanal::roteiro($doDia['assunto'] ?: (string) ($dados['assunto_semente'] ?? ''), array_merge($cfg, ['publico' => $doDia['publico'], 'tom' => $doDia['tom']]), $pesquisa > 0),
            'draftId' => $pesquisa > 0 ? $pesquisa : null,
            // Idioma do dia da peça: o roteiro nasce nele, e a narração e a legenda o seguem.
            'lang' => $doDia['idioma'],
        ], fn ($v) => $v !== null));
        $beats = array_values(array_filter((array) ($res['dados']['beats'] ?? []), 'is_array'));
        if (! $res['ok'] || $beats === []) {
            return 'Não consegui escrever o roteiro: '.($res['erro'] ?: 'resposta vazia');
        }
        $r->roteiro = $beats;
        $dados['sem_lastro'] = array_slice(array_values(array_filter((array) ($res['dados']['fatos_sem_lastro'] ?? []), 'is_string')), 0, 10);
        $r->dados = $dados;
        $this->passar($r, Estados::AGUARDANDO_ROTEIRO);

        return null;
    }

    /**
     * Produção: um formato por vez, um sub-passo por tique.
     * storyboard → pedir cenas → esperar cenas → montar → esperar filme → textos → pronta.
     */
    private function passoProducao(Piloto $p, User $user, PilotoRodada $r): ?string
    {
        $cfg = $p->cfg();
        $dados = $r->dados ?? [];
        $pecas = is_array($dados['pecas'] ?? null) ? $dados['pecas'] : [];
        $erro = null;
        foreach ((array) $p->formatos as $formato) {
            $peca = is_array($pecas[$formato] ?? null) ? $pecas[$formato] : ['fase' => 'storyboard'];
            if (($peca['fase'] ?? '') === 'pronta') {
                continue;
            }
            // Quadros prontos esperando o portão: este formato fica parado e o próximo anda.
            if (($peca['fase'] ?? '') === 'conferir' && $cfg['conferir_quadros']) {
                continue;
            }
            $erro = $this->produzirPeca($p, $user, $r, (string) $formato, $peca, $cfg);
            $pecas[$formato] = $peca;
            break; // um formato por tique
        }
        $dados['pecas'] = $pecas;
        $r->dados = $dados;
        if ($erro !== null) {
            return $erro;
        }
        // Só vai à vitrine com TODOS os formatos prontos. Um formato parado no portão nunca é
        // pulado: antes, com o 9:16 pronto e o 16:9 em `conferir`, o laço não achava nada a fazer e
        // a peça seguia para a vitrine sem a conferência (revisão de 2026-12-13).
        $formatos = (array) $p->formatos;
        $fase = fn ($f) => (string) ($pecas[$f]['fase'] ?? 'storyboard');
        $prontas = array_filter($formatos, fn ($f) => $fase($f) === 'pronta');
        if (count($prontas) === count($formatos)) {
            $this->passar($r, Estados::VITRINE);

            return null;
        }
        // Os que faltam estão todos com os quadros prontos: para no portão dos quadros.
        $faltam = array_diff($formatos, $prontas);
        if ($cfg['conferir_quadros'] && $faltam !== [] && array_filter($faltam, fn ($f) => $fase($f) !== 'conferir') === []) {
            $this->passar($r, Estados::AGUARDANDO_QUADROS); // aviso de quadro trocado: `quadro_mudou` na peça
        }

        return null;
    }

    /**
     * O roteiro é escrito uma vez, no primeiro formato, e cada descrição de cena carrega a
     * orientação ("vertical portrait 9:16"). Na peça do outro formato a descrição segue junto com a
     * orientação certa, senão a cena horizontal era pedida como vertical.
     *
     * @param  array<int,mixed>  $beats
     * @return array<int,mixed>
     */
    public static function beatsNoFormato(array $beats, string $formato): array
    {
        [$de, $para] = $formato === '16:9'
            ? ['/vertical\s+portrait\s+9:16/i', 'horizontal landscape 16:9']
            : ['/horizontal\s+landscape\s+16:9/i', 'vertical portrait 9:16'];

        return array_map(function ($b) use ($de, $para) {
            if (is_array($b)) {
                foreach (['image_prompt', 'image_prompt_b', 'image_prompt_fim'] as $campo) {
                    if (is_string($b[$campo] ?? null)) {
                        $b[$campo] = (string) preg_replace($de, $para, $b[$campo]);
                    }
                }
            }

            return $b;
        }, $beats);
    }

    /**
     * @param  array<string,mixed>  $peca  (por referência: guarda a fase e o que já foi feito)
     *
     * @param-out array<mixed> $peca
     */
    private function produzirPeca(Piloto $p, User $user, PilotoRodada $r, string $formato, array &$peca, array $cfg): ?string
    {
        $fase = (string) ($peca['fase'] ?? 'storyboard');

        if ($fase === 'storyboard') {
            // A peça do primeiro formato é o próprio rascunho da pesquisa; as outras recebem cópia
            // do material, para os textos de todas saírem das mesmas fontes.
            $pesquisaId = (int) ($r->dados['pesquisa_draft_id'] ?? 0);
            $usados = array_filter(array_map(fn ($x) => (int) ($x['draft_id'] ?? 0), (array) ($r->dados['pecas'] ?? [])));
            $reusar = $pesquisaId > 0 && ! in_array($pesquisaId, $usados, true);
            $estilo = EstiloDaPeca::resolver($r->dados['estilo'] ?? null);
            $beats = self::beatsNoFormato((array) $r->roteiro, $formato);
            // Estilo extraído dos vídeos de referência do perfil. Fora do Vox: a colagem do Vox
            // tem visual próprio e misturar os dois estraga as duas coisas.
            if ($cfg['estilo_do_canal'] && ! $estilo['vox']) {
                $beats = CanalDoPerfil::beatsComEstilo($beats, CanalDoPerfil::promptDoEstilo(CanalDoPerfil::perfil((int) $p->tenant_id, $this->perfilPrincipal($p, (array) $r->dados))));
            }
            $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, StudioController::class, 'voxStoryboard', array_filter([
                'draftId' => $reusar ? $pesquisaId : null,
                'beats' => $beats, 'tema' => (string) $r->tema, 'aspect' => $formato,
                'style' => $estilo['style'], 'duration' => $cfg['duracao'],
                'estilo_id' => $estilo['estilo_id'],
                // Fora do Vox o motor é escolha da peça: sem nada configurado, vale o padrão da casa.
                'model' => $estilo['vox'] ? null : ($cfg['modelo'] ?: StudioController::VOX_VIDEO_SLUG),
                'voice_id' => $cfg['voz'] ?: null,
            ], fn ($v) => $v !== null));
            $id = (int) ($res['dados']['draftId'] ?? 0);
            if (! $res['ok'] || $id <= 0) {
                return "Storyboard {$formato}: ".($res['erro'] ?: 'não foi criado');
            }
            if ($pesquisaId > 0 && ! $reusar) {
                $origem = Draft::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->find($pesquisaId);
                if ($origem && is_array($origem->research)) {
                    Draft::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->where('id', $id)->update(['research' => json_encode($origem->research)]);
                }
            }
            $peca['draft_id'] = $id;
            $peca['fase'] = $cfg['conferir_quadros'] ? 'quadros' : 'pedir_cenas';

            return null;
        }

        $d = Draft::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->find((int) ($peca['draft_id'] ?? 0));
        if (! $d) {
            return "A peça {$formato} sumiu da galeria.";
        }

        // O dono aprovou no portão (PilotoController::aprovarQuadros): marca os quadros e segue.
        if ($fase === 'aprovar_quadros') {
            // O dono aprovou ESTAS imagens. Se alguma mudou depois (refeita no estúdio, por
            // exemplo), não se aprova a nova no lugar: o formato volta ao portão.
            $vistos = is_array($peca['quadros_aprovados'] ?? null) ? $peca['quadros_aprovados'] : null;
            if ($vistos !== null && self::retratoDosQuadros($d) !== $vistos) {
                $peca['fase'] = 'conferir';
                $peca['quadro_mudou'] = true;
                unset($peca['quadros_aprovados']);

                return null;
            }
            unset($peca['quadro_mudou']);
            $erro = $this->aprovarQuadros($user, $d);
            if ($erro !== null) {
                return "Quadros {$formato}: {$erro}";
            }
            $peca['fase'] = 'pedir_cenas';

            return null;
        }

        if ($fase === 'quadros' || $fase === 'conferir') {
            // A opção foi desligada no meio: os quadros que já existem valem como aprovados.
            if (! $cfg['conferir_quadros']) {
                $erro = $this->aprovarQuadros($user, $d);
                if ($erro !== null) {
                    return "Quadros {$formato}: {$erro}";
                }
                $peca['fase'] = 'pedir_cenas';

                return null;
            }
            if ($fase === 'conferir') {
                return null; // esperando o portão
            }

            return $this->pedirQuadros($user, $d, $formato, $peca);
        }

        if ($fase === 'pedir_cenas') {
            $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, CenaController::class, 'gerarTudo', ['draftId' => $d->id]);
            if (! $res['ok']) {
                return "Cenas {$formato}: ".$res['erro'];
            }
            if ((int) ($res['dados']['enfileiradas'] ?? 0) === 0 && $this->cenasFaltando($d) !== []) {
                $aviso = (string) (((array) ($res['dados']['avisos'] ?? []))[0] ?? 'nenhuma cena entrou na fila');

                return "Cenas {$formato}: {$aviso}";
            }
            $peca['cenas_pedidas_em'] = time();
            $peca['fase'] = 'cenas';

            return null;
        }

        if ($fase === 'cenas') {
            $faltam = $this->cenasFaltando($d);
            if ($faltam === []) {
                $peca['fase'] = 'montar';

                return null;
            }
            $espera = (int) config('piloto.espera_cenas_min', 90) * 60;
            if ($this->temPendente($d) && time() - (int) ($peca['cenas_pedidas_em'] ?? 0) < $espera) {
                return null; // ainda gerando
            }
            $peca['fase'] = 'pedir_cenas'; // a nova tentativa pede só o que falta

            return "Cenas {$formato}: ".count($faltam).' não ficaram prontas ('.implode(', ', array_map(fn ($i) => $i + 1, $faltam)).').';
        }

        if ($fase === 'montar') {
            $beats = (array) ($d->story['vox']['beats'] ?? []);
            $padrao = PadraoDaSemana::daPeca($cfg, $r->dados);
            // 🎵 Trilha por uma IA escolhida: a faixa é gerada antes, na galeria da peça, e entra na
            // montagem como faixa pronta. Sem IA escolhida, a própria montagem gera a trilha.
            $trilha = $padrao['trilha'];
            $trilhaPropria = $padrao['musica'] && $trilha['fonte'] === 'ia' && $trilha['modelo'] !== '';
            if ($trilhaPropria && empty($peca['trilha_url']) && empty($peca['trilha_desistiu'])) {
                $falhou = $this->passoTrilha($user, $d, $peca, $trilha, count($beats) * (float) $cfg['duracao']);
                if ($falhou !== null || empty($peca['trilha_url']) && empty($peca['trilha_desistiu'])) {
                    return $falhou; // pedida agora ou ainda gerando
                }
            }
            $faixa = $trilha['fonte'] === 'faixa' ? $trilha['url'] : (string) ($peca['trilha_url'] ?? '');
            $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, StudioController::class, 'voxMontar', array_filter([
                'draftId' => $d->id,
                'clipUrls' => array_values(array_map(fn ($b) => (string) ($b['clip_url'] ?? ''), $beats)),
                'scripts' => array_values(array_map(fn ($b) => (string) ($b['script'] ?? ''), $beats)),
                'durations' => array_fill(0, count($beats), (float) $cfg['duracao']),
                'aspect' => $formato, 'style' => EstiloDaPeca::resolver($r->dados['estilo'] ?? null)['style'],
                'narration' => $padrao['narracao'], 'subtitles' => $padrao['legendas'], 'music' => $padrao['musica'],
                'musicVolume' => $trilha['volume'],
                // Trilha: faixa pronta do acervo ou gerada pela IA no estilo pedido.
                'musicUrl' => $padrao['musica'] && $faixa !== '' ? $faixa : null,
                'musicPrompt' => $faixa !== '' ? null : $trilha['estilo'],
                'voice_id' => $padrao['narracao'] ? ($padrao['voz'] ?: null) : null,
                'audioModel' => $padrao['narracao'] ? ($padrao['voz_modelo'] ?: null) : null,
                'platforms' => self::redesDoFormato($p, $r->dados, $formato),
            ] + $padrao['legenda'], fn ($v) => $v !== null));
            if (! $res['ok']) {
                return "Montagem {$formato}: ".$res['erro'];
            }
            // Remontagem: o filme que já existia não conta como o novo.
            $peca['filme_anterior'] = self::filmeFinal($d);
            $peca['montagem_pedida_em'] = time();
            $peca['fase'] = 'montando';

            return null;
        }

        if ($fase === 'montando') {
            $filme = self::filmeFinal($d->refresh());
            if ($filme !== null && $filme !== ($peca['filme_anterior'] ?? null)) {
                $peca['filme_url'] = $filme;
                $peca['fase'] = 'textos';

                return null;
            }
            $pedida = (int) ($peca['montagem_pedida_em'] ?? 0);
            $falha = Cache::get("draft:media_err:{$d->id}");
            $quando = is_array($falha) ? strtotime((string) ($falha['at'] ?? '')) : false;
            if (is_array($falha) && ($quando === false || $quando >= $pedida)) {
                $peca['fase'] = 'montar';

                return "Montagem {$formato}: ".((string) ($falha['message'] ?? 'falhou'));
            }
            if (time() - $pedida >= (int) config('piloto.espera_montagem_min', 45) * 60) {
                $peca['fase'] = 'montar';

                return "Montagem {$formato}: passou do tempo de espera.";
            }

            return null; // ainda montando
        }

        if ($fase === 'textos') {
            $tem = array_keys(array_filter((array) ($d->texts ?? []), fn ($v) => trim((string) $v) !== ''));
            foreach (self::redesDoFormato($p, $r->dados, $formato) as $rede) {
                if (in_array($rede, $tem, true)) {
                    continue;
                }
                $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, StudioController::class, 'text', ['draftId' => $d->id, 'platform' => $rede]);
                if (! $res['ok']) {
                    return "Texto do {$rede} ({$formato}): ".$res['erro'];
                }
            }
            $peca['fase'] = 'pronta';
        }

        return null;
    }

    /** Vitrine: título, descrição, tags e hashtags de cada formato; para no segundo portão. */
    private function passoVitrine(Piloto $p, User $user, PilotoRodada $r): ?string
    {
        $dados = $r->dados ?? [];
        foreach ((array) ($dados['pecas'] ?? []) as $formato => $peca) {
            $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, PacoteController::class, 'show', [
                'draftId' => (int) ($peca['draft_id'] ?? 0), 'profileId' => $this->perfilPrincipal($p, $dados), 'regerar' => 1,
            ], 'GET');
            if (! $res['ok']) {
                return "Pacote {$formato}: ".$res['erro'];
            }
            $dados['pecas'][$formato]['pacote'] = (array) ($res['dados']['pacote'] ?? []);
            $dados['pecas'][$formato]['avisos'] = array_values((array) ($res['dados']['avisos'] ?? []));
        }
        $r->dados = $dados;
        $this->passar($r, Estados::AGUARDANDO_PACOTE);

        return null;
    }

    /** Estoque: a peça aprovada ganha dia e hora na cadência e é agendada pela rota da tela. */
    private function passoEstoque(Piloto $p, User $user, PilotoRodada $r): ?string
    {
        if ($fora = self::filmesSumidos($r)) {
            return 'O filme '.implode(' e ', $fora).' '.self::AVISO_FILME_SUMIU;
        }
        // Peça aprovada antes desta regra existir: congela os destinos de agora, antes de agendar.
        $dados = self::comAprovacao($p, $r->dados ?? []);
        $r->dados = $dados;
        $pecas = (array) ($dados['pecas'] ?? []);
        $perfil = Profile::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->find($this->perfilPrincipal($p, $dados) ?? 0);
        $horarios = CanalDoPerfil::de($perfil)['horarios'] ?? ['12:00', '19:00'];
        $tz = 'America/Sao_Paulo';

        $ocupados = [];
        // Cada formato pendente reserva o próprio dia (não só o horário da rodada).
        foreach ($p->rodadas()->where('estado', Estados::AGENDADA)->get() as $o) {
            foreach (self::horariosPendentes($o) as $h) {
                $ocupados[] = $h;
            }
        }
        // A peça vai ao ar no dia da semana dela; sem dia (peça antiga), em qualquer dia do padrão.
        // Peça aprovada vai no dia gravado, mesmo que ele tenha saído da semana depois (revisão 8, B2).
        $semana = PadraoDaSemana::semanaDaPeca($p->cfg(), $dados);
        $diaDaPeca = (int) (self::aprovado($dados)['dia'] ?? $dados['dia'] ?? 0);
        $dias = (self::aprovado($dados) !== null && $diaDaPeca > 0) || isset($semana[$diaDaPeca]) ? [$diaDaPeca] : array_keys($semana);
        $agora = CarbonImmutable::now($tz);
        $antecedencia = (int) config('piloto.antecedencia_min', 120);
        $intervalo = max(30, (int) config('piloto.intervalo_formatos_min', 180));

        // Formatos já agendados (agendamento anterior interrompido no meio) fixam o dia.
        $anterior = null;
        $faltam = 0;
        foreach ($pecas as $peca) {
            if (! empty($peca['agendada_para'])) {
                $anterior = CarbonImmutable::parse((string) $peca['agendada_para'])->setTimezone($tz);
            } else {
                $faltam++;
            }
        }
        // Cada formato num horário do canal, TODOS no mesmo dia permitido: curto primeiro, longo
        // depois, com `intervalo` minutos entre eles. Não cabe no dia = próximo dia permitido livre.
        $minimo = $agora->addMinutes($antecedencia);
        $plano = null;
        if ($anterior !== null) {
            $dia = $anterior->startOfDay();
            $plano = Agenda::horariosNoDia($dia, array_slice($horarios, count($pecas) - $faltam), $faltam, $intervalo, $minimo, $anterior);
            if ($plano === null) {
                return 'Agenda: os formatos que faltam não cabem no dia '.$dia->format('d/m').' com o intervalo mínimo entre eles. Agende-os na tela.';
            }
        } else {
            $vistos = $ocupados;
            for ($tentativa = 0; $tentativa < 60 && $plano === null; $tentativa++) {
                $dia = Agenda::proximaVagaNosDias($dias, (string) ($horarios[0] ?? '12:00'), $agora, $vistos, $antecedencia);
                $plano = Agenda::horariosNoDia($dia, $horarios, $faltam, $intervalo, $minimo);
                $vistos[] = $dia;
            }
            if ($plano === null) {
                return 'Agenda: nenhum dia permitido comporta os formatos com o intervalo mínimo entre eles.';
            }
        }

        // Todos os formatos ou nenhum (revisão 8, B3): o que foi agendado NESTA tentativa é desfeito
        // se um formato falhar. Sem isto, o 9:16 ficava marcado enquanto a rodada seguia em estoque
        // e o PublishDue publicava um formato que o dono nem via como agendado.
        $n = 0;
        $nestaTentativa = [];
        foreach ($pecas as $formato => $peca) {
            if (! empty($peca['agendada_para'])) {
                continue;
            }
            $quando = $plano[$n];
            $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, StudioController::class, 'schedule', [
                'draftId' => (int) ($peca['draft_id'] ?? 0),
                'scheduledAt' => $quando->toIso8601String(),
                'platforms' => self::redesDoFormato($p, $dados, (string) $formato),
                'profiles' => self::perfisDaPeca($p, $dados),
                'youtube_title' => (string) ($peca['pacote']['titulo_escolhido'] ?? ''),
                'ai_label' => true,
            ]);
            if (! $res['ok']) {
                $sobrou = $this->desfazerAgendamentos($p, $user, $nestaTentativa);
                foreach (array_keys($nestaTentativa) as $f) {
                    if (! isset($sobrou[$f])) {
                        unset($pecas[$f]['agendada_para'], $pecas[$f]['situacao']);
                    }
                }
                $r->dados = ['pecas' => $pecas] + $dados;
                $msg = "Agenda {$formato}: ".$res['erro'];
                if ($sobrou !== []) {
                    // Não deu para desfazer: a rodada diz com todas as letras o que ficou marcado.
                    $msg .= ' Atenção: agendada em parte, '.implode(' e ', array_map(fn ($f, $h) => "{$f} segue marcado para ".CarbonImmutable::parse($h)->setTimezone($tz)->format('d/m H:i'), array_keys($sobrou), $sobrou)).'. Veja na Agenda.';
                }

                return $msg;
            }
            $pecas[$formato]['agendada_para'] = $quando->toIso8601String();
            $pecas[$formato]['situacao'] = self::SIT_AGENDADA;
            $nestaTentativa[$formato] = ['draft' => (int) ($peca['draft_id'] ?? 0), 'quando' => $quando->toIso8601String()];
            $n++;
        }
        $dados['pecas'] = $pecas;
        $r->dados = $dados;
        // A rodada fica marcada no primeiro horário em que algum formato dela vai ao ar.
        $horas = array_map(fn ($x) => CarbonImmutable::parse((string) $x['agendada_para']), array_filter($pecas, fn ($x) => ! empty($x['agendada_para'])));
        $r->agendada_para = ($horas !== [] ? min($horas) : $dia)->utc();
        $this->passar($r, Estados::AGENDADA);

        return null;
    }

    /**
     * Desmarca, pela mesma rota do "cancelar agendamento" da Agenda, os formatos agendados nesta
     * tentativa. Devolve o que NÃO deu para desmarcar (formato => horário ISO).
     *
     * @param  array<string,array{draft:int,quando:string}>  $feitos
     * @return array<string,string>
     */
    private function desfazerAgendamentos(Piloto $p, User $user, array $feitos): array
    {
        $sobrou = [];
        foreach ($feitos as $formato => $f) {
            $res = $this->estudio->naMarca((int) $p->tenant_id)->chamar($user, StudioController::class, 'unschedule', ['draftId' => $f['draft']]);
            if (! $res['ok']) {
                $sobrou[$formato] = $f['quando'];
            }
        }

        return $sobrou;
    }

    /**
     * Agendada: acompanha a publicação que o `reachyn:publish-due` dispara. A Agenda é a verdade e
     * o desfecho inteiro (seguir agendada, publicada, publicada em parte, falhou, cancelada) é
     * decidido formato por formato em PilotoMotor::sincronizarAgenda, a mesma regra que roda quando
     * a Agenda muda pelo Estúdio.
     */
    private function passoAgendada(PilotoRodada $r): ?string
    {
        self::sincronizarAgenda($r->id);
        $r->refresh();

        return null;
    }

    public const AVISO_AGENDA_CANCELADA = 'Agendamento cancelado na Agenda. O vídeo continua na Galeria para publicar quando quiser.';

    /** Situação de cada formato numa rodada agendada (dados.pecas[f].situacao). */
    public const SIT_AGENDADA = 'agendada';

    public const SIT_PUBLICANDO = 'publicando';

    public const SIT_PUBLICADA = 'publicada';

    public const SIT_PARCIAL = 'parcial';

    public const SIT_FALHOU = 'falhou';

    public const SIT_CANCELADA = 'cancelada';

    /**
     * Destinos (perfil + rede) que não foram ao ar neste rascunho. Revisão 7, A1: a falha é
     * identificada pelo PAR perfil+rede, nunca só pela rede, e não depende da ordem dos resultados.
     * Instagram do perfil A no ar + Instagram do perfil B recusado = o destino B falhou.
     *
     * O destino é o que foi tentado e gravado naquela tentativa (`results[].profile_id`, ou
     * `publish.profile_ids` quando o job quebrou): trocar o perfil na configuração depois da
     * aprovação não cria destino novo. Entrega registrada em `publish.done` (tentativas anteriores)
     * também tira o destino da lista. Resultado antigo sem perfil só é tirado por sucesso da
     * mesma rede sem perfil.
     *
     * @return list<array{profile_id:int|null,profile:string|null,platform:string,detail:string,perfil_removido:bool,ambiguo:bool}>
     */
    public static function destinosFalhos(?Draft $d): array
    {
        $pub = is_array($d?->publish) ? $d->publish : [];
        $estado = $pub['state'] ?? null;
        $tentados = [];
        $ok = [];
        if ($estado === 'failed') {
            $motivo = mb_substr((string) ($pub['error'] ?? 'erro desconhecido'), 0, 200);
            $nomes = (array) ($pub['profile_names'] ?? []);
            $pares = [];
            foreach ((array) ($pub['pares'] ?? []) as $par) {
                if (is_array($par) && is_numeric($par['profile_id'] ?? null) && is_string($par['platform'] ?? null)) {
                    $pares[] = ['profile_id' => (int) $par['profile_id'], 'platform' => $par['platform']];
                }
            }
            // Sem `pares`, o envio com destinos exatos ainda guarda as chaves `id:N|rede`.
            if ($pares === [] && is_array($pub['destinos'] ?? null)) {
                $pares = PublishService::paresDasChaves(array_map('strval', $pub['destinos']));
            }
            $perfis = array_values(array_unique(array_map('intval', array_filter((array) ($pub['profile_ids'] ?? []), 'is_numeric'))));
            $redes = array_values(array_unique(array_map('strval', (array) ($pub['platforms'] ?? []))));
            $ambiguo = false;
            if ($pares === []) {
                // Registro antigo, sem os pares: com um perfil só, perfis × redes é a seleção. Com
                // mais de um não dá para saber quem recebia o quê: vai sem perfil e a API pede a
                // confirmação em vez de combinar (revisão 8, B1).
                if (count($perfis) > 1) {
                    $ambiguo = true;
                    $pares = array_map(fn (string $rede) => ['profile_id' => null, 'platform' => $rede], $redes);
                } else {
                    foreach ($redes as $rede) {
                        $pares[] = ['profile_id' => $perfis[0] ?? null, 'platform' => $rede];
                    }
                }
            }
            foreach ($pares as $par) {
                $pid = $par['profile_id'];
                $tentados[] = ['profile_id' => $pid, 'profile' => $pid !== null ? ($nomes[(string) $pid] ?? null) : null,
                    'platform' => $par['platform'], 'detail' => $motivo, 'perfil_removido' => false, 'ambiguo' => $ambiguo];
            }
        } elseif ($estado === 'done') {
            foreach ((array) ($pub['results'] ?? []) as $res) {
                $rede = (string) ($res['platform'] ?? '');
                if ($rede === '') {
                    continue;
                }
                $pid = isset($res['profile_id']) && is_numeric($res['profile_id']) ? (int) $res['profile_id'] : null;
                if (! empty($res['ok'])) {
                    $ok[PublishService::chaveFeito($pid, '', $rede)] = true;

                    continue;
                }
                $tentados[] = ['profile_id' => $pid, 'profile' => isset($res['profile']) ? (string) $res['profile'] : null,
                    'platform' => $rede, 'detail' => mb_substr((string) ($res['detail'] ?? $res['error'] ?? 'falhou'), 0, 200),
                    'perfil_removido' => ! empty($res['perfil_removido']), 'ambiguo' => false];
            }
        } else {
            return [];
        }
        $feitos = $d ? PublishService::feitos($d) : [];
        $falhas = [];
        foreach ($tentados as $t) {
            $chave = PublishService::chaveFeito($t['profile_id'], '', $t['platform']);
            if (isset($ok[$chave]) || isset($falhas[$chave])) {
                continue;
            }
            if ($t['profile_id'] !== null && PublishService::acharFeito($feitos, $t['profile_id'], (string) $t['profile'], $t['platform']) !== null) {
                continue;
            }
            $falhas[$chave] = $t;
        }

        return array_values($falhas);
    }

    /**
     * Redes que não foram ao ar neste rascunho, rede ⇒ motivo (uma rede entra se ALGUM destino dela
     * falhou; ver destinosFalhos para o detalhe por perfil).
     *
     * @return array<string,string>
     */
    public static function falhasDoRascunho(?Draft $d): array
    {
        $falhas = [];
        foreach (self::destinosFalhos($d) as $t) {
            $falhas[$t['platform']] ??= $t['detail'];
        }

        return $falhas;
    }

    /**
     * Traz para a rodada AGENDADA o que mudou na Agenda (o rascunho é a verdade), sob trava. Cada
     * formato ganha a situação de AGORA, calculada só do rascunho dele:
     * - agendado: `agendada_para` = o horário do rascunho (remarcação chega aqui);
     * - enviando / publicado (inteiro ou em parte) / falhou: perde a marca de cancelado, se tinha
     *   (cancelar e depois publicar na hora é publicar);
     * - nem agendado nem enviado: cancelado na Agenda; o horário sai e fica só em `agendada_antes`.
     * A rodada vai ao ar no formato pendente mais próximo (`agendada_para`); todos cancelados e
     * nenhum enviado = RECUSADA com o aviso, sem horário ativo (o antigo fica em dados.agendada_antes).
     *
     * Desfecho, só quando NENHUM formato está agendado ou enviando (revisão 5, 2026-12-13: a falha
     * de um formato parava a rodada inteira e tirava do estoque o outro, ainda agendado):
     * - algum formato no ar = PUBLICADA, `publicacao` completa ou parcial (rede que falhou ou
     *   formato que não foi ao ar entram em `redes_falhas`);
     * - nenhum no ar e algum falhou = FALHOU com o motivo (`falha_na_publicacao`).
     * Rodada PUBLICADA em parte ou FALHOU na publicação continua sendo sincronizada: reenviar ou
     * reagendar só o formato que falhou a traz de volta para AGENDADA, e o próximo desfecho
     * substitui o aviso antigo.
     *
     * Chamado no tique e na hora em que a Agenda muda (StudioController::schedule/unschedule/submit).
     */
    public static function sincronizarAgenda(int $rodadaId): void
    {
        DB::transaction(function () use ($rodadaId) {
            $r = PilotoRodada::withoutGlobalScopes()->lockForUpdate()->find($rodadaId);
            if (! $r || ! self::acompanhaAgenda($r)) {
                return;
            }
            $dados = $r->dados ?? [];
            $pecas = (array) ($dados['pecas'] ?? []);
            $ids = array_filter(array_map(fn ($x) => (int) ($x['draft_id'] ?? 0), $pecas));
            $drafts = Draft::withoutGlobalScopes()->where('tenant_id', $r->tenant_id)->whereIn('id', $ids)->get()->keyBy('id');
            $pendentes = [];
            $vivas = 0;
            $sitAntes = array_map(fn ($x) => $x['situacao'] ?? null, $pecas);
            $horaAntes = array_map(fn ($x) => $x['agendada_para'] ?? null, $pecas);
            foreach ($pecas as $f => $peca) {
                $d = $drafts->get((int) ($peca['draft_id'] ?? 0));
                $estado = (string) ($d?->publish['state'] ?? '');
                unset($pecas[$f]['redes_falhas'], $pecas[$f]['erro_publicacao']);
                if ($estado === 'scheduled' && $d?->scheduled_at !== null) {
                    $sit = self::SIT_AGENDADA;
                    $pecas[$f]['agendada_para'] = $d->scheduled_at->copy()->utc()->toIso8601String();
                    $pendentes[] = CarbonImmutable::parse($pecas[$f]['agendada_para']);
                } elseif ($estado === 'running') {
                    $sit = self::SIT_PUBLICANDO;
                } elseif ($estado === 'done') {
                    $results = (array) ($d->publish['results'] ?? []);
                    $desfecho = Esteira::desfecho($results);
                    $sit = match ($desfecho) {
                        Esteira::FALHOU => self::SIT_FALHOU,
                        Esteira::PARCIAL => self::SIT_PARCIAL,
                        default => self::SIT_PUBLICADA,
                    };
                    if ($sit === self::SIT_FALHOU) {
                        $pecas[$f]['erro_publicacao'] = 'Nenhuma rede aceitou a publicação. Veja o motivo na peça.';
                    }
                    if ($sit === self::SIT_PARCIAL) {
                        $pecas[$f]['redes_falhas'] = array_values(array_map(fn ($x) => (string) ($x['platform'] ?? '?'),
                            array_filter($results, fn ($x) => empty($x['ok']))));
                    }
                } elseif ($estado === 'failed') {
                    $sit = self::SIT_FALHOU;
                    $pecas[$f]['erro_publicacao'] = 'A publicação falhou: '.mb_substr((string) ($d->publish['error'] ?? 'erro desconhecido'), 0, 300);
                } else {
                    $sit = self::SIT_CANCELADA;
                }
                $pecas[$f]['situacao'] = $sit;
                if ($sit === self::SIT_CANCELADA) {
                    $pecas[$f]['agenda_cancelada'] = true;
                    if (! empty($pecas[$f]['agendada_para'])) {
                        $pecas[$f]['agendada_antes'] = $pecas[$f]['agendada_para'];
                    }
                    unset($pecas[$f]['agendada_para']);
                } else {
                    unset($pecas[$f]['agenda_cancelada']);
                    $vivas++;
                }
            }
            $dados['pecas'] = $pecas;
            // Linha do tempo: o que mudou na Agenda, formato por formato.
            foreach ($pecas as $f => $peca) {
                $sit = $peca['situacao'] ?? null;
                $hora = $peca['agendada_para'] ?? null;
                if (($sitAntes[$f] ?? null) !== $sit) {
                    $texto = match ($sit) {
                        self::SIT_FALHOU => (string) ($peca['erro_publicacao'] ?? 'Publicação falhou'),
                        self::SIT_PARCIAL => 'Publicado em parte; faltou: '.implode(', ', (array) ($peca['redes_falhas'] ?? [])),
                        default => null,
                    };
                    $r->anotar(array_filter(['tipo' => 'agenda', 'formato' => (string) $f,
                        'de' => $sitAntes[$f] ?? null, 'para' => $sit, 'texto' => $texto], fn ($v) => $v !== null));
                } elseif ($sit === self::SIT_AGENDADA && ($horaAntes[$f] ?? null) !== null && $hora !== $horaAntes[$f]) {
                    $r->anotar(['tipo' => 'agenda', 'formato' => (string) $f,
                        'texto' => 'Remarcado', 'de' => $horaAntes[$f], 'para' => $hora]);
                }
            }
            if ($pendentes !== []) {
                $r->agendada_para = min($pendentes)->utc();
            }
            $sits = array_map(fn ($x) => (string) ($x['situacao'] ?? ''), $pecas);
            $abertas = array_intersect($sits, [self::SIT_AGENDADA, self::SIT_PUBLICANDO]);
            $noAr = array_intersect($sits, [self::SIT_PUBLICADA, self::SIT_PARCIAL]);
            $falhos = array_keys(array_filter($pecas, fn ($x) => ($x['situacao'] ?? '') === self::SIT_FALHOU));
            if ($pecas !== [] && $vivas === 0 && $r->estado !== Estados::AGENDADA) {
                // Rodada fechada cujos formatos voltaram todos a "nada enviado": não reabre nem recusa.
                $r->dados = $dados;
                $r->save();

                return;
            }
            if ($pecas !== [] && $vivas > 0) {
                if ($abertas !== []) {
                    // Algum formato ainda vai ao ar: a rodada segue (ou volta a ser) agendada.
                    $r->estado = Estados::AGENDADA;
                    $r->erro = null;
                    unset($dados['falha_na_publicacao']);
                } elseif ($noAr !== []) {
                    $falhas = [];
                    foreach ($pecas as $f => $peca) {
                        if (($peca['situacao'] ?? '') === self::SIT_FALHOU) {
                            $falhas[] = $f.' · nenhuma rede';
                        }
                        foreach ((array) ($peca['redes_falhas'] ?? []) as $rede) {
                            $falhas[] = $f.' · '.$rede;
                        }
                    }
                    $dados['publicacao'] = $falhas === [] ? 'completa' : 'parcial';
                    $dados['redes_falhas'] = $falhas;
                    unset($dados['falha_na_publicacao']);
                    $r->estado = Estados::PUBLICADA;
                    $r->erro = null;
                    $r->tentativas = 0;
                } elseif ($falhos !== []) {
                    $r->estado = Estados::FALHOU;
                    $r->erro = mb_substr((string) ($pecas[$falhos[0]]['erro_publicacao'] ?? 'A publicação falhou. Veja o motivo na peça.'), 0, 500);
                    $r->tentativas = 99; // erro de publicação não se repete sozinho
                    $dados['falha_na_publicacao'] = true;
                    $dados['parou_em'] = Estados::AGENDADA; // "tentar de novo" volta a acompanhar a Agenda
                    unset($dados['publicacao'], $dados['redes_falhas']);
                }
            }
            if ($pecas !== [] && $vivas === 0) {
                $r->estado = Estados::RECUSADA;
                $r->erro = self::AVISO_AGENDA_CANCELADA;
                // Sem horário ativo: a tela não mostra "vai ao ar" numa peça cancelada (revisão 2026-12-13).
                if ($r->agendada_para !== null) {
                    $dados['agendada_antes'] = CarbonImmutable::parse($r->agendada_para)->utc()->toIso8601String();
                }
                $r->agendada_para = null;
            }
            $r->dados = $dados;
            $r->save();
        });
    }

    /**
     * Rodadas cujo desfecho ainda pode mudar pela Agenda: AGENDADA, PUBLICADA em parte e FALHOU na
     * publicação. PUBLICADA completa e as demais paradas não mudam mais.
     */
    public static function acompanhaAgenda(PilotoRodada $r): bool
    {
        return match ($r->estado) {
            Estados::AGENDADA => true,
            Estados::PUBLICADA => ($r->dados['publicacao'] ?? null) === 'parcial',
            Estados::FALHOU => ! empty($r->dados['falha_na_publicacao']),
            default => false,
        };
    }

    /**
     * Horários AINDA por vir de uma rodada agendada, formato por formato. Formato já publicado,
     * enviando ou cancelado não ocupa vaga nem conta estoque. Rodada antiga sem situação por
     * formato: o horário da rodada.
     *
     * @return list<CarbonImmutable>
     */
    public static function horariosPendentes(PilotoRodada $r): array
    {
        $pecas = (array) ($r->dados['pecas'] ?? []);
        $comSituacao = array_filter($pecas, fn ($x) => isset($x['situacao']));
        if ($comSituacao === []) {
            return $r->agendada_para ? [CarbonImmutable::parse($r->agendada_para)] : [];
        }
        $out = [];
        foreach ($comSituacao as $peca) {
            if (($peca['situacao'] ?? '') === self::SIT_AGENDADA && ! empty($peca['agendada_para'])) {
                $out[] = CarbonImmutable::parse((string) $peca['agendada_para']);
            }
        }

        return $out;
    }

    /** A Agenda mudou para este rascunho: sincroniza as rodadas agendadas que o usam. */
    public static function aoMudarAgenda(int $tenantId, int $draftId): void
    {
        self::aoMudarAgendaDe($tenantId, [$draftId]);
    }

    /**
     * A Agenda mudou para estes rascunhos (agendamento em lote): lê as rodadas agendadas da marca
     * UMA vez e sincroniza cada rodada afetada uma vez só, por mais formatos dela que estejam no lote.
     *
     * @param  list<int>  $draftIds
     */
    public static function aoMudarAgendaDe(int $tenantId, array $draftIds): void
    {
        $ids = array_flip(array_map('intval', $draftIds));
        if ($ids === []) {
            return;
        }
        $rodadas = PilotoRodada::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereIn('estado', [Estados::AGENDADA, Estados::PUBLICADA, Estados::FALHOU])->get(['id', 'estado', 'dados']);
        foreach ($rodadas as $r) {
            if (! self::acompanhaAgenda($r)) {
                continue;
            }
            foreach ((array) ($r->dados['pecas'] ?? []) as $peca) {
                if (isset($ids[(int) ($peca['draft_id'] ?? 0)])) {
                    self::sincronizarAgenda($r->id);
                    break;
                }
            }
        }
    }

    // ───────────────────────── quadros para conferir ─────────────────────────

    /**
     * Pede o quadro de cada cena que ainda não tem e não está gerando. Cena que continua da
     * anterior espera o final dela (o estúdio responde etapa "anterior"); fica para o próximo tique.
     * Quando todas têm quadro, a peça vai para "conferir".
     *
     * @param  array<string,mixed>  $peca
     *
     * @param-out array<mixed> $peca
     */
    private function pedirQuadros(User $user, Draft $d, string $formato, array &$peca): ?string
    {
        $situacao = CenaController::quadrosDasCenas((array) ($d->story['vox'] ?? []));
        if ($situacao !== [] && array_filter($situacao, fn ($q) => ! $q['pronto'] || $q['pendente']) === []) {
            $peca['fase'] = 'conferir';

            return null;
        }
        $pediu = (int) ($peca['quadros_pedidos_em'] ?? 0);
        if ($pediu > 0 && time() - $pediu >= (int) config('piloto.espera_cenas_min', 90) * 60) {
            $peca['quadros_pedidos_em'] = 0;

            return "Quadros {$formato}: passou do tempo de espera.";
        }
        foreach ($situacao as $i => $q) {
            if ($q['pronto'] || $q['pendente']) {
                continue;
            }
            $res = $this->estudio->naMarca((int) $d->tenant_id)->chamar($user, CenaController::class, 'quadro', ['draftId' => $d->id, 'index' => $i]);
            if (! $res['ok']) {
                if (($res['dados']['etapa'] ?? '') === 'anterior' || $res['status'] === 409) {
                    continue; // depende da cena anterior ou já está gerando
                }

                return 'Quadro da cena '.($i + 1)." ({$formato}): ".$res['erro'];
            }
            if ($pediu === 0) {
                $peca['quadros_pedidos_em'] = $pediu = time();
            }
        }

        return null;
    }

    /** Aprova os quadros de todas as cenas do rascunho (mesma rota do botão Aprovar da cena). */
    /** Aviso na peça quando um quadro mudou entre a aprovação e o motor. */
    public const AVISO_QUADRO_MUDOU = 'Um quadro mudou depois da sua aprovação. Confira os quadros de novo antes de gerar os vídeos.';

    /**
     * Retrato do que o dono vê no portão: por cena, o quadro inicial e o final. É o que se guarda
     * na aprovação e se compara antes de marcar os quadros como aprovados.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function retratoDosQuadros(Draft $d): array
    {
        $out = [];
        foreach (CenaController::quadrosDasCenas((array) ($d->story['vox'] ?? [])) as $i => $q) {
            $out[(int) $i] = [(string) $q['frame_url'], (string) $q['frame_fim_url']];
        }

        return $out;
    }

    public function aprovarQuadros(User $user, Draft $d): ?string
    {
        foreach (CenaController::quadrosDasCenas((array) ($d->story['vox'] ?? [])) as $i => $q) {
            if ($q['aprovado'] || $q['frame_url'] === '') {
                continue;
            }
            $res = $this->estudio->naMarca((int) $d->tenant_id)->chamar($user, CenaController::class, 'aprovar', ['draftId' => $d->id, 'index' => $i, 'approved' => true]);
            if (! $res['ok']) {
                return 'cena '.($i + 1).': '.$res['erro'];
            }
        }

        return null;
    }

    // ───────────────────────── leitura do rascunho ─────────────────────────

    /** Índices das cenas ainda sem clipe. @return array<int,int> */
    private function cenasFaltando(Draft $d): array
    {
        $faltam = [];
        foreach ((array) ($d->story['vox']['beats'] ?? []) as $i => $b) {
            if (trim((string) ($b['clip_url'] ?? '')) === '') {
                $faltam[] = (int) $i;
            }
        }

        return $faltam;
    }

    private function temPendente(Draft $d): bool
    {
        foreach ((array) ($d->story['vox']['beats'] ?? []) as $b) {
            $pend = $b['pendente'] ?? null;
            if (is_array($pend) && time() - (int) ($pend['em'] ?? 0) < self::PENDENTE_TTL) {
                return true;
            }
        }

        return false;
    }

    /** Estilo pedido à IA quando o campo "estilo da trilha" está vazio. */
    private const TRILHA_PADRAO = 'trilha instrumental de fundo, discreta e moderna, sem vocais, que sustenta uma narração explicativa';

    /**
     * Trilha pela IA escolhida. 1ª passada: pede a faixa. Seguintes: espera ela aparecer na galeria
     * da peça. Se a IA falhar ou demorar demais, desiste dela e a montagem gera a trilha do jeito
     * antigo: o vídeo não fica preso por causa da música. Devolve o erro só quando nem pedir deu.
     */
    private function passoTrilha(User $user, Draft $d, array &$peca, array $trilha, float $segundosDoFilme): ?string
    {
        $audios = fn (Draft $x): array => array_values(array_map(fn ($m) => (string) $m['url'], array_filter(
            (array) ($x->media ?? []),
            fn ($m) => is_array($m) && ($m['kind'] ?? '') === 'audio' && empty($m['scene']) && ! empty($m['url'])
        )));
        if (empty($peca['trilha_pedida_em'])) {
            $tamanho = 120;
            foreach ([15, 30, 60, 90, 120] as $t) {
                if ($t >= $segundosDoFilme + 2) {
                    $tamanho = $t;
                    break;
                }
            }
            $res = $this->estudio->naMarca((int) $d->tenant_id)->chamar($user, StudioController::class, 'studioMusic', [
                'draftId' => $d->id, 'prompt' => $trilha['estilo'] ?: self::TRILHA_PADRAO,
                'instrumental' => true, 'seconds' => $tamanho, 'model' => $trilha['modelo'],
            ]);
            if (! $res['ok']) {
                $peca['trilha_desistiu'] = true; // segue com a trilha da própria montagem

                return null;
            }
            $peca['trilha_antes'] = $audios($d);
            $peca['trilha_pedida_em'] = time();
            // Id da encomenda (o `op` do item que o job grava): o ciclo seguinte lê exatamente ele.
            $solicitacao = (string) ($res['dados']['solicitacao'] ?? '');
            if ($solicitacao !== '') {
                $peca['trilha_op'] = $solicitacao;
            }

            return null;
        }
        $d->refresh();
        if (! empty($peca['trilha_op'])) {
            // Só o item da encomenda vale; faixa inserida à mão enquanto espera é ignorada.
            $url = '';
            foreach ((array) ($d->media ?? []) as $m) {
                if (is_array($m) && ($m['kind'] ?? '') === 'audio' && ($m['op'] ?? null) === $peca['trilha_op'] && ! empty($m['url'])) {
                    $url = (string) $m['url'];
                }
            }
            if ($url !== '') {
                $peca['trilha_url'] = $url;

                return null;
            }
        } else {
            // Rodada que pediu a trilha antes do id da encomenda existir: segue pela faixa nova.
            $novas = array_values(array_diff($audios($d), (array) ($peca['trilha_antes'] ?? [])));
            if ($novas !== []) {
                $peca['trilha_url'] = end($novas);

                return null;
            }
        }
        if (time() - (int) $peca['trilha_pedida_em'] >= (int) config('piloto.espera_trilha_min', 15) * 60) {
            $peca['trilha_desistiu'] = true;
        }

        return null;
    }

    /**
     * Formatos cujo filme pronto não está mais na galeria da peça (apagado depois de montado).
     * O piloto não agenda nem deixa aprovar o que não existe mais.
     *
     * @return array<int,string>
     */
    public static function filmesSumidos(PilotoRodada $r): array
    {
        $fora = [];
        foreach ((array) ($r->dados['pecas'] ?? []) as $formato => $peca) {
            $url = (string) ($peca['filme_url'] ?? '');
            if ($url === '' || ($peca['fase'] ?? '') !== 'pronta') {
                continue;
            }
            $d = Draft::withoutGlobalScopes()->where('tenant_id', $r->tenant_id)->find((int) ($peca['draft_id'] ?? 0));
            $tem = $d && collect((array) ($d->media ?? []))->contains(fn ($m) => is_array($m) && ($m['url'] ?? '') === $url);
            if (! $tem) {
                $fora[] = (string) $formato;
            }
        }

        return $fora;
    }

    public const AVISO_FILME_SUMIU = 'foi apagado da Galeria. Restaure em Galeria → Lixeira ou recuse a peça.';

    /** URL do filme montado: o vídeo da galeria da peça que não é clipe de cena. */
    public static function filmeFinal(Draft $d): ?string
    {
        foreach (array_reverse((array) ($d->media ?? [])) as $m) {
            if (is_array($m) && ($m['kind'] ?? '') === 'video' && empty($m['scene']) && ! empty($m['url'])) {
                return (string) $m['url'];
            }
        }

        return null;
    }
}
