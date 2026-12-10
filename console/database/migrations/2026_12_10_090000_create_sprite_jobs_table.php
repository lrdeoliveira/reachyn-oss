<?php

use App\Support\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * sprite_jobs — DONO de cada job do motor hospedado de sprites (auditoria de 2026-12-10).
 *
 * O motor usa UMA chave para todas as marcas e não conhece tenant: sem este registro, qualquer
 * usuário logado listava e baixava os jobs de todas as marcas pelo proxy /api/sprite/jobs*.
 * Aqui fica só "este job é desta marca"; o conteúdo do job continua no motor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sprite_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('job_id', 64)->unique();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        if (! DB::selectOne('SELECT to_regclass(?) AS t', ['public.sprite_jobs'])->t) {
            return;
        }
        TenantRls::protect('sprite_jobs');
        if (DB::selectOne("SELECT 1 FROM pg_roles WHERE rolname = 'reachyn_app'")) {
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON sprite_jobs TO reachyn_app');
            DB::statement('GRANT USAGE, SELECT, UPDATE ON SEQUENCE sprite_jobs_id_seq TO reachyn_app');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP POLICY IF EXISTS tenant_isolation ON sprite_jobs');
        }
        Schema::dropIfExists('sprite_jobs');
    }
};
