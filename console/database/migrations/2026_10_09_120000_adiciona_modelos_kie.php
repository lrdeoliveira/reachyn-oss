<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adiciona os modelos curados do KIE.ai ao catálogo (gen_models):
 *  - Vídeo: Kling 3.0 Pro, Kling 2.6, Seedance 2.0, Seedance 1.5 Pro, Wan 2.7, Hailuo 2.3 Turbo
 *  - Lip Sync: OmniHuman 1.5
 *  - Imagem: Ideogram 2.0, FLUX 1.1 Pro, Imagen 3.0
 *  - Edição: Topaz 4K HDR, Remove Background Ultra
 *
 * Preços calculados estritamente na regra de ouro do Reachyn:
 *  custo real do provedor (USD) ÷ US$ 0,005/crédito = cost_credits.
 */
return new class extends Migration
{
    public function up(): void
    {
        $agora = now();

        $modelos = [
            // ── VÍDEO ──
            [
                'slug' => 'vid-kie-kling-3-pro',
                'display_name' => 'Kling 3.0 Pro (Cinema · Multi-Shots & 1080p)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'kie',
                'provider_model_id' => 'kling/v3-turbo-text-to-video',
                'cost_credits' => 90,
                'cost_basis_micro' => 450000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 10],
                    'aspect_ratios' => ['16:9', '9:16', '1:1'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'tail' => true,
                    'kie' => [
                        'model_i2v' => 'kling/v3-turbo-image-to-video',
                        'aspect_field' => 'aspect_ratio',
                        'refs_field' => 'image_urls',
                        'refs_single' => false,
                        'tail' => true,
                        'duration_field' => 'duration',
                        'duration_string' => true,
                        'multi_prompt_field' => 'multi_prompt',
                        'extra' => ['resolution' => '720p'],
                    ],
                ],
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'slug' => 'vid-kie-kling-26',
                'display_name' => 'Kling 2.6 (Movimento Cinemático & Físicas)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'kie',
                'provider_model_id' => 'kling-v2-6-pro',
                'cost_credits' => 60,
                'cost_basis_micro' => 300000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 10],
                    'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio',
                        'refs_field' => 'image_urls',
                        'refs_single' => false,
                        'duration_field' => 'duration',
                        'duration_string' => true,
                    ],
                ],
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'slug' => 'vid-kie-seedance-2',
                'display_name' => 'Seedance 2.0 (Movimento Fluido & Alta Dinâmica)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'kie',
                'provider_model_id' => 'bytedance/seedance-2',
                'cost_credits' => 75,
                'cost_basis_micro' => 375000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 10],
                    'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio',
                        'refs_field' => 'first_frame_url',
                        'refs_single' => true,
                        'duration_field' => 'duration',
                        'duration_string' => false,
                    ],
                ],
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'slug' => 'vid-kie-seedance-pro',
                'display_name' => 'Seedance 1.5 Pro (Equilibrado · Custo-Benefício)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'kie',
                'provider_model_id' => 'bytedance/seedance-1.5-pro',
                'cost_credits' => 18,
                'cost_basis_micro' => 87500,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 10],
                    'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio',
                        'refs_field' => 'first_frame_url',
                        'refs_single' => true,
                        'duration_field' => 'duration',
                        'duration_string' => false,
                        'extra' => ['resolution' => '720p'],
                    ],
                ],
                'is_active' => true,
                'sort_order' => 4,
            ],
            [
                'slug' => 'vid-kie-wan-27',
                'display_name' => 'Wan 2.7 (Render Fino & Detalhes Suaves)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'kie',
                'provider_model_id' => 'wan/2-7-text-to-video',
                'cost_credits' => 80,
                'cost_basis_micro' => 400000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5],
                    'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'model_i2v' => 'wan/2-7-image-to-video',
                        'aspect_field' => 'aspect_ratio',
                        'no_aspect_i2v' => true,
                        'refs_field' => 'first_frame_url',
                        'refs_single' => true,
                        'duration_field' => 'duration',
                        'duration_string' => false,
                        'extra' => ['resolution' => '720p'],
                    ],
                ],
                'is_active' => true,
                'sort_order' => 5,
            ],
            [
                'slug' => 'vid-kie-hailuo-turbo',
                'display_name' => 'Hailuo 2.3 Turbo (Expressão Facial & Físicas KIE)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'kie',
                'provider_model_id' => 'minimax/hailuo-02',
                'cost_credits' => 30,
                'cost_basis_micro' => 150000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [6],
                    'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'refs_field' => 'image_url',
                        'refs_single' => true,
                        'duration_field' => 'duration',
                        'duration_string' => true,
                        'extra' => ['resolution' => '768P'],
                    ],
                ],
                'is_active' => true,
                'sort_order' => 11,
            ],

            // ── LIP SYNC ──
            [
                'slug' => 'vid-kie-omnihuman',
                'display_name' => 'OmniHuman 1.5 (Apresentador · Lip Sync KIE)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'kie',
                'provider_model_id' => 'omnihuman-1-5',
                'cost_credits' => 135,
                'cost_basis_micro' => 675000,
                'capabilities' => [
                    'task_types' => ['Lip Sync', 'Talking Photo'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'refs_field' => 'image_url',
                        'refs_single' => true,
                        'audio_field' => 'audio_url',
                        'extra' => ['output_resolution' => '720'],
                    ],
                ],
                'is_active' => true,
                'sort_order' => 7,
            ],

            // ── IMAGEM ──
            [
                'slug' => 'img-kie-ideogram-2',
                'display_name' => 'Ideogram 2.0 (Design Gráfico & Tipografia)',
                'kind' => 'image',
                'subtype' => 'text_to_image',
                'provider' => 'kie',
                'provider_model_id' => 'ideogram/v2',
                'cost_credits' => 7,
                'cost_basis_micro' => 35000,
                'capabilities' => [
                    'task_types' => ['Text to Image'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio',
                        'extra' => ['style_type' => 'DESIGN'],
                    ],
                ],
                'is_active' => true,
                'sort_order' => 4,
            ],
            [
                'slug' => 'img-kie-flux-pro',
                'display_name' => 'FLUX 1.1 Pro (Fotorrealismo Ultra & Detalhes)',
                'kind' => 'image',
                'subtype' => 'text_to_image',
                'provider' => 'kie',
                'provider_model_id' => 'black-forest-labs/flux-1.1-pro',
                'cost_credits' => 8,
                'cost_basis_micro' => 40000,
                'capabilities' => [
                    'task_types' => ['Text to Image'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio',
                    ],
                ],
                'is_active' => true,
                'sort_order' => 5,
            ],
            [
                'slug' => 'img-kie-imagen-3',
                'display_name' => 'Imagen 3.0 (Iluminação Rica & Composição)',
                'kind' => 'image',
                'subtype' => 'text_to_image',
                'provider' => 'kie',
                'provider_model_id' => 'google/imagen-3',
                'cost_credits' => 8,
                'cost_basis_micro' => 40000,
                'capabilities' => [
                    'task_types' => ['Text to Image'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio',
                    ],
                ],
                'is_active' => true,
                'sort_order' => 6,
            ],

            // ── EDIÇÃO ──
            [
                'slug' => 'edit-kie-upscale',
                'display_name' => 'Topaz 4K HDR (Restauração e Super-Resolução)',
                'kind' => 'image',
                'subtype' => 'image_to_image',
                'provider' => 'kie',
                'provider_model_id' => 'topaz/image-upscale',
                'cost_credits' => 20,
                'cost_basis_micro' => 100000,
                'capabilities' => [
                    'task_types' => ['Image Upscale'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'image_field' => 'image',
                        'extra' => ['upscale_factor' => 2],
                    ],
                ],
                'is_active' => true,
                'sort_order' => 8,
            ],
            [
                'slug' => 'edit-kie-remove-bg',
                'display_name' => 'Remove Background Ultra (Recorte & Transparência KIE)',
                'kind' => 'image',
                'subtype' => 'image_to_image',
                'provider' => 'kie',
                'provider_model_id' => 'bria/remove-background',
                'cost_credits' => 4,
                'cost_basis_micro' => 20000,
                'capabilities' => [
                    'task_types' => ['Remove Background'],
                    'upstream' => 'KIE',
                    'async' => true,
                    'kie' => [
                        'image_field' => 'image',
                    ],
                ],
                'is_active' => true,
                'sort_order' => 9,
            ],
        ];

        foreach ($modelos as $m) {
            DB::table('gen_models')->updateOrInsert(
                ['slug' => $m['slug']],
                [
                    'display_name' => $m['display_name'],
                    'kind' => $m['kind'],
                    'subtype' => $m['subtype'],
                    'provider' => $m['provider'],
                    'provider_model_id' => $m['provider_model_id'],
                    'cost_credits' => $m['cost_credits'],
                    'cost_basis_micro' => $m['cost_basis_micro'],
                    'capabilities' => json_encode($m['capabilities']),
                    'is_active' => $m['is_active'],
                    'min_plan' => null,
                    'sort_order' => $m['sort_order'],
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('gen_models')
            ->where('provider', 'kie')
            ->delete();
    }
};
