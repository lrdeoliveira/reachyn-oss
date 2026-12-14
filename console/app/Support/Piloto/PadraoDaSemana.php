<?php

namespace App\Support\Piloto;

use App\Models\Piloto;
use App\Support\VolumeDaTrilha;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Padrão da semana do piloto: em que dias sai vídeo e como é o vídeo de cada dia (estilo,
 * narração, legenda na tela, trilha de fundo). Ex.: segunda em Vox com legenda e trilha; quarta em cartoon sem trilha.
 * A peça recebe o dia ao nascer, segue o padrão dele na produção e é agendada nesse dia da semana.
 */
final class PadraoDaSemana
{
    /** Máximo de variações de semana (Semana A a D). */
    public const MAX_VARIACOES = 4;

    /** Fuso do calendário do rodízio: a semana vai de segunda a domingo em São Paulo. */
    public const FUSO = 'America/Sao_Paulo';

    public const NOMES = [1 => 'Segunda', 2 => 'Terça', 3 => 'Quarta', 4 => 'Quinta', 5 => 'Sexta', 6 => 'Sábado', 7 => 'Domingo'];

    /** Tamanho da legenda na régua do estúdio (20 é o padrão de lá, grande demais no vertical). */
    public const TAMANHOS = ['pequena' => 12, 'media' => 15, 'grande' => 20];

    /** Idioma do vídeo do dia: roteiro, narração e legenda saem nele. O primeiro é o padrão. */
    public const IDIOMAS = ['pt-BR', 'en-US'];

    /**
     * Estilo das letras da legenda, limpo: os mesmos campos e limites do painel de legenda do
     * Estúdio. Vazio = o padrão do formato (só o tamanho geral do piloto).
     *
     * @return array<string,mixed>
     */
    public static function legenda(mixed $l): array
    {
        if (! is_array($l) || $l === []) {
            return [];
        }
        $cor = fn (string $k, string $padrao): string => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($l[$k] ?? '')) ? (string) $l[$k] : $padrao;

        return [
            'pos' => in_array($l['pos'] ?? '', ['top', 'middle'], true) ? (string) $l['pos'] : 'bottom',
            'size' => max(10, min(56, (int) ($l['size'] ?? self::TAMANHOS['pequena']))),
            'color' => $cor('color', '#FFFFFF'),
            'accentColor' => $cor('accentColor', '#FFD700'),
            'border' => max(0, min(10, (int) ($l['border'] ?? 3))),
            'borderColor' => $cor('borderColor', '#000000'),
            'font' => in_array($l['font'] ?? '', ['sans', 'serif', 'mono', 'dejavu', 'dejavu-serif', 'noto'], true) ? (string) $l['font'] : 'sans',
            'opacity' => max(0, min(90, (int) ($l['opacity'] ?? 0))),
            'bg' => (bool) ($l['bg'] ?? false),
            'bgColor' => $cor('bgColor', '#000000'),
            'bgOpacity' => max(10, min(100, (int) ($l['bgOpacity'] ?? 60))),
        ];
    }

    /**
     * Trilha do dia, limpa: de onde vem (IA ou faixa pronta), qual IA, o estilo pedido, a faixa e
     * o volume. Vazio = a trilha geral do piloto (configuração antiga).
     *
     * @return array<string,mixed>
     */
    public static function trilha(mixed $t): array
    {
        if (! is_array($t) || $t === []) {
            return [];
        }
        $url = trim((string) ($t['url'] ?? ''));

        return [
            'fonte' => ($t['fonte'] ?? '') === 'faixa' && $url !== '' ? 'faixa' : 'ia',
            'modelo' => mb_substr(trim((string) ($t['modelo'] ?? '')), 0, 80),
            'estilo' => mb_substr(trim((string) ($t['estilo'] ?? '')), 0, 300),
            'url' => mb_substr($url, 0, 2048),
            'volume' => VolumeDaTrilha::limpar($t['volume'] ?? null) ?? VolumeDaTrilha::PADRAO,
        ];
    }

    /**
     * Campos de legenda do pedido de montagem (os nomes que o Estúdio usa).
     *
     * @param  array<string,mixed>  $l  estilo já limpo, ou vazio
     * @return array<string,mixed>
     */
    public static function legendaDoPedido(array $l, int $tamanhoGeral): array
    {
        if ($l === []) {
            return ['subtitleSize' => $tamanhoGeral];
        }

        return [
            'subtitlePos' => $l['pos'], 'subtitleSize' => $l['size'], 'subtitleColor' => $l['color'],
            'subtitleAccentColor' => $l['accentColor'], 'subtitleBorder' => $l['border'],
            'subtitleBorderColor' => $l['borderColor'], 'subtitleFont' => $l['font'], 'subtitleOpacity' => $l['opacity'],
            'subtitleBg' => $l['bg'], 'subtitleBgColor' => $l['bgColor'], 'subtitleBgOpacity' => $l['bgOpacity'],
        ];
    }

    /** Texto livre do dia (assunto, público, tom): aparado e limitado a 200 caracteres. */
    public static function texto(mixed $v): string
    {
        return is_scalar($v) ? mb_substr(trim((string) $v), 0, 200) : '';
    }

    /**
     * Ids de perfil, inteiros positivos e sem repetição.
     *
     * @return array<int,int>
     */
    public static function ids(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? $v : [] as $i) {
            if (is_numeric($i) && (int) $i > 0) {
                $out[(int) $i] = (int) $i;
            }
        }

        return array_values($out);
    }

    /**
     * Dia que repete o geral vira vazio: o usuário quer herdar, não copiar. Assunto, público e tom
     * iguais ao geral (sem diferença de caixa ou espaço) saem do dia; perfis iguais aos do piloto também.
     *
     * @param  array<int,array<string,mixed>>  $semana
     * @param  array<int,int>  $perfisGerais
     * @return array<int,array<string,mixed>>
     */
    public static function semHerdado(array $semana, string $assunto, string $publico, string $tom, array $perfisGerais): array
    {
        $igual = fn (mixed $a, string $b): bool => trim($b) !== '' && mb_strtolower(trim((string) $a)) === mb_strtolower(trim($b));
        $gerais = $perfisGerais;
        sort($gerais);
        foreach ($semana as $dia => $d) {
            if (! is_array($d)) {
                continue;
            }
            foreach (['assunto' => $assunto, 'publico' => $publico, 'tom' => $tom] as $campo => $geral) {
                if (array_key_exists($campo, $d) && $igual($d[$campo], $geral)) {
                    $semana[$dia][$campo] = '';
                }
            }
            $meus = self::ids($d['perfis'] ?? null);
            sort($meus);
            if ($meus !== [] && $meus === $gerais) {
                $semana[$dia]['perfis'] = [];
            }
        }

        return $semana;
    }

    /**
     * Padrão de UMA semana, limpo, sem inventar nada: dia ausente continua ausente (e semana sem dia
     * volta vazia). Cada variação da semana passa por aqui.
     *
     * @return array<int,array{estilo:string,legendas:bool,musica:bool,narracao:bool,idioma:string,voz:string,voz_modelo:string,legenda:array<string,mixed>,trilha:array<string,mixed>,assunto:string,publico:string,tom:string,perfis:array<int,int>}>
     */
    public static function limpar(mixed $bruto, bool $legendas, bool $musica): array
    {
        $out = [];
        if (! is_array($bruto)) {
            return $out;
        }
        foreach (array_keys(self::NOMES) as $dia) {
            $d = $bruto[$dia] ?? $bruto[(string) $dia] ?? null;
            if (! is_array($d)) {
                continue;
            }
            $out[$dia] = [
                'estilo' => EstiloDaPeca::validos([(string) ($d['estilo'] ?? '')])[0],
                'legendas' => (bool) ($d['legendas'] ?? $legendas),
                'musica' => (bool) ($d['musica'] ?? $musica),
                'narracao' => (bool) ($d['narracao'] ?? true),
                'idioma' => in_array($d['idioma'] ?? '', self::IDIOMAS, true) ? (string) $d['idioma'] : self::IDIOMAS[0],
                'voz' => mb_substr(trim((string) ($d['voz'] ?? '')), 0, 120),
                // Modelo de voz do dia (slug do catálogo, ex.: o da HeyGen). Vazio = o padrão da conta.
                'voz_modelo' => mb_substr(trim((string) ($d['voz_modelo'] ?? '')), 0, 80),
                'legenda' => self::legenda($d['legenda'] ?? null),
                'trilha' => self::trilha($d['trilha'] ?? null),
                // Sobre o que, para quem e em que tom é o vídeo deste dia. Vazio = o geral do piloto.
                'assunto' => self::texto($d['assunto'] ?? null),
                'publico' => self::texto($d['publico'] ?? null),
                'tom' => self::texto($d['tom'] ?? null),
                // Perfis de publicação do dia (subconjunto dos do piloto). Vazio = todos os do piloto.
                'perfis' => self::ids($d['perfis'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * Padrão salvo, limpo. Sem padrão salvo, monta um a partir da cadência antiga (N vídeos por
     * semana, estilos em rodízio), só EM MEMÓRIA, para o piloto que já existia seguir igual: a tela
     * não recebe esses dias (Piloto::cfgParaTela) e salvar sem marcar dia é recusado.
     *
     * @param  array<int,string>  $estilos
     * @return array<int,array{estilo:string,legendas:bool,musica:bool,narracao:bool,idioma:string,voz:string,voz_modelo:string,legenda:array<string,mixed>,trilha:array<string,mixed>,assunto:string,publico:string,tom:string,perfis:array<int,int>}>
     */
    public static function normalizar(mixed $bruto, int $porSemana, array $estilos, bool $legendas, bool $musica): array
    {
        $out = self::limpar($bruto, $legendas, $musica);
        if ($out !== []) {
            return $out;
        }
        foreach (Agenda::dias($porSemana) as $i => $dia) {
            $out[$dia] = ['estilo' => EstiloDaPeca::daVez($estilos, $i), 'legendas' => $legendas, 'musica' => $musica, 'narracao' => true, 'idioma' => self::IDIOMAS[0], 'voz' => '', 'voz_modelo' => '', 'legenda' => [], 'trilha' => [], 'assunto' => '', 'publico' => '', 'tom' => '', 'perfis' => []];
        }

        return $out;
    }

    /**
     * As variações de semana salvas (1 a 4), cada uma no formato de `config.semana`. Piloto antigo, só
     * com `semana`, é UMA variação; sem nada salvo, a cadência antiga em memória (ver `normalizar`).
     *
     * @param  array<string,mixed>  $config  `pilotos.config` cru
     * @param  array<int,string>  $estilos
     * @return list<array<int,array<string,mixed>>>
     */
    public static function variacoes(array $config, int $porSemana, array $estilos, bool $legendas, bool $musica): array
    {
        $lista = $config['semanas'] ?? null;
        if (is_array($lista) && $lista !== []) {
            return array_map(fn ($v) => self::limpar($v, $legendas, $musica), array_slice(array_values($lista), 0, self::MAX_VARIACOES));
        }

        return [self::normalizar($config['semana'] ?? null, $porSemana, $estilos, $legendas, $musica)];
    }

    /** Letra da variação: 0 = A … 3 = D. */
    public static function letra(int $indice): string
    {
        return chr(65 + max(0, min(self::MAX_VARIACOES - 1, $indice)));
    }

    /** "Semana A" … "Semana D". */
    public static function nomeDaVariacao(int $indice): string
    {
        return 'Semana '.self::letra($indice);
    }

    /** Segunda-feira (00:00, fuso de São Paulo) da semana da data. */
    public static function segundaDa(CarbonInterface $data): CarbonImmutable
    {
        return CarbonImmutable::instance($data)->setTimezone(self::FUSO)->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
    }

    /**
     * Qual variação vale na semana (segunda a domingo, São Paulo) da data: semanas inteiras desde a
     * âncora `semanas_inicio`, módulo o número de variações. Com uma só, é sempre a 0. Sem âncora,
     * conta de uma segunda fixa (1970-01-05), estável.
     */
    public static function indiceDaData(int $n, ?string $inicio, CarbonInterface $data): int
    {
        if ($n <= 1) {
            return 0;
        }
        $ancora = $inicio !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $inicio) ? self::segundaDa(CarbonImmutable::parse($inicio, self::FUSO)) : CarbonImmutable::parse('1970-01-05', self::FUSO);
        $dias = intdiv(CarbonImmutable::parse(self::segundaDa($data)->format('Y-m-d'), 'UTC')->getTimestamp() - CarbonImmutable::parse($ancora->format('Y-m-d'), 'UTC')->getTimestamp(), 86400);

        return (((int) floor($dias / 7)) % $n + $n) % $n;
    }

    /**
     * Variações como a tela e o motor as leem: de `cfg()` ou, sem `semanas` (cfg montada à mão),
     * a `semana` como variação única.
     *
     * @param  array<string,mixed>  $cfg
     * @return list<array<int,array<string,mixed>>>
     */
    private static function dasCfg(array $cfg): array
    {
        $lista = $cfg['semanas'] ?? null;

        return is_array($lista) && $lista !== [] ? array_values($lista) : [(array) ($cfg['semana'] ?? [])];
    }

    /**
     * O padrão da semana VIGENTE na data (hoje, sem data): o único ponto de leitura do rodízio.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function daSemana(Piloto $p, ?CarbonInterface $data = null): array
    {
        return self::daSemanaDaCfg($p->cfg(), $data);
    }

    /**
     * @param  array<string,mixed>  $cfg
     * @return array<int,array<string,mixed>>
     */
    public static function daSemanaDaCfg(array $cfg, ?CarbonInterface $data = null): array
    {
        $v = self::dasCfg($cfg);

        return $v[self::indiceDaData(count($v), $cfg['semanas_inicio'] ?? null, $data ?? CarbonImmutable::now(self::FUSO))] ?? [];
    }

    /**
     * Índice da variação de uma peça: o que ela gravou ao nascer (`dados.variacao.indice`), sem
     * passar do que existe hoje; peça antiga, sem o dado, é da primeira.
     *
     * @param  array<string,mixed>|null  $dados
     */
    public static function indiceDaPeca(int $total, ?array $dados): int
    {
        return max(0, min(max(0, $total - 1), (int) ($dados['variacao']['indice'] ?? 0)));
    }

    /**
     * O padrão da semana da peça: a variação em que ela nasceu.
     *
     * @param  array<string,mixed>  $cfg
     * @param  array<string,mixed>|null  $dados
     * @return array<int,array<string,mixed>>
     */
    public static function semanaDaPeca(array $cfg, ?array $dados): array
    {
        $v = self::dasCfg($cfg);

        return $v[self::indiceDaPeca(count($v), $dados)] ?? [];
    }

    /**
     * O mesmo, sobre `pilotos.config` cru (sem a limpeza de `cfg()`, que consulta o banco).
     *
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>|null  $dados
     * @return array<int|string,mixed>
     */
    public static function semanaCruaDaPeca(array $config, ?array $dados): array
    {
        $lista = $config['semanas'] ?? null;
        if (is_array($lista) && $lista !== []) {
            $lista = array_values($lista);

            return (array) ($lista[self::indiceDaPeca(count($lista), $dados)] ?? []);
        }

        return (array) ($config['semana'] ?? []);
    }

    /**
     * Dia e variação da peça nova. A peça nasce com a variação da semana da data em que vai ao ar:
     * com UMA variação vale a regra de sempre (o dia com menos peças em andamento; no empate, o próximo
     * depois de hoje); com mais, o primeiro dia livre do calendário (a partir de agora, respeitada a
     * antecedência), olhando a variação de cada semana, a partir das datas já tomadas.
     *
     * @param  array<string,mixed>  $cfg
     * @param  array<int,int>  $emAndamento  dia de cada peça ainda não agendada
     * @param  array<int,CarbonImmutable>  $ocupadas  datas já tomadas (peças agendadas e datas previstas das em andamento)
     * @return array{dia:int,indice:int,letra:string,data:string}
     */
    public static function daVez(array $cfg, array $emAndamento, CarbonImmutable $agora, string $hora, array $ocupadas = [], int $antecedenciaMin = 120): array
    {
        $variacoes = self::dasCfg($cfg);
        $n = count($variacoes);
        $inicio = $cfg['semanas_inicio'] ?? null;
        if ($n > 1) {
            [$h, $m] = array_map('intval', explode(':', preg_match('/^\d{1,2}:\d{2}$/', $hora) ? $hora : '12:00'));
            $tomadas = [];
            foreach ($ocupadas as $o) {
                $tomadas[$o->setTimezone($agora->getTimezone())->format('Y-m-d')] = true;
            }
            $minimo = $agora->addMinutes($antecedenciaMin);
            for ($i = 0; $i < 7 * self::MAX_VARIACOES + 7; $i++) {
                $dia = $agora->startOfDay()->addDays($i);
                $indice = self::indiceDaData($n, $inicio, $dia);
                if (isset($variacoes[$indice][$dia->dayOfWeekIso]) && $dia->setTime($h, $m)->gte($minimo) && ! isset($tomadas[$dia->format('Y-m-d')])) {
                    return ['dia' => $dia->dayOfWeekIso, 'indice' => $indice, 'letra' => self::letra($indice), 'data' => $dia->format('Y-m-d')];
                }
            }
        }
        $dia = self::diaDaVez($variacoes[0] ?? [], $emAndamento, $agora->dayOfWeekIso);
        $data = Agenda::proximaVagaNosDias([$dia], $hora, $agora, $ocupadas, $antecedenciaMin);

        return ['dia' => $dia, 'indice' => 0, 'letra' => self::letra(0), 'data' => $data->format('Y-m-d')];
    }

    /**
     * Dia da peça nova: o dia do padrão com menos peças em andamento; no empate, o primeiro que
     * vem depois de hoje.
     *
     * @param  array<int,mixed>  $semana  padrão (chave = dia 1..7)
     * @param  array<int,int>  $emAndamento  dia de cada peça ainda não agendada
     */
    public static function diaDaVez(array $semana, array $emAndamento, int $hoje): int
    {
        $dias = array_keys($semana);
        $conta = array_count_values(array_map('intval', $emAndamento));
        usort($dias, fn (int $a, int $b) => [($conta[$a] ?? 0), ($a - $hoje + 6) % 7] <=> [($conta[$b] ?? 0), ($b - $hoje + 6) % 7]);

        return (int) ($dias[0] ?? 1);
    }

    /**
     * Como é o vídeo desta peça: o padrão do dia dela ou, sem dia (peça antiga), o geral. Assunto,
     * público e tom são os do dia; dia que os deixou vazios usa o geral do piloto (cfg).
     *
     * @return array{dia:?int,perfis:array<int,int>,assunto:string,publico:string,tom:string,legendas:bool,musica:bool,narracao:bool,idioma:string,voz:string,voz_modelo:string,trilha:array<string,mixed>,legenda:array<string,mixed>,tamanho:int}
     */
    public static function daPeca(array $cfg, ?array $dados): array
    {
        $dia = (int) ($dados['dia'] ?? 0);
        $d = self::semanaDaPeca($cfg, $dados)[$dia] ?? null;

        $tamanho = self::TAMANHOS[$cfg['legenda_tamanho']] ?? self::TAMANHOS['pequena'];

        return [
            'dia' => $d ? $dia : null,
            // Perfis de publicação do dia; vazio = todos os do piloto (quem decide é PilotoMotor::perfisDaPeca).
            'perfis' => self::ids($d['perfis'] ?? null),
            'assunto' => self::texto($d['assunto'] ?? null) ?: trim((string) ($cfg['assunto'] ?? '')),
            'publico' => self::texto($d['publico'] ?? null) ?: trim((string) ($cfg['publico'] ?? '')),
            'tom' => self::texto($d['tom'] ?? null) ?: trim((string) ($cfg['tom'] ?? '')),
            'legendas' => (bool) ($d['legendas'] ?? $cfg['legendas']),
            'musica' => (bool) ($d['musica'] ?? $cfg['musica']),
            'narracao' => (bool) ($d['narracao'] ?? true),
            'idioma' => (string) ($d['idioma'] ?? self::IDIOMAS[0]),
            // Narrador do dia; sem escolha, o geral do piloto (que pode ser a voz da marca).
            'voz' => (string) (($d['voz'] ?? '') ?: ($cfg['voz'] ?? '')),
            'voz_modelo' => (string) ($d['voz_modelo'] ?? ''),
            // Trilha do dia; sem ela, a geral do piloto.
            'trilha' => ($d['trilha'] ?? []) !== [] ? $d['trilha'] : [
                'fonte' => (string) ($cfg['musica_fonte'] ?? 'ia'), 'modelo' => (string) ($cfg['musica_modelo'] ?? ''),
                'estilo' => (string) ($cfg['musica_estilo'] ?? ''), 'url' => (string) ($cfg['musica_url'] ?? ''),
                'volume' => (int) ($cfg['musica_volume'] ?? VolumeDaTrilha::PADRAO),
            ],
            'legenda' => self::legendaDoPedido((array) ($d['legenda'] ?? []), $tamanho),
            'tamanho' => $tamanho,
        ];
    }
}
