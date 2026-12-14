<?php

use App\Support\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * pilotos + piloto_rodadas — PILOTO AUTOMÁTICO do perfil.
 *
 * `pilotos` guarda a configuração (assunto, cadência, formatos, teto de gasto). Cada vídeo que o
 * piloto conduz é uma linha de `piloto_rodadas`, com o estado em que está e o que já produziu.
 * Migração só de ESTRUTURA (nenhum dado é gravado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pilotos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // Em nome de quem o piloto chama as rotas do estúdio (precisa ser operador).
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('nome', 80);
            $table->string('assunto', 120);
            $table->boolean('ativo')->default(false);
            $table->unsignedTinyInteger('videos_por_semana')->default(3);
            $table->json('formatos');          // ['9:16','16:9']
            $table->json('profile_ids');       // perfis de publicação (profiles.id)
            $table->json('config')->nullable(); // cenas, duração, estilo, motor, voz, redes por formato
            $table->unsignedInteger('teto_semanal')->default(0); // créditos; 0 = sem teto
            $table->string('aviso', 300)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'ativo']);
        });

        Schema::create('piloto_rodadas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('piloto_id')->constrained('pilotos')->cascadeOnDelete();
            $table->string('estado', 30)->default('tema');
            $table->string('tema', 300)->nullable();
            $table->json('roteiro')->nullable(); // beats [{caption, script, image_prompt, ...}]
            $table->json('dados')->nullable();   // peças por formato, pacote, estado anterior
            $table->unsignedTinyInteger('tentativas')->default(0);
            $table->unsignedInteger('gasto')->default(0); // créditos debitados nos passos desta peça
            $table->string('erro', 500)->nullable();
            $table->timestamp('agendada_para')->nullable();
            $table->timestamps();
            $table->index(['piloto_id', 'estado']);
            $table->index(['tenant_id', 'estado']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach (['pilotos', 'piloto_rodadas'] as $t) {
            TenantRls::protect($t);
            if (DB::selectOne("SELECT 1 FROM pg_roles WHERE rolname = 'reachyn_app'")) {
                DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$t} TO reachyn_app");
                DB::statement("GRANT USAGE, SELECT, UPDATE ON SEQUENCE {$t}_id_seq TO reachyn_app");
            }
        }
    }

    public function down(): void
    {
        foreach (['piloto_rodadas', 'pilotos'] as $t) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$t}");
            }
            Schema::dropIfExists($t);
        }
    }
};
