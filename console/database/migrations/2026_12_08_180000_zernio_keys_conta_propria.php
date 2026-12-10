<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CONTA ZERNIO PRÓPRIA DO CLIENTE (2026-12-08). As contas do operador lotaram (2 redes grátis por
 * conta) e os termos do Zernio proíbem contornar limites. O cliente passa a autorizar a conta dele
 * (OAuth 2.1 + PKCE) e as redes dele usam as 2 vagas grátis DELE.
 *
 * A linha continua em zernio_keys (o resto do código já resolve a chave por conta), com:
 *  - organization_id: dona da conta. Nulo = conta do operador (pool). Preenchido = só essa org usa.
 *    Sem FK de propósito: a exclusão de conta (LGPD) apaga a org e não pode travar aqui.
 *  - api_key: o access token (1 h); refresh_token: renova (30 dias, gira a cada uso).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zernio_keys', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->nullable()->after('id')->index();
            $table->text('refresh_token')->nullable()->after('api_key');
            $table->timestamp('token_expires_at')->nullable()->after('refresh_token');
            $table->string('workspace_id')->nullable()->after('token_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('zernio_keys', function (Blueprint $table) {
            $table->dropColumn(['organization_id', 'refresh_token', 'token_expires_at', 'workspace_id']);
        });
    }
};
