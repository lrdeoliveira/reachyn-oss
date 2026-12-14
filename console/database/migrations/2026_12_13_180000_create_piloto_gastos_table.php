<?php

use App\Support\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * piloto_gastos — gasto do piloto por OPERAÇÃO (revisão 7, achado A3). Cada lançamento do extrato
 * de créditos que uma etapa do piloto causou vira uma linha aqui, ligada à rodada, ao formato e à
 * etapa. `valor` é o custo em créditos (positivo = gasto, negativo = estorno) e, em conta isenta,
 * o custo teórico (meta.would_be do extrato). O teto semanal soma esta tabela pela data da
 * operação. Migração só de ESTRUTURA (aditiva): rodadas antigas continuam valendo pela coluna
 * piloto_rodadas.gasto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('piloto_gastos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('piloto_id');
            $table->unsignedBigInteger('rodada_id')->nullable();
            $table->string('formato', 16)->nullable();
            $table->string('etapa', 32);
            $table->unsignedBigInteger('credit_transaction_id')->nullable()->unique();
            $table->unsignedBigInteger('estorna_id')->nullable()->index();
            $table->string('tipo_geracao', 32)->nullable();
            $table->bigInteger('valor');
            $table->boolean('teorico')->default(false);
            $table->timestamp('ocorrido_em');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['piloto_id', 'ocorrido_em']);
            $table->index('rodada_id');
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        TenantRls::protect('piloto_gastos');
        if (DB::selectOne("SELECT 1 FROM pg_roles WHERE rolname = 'reachyn_app'")) {
            DB::statement('GRANT SELECT, INSERT ON piloto_gastos TO reachyn_app');
            DB::statement('GRANT USAGE, SELECT, UPDATE ON SEQUENCE piloto_gastos_id_seq TO reachyn_app');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP POLICY IF EXISTS tenant_isolation ON piloto_gastos');
        }
        Schema::dropIfExists('piloto_gastos');
    }
};
