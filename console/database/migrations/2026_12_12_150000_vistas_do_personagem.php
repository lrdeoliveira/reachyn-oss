<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vistas soltas do turnaround do personagem (frente, perfil, costas…), uma URL por ângulo.
 *
 * As vistas já eram geradas uma a uma para montar a prancha de ângulos, mas só a prancha
 * montada era guardada. A cena de costas recebia só a foto de frente e o gerador inventava as
 * costas. Com as vistas guardadas, a cena leva a vista do ângulo que ela pede (2026-12-12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $t) {
            $t->jsonb('views')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('characters', function (Blueprint $t) {
            $t->dropColumn('views');
        });
    }
};
