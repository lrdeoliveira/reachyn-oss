<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Várias contas Zernio do operador (2026-12-01).
 *
 * O Zernio cobra por rede conectada, mas as 2 primeiras redes de CADA conta são grátis. Com N contas
 * o operador tem 2×N redes sem custo (4 contas = 8 redes). Cada linha aqui é uma conta Zernio:
 *   - `free_slots`: quantas redes grátis ela tem (2 hoje);
 *   - `is_active`: false = não recebe perfil NOVO, mas continua servindo os perfis que já estão nela;
 *   - `is_primary`: a conta PAGA, para onde vai o perfil novo quando todas as vagas grátis lotaram.
 *
 * `profiles.zernio_key_id` prende o perfil à conta em que ele foi criado: um profile do Zernio só
 * existe dentro de UMA conta, então toda chamada daquele perfil (OAuth, listar, publicar, comentar)
 * tem de usar a chave dela. NULL = a chave original (provider_keys → ZERNIO_API_KEY), como antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zernio_keys', function (Blueprint $table) {
            $table->id();
            $table->string('label');
            $table->text('api_key');                         // cifrada (cast encrypted no model)
            $table->unsignedSmallInteger('free_slots')->default(2);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->foreignId('zernio_key_id')->nullable()->after('zernio_profile_id')
                ->constrained('zernio_keys')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('zernio_key_id');
        });
        Schema::dropIfExists('zernio_keys');
    }
};
