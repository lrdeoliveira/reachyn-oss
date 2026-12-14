<?php

namespace App\Support\Piloto;

use App\Models\Profile;
use App\Support\CanalDoPerfil;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * O que o piloto aprendeu com o dono do canal.
 *
 * Cada recusa com motivo e cada fala reescrita no portão do roteiro vira uma NOTA. O dono lê as
 * notas na página do piloto e decide quais viram REGRA; só as regras entram no pedido de roteiro
 * (RegrasDoCanal). Nota não vira regra sozinha: uma reescrita pode ter sido um ajuste daquele
 * tema e não um gosto do canal.
 *
 * Guardado em `pilotos.config.aprendizados`, lista de
 * {id, texto, origem, tema, em, regra}. Toda escrita relê a linha com trava, porque o portão e a
 * página podem gravar ao mesmo tempo.
 */
final class Aprendizados
{
    /** Notas guardadas por piloto. As mais antigas que não são regra saem primeiro. */
    public const MAX_NOTAS = 40;

    /** Regras ativas ao mesmo tempo (todas vão em cada pedido de roteiro). */
    public const MAX_REGRAS = 8;

    /** Tamanho de uma nota ou regra. */
    public const MAX_TEXTO = 160;

    /** Espaço das regras no pedido de roteiro (o pedido inteiro tem 2000 caracteres). */
    public const MAX_NO_ROTEIRO = 700;

    public const ORIGENS = [
        'roteiro_recusado' => 'Roteiro recusado',
        'video_recusado' => 'Vídeo recusado',
        'quadros_recusados' => 'Quadros recusados',
        'roteiro_editado' => 'Fala reescrita',
        'aprovacao_recusada' => 'Recusada na aprovação',
        'manual' => 'Escrita por você',
    ];

    /**
     * Lista limpa a partir do que está guardado.
     *
     * @return array<int,array{id:string,texto:string,origem:string,tema:string,em:string,regra:bool}>
     */
    public static function lista(mixed $guardado): array
    {
        $out = [];
        $ids = [];
        foreach (is_array($guardado) ? $guardado : [] as $n) {
            if (! is_array($n)) {
                continue;
            }
            $texto = self::limpar((string) ($n['texto'] ?? ''));
            $id = preg_replace('/[^a-z0-9]/i', '', (string) ($n['id'] ?? '')) ?: '';
            if ($texto === '' || $id === '' || isset($ids[$id])) {
                continue;
            }
            $ids[$id] = true;
            $out[] = [
                'id' => mb_substr($id, 0, 32),
                'texto' => $texto,
                'origem' => isset(self::ORIGENS[$n['origem'] ?? '']) ? (string) $n['origem'] : 'manual',
                'tema' => mb_substr(trim((string) ($n['tema'] ?? '')), 0, 160),
                'em' => mb_substr((string) ($n['em'] ?? ''), 0, 40),
                'regra' => (bool) ($n['regra'] ?? false),
            ];
        }

        return $out;
    }

    /** Regras ativas, na ordem em que foram escritas. @return array<int,string> */
    public static function regras(mixed $guardado): array
    {
        $r = array_values(array_map(fn ($n) => $n['texto'], array_filter(self::lista($guardado), fn ($n) => $n['regra'])));

        return array_slice($r, 0, self::MAX_REGRAS);
    }

    /** Anota algo que o dono fez no portão. Texto vazio não anota. */
    public static function anotar(int $tenantId, string $origem, string $texto, string $tema = ''): void
    {
        $texto = self::limpar($texto);
        if ($texto === '') {
            return;
        }
        self::mudar($tenantId, function (array $lista) use ($origem, $texto, $tema): array {
            $lista[] = [
                'id' => Str::lower(Str::random(12)), 'texto' => $texto, 'origem' => $origem,
                'tema' => $tema, 'em' => now()->toIso8601String(), 'regra' => false,
            ];

            return $lista;
        });
    }

    /**
     * Ação do dono na página: regra (liga/desliga), editar, apagar ou criar.
     *
     * @return string|null mensagem de erro, ou nula quando deu certo
     */
    public static function agir(int $tenantId, string $acao, ?string $id, ?string $texto, ?bool $regra): ?string
    {
        $erro = null;
        self::mudar($tenantId, function (array $lista) use ($acao, $id, $texto, $regra, &$erro): array {
            if ($acao === 'criar') {
                $t = self::limpar((string) $texto);
                if ($t === '') {
                    $erro = 'Escreva a regra.';

                    return $lista;
                }
                if (count(array_filter($lista, fn ($n) => $n['regra'])) >= self::MAX_REGRAS) {
                    $erro = 'Já são '.self::MAX_REGRAS.' regras. Desligue uma antes de criar outra.';

                    return $lista;
                }
                $lista[] = ['id' => Str::lower(Str::random(12)), 'texto' => $t, 'origem' => 'manual', 'tema' => '', 'em' => now()->toIso8601String(), 'regra' => true];

                return $lista;
            }
            $i = null;
            foreach ($lista as $k => $n) {
                if ($n['id'] === $id) {
                    $i = $k;
                    break;
                }
            }
            if ($i === null) {
                $erro = 'Esta nota não existe mais. Recarregue a página.';

                return $lista;
            }
            if ($acao === 'apagar') {
                unset($lista[$i]);

                return array_values($lista);
            }
            if ($acao === 'editar') {
                $t = self::limpar((string) $texto);
                if ($t === '') {
                    $erro = 'O texto não pode ficar vazio.';

                    return $lista;
                }
                $lista[$i]['texto'] = $t;

                return $lista;
            }
            if ($acao === 'regra') {
                $liga = (bool) $regra;
                if ($liga && ! $lista[$i]['regra'] && count(array_filter($lista, fn ($n) => $n['regra'])) >= self::MAX_REGRAS) {
                    $erro = 'Já são '.self::MAX_REGRAS.' regras. Desligue uma antes de ligar outra.';

                    return $lista;
                }
                $lista[$i]['regra'] = $liga;

                return $lista;
            }
            $erro = 'Ação desconhecida.';

            return $lista;
        });

        return $erro;
    }

    /**
     * Notas das falas que o dono reescreveu no portão do roteiro: uma nota por aprovação, com até
     * três cenas. Trocas só de espaço ou pontuação final não contam.
     *
     * @param  array<int,mixed>  $antes  roteiro gerado
     * @param  array<int,mixed>  $depois  roteiro aprovado
     */
    public static function daEdicao(array $antes, array $depois): string
    {
        $trocas = [];
        foreach (array_values($depois) as $i => $b) {
            $novo = trim((string) (is_array($b) ? ($b['script'] ?? '') : ''));
            $velho = trim((string) (is_array($antes[$i] ?? null) ? ($antes[$i]['script'] ?? '') : ''));
            $norm = fn (string $s) => mb_strtolower(rtrim(preg_replace('/\s+/u', ' ', $s) ?? $s, ' .!?…'));
            if ($novo === '' || $velho === '' || $norm($novo) === $norm($velho)) {
                continue;
            }
            $trocas[] = 'cena '.($i + 1).': "'.Str::limit($velho, 40, '…').'" → "'.Str::limit($novo, 40, '…').'"';
        }
        if ($trocas === []) {
            return '';
        }
        $n = count($trocas);

        return 'Você reescreveu '.($n === 1 ? 'uma fala' : "{$n} falas").'. '.implode('; ', array_slice($trocas, 0, 2)).($n > 2 ? '…' : '');
    }

    /**
     * As notas da marca. Ficam no canal do perfil principal (`profiles.canal.aprendizados`), e não
     * no piloto: valem em todo roteiro, texto, história e carrossel da marca, com ou sem piloto.
     *
     * @return list<array{id: string, texto: string, origem: string, tema: string, em: string, regra: bool}>
     */
    public static function daMarca(int $tenantId): array
    {
        return self::lista(CanalDoPerfil::de(CanalDoPerfil::perfil($tenantId))['aprendizados'] ?? []);
    }

    /**
     * Regras ligadas da marca.
     *
     * @return list<string>
     */
    public static function regrasDaMarca(int $tenantId): array
    {
        return self::regras(self::daMarca($tenantId));
    }

    /** O bloco pronto para o campo `rules` do motor (texto, história, carrossel). "" sem regras. */
    public static function paraOMotor(int $tenantId): string
    {
        return self::noRoteiro(self::regrasDaMarca($tenantId));
    }

    /**
     * Bloco das regras para o pedido de roteiro. Vazio quando não há regra ligada.
     *
     * @param  array<int,string>  $regras
     */
    public static function noRoteiro(array $regras): string
    {
        if ($regras === []) {
            return '';
        }
        $linhas = ['Regras que o dono do canal definiu (siga sempre):'];
        $total = mb_strlen($linhas[0]);
        foreach ($regras as $r) {
            $l = '- '.$r;
            if ($total + mb_strlen($l) + 1 > self::MAX_NO_ROTEIRO) {
                break;
            }
            $linhas[] = $l;
            $total += mb_strlen($l) + 1;
        }

        return count($linhas) > 1 ? implode("\n", $linhas) : '';
    }

    private static function limpar(string $t): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');

        return mb_substr($t, 0, self::MAX_TEXTO);
    }

    /** Relê o piloto com trava, aplica a mudança e grava só a lista. */
    private static function mudar(int $tenantId, callable $fn): void
    {
        DB::transaction(function () use ($tenantId, $fn) {
            $perfil = CanalDoPerfil::perfil($tenantId);
            $l = $perfil ? Profile::withoutGlobalScopes()->lockForUpdate()->find($perfil->id) : null;
            if (! $l) {
                return; // marca sem perfil: não há canal onde guardar
            }
            $canal = is_array($l->canal) ? $l->canal : [];
            $lista = $fn(self::lista($canal['aprendizados'] ?? []));
            // Passou do teto: saem as notas mais antigas que não são regra.
            while (count($lista) > self::MAX_NOTAS) {
                $k = null;
                foreach ($lista as $i => $n) {
                    if (! $n['regra']) {
                        $k = $i;
                        break;
                    }
                }
                if ($k === null) {
                    break;
                }
                unset($lista[$k]);
                $lista = array_values($lista);
            }
            $canal['aprendizados'] = array_values($lista);
            $l->forceFill(['canal' => $canal])->save();
        });
    }
}
