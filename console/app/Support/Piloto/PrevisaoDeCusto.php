<?php

namespace App\Support\Piloto;

use App\Http\Controllers\Api\GenerateController;
use App\Http\Controllers\Api\StudioController;
use App\Models\GenModel;
use App\Models\Piloto;
use App\Models\PilotoRodada;
use App\Support\GenPayload;

/**
 * Previsão de créditos de uma peça ANTES de produzir (melhoria 4 da revisão de 2026-12-13), para o
 * dono ver o custo no portão do roteiro. Usa as mesmas regras de preço do "gerar tudo"
 * (CenaController::gerarTudo): por cena, o clipe no motor de vídeo da peça + o quadro no motor de
 * imagem padrão (dois quadros quando a cena tem quadro final); cena de card animado (motion
 * graphics, `motion_dsl`) e o quadro do Vox custam 0; trilha por IA escolhida, uma por formato.
 * Narração e montagem não entram (custo simbólico/nosso). É estimativa: refação de cena, troca de
 * motor no meio ou preço do catálogo alterado mudam o valor final.
 */
final class PrevisaoDeCusto
{
    /**
     * @param  list<array<string,mixed>>|null  $roteiro  cenas (null = as da rodada)
     * @return array{total:int, por_formato:array<string,array{cenas:int,cards:int,clipes:int,quadros:int,trilha:int,total:int,custo_quadros:int,custo_clipes:int}>, incompleta:bool}
     */
    public static function daRodada(Piloto $p, PilotoRodada $r, ?array $roteiro = null): array
    {
        $cfg = $p->cfg();
        $plano = $p->tenant?->plan;
        $cenas = array_values(array_filter($roteiro ?? (array) $r->roteiro, 'is_array'));
        if ($cenas === []) {
            $cenas = array_fill(0, max(1, (int) ($cfg['cenas'] ?? 4)), []);
        }
        $estilo = EstiloDaPeca::resolver($r->dados['estilo'] ?? null);
        $incompleta = false;

        $precos = self::precosUnitarios($p, $r, $incompleta);
        $clipe = $precos['clipe'];
        $quadro = $precos['quadro'];

        $padrao = PadraoDaSemana::daPeca($cfg, $r->dados);
        $t = $padrao['trilha'];
        $trilha = 0;
        if ($padrao['musica'] && ($t['fonte'] ?? '') === 'ia' && ($t['modelo'] ?? '') !== '') {
            $trilha = self::preco(GenModel::resolveSelectable((string) $t['modelo'], 'audio', $plano), $incompleta);
        }

        $porFormato = [];
        $total = 0;
        foreach ((array) $p->formatos as $f) {
            $cards = 0;
            $clipes = 0;
            $quadros = 0;
            foreach ($cenas as $c) {
                if (! $estilo['vox'] && trim((string) ($c['motion_dsl'] ?? '')) !== '') {
                    $cards++;

                    continue;
                }
                $clipes++;
                if (! $estilo['vox']) {
                    $quadros += trim((string) ($c['image_prompt_fim'] ?? '')) !== '' ? 2 : 1;
                }
            }
            $soma = $clipes * $clipe + $quadros * $quadro + $trilha;
            $porFormato[(string) $f] = ['cenas' => count($cenas), 'cards' => $cards, 'clipes' => $clipes, 'quadros' => $quadros, 'trilha' => $trilha, 'total' => $soma,
                // Partes do total: o orçamento semanal confere só o que a ETAPA da vez vai gastar.
                'custo_quadros' => $quadros * $quadro, 'custo_clipes' => $clipes * $clipe];
            $total += $soma;
        }

        return ['total' => $total, 'por_formato' => $porFormato, 'incompleta' => $incompleta];
    }

    /** Cena em geração há menos que isto (s) já foi paga: o "gerar tudo" a pula (mesmo prazo do CenaController). */
    public const PENDENTE_TTL = 1500;

    /**
     * Preço unitário do clipe e do quadro da peça (o quadro é 0 no estilo Vox).
     *
     * @return array{clipe:int,quadro:int,vox:bool}
     */
    public static function precosUnitarios(Piloto $p, PilotoRodada $r, bool &$incompleta = false): array
    {
        $cfg = $p->cfg();
        $plano = $p->tenant?->plan;
        $estilo = EstiloDaPeca::resolver($r->dados['estilo'] ?? null);
        if ($estilo['vox']) {
            return ['clipe' => self::preco(StudioController::voxVideoModel($plano), $incompleta), 'quadro' => 0, 'vox' => true];
        }
        $slug = (string) ($cfg['modelo'] ?: StudioController::VOX_VIDEO_SLUG);

        return [
            'clipe' => self::preco(GenModel::resolveSelectable($slug, 'video', $plano), $incompleta),
            'quadro' => self::preco(GenerateController::maisBaratoComRefs('image', false), $incompleta),
            'vox' => false,
        ];
    }

    /** Preço em créditos de um motor (o de 5 s quando o motor cobra por duração). */
    private static function preco(?GenModel $gm, bool &$incompleta): int
    {
        if (! $gm) {
            $incompleta = true;

            return 0;
        }
        $q = GenPayload::quality($gm, null);
        $c = ($q['p5'] ?? null) ?? $gm->cost_credits;
        if ($c === null) {
            $incompleta = true;
        }

        return (int) ($c ?? 0);
    }
}
