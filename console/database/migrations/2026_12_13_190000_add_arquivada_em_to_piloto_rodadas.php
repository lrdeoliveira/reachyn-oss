<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * piloto_rodadas.arquivada_em — botão "Limpar peças" do Piloto Automático. Arquivar NÃO apaga:
 * a peça some da lista e dos contadores da tela, mas continua no banco, então o tema já feito
 * segue contando (não se repete) e o gasto da semana não encolhe. Migration aditiva: só uma
 * coluna anulável e um índice; nenhuma linha existente muda (todas começam como não arquivadas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('piloto_rodadas', function (Blueprint $table) {
            $table->timestamp('arquivada_em')->nullable();
            $table->index(['piloto_id', 'arquivada_em'], 'piloto_rodadas_piloto_arquivada_idx');
        });
    }

    public function down(): void
    {
        Schema::table('piloto_rodadas', function (Blueprint $table) {
            $table->dropIndex('piloto_rodadas_piloto_arquivada_idx');
            $table->dropColumn('arquivada_em');
        });
    }
};
