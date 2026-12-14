<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Networks;
use App\Support\Piloto\Aprendizados;
use App\Support\Piloto\EstiloDaPeca;
use App\Support\Piloto\PadraoDaSemana;
use App\Support\TamanhoDoFilme;
use App\Support\VolumeDaTrilha;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 🤖 Piloto automático de um canal: assunto, cadência, formatos e teto de gasto.
 * Ver App\Services\Piloto\PilotoMotor.
 *
 * @property array<int,string> $formatos
 * @property array<int,int|string> $profile_ids
 * @property array<string,mixed>|null $config
 */
class Piloto extends Model
{
    use BelongsToTenant;

    public const FORMATOS = ['9:16', '16:9'];

    protected $fillable = [
        'tenant_id', 'user_id', 'nome', 'assunto', 'ativo', 'videos_por_semana',
        'formatos', 'profile_ids', 'config', 'teto_semanal', 'aviso',
    ];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean', 'formatos' => 'array', 'profile_ids' => 'array', 'config' => 'array',
            'videos_por_semana' => 'integer', 'teto_semanal' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<PilotoRodada, $this> */
    public function rodadas(): HasMany
    {
        return $this->hasMany(PilotoRodada::class);
    }

    /**
     * O que falta salvar para o piloto poder ser ligado: os dias de CADA variação da semana cujo
     * estilo não foi escolhido e salvo. Lê a configuração GRAVADA, não cfg(): lá um dia sem estilo vira
     * Vox em silêncio, e a regra (do dono, 2026-12-13) é que o automático só liga com o estilo de
     * cada dia escolhido e salvo de propósito. Padrão da semana nunca salvo = ['padrão da semana'].
     * Com mais de uma variação, o nome diz qual: "Segunda (Semana B)".
     *
     * @return array<int,string> dias sem estilo (vazio = pode ligar)
     */
    public function estilosFaltando(): array
    {
        $porVariacao = $this->diasSemEstiloPorVariacao();
        if ($porVariacao === null) {
            return ['padrão da semana'];
        }
        $varias = count($porVariacao) > 1;
        $out = [];
        foreach ($porVariacao as $i => $dias) {
            foreach ($dias as $dia) {
                $out[] = PadraoDaSemana::NOMES[$dia].($varias ? ' ('.PadraoDaSemana::nomeDaVariacao($i).')' : '');
            }
        }

        return $out;
    }

    /**
     * As variações GRAVADAS (cruas, como foram salvas); null = padrão da semana nunca salvo.
     * Piloto antigo só com `semana` é uma variação.
     *
     * @return list<array<int|string,mixed>>|null
     */
    private function variacoesGravadas(): ?array
    {
        $c = (array) ($this->config ?? []);
        $lista = $c['semanas'] ?? null;
        if (is_array($lista) && $lista !== []) {
            return array_values(array_map(fn ($v) => (array) $v, array_slice($lista, 0, PadraoDaSemana::MAX_VARIACOES)));
        }
        $semana = $c['semana'] ?? null;

        return is_array($semana) && $semana !== [] ? [$semana] : null;
    }

    /** Há padrão da semana salvo (ao menos uma variação com algum dia)? */
    public function temPadraoSalvo(): bool
    {
        return $this->variacoesGravadas() !== null;
    }

    /**
     * Dias do padrão GRAVADO sem estilo válido salvo, por variação; null = padrão nunca salvo.
     *
     * @return list<list<int>>|null
     */
    public function diasSemEstiloPorVariacao(): ?array
    {
        $variacoes = $this->variacoesGravadas();
        if ($variacoes === null) {
            return null;
        }
        $out = [];
        foreach ($variacoes as $semana) {
            $falta = [];
            foreach (array_keys(PadraoDaSemana::NOMES) as $dia) {
                $d = $semana[$dia] ?? $semana[(string) $dia] ?? null;
                if (! is_array($d)) {
                    continue;
                }
                $id = trim((string) ($d['estilo'] ?? ''));
                if ($id === '' || EstiloDaPeca::validos([$id]) !== [$id]) {
                    $falta[] = $dia;
                }
            }
            $out[] = $falta;
        }

        return $out;
    }

    /**
     * Dias da PRIMEIRA variação sem estilo válido salvo; null = padrão da semana nunca salvo.
     *
     * @return list<int>|null
     */
    public function diasSemEstilo(): ?array
    {
        return $this->diasSemEstiloPorVariacao()[0] ?? null;
    }

    /**
     * cfg() para a TELA: dia sem estilo salvo vai com estilo vazio, não com o Vox que cfg() põe no
     * lugar. Senão o formulário recebia Vox preenchido, e salvar outra coisa gravava esse Vox como
     * se tivesse sido escolhido, liberando ligar o piloto (revisão 5, 2026-12-13). Padrão nunca salvo
     * vai SEM dia nenhum: a tela não recebe a cadência antiga que `cfg()` monta em memória.
     *
     * @return array<string,mixed>
     */
    public function cfgParaTela(): array
    {
        $cfg = $this->cfg();
        $porVariacao = $this->diasSemEstiloPorVariacao();
        $geral = [$cfg['assunto'], $cfg['publico'], $cfg['tom'], array_map('intval', (array) $this->profile_ids)];
        if ($porVariacao === null) {
            $cfg['semanas'] = [[]];
            $cfg['semana'] = [];

            return $cfg;
        }
        foreach ($cfg['semanas'] as $i => $semana) {
            // Dia que repete o geral volta em branco: o formulário herda, não copia.
            $semana = PadraoDaSemana::semHerdado($semana, ...$geral);
            foreach ($porVariacao[$i] ?? array_keys($semana) as $dia) {
                if (isset($semana[$dia])) {
                    $semana[$dia]['estilo'] = '';
                }
            }
            $cfg['semanas'][$i] = $semana;
        }
        $cfg['semana'] = $cfg['semanas'][0] ?? [];

        return $cfg;
    }

    /** Frase para a tela quando falta estilo (null = nada falta). */
    public function avisoDeEstilo(): ?string
    {
        $falta = $this->estilosFaltando();
        if ($falta === []) {
            return null;
        }
        if ($falta === ['padrão da semana']) {
            return 'Escolha e salve o estilo de cada dia do padrão da semana antes de ligar o piloto.';
        }

        // "Segunda (Semana B)" → "segunda (Semana B)": só o nome do dia vai para minúscula.
        return 'Escolha e salve o estilo de '.implode(', ', array_map(fn (string $f) => mb_strtolower(mb_substr($f, 0, 1)).mb_substr($f, 1), $falta)).' antes de ligar o piloto.';
    }

    /** Configuração com os padrões da casa preenchidos. */
    public function cfg(): array
    {
        $c = is_array($this->config) ? $this->config : [];

        $estilos = EstiloDaPeca::validos((array) ($c['estilos'] ?? []));
        $legendas = (bool) ($c['legendas'] ?? true);
        $musica = (bool) ($c['musica'] ?? true);
        $duracao = in_array((string) ($c['duracao'] ?? ''), ['5', '6', '8', '10'], true) ? (string) $c['duracao'] : '6';
        $filme = TamanhoDoFilme::limpar($c['filme'] ?? 0);

        return [
            // Assunto geral do piloto (coluna): é o que vale nos dias que não escolheram o seu.
            'assunto' => trim((string) $this->assunto),
            // Variações da semana (1 a 4) e a primeira delas em `semana` (o que o código antigo lê).
            'semanas' => $semanas = PadraoDaSemana::variacoes($c, (int) $this->videos_por_semana, $estilos, $legendas, $musica),
            'semana' => $semanas[0],
            // Segunda-feira (Y-m-d) da semana em que as variações foram salvas ou mudaram de quantidade.
            'semanas_inicio' => is_string($c['semanas_inicio'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $c['semanas_inicio']) ? $c['semanas_inicio'] : null,
            // Origem da trilha: 'ia' = gerada a cada vídeo (segue musica_estilo); 'faixa' = sempre o
            // mesmo arquivo de áudio do acervo (musica_url). Faixa sem arquivo volta para a IA.
            'musica_fonte' => ($c['musica_fonte'] ?? '') === 'faixa' && trim((string) ($c['musica_url'] ?? '')) !== '' ? 'faixa' : 'ia',
            'musica_url' => trim((string) ($c['musica_url'] ?? '')),
            // IA que gera a trilha (slug do catálogo de áudio). Vazio = o gerador embutido na montagem.
            'musica_modelo' => mb_substr(trim((string) ($c['musica_modelo'] ?? '')), 0, 80),
            'musica_estilo' => mb_substr(trim((string) ($c['musica_estilo'] ?? '')), 0, 300),
            'musica_volume' => VolumeDaTrilha::limpar($c['musica_volume'] ?? null) ?? VolumeDaTrilha::PADRAO,
            'legenda_tamanho' => isset(PadraoDaSemana::TAMANHOS[$c['legenda_tamanho'] ?? '']) ? (string) $c['legenda_tamanho'] : 'pequena',
            // Tamanho do filme final (s). Escolhido, ele decide o número de cenas; 0 = `cenas` manual.
            'filme' => $filme,
            'cenas' => $filme > 0 ? TamanhoDoFilme::cenas($filme, (float) $duracao) : max(2, min(12, (int) ($c['cenas'] ?? 6))),
            'duracao' => $duracao,
            'estilo' => trim((string) ($c['estilo'] ?? '')) ?: 'vox',
            'estilos' => EstiloDaPeca::validos((array) ($c['estilos'] ?? [])),
            'modelo' => trim((string) ($c['modelo'] ?? '')),
            'voz' => trim((string) ($c['voz'] ?? '')),
            'publico' => mb_substr(trim((string) ($c['publico'] ?? '')), 0, 200),
            'tom' => mb_substr(trim((string) ($c['tom'] ?? '')), 0, 120),
            'evitar' => array_slice(array_values(array_filter(array_map(fn ($v) => mb_substr(trim((string) $v), 0, 60), (array) ($c['evitar'] ?? [])))), 0, 20),
            'pesquisar' => (bool) ($c['pesquisar'] ?? true),
            // Regras que o dono ligou na lista do que o piloto aprendeu (vão no pedido de roteiro).
            'regras' => Aprendizados::regrasDaMarca((int) $this->tenant_id),
            // Parar para conferir os quadros parados antes de pagar os clipes (desligado = dois sins).
            'conferir_quadros' => (bool) ($c['conferir_quadros'] ?? false),
            // Usar nas cenas o estilo extraído de vídeos de referência do perfil (fora do Vox).
            'estilo_do_canal' => (bool) ($c['estilo_do_canal'] ?? false),
            'legendas' => (bool) ($c['legendas'] ?? true),
            'musica' => (bool) ($c['musica'] ?? true),
            'redes' => $this->redesPorFormato(),
        ];
    }

    /**
     * Redes de cada formato (sem o resto da configuração: não consulta o banco).
     *
     * @return array<string,array<int,string>>
     */
    public function redesPorFormato(): array
    {
        $c = is_array($this->config) ? $this->config : [];

        return [
            '9:16' => self::redes($c['redes']['9:16'] ?? null, ['youtube', 'instagram', 'tiktok']),
            '16:9' => self::redes($c['redes']['16:9'] ?? null, ['youtube']),
        ];
    }

    /** @return array<int,string> */
    private static function redes(mixed $in, array $padrao): array
    {
        $r = Networks::only($in); // só redes que o Reachyn conhece: o valor vem da tela

        return $r !== [] ? $r : $padrao;
    }
}
