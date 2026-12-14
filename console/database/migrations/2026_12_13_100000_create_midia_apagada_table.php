<?php

use App\Support\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * midia_apagada — LIXEIRA DA GALERIA (2026-12-13). Apagar um item na Galeria tirava o registro e o
 * arquivo na hora; em 2026-12-12 cinco filmes prontos se perderam assim. Agora o item sai do
 * rascunho e vem para cá, com o arquivo intacto, por 30 dias. Migração só de ESTRUTURA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('midia_apagada', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('draft_id')->nullable(); // de onde saiu (o rascunho pode sumir depois)
            $table->string('keyword', 200)->nullable();          // nome do rascunho na hora, para a tela
            $table->json('item');                                // o item de mídia inteiro, como estava
            $table->timestamp('apagado_em');
            $table->timestamps();
            $table->index(['tenant_id', 'apagado_em']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        TenantRls::protect('midia_apagada');
        if (DB::selectOne("SELECT 1 FROM pg_roles WHERE rolname = 'reachyn_app'")) {
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON midia_apagada TO reachyn_app');
            DB::statement('GRANT USAGE, SELECT, UPDATE ON SEQUENCE midia_apagada_id_seq TO reachyn_app');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP POLICY IF EXISTS tenant_isolation ON midia_apagada');
        }
        Schema::dropIfExists('midia_apagada');
    }
};
