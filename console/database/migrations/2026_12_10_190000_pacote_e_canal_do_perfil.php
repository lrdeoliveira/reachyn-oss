<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 📦 Pacote de publicação (drafts.pacote) + 📺 arquivo do canal por perfil (profiles.canal).
 *
 * SÓ ESTRUTURA: duas colunas json anuláveis, sem dado novo. Rascunho sem `pacote` monta o pacote
 * na hora a partir do que já tem (roteiro, títulos, mídia); perfil sem `canal` usa os padrões de
 * App\Support\CanalDoPerfil (12h e 19h, 12 s por fonte). Por isso não há backfill.
 *
 * profiles já tem RLS (TenantRls) desde a criação; coluna nova herda a policy da tabela.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drafts', function (Blueprint $t) {
            $t->json('pacote')->nullable();
        });
        Schema::table('profiles', function (Blueprint $t) {
            $t->json('canal')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('drafts', function (Blueprint $t) {
            $t->dropColumn('pacote');
        });
        Schema::table('profiles', function (Blueprint $t) {
            $t->dropColumn('canal');
        });
    }
};
