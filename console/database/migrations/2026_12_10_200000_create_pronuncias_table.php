<?php

use App\Support\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * pronuncias — DICIONÁRIO DE PRONÚNCIA do canal (live do Antares, 2026-12-10).
 *
 * "palavra escrita → como falar". Vale para a marca inteira (profile_id NULL) ou só para um perfil
 * de publicação; a entrada do perfil vence a da marca. Só o texto que vai para a VOZ recebe a
 * troca: legenda e post seguem com a grafia original (ver App\Support\TextoFalado).
 * Migração só de ESTRUTURA (nenhum dado é gravado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pronuncias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('profile_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('palavra', 80);
            $table->string('fala', 160);
            $table->timestamps();
            $table->index(['tenant_id', 'profile_id']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        // Uma palavra por escopo, sem diferenciar maiúscula (NULL de profile_id = escopo da marca).
        DB::statement('CREATE UNIQUE INDEX pronuncias_escopo_palavra ON pronuncias (tenant_id, COALESCE(profile_id, 0), lower(palavra))');
        TenantRls::protect('pronuncias');
        if (DB::selectOne("SELECT 1 FROM pg_roles WHERE rolname = 'reachyn_app'")) {
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON pronuncias TO reachyn_app');
            DB::statement('GRANT USAGE, SELECT, UPDATE ON SEQUENCE pronuncias_id_seq TO reachyn_app');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP POLICY IF EXISTS tenant_isolation ON pronuncias');
        }
        Schema::dropIfExists('pronuncias');
    }
};
