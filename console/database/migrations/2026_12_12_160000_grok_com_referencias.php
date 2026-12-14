<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Grok pelo bridge passa a usar o que as ferramentas dele já aceitavam (2026-12-12):
 *  - img-grok: até 4 imagens de referência (base de personagem a partir de várias fotos; i2i).
 *  - vid-grok: clipe direto de até 6 referências, sem quadro inicial (`ref_video`), e quadro final.
 * Antes o bridge mandava só 1 referência na imagem e só o quadro inicial no vídeo.
 * EXIGE o bridge com reference_urls/last_frame_url (mesmo commit) no ar ANTES.
 */
return new class extends Migration
{
    private const NOVO = [
        'img-grok' => ['refs' => true, 'refs_max' => 4, 'task_types' => ['Text to Image', 'Image to Image']],
        'vid-grok' => ['refs' => true, 'refs_max' => 6, 'ref_video' => true, 'last_frame' => true,
            'task_types' => ['Text to Video', 'Image to Video', 'Reference to Video']],
    ];

    private const ANTES = [
        'img-grok' => ['task_types' => ['Text to Image']],
        'vid-grok' => ['task_types' => ['Text to Video', 'Image to Video']],
    ];

    public function up(): void
    {
        foreach (self::NOVO as $slug => $caps) {
            $this->mescla($slug, $caps, []);
        }
    }

    public function down(): void
    {
        foreach (self::ANTES as $slug => $caps) {
            $this->mescla($slug, $caps, ['refs', 'refs_max', 'ref_video', 'last_frame']);
        }
    }

    private function mescla(string $slug, array $caps, array $tirar): void
    {
        $row = DB::table('gen_models')->where('slug', $slug)->first();
        if (! $row) {
            return;
        }
        $atual = json_decode((string) $row->capabilities, true) ?: [];
        foreach ($tirar as $k) {
            unset($atual[$k]);
        }
        DB::table('gen_models')->where('slug', $slug)->update([
            'capabilities' => json_encode(array_merge($atual, $caps)),
            'updated_at' => now(),
        ]);
    }
};
