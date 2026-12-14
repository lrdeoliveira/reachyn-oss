<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * piloto_rodadas.historico — linha do tempo da peça (melhoria 1 da revisão de 2026-12-13): cada
 * troca de etapa, erro, gasto, decisão do dono e mudança na Agenda, com data. Coluna própria (e
 * não dentro de `dados`) porque vários passos reescrevem `dados` inteiro. Só ESTRUTURA: rodadas
 * antigas começam com histórico vazio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('piloto_rodadas', function (Blueprint $table) {
            $table->json('historico')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('piloto_rodadas', function (Blueprint $table) {
            $table->dropColumn('historico');
        });
    }
};
