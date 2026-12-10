<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Velocidade da narração por FORMATO, ajustável por perfil (live do Antares, 2026-12-10: short
 * mais rápido que vídeo longo). NULL = padrão da configuração (config/narracao.php).
 * Migração só de ESTRUTURA (colunas novas, nulas; nenhum dado é gravado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->decimal('narracao_vel_curto', 3, 2)->nullable();
            $table->decimal('narracao_vel_longo', 3, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['narracao_vel_curto', 'narracao_vel_longo']);
        });
    }
};
