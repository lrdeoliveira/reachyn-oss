<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo de IMAGEM só com os melhores modelos e os lançamentos recentes (2026-12-11, decisão
 * do dono: "o Higgsfield somente para vídeo, e imagens melhores modelos e últimos
 * lançamentos"; na pergunta seguinte ele escolheu manter na Higgsfield só as imagens de ponta).
 *
 * Ficam: Nano Banana 3 (padrão) e Pro; assinaturas (Antigravity, Grok); Higgsfield Grok Imagine
 * Image 2, Ideogram 4 e Recraft 4.1 Pro; locais FLUX 3 Klein, Qwen 2.1, H3, Z-Image, ícones de
 * jogo, "copiar composição", SeedVR2 e rosto/mãos. O img-referencia (âncora de personagem) fica:
 * é usado por dentro (personagens, filme, animação) e só o operador o vê.
 *
 * Só desliga (is_active=false); nenhuma linha é apagada. Desfazer = down().
 */
return new class extends Migration
{
    private const DESLIGA = [
        // Higgsfield: ficam só Grok Image 2, Ideogram 4 e Recraft 4.1 Pro
        'img-higgsfield-soul-2', 'img-higgsfield-soul-cinema', 'img-higgsfield-z-image',
        'img-higgsfield-recraft-41', 'img-higgsfield-recraft-41-utility', 'img-higgsfield-qwen-3',
        // Google: gerações anteriores ao Nano Banana 3
        'img-google-nano2', 'img-google-nb2', 'img-google-nb21', 'img-google-nb2-lite',
    ];

    public function up(): void
    {
        DB::table('gen_models')->whereIn('slug', self::DESLIGA)->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', self::DESLIGA)->update(['is_active' => true, 'updated_at' => now()]);
    }
};
