<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migration para desativação definitiva da Higgsfield e alinhamento de Google (Gemini) e MMX.
 *
 * 1. Desativa (is_active = false) todos os modelos da Higgsfield (slugs hf-*, provider_model_id higgsfield%, etc.)
 * 2. Atualiza 'img-referencia' para usar o adapter 'mmx' via cli-bridge (consistência de personagem via --subject-ref)
 * 3. Garante e ativa os novos modelos:
 *    - 'img-google-nano2' (gemini-2.5-flash-image / Nano Banana)
 *    - 'vid-mmx-cli' (MiniMax-Hailuo-2.3 via cli-bridge)
 *    - 'audio-mmx-tts' (MiniMax speech-2.8-hd via cli-bridge)
 */
return new class extends Migration
{
    public function up(): void
    {
        $agora = now();

        // 1. Desativa todos os modelos Higgsfield
        DB::table('gen_models')
            ->where(function ($q) {
                $q->where('provider_model_id', 'like', 'higgsfield%')
                    ->orWhere('slug', 'like', 'hf-%')
                    ->orWhereIn('slug', [
                        'img-higgsfield-nano2',
                        'img-higgsfield-soul',
                        'vid-higgsfield-cinema',
                        'audio-higgsfield-tts',
                    ]);
            })
            ->update([
                'is_active' => false,
                'updated_at' => $agora,
            ]);

        // 2. Atualiza img-referencia para mmx
        DB::table('gen_models')
            ->where('slug', 'img-referencia')
            ->update([
                'provider' => 'cli-bridge',
                'provider_model_id' => 'mmx',
                'capabilities' => json_encode([
                    'task_types' => ['Image to Image'],
                    'upstream' => 'MiniMax',
                    'async' => true,
                    'refs' => true,
                ]),
                'is_active' => true,
                'updated_at' => $agora,
            ]);

        // 3. Cadastra/ativa img-google-nano2 (gemini-2.5-flash-image)
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'img-google-nano2'],
            [
                'display_name' => 'Nano Banana (Google)',
                'kind' => 'image',
                'subtype' => 'text_to_image',
                'provider' => 'google',
                'provider_model_id' => 'gemini-2.5-flash-image',
                'cost_credits' => 4,
                'cost_basis_micro' => 20000,
                'capabilities' => json_encode([
                    'task_types' => ['Text to Image', 'Image to Image'],
                    'upstream' => 'Google',
                    'async' => true,
                    'refs' => true,
                ]),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 2,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );

        // 4. Cadastra/ativa vid-mmx-cli (MiniMax Hailuo 2.3 via cli-bridge)
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'vid-mmx-cli'],
            [
                'display_name' => 'Hailuo 2.3 (Assinatura)',
                'kind' => 'video',
                'subtype' => 'image_to_video',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'mmx-hailuo',
                'cost_credits' => 30,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode([
                    'task_types' => ['Text to Video', 'Image to Video'],
                    'durations' => [5, 6, 10],
                    'upstream' => 'MiniMax',
                    'async' => true,
                ]),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 8,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );

        // 5. Cadastra/ativa audio-mmx-tts (MiniMax speech via cli-bridge)
        DB::table('gen_models')->updateOrInsert(
            ['slug' => 'audio-mmx-tts'],
            [
                'display_name' => 'Narração MMX (Assinatura)',
                'kind' => 'audio',
                'subtype' => 'text_to_speech',
                'provider' => 'cli-bridge',
                'provider_model_id' => 'mmx-tts',
                'cost_credits' => 1,
                'cost_basis_micro' => 0,
                'capabilities' => json_encode([
                    'task_types' => ['Text to Speech'],
                    'upstream' => 'MiniMax',
                    'max_chars' => 10000,
                ]),
                'is_active' => true,
                'min_plan' => null,
                'sort_order' => 2,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]
        );
    }

    public function down(): void
    {
        // Reversão
        DB::table('gen_models')
            ->whereIn('slug', ['img-google-nano2', 'vid-mmx-cli', 'audio-mmx-tts'])
            ->delete();

        DB::table('gen_models')
            ->where('slug', 'img-referencia')
            ->update([
                'provider' => 'cli-bridge',
                'provider_model_id' => 'higgsfield',
                'capabilities' => json_encode([
                    'task_types' => ['Image to Image'],
                    'upstream' => 'Higgsfield',
                    'async' => true,
                    'refs' => true,
                ]),
            ]);
    }
};
