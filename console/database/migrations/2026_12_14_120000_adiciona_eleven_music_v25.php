<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Eleven Music v2.5 como opção de música com a letra do cliente (autorizado pelo dono em
 * 2026-12-14). Aditiva: só insere o modelo. O padrão continua o Lyria 3 Pro, e o `min_plan` fica
 * vazio (todos os planos), igual ao dele. Preço no mesmo nível do Lyria: 1 crédito.
 *
 * A `music_v1` do provedor sai em 31/01/2027: o id aqui é o da v2.5 e o engine nunca usa outro.
 */
return new class extends Migration
{
    private const SLUG = 'audio-eleven-music-25';

    public function up(): void
    {
        DB::table('gen_models')->updateOrInsert(['slug' => self::SLUG], [
            'display_name' => 'Eleven Music v2.5', 'kind' => 'audio', 'subtype' => 'music',
            'provider' => 'elevenlabs', 'provider_model_id' => 'music_v2_5',
            'cost_credits' => 1, 'is_active' => true, 'sort_order' => 15,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('gen_models')->where('slug', self::SLUG)->delete();
    }
};
