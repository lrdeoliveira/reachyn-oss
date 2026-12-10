<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 📈 Sinais de uso (plano Physia, fase 0, 2026-12-10). Em 14 dias saíram 72 rascunhos e 1
 * publicação; sem registro não dá para saber onde o rascunho para. Cada linha é um evento do
 * funil (roteiro gerado, texto gerado, texto editado, publicado) com detalhes em `dados`.
 * Decisão do dono: a medição começa com as publicações novas, sem reconstruir o passado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sinais_de_uso', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->index();
            $t->unsignedBigInteger('draft_id')->nullable()->index();
            $t->string('evento', 40)->index();
            $t->jsonb('dados')->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sinais_de_uso');
    }
};
