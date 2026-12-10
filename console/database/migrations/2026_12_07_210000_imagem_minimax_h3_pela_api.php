<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MiniMax H3 pela API OFICIAL (chave MINIMAX_API_KEY do engine), em vez da CLI mmx (assinatura pessoal).
 *
 * Contrato (lido em 2026-12-07): POST api.minimax.io/v1/images/generations (t2i) e /v1/images/edits
 * (referência/edição, até 16 imagens); modelos MiniMax-H3-Image e MiniMax-H3-Image-Highspeed.
 * https://platform.minimax.io/docs/api-reference/image-generation-h3-generations.md
 * O image-01 (img-padrao) NÃO volta: resultado ruim, decisão do dono.
 *
 * Custo real da API (2K, tabela de preços de 2026-12-07): t2i US$0,02333 · edição com 1 referência
 * US$0,02658 · Highspeed t2i US$0,03622. `cost_basis_micro` = US$ × 1e6. Os créditos cobrados ao
 * cliente seguem os do img-mmx-h3 (2) — o operador recalibra no Filament se quiser margem.
 *
 * Também:
 *  - vid-simples (Hailuo 2.3 pela API, /v1/video_generation) volta a ficar ATIVO — o caminho está
 *    coberto por teste de unidade no engine (submit → consulta → retrieve).
 *  - vid-api-h3 (vídeo MiniMax-H3 pela API v2) nasce DESLIGADO: não foi testado de verdade (sem
 *    geração paga nesta etapa) e o plano de assinatura recusou o H3 com 2068 em 2026-12-05. O
 *    operador liga depois de um clipe de teste.
 */
return new class extends Migration
{
    private function modelos(): array
    {
        $t2i = ['task_types' => ['Text to Image', 'Image to Image'], 'async' => true, 'upstream' => 'MiniMax', 'refs' => true, 'refs_max' => 5];

        return [
            'img-api-h3' => [
                'display_name' => 'MiniMax H3 Image (2K · Formato livre)',
                'kind' => 'image', 'subtype' => 'text_to_image', 'provider_model_id' => 'MiniMax-H3-Image',
                'cost_credits' => 4, 'cost_basis_micro' => 23330, 'capabilities' => $t2i,
                'is_active' => true, 'sort_order' => -2,
            ],
            'img-api-h3-rapido' => [
                'display_name' => 'MiniMax H3 Image Rápido (2K · Formato livre)',
                'kind' => 'image', 'subtype' => 'text_to_image', 'provider_model_id' => 'MiniMax-H3-Image-Highspeed',
                'cost_credits' => 5, 'cost_basis_micro' => 36220, 'capabilities' => $t2i,
                'is_active' => true, 'sort_order' => 0,
            ],
            'img-api-h3-ref' => [
                'display_name' => 'MiniMax H3 Âncora (Referência i2i)',
                'kind' => 'image', 'subtype' => 'image_to_image', 'provider_model_id' => 'MiniMax-H3-Image',
                'cost_credits' => 4, 'cost_basis_micro' => 26580,
                'capabilities' => ['task_types' => ['Image to Image'], 'async' => true, 'upstream' => 'MiniMax', 'refs' => true, 'refs_max' => 5],
                'is_active' => true, 'sort_order' => 1,
            ],
            'vid-api-h3' => [
                'display_name' => 'MiniMax H3 Vídeo (768P · 4-15 s)',
                'kind' => 'video', 'subtype' => 'image_to_video', 'provider_model_id' => 'MiniMax-H3',
                // 5 s em 768P, sem áudio: US$0,08/s → US$0,40. Preço é por segundo; o crédito aqui é por clipe.
                'cost_credits' => 80, 'cost_basis_micro' => 400000,
                'capabilities' => ['task_types' => ['Text to Video', 'Image to Video'], 'durations' => [5, 6, 8, 10], 'upstream' => 'MiniMax'],
                'is_active' => false, 'sort_order' => 21,
            ],
        ];
    }

    public function up(): void
    {
        $agora = now();
        foreach ($this->modelos() as $slug => $m) {
            DB::table('gen_models')->updateOrInsert(['slug' => $slug], [
                'display_name' => $m['display_name'],
                'kind' => $m['kind'],
                'subtype' => $m['subtype'],
                'provider' => 'minimax',
                'provider_model_id' => $m['provider_model_id'],
                'cost_credits' => $m['cost_credits'],
                'cost_basis_micro' => $m['cost_basis_micro'],
                'capabilities' => json_encode($m['capabilities']),
                'is_active' => $m['is_active'],
                'is_unstable' => false,
                'min_plan' => null,
                'sort_order' => $m['sort_order'],
                'created_at' => $agora,
                'updated_at' => $agora,
            ]);
        }

        DB::table('gen_models')->where('slug', 'vid-simples')->update(['is_active' => true, 'updated_at' => $agora]);
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', array_keys($this->modelos()))->delete();
        DB::table('gen_models')->where('slug', 'vid-simples')->update(['is_active' => false, 'updated_at' => now()]);
    }
};
