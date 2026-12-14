<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Elenco pronto (2026-12-12): personagens do PRÓPRIO Reachyn, já com imagem-base, que qualquer
 * cliente copia para a conta com um clique. Catálogo GLOBAL (sem tenant). As imagens são geradas
 * uma vez por nós (`php artisan elenco:gerar`) — a cópia para o cliente não gasta crédito.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('elenco_pronto', function (Blueprint $t) {
            $t->id();
            $t->string('chave', 40)->unique();
            $t->string('nome', 80);
            $t->string('papel', 120);          // uma linha do que ele faz bem (aparece no cartão)
            $t->text('descricao');             // vira a description do personagem copiado
            $t->string('estilo', 40);
            $t->string('base_url', 2000)->nullable();
            $t->unsignedSmallInteger('ordem')->default(0);
            $t->boolean('ativo')->default(true);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('elenco_pronto');
    }
};
