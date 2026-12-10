<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vídeo → Filme com QUADRO INICIAL e QUADRO FINAL: o clipe gera o movimento entre os dois.
 *
 * Migration de DADOS (sem DDL). Marca `capabilities.last_frame = true` no vid-api-h3 (MiniMax-H3 pela
 * API v2: content com image_url role "first_frame" e "last_frame"; ratio adaptive em i2v). Lido em
 * 2026-12-08: https://platform.minimax.io/docs/api-reference/video-generation-v2-create.md
 *
 * NÃO liga o modelo: o vid-api-h3 segue com `is_active` como estava (desligado). A ativação depende de
 * um clipe de teste real PAGO que o dono vai autorizar — até lá a flag só descreve o que o motor aceita.
 *
 * O Hailuo 2.3 (vid-simples) NÃO aceita último quadro (só o Hailuo-02 aceita, por outro contrato) e por
 * isso fica sem a flag: animar com ele usa só o quadro inicial e a tela avisa.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->marcar(true);
    }

    public function down(): void
    {
        $this->marcar(false);
    }

    private function marcar(bool $liga): void
    {
        $m = DB::table('gen_models')->where('slug', 'vid-api-h3')->first();
        if (! $m) {
            return;
        }
        $caps = json_decode((string) $m->capabilities, true);
        $caps = is_array($caps) ? $caps : [];
        if ($liga) {
            $caps['last_frame'] = true;
        } else {
            unset($caps['last_frame']);
        }
        // Só capabilities: is_active e o resto ficam exatamente como estão.
        DB::table('gen_models')->where('slug', 'vid-api-h3')->update(['capabilities' => json_encode($caps), 'updated_at' => now()]);
    }
};
