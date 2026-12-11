<?php

namespace Database\Seeders;

use App\Models\GenModel;
use Illuminate\Database\Seeder;

/**
 * Modelos que JÁ GERAM hoje (providers de produção: cli-bridge/Higgsfield, MiniMax, Google,
 * ElevenLabs, Magnific) — entram no catálogo `gen_models` ATIVOS e PRECIFICADOS. É a Fase 1 do
 * seletor de modelo: dar escolha real usando o que já roda.
 *
 * ⚠️ Este seeder tem que concordar com as MIGRATIONS de catálogo. Depois da saída do agregador
 * (2026-08-03) ele ficou descrevendo o mundo velho e um `db:seed` religava motores mortos —
 * corrigido em 2026-08-04. Ao mexer numa linha aqui, confira o estado VIVO em produção antes
 * (guideline #4): o catálogo real mora no banco, não neste arquivo.
 *
 * Custos (cost_credits) = custo real do provedor ÷ US$0,005/crédito (ver docs/custos-e-planos.md §9.2).
 * A margem vive no PREÇO de venda do crédito ($0,00833), não aqui. cost_basis_micro = custo upstream
 * real em micro-USD (interno, p/ margem).
 *
 * provider_model_id = a CHAVE que o engine já entende no roteamento atual:
 *  - vídeo Google: veo  (engine roteia pra VeoGoogle)
 *  - imagem: image-01 (MiniMax t2i) | nano-banana-2 (KIE i2i)
 * O console resolve slug -> provider/provider_model_id server-side; o cliente só manda o slug.
 *
 * Idempotente (updateOrCreate por slug). White-label: display_name sem citar o provedor.
 */
class CurrentModelsSeeder extends Seeder
{
    public function run(): void
    {
        $models = [
            // ---------------- VÍDEO ----------------
            [
                'slug' => 'vid-premium', 'display_name' => 'Veo 3.1 (Cinematográfico + Áudio Nativo)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'google', 'provider_model_id' => 'veo',
                'cost_credits' => 60, 'cost_basis_micro' => 300000,
                'capabilities' => ['task_types' => ['Text to Video', 'Image to Video'], 'audio' => true, 'durations' => [8], 'upstream' => 'Google'],
                'is_active' => true, 'min_plan' => null, 'sort_order' => 0,
            ],
            [
                // 🎬 LIP SYNC (talking-head): imagem-retrato + áudio → clipe com a BOCA sincronizada
                // com a fala. Usado no Estúdio de Animação nas cenas com diálogo (no lugar do i2v
                // mudo + áudio colado por cima). Provider KIE (schema: refs_field=image_url +
                // audio_field=audio_url). Validado e2e 2026-07-13 (clipe 4.6s, boca em sincronia).
                // ⚠️ 2026-08-04: era provider 'kie' e is_active=true. A saída do agregador
                // (migration saida_do_agregador_kie) moveu o MESMO OmniHuman 1.5 pro Magnific e
                // deixou DESLIGADO até a MAGNIFIC_API_KEY existir. O seeder ficou descrevendo o
                // mundo velho — rodar `db:seed` religava um motor que ninguém pode chamar, com
                // preço e ativo. Seeder que contradiz migration é uma bomba de relógio.
                'slug' => 'vid-lipsync', 'display_name' => 'OmniHuman 1.5 (Fala Sincronizada · Lip Sync)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'magnific', 'provider_model_id' => 'omni-human-1-5',
                'cost_credits' => 200, 'cost_basis_micro' => 1000000,
                'capabilities' => ['task_types' => ['Lip Sync'], 'upstream' => 'Magnific', 'magnific' => [
                    'image_field' => 'image', 'audio_field' => 'audio',
                ]],
                'is_active' => false, 'min_plan' => null, 'sort_order' => 5,
            ],

            [
                // 🧩 MODO SIMPLES: Hailuo 2.3 DIRETO na conta MiniMax pré-paga — o caminho de vídeo
                // que NÃO depende de saldo do agregador (contingência do 402 de 2026-07-17). i2v
                // (first_frame) e t2v; SEM 1º+último frame nem multi_shots → no Filme cai no modo
                // corrente. Durações reais da API: 6 ou 10s/768P (o engine clampa o 5s do Filme).
                // ⚠️ A conta MiniMax comporta POUCOS vídeos por dia — caminho de contingência/uso
                // leve, não de escala.
                'slug' => 'vid-simples', 'display_name' => 'Hailuo 2.3 API (Contingência)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'minimax', 'provider_model_id' => 'MiniMax-Hailuo-2.3',
                'cost_credits' => 30, 'cost_basis_micro' => 150000, // ~US$0,15 (768P/6s, preço direto)
                'capabilities' => ['task_types' => ['Text to Video', 'Image to Video'], 'durations' => [6, 10], 'upstream' => 'MiniMax'],
                'is_active' => true, 'sort_order' => 20,
            ],

            [
                'slug' => 'vid-mmx-cli', 'display_name' => 'Hailuo 2.3 (Movimento Humano · Físicas)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'cli-bridge', 'provider_model_id' => 'mmx-hailuo',
                'cost_credits' => 30, 'cost_basis_micro' => 0,
                'capabilities' => ['task_types' => ['Text to Video', 'Image to Video'], 'durations' => [5, 6, 10], 'upstream' => 'MiniMax', 'async' => true],
                'is_active' => true, 'sort_order' => 10, 'min_plan' => null,
            ],
            [
                'slug' => 'vid-heygen-video', 'display_name' => 'HeyGen Video 1 (Cena · Fotorrealismo)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'heygen', 'provider_model_id' => 'heygen-video-1',
                // 768p a US$ 0,035/s (tabela oficial, 2026-12-11): 5 s = 35 créditos, 10 s = 70.
                'cost_credits' => 35, 'cost_basis_micro' => 175000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 10],
                    'aspect_ratios' => ['16:9', '9:16'],
                    'resolutions' => ['768p'],
                    'upstream' => 'HeyGen',
                    'refs' => true,
                    'refs_max' => 1,
                    'heygen' => [
                        'qualities' => [['key' => '768p', 'label' => '768p', 'extra' => new \stdClass, 'p5' => 35, 'p10' => 70]],
                        'default_quality' => '768p',
                    ],
                ],
                'is_active' => true, 'sort_order' => 15, 'min_plan' => null,
            ],
            [
                'slug' => 'vid-heygen-avatar', 'display_name' => 'HeyGen Avatar (Apresentador · Lip Sync)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'heygen', 'provider_model_id' => 'heygen-avatar',
                'cost_credits' => 60, 'cost_basis_micro' => 300000,
                'capabilities' => [
                    'task_types' => ['Lip Sync', 'Talking Photo'],
                    'upstream' => 'HeyGen',
                    'refs' => true,
                    'refs_max' => 1,
                ],
                // Substituído pelo Avatar 6 (2026-12-11): fica cadastrado, mas desligado.
                'is_active' => false, 'sort_order' => 6, 'min_plan' => null,
            ],
            // Modelos KIE.ai (Vídeo & Lip Sync)
            [
                'slug' => 'vid-kie-kling-3-pro', 'display_name' => 'Kling 3.0 Pro (Cinema · Multi-Shots & 1080p)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'kie', 'provider_model_id' => 'kling/v3-turbo-text-to-video',
                'cost_credits' => 90, 'cost_basis_micro' => 450000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'], 'durations' => [5, 10], 'aspect_ratios' => ['16:9', '9:16', '1:1'],
                    'upstream' => 'KIE', 'async' => true, 'tail' => true,
                    'kie' => [
                        'model_i2v' => 'kling/v3-turbo-image-to-video', 'aspect_field' => 'aspect_ratio', 'refs_field' => 'image_urls',
                        'refs_single' => false, 'tail' => true, 'duration_field' => 'duration', 'duration_string' => true, 'multi_prompt_field' => 'multi_prompt',
                        'extra' => ['resolution' => '720p'],
                    ],
                ],
                'is_active' => true, 'sort_order' => 1,
            ],
            [
                'slug' => 'vid-kie-kling-26', 'display_name' => 'Kling 2.6 (Movimento Cinemático & Físicas)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'kie', 'provider_model_id' => 'kling-v2-6-pro',
                'cost_credits' => 60, 'cost_basis_micro' => 300000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'], 'durations' => [5, 10], 'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE', 'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio', 'refs_field' => 'image_urls', 'refs_single' => false,
                        'duration_field' => 'duration', 'duration_string' => true,
                    ],
                ],
                'is_active' => true, 'sort_order' => 2,
            ],
            [
                'slug' => 'vid-kie-seedance-2', 'display_name' => 'Seedance 2.0 (Movimento Fluido & Alta Dinâmica)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'kie', 'provider_model_id' => 'bytedance/seedance-2',
                'cost_credits' => 75, 'cost_basis_micro' => 375000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'], 'durations' => [5, 10], 'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE', 'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio', 'refs_field' => 'first_frame_url', 'refs_single' => true,
                        'duration_field' => 'duration', 'duration_string' => false,
                    ],
                ],
                'is_active' => true, 'sort_order' => 3,
            ],
            [
                'slug' => 'vid-kie-seedance-pro', 'display_name' => 'Seedance 1.5 Pro (Equilibrado · Custo-Benefício)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'kie', 'provider_model_id' => 'bytedance/seedance-1.5-pro',
                'cost_credits' => 18, 'cost_basis_micro' => 87500,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'], 'durations' => [5, 10], 'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE', 'async' => true,
                    'kie' => [
                        'aspect_field' => 'aspect_ratio', 'refs_field' => 'first_frame_url', 'refs_single' => true,
                        'duration_field' => 'duration', 'duration_string' => false, 'extra' => ['resolution' => '720p'],
                    ],
                ],
                'is_active' => true, 'sort_order' => 4,
            ],
            [
                'slug' => 'vid-kie-wan-27', 'display_name' => 'Wan 2.7 (Render Fino & Detalhes Suaves)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'kie', 'provider_model_id' => 'wan/2-7-text-to-video',
                'cost_credits' => 80, 'cost_basis_micro' => 400000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'], 'durations' => [5], 'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE', 'async' => true,
                    'kie' => [
                        'model_i2v' => 'wan/2-7-image-to-video', 'aspect_field' => 'aspect_ratio', 'no_aspect_i2v' => true,
                        'refs_field' => 'first_frame_url', 'refs_single' => true, 'duration_field' => 'duration',
                        'duration_string' => false, 'extra' => ['resolution' => '720p'],
                    ],
                ],
                'is_active' => true, 'sort_order' => 5,
            ],
            [
                'slug' => 'vid-kie-hailuo-turbo', 'display_name' => 'Hailuo 2.3 Turbo (Expressão Facial & Físicas KIE)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'kie', 'provider_model_id' => 'minimax/hailuo-02',
                'cost_credits' => 30, 'cost_basis_micro' => 150000,
                'capabilities' => [
                    'task_types' => ['Text to Video', 'Image to Video'], 'durations' => [6], 'aspect_ratios' => ['16:9', '9:16'],
                    'upstream' => 'KIE', 'async' => true,
                    'kie' => [
                        'refs_field' => 'image_url', 'refs_single' => true, 'duration_field' => 'duration',
                        'duration_string' => true, 'extra' => ['resolution' => '768P'],
                    ],
                ],
                'is_active' => true, 'sort_order' => 11,
            ],
            [
                'slug' => 'vid-kie-omnihuman', 'display_name' => 'OmniHuman 1.5 (Apresentador · Lip Sync KIE)', 'kind' => 'video',
                'subtype' => 'image_to_video', 'provider' => 'kie', 'provider_model_id' => 'omnihuman-1-5',
                'cost_credits' => 135, 'cost_basis_micro' => 675000,
                'capabilities' => [
                    'task_types' => ['Lip Sync', 'Talking Photo'], 'upstream' => 'KIE', 'async' => true,
                    'kie' => [
                        'refs_field' => 'image_url', 'refs_single' => true, 'audio_field' => 'audio_url',
                        'extra' => ['output_resolution' => '720'],
                    ],
                ],
                'is_active' => true, 'sort_order' => 7,
            ],

            // ---------------- IMAGEM ----------------
            [
                // ⚠️ DESATIVADO em 2026-07-20: é o MESMO image-01 que o img-cli-mmx roda,
                // só que pela API paga (US$0,0035/img) em vez da CLI de assinatura (custo
                // marginal zero). Mantido no catálogo, e não removido, porque não depende
                // do sidecar: se o bridge cair, reativar aqui devolve t2i na hora.
                'slug' => 'img-padrao', 'display_name' => 'MiniMax API (Contingência)', 'kind' => 'image',
                'subtype' => 'text_to_image', 'provider' => 'minimax', 'provider_model_id' => 'image-01',
                'cost_credits' => 2, 'cost_basis_micro' => 3500, // US$0,0035/img
                'capabilities' => ['task_types' => ['Text to Image'], 'upstream' => 'MiniMax'],
                'is_active' => false, 'sort_order' => 3,
            ],
            [
                // i2i (ancoragem de personagem) — este registro é a COBRANÇA desse i2i.
                'slug' => 'img-referencia', 'display_name' => 'MiniMax Âncora (Referência i2i)', 'kind' => 'image',
                'subtype' => 'image_to_image', 'provider' => 'cli-bridge', 'provider_model_id' => 'mmx',
                'cost_credits' => 2, 'cost_basis_micro' => 0,
                'capabilities' => ['task_types' => ['Image to Image'], 'upstream' => 'MiniMax', 'async' => true, 'refs' => true],
                'is_active' => true, 'sort_order' => 1,
            ],
            [
                'slug' => 'img-google-nano2', 'display_name' => 'Nano Banana 2 (Qualidade Máxima · Fotorrealismo)', 'kind' => 'image',
                'subtype' => 'text_to_image', 'provider' => 'google', 'provider_model_id' => 'gemini-2.5-flash-image',
                'cost_credits' => 4, 'cost_basis_micro' => 20000,
                'capabilities' => ['task_types' => ['Text to Image', 'Image to Image'], 'upstream' => 'Google', 'async' => true, 'refs' => true],
                'is_active' => true, 'sort_order' => 2, 'min_plan' => null,
            ],
            [
                // Motor de imagem via CLI BRIDGE (sidecar opcional no host)
                'slug' => 'img-cli-mmx', 'display_name' => 'MiniMax (Consistência de Personagem)', 'kind' => 'image',
                'subtype' => 'text_to_image', 'provider' => 'cli-bridge', 'provider_model_id' => 'mmx',
                'cost_credits' => 2, 'cost_basis_micro' => 0, // conta de assinatura — custo marginal zero
                'capabilities' => ['task_types' => ['Text to Image'], 'upstream' => 'MiniMax', 'async' => true],
                'is_active' => true, 'sort_order' => 0, 'min_plan' => null,
            ],
            [
                // Segundo motor via CLI BRIDGE — o agente `cursor`
                'slug' => 'img-cli-cursor', 'display_name' => 'Cursor (Rascunho Rápido · Assinatura)', 'kind' => 'image',
                'subtype' => 'text_to_image', 'provider' => 'cli-bridge', 'provider_model_id' => 'cursor',
                'cost_credits' => 2, 'cost_basis_micro' => 0,
                'capabilities' => ['task_types' => ['Text to Image'], 'async' => true],
                'is_active' => true, 'sort_order' => 1, 'min_plan' => null,
            ],
            // Modelos KIE.ai (Imagem & Edição)
            [
                'slug' => 'img-kie-ideogram-2', 'display_name' => 'Ideogram 2.0 (Design Gráfico & Tipografia)', 'kind' => 'image',
                'subtype' => 'text_to_image', 'provider' => 'kie', 'provider_model_id' => 'ideogram/v2',
                'cost_credits' => 7, 'cost_basis_micro' => 35000,
                'capabilities' => [
                    'task_types' => ['Text to Image'], 'upstream' => 'KIE', 'async' => true,
                    'kie' => ['aspect_field' => 'aspect_ratio', 'extra' => ['style_type' => 'DESIGN']],
                ],
                'is_active' => true, 'sort_order' => 4,
            ],
            [
                'slug' => 'img-kie-flux-pro', 'display_name' => 'FLUX 1.1 Pro (Fotorrealismo Ultra & Detalhes)', 'kind' => 'image',
                'subtype' => 'text_to_image', 'provider' => 'kie', 'provider_model_id' => 'black-forest-labs/flux-1.1-pro',
                'cost_credits' => 8, 'cost_basis_micro' => 40000,
                'capabilities' => [
                    'task_types' => ['Text to Image'], 'upstream' => 'KIE', 'async' => true,
                    'kie' => ['aspect_field' => 'aspect_ratio'],
                ],
                'is_active' => true, 'sort_order' => 5,
            ],
            [
                'slug' => 'img-kie-imagen-3', 'display_name' => 'Imagen 3.0 (Iluminação Rica & Composição)', 'kind' => 'image',
                'subtype' => 'text_to_image', 'provider' => 'kie', 'provider_model_id' => 'google/imagen-3',
                'cost_credits' => 8, 'cost_basis_micro' => 40000,
                'capabilities' => [
                    'task_types' => ['Text to Image'], 'upstream' => 'KIE', 'async' => true,
                    'kie' => ['aspect_field' => 'aspect_ratio'],
                ],
                'is_active' => true, 'sort_order' => 6,
            ],
            [
                'slug' => 'edit-kie-upscale', 'display_name' => 'Topaz 4K HDR (Restauração e Super-Resolução)', 'kind' => 'image',
                'subtype' => 'image_to_image', 'provider' => 'kie', 'provider_model_id' => 'topaz/image-upscale',
                'cost_credits' => 20, 'cost_basis_micro' => 100000,
                'capabilities' => [
                    'task_types' => ['Image Upscale'], 'upstream' => 'KIE', 'async' => true,
                    'kie' => ['image_field' => 'image', 'extra' => ['upscale_factor' => 2]],
                ],
                'is_active' => true, 'sort_order' => 8,
            ],
            [
                'slug' => 'edit-kie-remove-bg', 'display_name' => 'Remove Background Ultra (Recorte & Transparência KIE)', 'kind' => 'image',
                'subtype' => 'image_to_image', 'provider' => 'kie', 'provider_model_id' => 'bria/remove-background',
                'cost_credits' => 4, 'cost_basis_micro' => 20000,
                'capabilities' => [
                    'task_types' => ['Remove Background'], 'upstream' => 'KIE', 'async' => true,
                    'kie' => ['image_field' => 'image'],
                ],
                'is_active' => true, 'sort_order' => 9,
            ],
            // ---------------- ÁUDIO ----------------
            [
                'slug' => 'audio-narracao', 'display_name' => 'ElevenLabs (Voz HD · Emoção)', 'kind' => 'audio',
                'subtype' => 'text_to_speech', 'provider' => 'elevenlabs', 'provider_model_id' => 'eleven_multilingual_v2',
                'cost_credits' => 1, 'cost_basis_micro' => 30000, // ~US$0,03/narração de cena
                'capabilities' => ['task_types' => ['Text to Speech'], 'elevenlabs' => [
                    'qualities' => [
                        ['key' => 'padrao', 'label' => 'Padrão', 'p' => 1, 'extra' => ['output_format' => 'mp3_44100_128']],
                        ['key' => 'hd', 'label' => 'HD (192k)', 'p' => 2, 'extra' => ['output_format' => 'mp3_44100_192']],
                    ],
                    'default_quality' => 'padrao',
                ]],
                'is_active' => true, 'sort_order' => 0,
            ],
            [
                'slug' => 'audio-mmx-tts', 'display_name' => 'MiniMax TTS (Voz Rápida · Assinatura)', 'kind' => 'audio',
                'subtype' => 'text_to_speech', 'provider' => 'cli-bridge', 'provider_model_id' => 'mmx-tts',
                'cost_credits' => 1, 'cost_basis_micro' => 0,
                'capabilities' => ['task_types' => ['Text to Speech'], 'upstream' => 'MiniMax',
                    'max_chars' => 10000],
                'is_active' => true, 'min_plan' => null, 'sort_order' => 1,
            ],

            // ---------------- TEXTO ----------------
            [
                'slug' => 'txt-google-flash', 'display_name' => 'Gemini 3.8 Flash (Roteiro e Pesquisa Profunda)', 'kind' => 'text',
                'subtype' => 'chat', 'provider' => 'google', 'provider_model_id' => 'gemini-3.8-flash',
                'cost_credits' => 1, 'cost_basis_micro' => 1000,
                'capabilities' => ['task_types' => ['Text Generation'], 'upstream' => 'Google'],
                'is_active' => true, 'min_plan' => null, 'sort_order' => 0,
            ],
            [
                'slug' => 'txt-cursor', 'display_name' => 'Cursor Agent (Criação de Conteúdo · Roteiro)', 'kind' => 'text',
                'subtype' => 'chat', 'provider' => 'cli-bridge', 'provider_model_id' => 'cursor',
                'cost_credits' => 2, 'cost_basis_micro' => 0,
                'capabilities' => ['task_types' => ['Text Generation'], 'upstream' => 'Cursor'],
                'is_active' => true, 'min_plan' => null, 'sort_order' => 1,
            ],
            [
                'slug' => 'txt-rapido', 'display_name' => 'MiniMax (Texto Rápido · Síntese)', 'kind' => 'text',
                'subtype' => 'chat', 'provider' => 'cli-bridge', 'provider_model_id' => 'mmx',
                'cost_credits' => 1, 'cost_basis_micro' => 0,
                'capabilities' => ['task_types' => ['Text Generation'], 'upstream' => 'MiniMax'],
                'is_active' => true, 'min_plan' => null, 'sort_order' => 2,
            ],
        ];

        // Não-destrutivo: identidade/roteamento sempre atualizados (seeder = fonte), mas a CALIBRAÇÃO
        // do operador (cost_credits, is_active, sort_order) só no 1º insert — re-seed não sobrescreve
        // o preço/ativo ajustado no Filament.
        foreach ($models as $m) {
            $gm = GenModel::firstOrNew(['slug' => $m['slug']]);
            $gm->fill([
                'display_name' => $m['display_name'],
                'kind' => $m['kind'],
                'subtype' => $m['subtype'],
                'provider' => $m['provider'],
                'provider_model_id' => $m['provider_model_id'],
                'capabilities' => $m['capabilities'],
                'min_plan' => $m['min_plan'] ?? null,
            ]);
            if (! $gm->exists) {
                $gm->cost_credits = $m['cost_credits'];
                $gm->cost_basis_micro = $m['cost_basis_micro'];
                $gm->is_active = $m['is_active'];
                $gm->sort_order = $m['sort_order'];
            }
            $gm->save();
        }
    }
}
