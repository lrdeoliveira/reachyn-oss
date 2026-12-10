<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🧹 Limpar a esteira = ARQUIVAR, nunca apagar. A Galeria lê a mídia de dentro do rascunho:
 * apagar o rascunho levaria junto as fotos e os vídeos. Arquivado só sai da lista da esteira e
 * volta quando o usuário pedir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drafts', function (Blueprint $t) {
            $t->timestamp('arquivado_em')->nullable();
            $t->index(['tenant_id', 'arquivado_em']);
        });
    }

    public function down(): void
    {
        Schema::table('drafts', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'arquivado_em']);
            $t->dropColumn('arquivado_em');
        });
    }
};
