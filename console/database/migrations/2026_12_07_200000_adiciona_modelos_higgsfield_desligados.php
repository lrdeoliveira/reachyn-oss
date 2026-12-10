<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo do Higgsfield pela API REST DIRETA (provider 'higgsfield'), 2026-12-07.
 *
 * ⚠️ Nasce DESLIGADO (is_active=false). A chave só existe depois que o dono assina a API (pré-paga,
 * separada da assinatura do app que a migration 2026_10_04_140000 já removeu — aquela era a ponte
 * de CLI; esta é outro caminho). Ligar = definir HIGGSFIELD_API_KEY (ou a chave no console) e
 * ativar as linhas. Passo a passo: docs/PROVEDORES-HIGGSFIELD.md.
 *
 * `provider_model_id` = FAMÍLIA da tabela curada do engine (engine/internal/provider/higgsfield/
 * models.go) — o workflow (texto x imagem) o engine escolhe pela presença de referências. Por isso
 * não há spec `capabilities.higgsfield`: o schema de cada endpoint vive no engine, com teste.
 *
 * Preço: a doc pública não publica tarifa por modelo. `cost_credits` segue os vizinhos do catálogo
 * (imagem 8, vídeo 30–90) e `cost_basis_micro` fica 0 até a 1ª fatura real — recalibrar antes de
 * ativar (docs/custos-e-planos.md: refazer o levantamento contra a primeira fatura).
 *
 * White-label (#6): display_name traz o nome do MODELO (como Kling/Hailuo já aparecem), nunca o
 * provedor; `upstream` sai do payload do cliente (GenModelResource::publicCapabilities).
 */
return new class extends Migration
{
    private const SLUGS = [
        'img-higgsfield-soul-2',
        'img-higgsfield-qwen-3',
        'vid-higgsfield-seedance-25',
        'vid-higgsfield-kling-3-pro',
        'vid-higgsfield-hailuo-23',
    ];

    public function up(): void
    {
        $agora = now();

        $linhas = [
            [
                'slug' => 'img-higgsfield-soul-2',
                'display_name' => 'Soul 2 (Retrato Editorial · Estética de Moda)',
                'kind' => 'image', 'subtype' => 'text_to_image',
                'provider_model_id' => 'higgsfield-ai/soul/v2/standard',
                'cost_credits' => 8,
                'capabilities' => [
                    'task_types' => ['Text to Image'],
                    'aspect_ratios' => ['9:16', '16:9', '4:3', '3:4', '1:1', '2:3', '3:2'],
                    'refs' => false,
                ],
                'sort_order' => 40,
            ],
            [
                'slug' => 'img-higgsfield-qwen-3',
                'display_name' => 'Qwen Image 3 (Texto na Imagem · Edição por Referência)',
                'kind' => 'image', 'subtype' => 'text_to_image',
                'provider_model_id' => 'alibaba/qwen-image-3',
                'cost_credits' => 8,
                'capabilities' => [
                    'task_types' => ['Text to Image', 'Image to Image'],
                    'aspect_ratios' => ['1:1', '2:3', '3:2', '3:4', '4:3', '9:16', '16:9', '21:9'],
                    'refs' => true, 'refs_max' => 3,
                ],
                'sort_order' => 41,
            ],
            [
                'slug' => 'vid-higgsfield-seedance-25',
                'display_name' => 'Seedance 2.5 (Cinema · Áudio Nativo)',
                'kind' => 'video', 'subtype' => 'image_to_video',
                'provider_model_id' => 'bytedance/seedance-2.5',
                'cost_credits' => 80,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 10, 15],
                    'aspect_ratios' => ['16:9', '9:16', '1:1'],
                    'audio' => true, 'async' => true,
                    'refs' => true, 'refs_max' => 1,
                ],
                'sort_order' => 42,
            ],
            [
                'slug' => 'vid-higgsfield-kling-3-pro',
                'display_name' => 'Kling 3.0 Pro (Cinema · Áudio Nativo · API)',
                'kind' => 'video', 'subtype' => 'image_to_video',
                'provider_model_id' => 'kling-video/v3.0/pro',
                'cost_credits' => 90,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 10, 15],
                    'aspect_ratios' => ['16:9', '9:16', '1:1'],
                    'audio' => true, 'async' => true,
                    'refs' => true, 'refs_max' => 1,
                ],
                'sort_order' => 43,
            ],
            [
                'slug' => 'vid-higgsfield-hailuo-23',
                'display_name' => 'Hailuo 2.3 Standard (Movimento · Físicas · API)',
                'kind' => 'video', 'subtype' => 'image_to_video',
                'provider_model_id' => 'minimax/hailuo-2.3/standard',
                'cost_credits' => 30,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [6, 10],
                    'async' => true,
                    'refs' => true, 'refs_max' => 1,
                ],
                'sort_order' => 44,
            ],
        ];

        foreach ($linhas as $l) {
            $caps = $l['capabilities'] + ['upstream' => 'Higgsfield'];
            DB::table('gen_models')->updateOrInsert(
                ['slug' => $l['slug']],
                [
                    'display_name' => $l['display_name'],
                    'kind' => $l['kind'],
                    'subtype' => $l['subtype'],
                    'provider' => 'higgsfield',
                    'provider_model_id' => $l['provider_model_id'],
                    'cost_credits' => $l['cost_credits'],
                    'cost_basis_micro' => 0,
                    'capabilities' => json_encode($caps),
                    'is_active' => false,
                    'min_plan' => null,
                    'sort_order' => $l['sort_order'],
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', self::SLUGS)->delete();
    }
};
