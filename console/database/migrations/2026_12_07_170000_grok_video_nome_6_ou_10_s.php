<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O clipe do Grok sai com 6 ou 10 s: o engine só aceita essas duas durações, então o pedido
 * de 5 s volta com 6. Medido em produção em 2026-12-07 (rascunhos 523 = 6 s, 526 = 10 s).
 * O nome passa a dizer o que o cliente recebe.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('gen_models')->where('slug', 'vid-grok')
            ->update(['display_name' => 'Grok Imagine Vídeo (Com Som · 6 ou 10 s)']);
    }

    public function down(): void
    {
        DB::table('gen_models')->where('slug', 'vid-grok')
            ->update(['display_name' => 'Grok Imagine Vídeo (Com Som · 5 ou 10 s)']);
    }
};
