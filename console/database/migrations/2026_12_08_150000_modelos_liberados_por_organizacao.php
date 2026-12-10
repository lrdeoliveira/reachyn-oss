<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lista de modelos LIBERADOS por organização (2026-12-08). NULL = sem restrição (o padrão de todas).
 * Com a lista preenchida, imagem e vídeo ficam limitados aos slugs dela — o caso de origem é a conta
 * de teste de um convidado, que só pode usar o H3 (imagem) e o Grok (vídeo). Ver GenModel::scopeVisivelPara.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->jsonb('allowed_models')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropColumn('allowed_models');
        });
    }
};
