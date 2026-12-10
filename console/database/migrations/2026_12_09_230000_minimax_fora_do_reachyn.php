<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O MiniMax sai do Reachyn (decisão do dono, 2026-12-09): a cota daquela conta é uma só para
 * texto, imagem e leitura de imagem; o Reachyn a esvaziava e outro produto parava. A conta fica só
 * para outro produto. O engine deixou de receber a chave e de chamar os adapters `mmx*` da ponte.
 *
 * Catálogo:
 *  - desliga os modelos que rodavam naquela conta;
 *  - `img-referencia` (a âncora de personagem que o código usa em todo lugar) passa a apontar para
 *    o gerador de imagem do Google, que aceita referência — o slug fica, o motor muda;
 *  - liga `img-google-nano2` (imagem padrão). O texto pelo Google fica só como RESERVA no engine:
 *    `txt-google-flash` segue desligado no seletor (saiu em 2026-12-05 por voltar vazio às vezes).
 */
return new class extends Migration
{
    private const DESLIGAR = [
        'txt-rapido', 'img-api-h3', 'img-api-h3-rapido', 'img-api-h3-ref', 'img-mmx-h3',
        'vid-mmx-cli', 'vid-simples', 'audio-mmx-tts',
    ];

    public function up(): void
    {
        DB::table('gen_models')->whereIn('slug', self::DESLIGAR)->update(['is_active' => false, 'updated_at' => now()]);

        DB::table('gen_models')->where('slug', 'img-referencia')->update([
            'display_name' => 'Âncora de personagem (Referência i2i)',
            'provider' => 'google',
            'provider_model_id' => 'gemini-2.5-flash-image',
            'capabilities' => json_encode(['refs' => true, 'async' => true, 'upstream' => 'Google', 'task_types' => ['Image to Image']]),
            'is_active' => true,
            'updated_at' => now(),
        ]);

        DB::table('gen_models')->where('slug', 'img-google-nano2')->update([
            'display_name' => 'Nano Banana (Imagem padrão · aceita referência)',
            'is_active' => true,
            'is_unstable' => false,
            'sort_order' => 0,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', self::DESLIGAR)->update(['is_active' => true, 'updated_at' => now()]);

        DB::table('gen_models')->where('slug', 'img-referencia')->update([
            'display_name' => 'MiniMax Âncora (Referência i2i)',
            'provider' => 'cli-bridge',
            'provider_model_id' => 'mmx',
            'capabilities' => json_encode(['refs' => true, 'async' => true, 'upstream' => 'MiniMax', 'task_types' => ['Image to Image']]),
            'updated_at' => now(),
        ]);

        DB::table('gen_models')->where('slug', 'img-google-nano2')->update(['is_active' => false, 'updated_at' => now()]);
    }
};
