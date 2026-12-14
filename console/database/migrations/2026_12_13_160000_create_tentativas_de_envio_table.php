<?php

use App\Support\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * tentativas_de_envio — histórico dos identificadores de tentativa do "Publicar agora"
 * (revisão 5, 2026-12-13). O attempt_id vivia só em drafts.publish, que o agendamento sobrescreve:
 * falha → agendar outro dia → reenvio antigo com o mesmo id era aceito, apagava o agendamento e
 * disparava outro job. Aqui o id fica gravado de vez, único por rascunho, e o submit o insere na
 * mesma transação que marca 'running'. Migração só de ESTRUTURA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tentativas_de_envio', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('draft_id');
            $table->string('attempt_id', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['draft_id', 'attempt_id']);
            $table->index(['tenant_id', 'created_at']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        TenantRls::protect('tentativas_de_envio');
        if (DB::selectOne("SELECT 1 FROM pg_roles WHERE rolname = 'reachyn_app'")) {
            DB::statement('GRANT SELECT, INSERT ON tentativas_de_envio TO reachyn_app');
            DB::statement('GRANT USAGE, SELECT, UPDATE ON SEQUENCE tentativas_de_envio_id_seq TO reachyn_app');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP POLICY IF EXISTS tenant_isolation ON tentativas_de_envio');
        }
        Schema::dropIfExists('tentativas_de_envio');
    }
};
