<?php

use App\Support\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revisão 7, seção 6 — fecha o aviso do `reachyn:verify-db-isolation`: seis tabelas tinham
 * `tenant_id` e nenhuma policy, então só o TenantScope (aplicação) as isolava. Classificação:
 *
 *  - projects, scenes, shots → ESCALETA da marca (história, cenas e decupagem). Models com
 *    BelongsToTenant; os controllers filtram por tenant_id.
 *  - elements → catálogo de props/veículos/figurino DA MARCA (mesma mecânica de characters e
 *    scenarios, que já têm policy).
 *  - asset_versions → histórico de imagens/malhas de personagem, cenário e elemento; herda o
 *    tenant do dono (GuardaVersoes) e a API abre só versão da própria marca.
 *  - sinais_de_uso → telemetria de funil por marca (escrita por SinalDeUso::registrar com o
 *    tenant da peça; nenhuma tela ou comando lê a tabela hoje).
 *
 * Nenhuma é da organização nem global, então NÃO há exceção nova no verificador.
 *
 * Fora de requisição nada muda: a policy é FAIL-OPEN (App\Support\TenantRls) — job, comando,
 * operador do /admin e webhook rodam com `app.current_tenant` vazio e enxergam tudo, como já
 * acontece nas outras 19 tabelas. Só um cliente autenticado (setting = marca ativa) passa a ser
 * barrado pelo banco.
 *
 * Aditiva e idempotente (TenantRls::protect = DROP + CREATE da policy). Sem GRANT: as tabelas já
 * existem e o reachyn_app já tem os privilégios; ligar RLS não os altera.
 */
return new class extends Migration
{
    private array $tables = ['projects', 'scenes', 'shots', 'elements', 'asset_versions', 'sinais_de_uso'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($this->tables as $t) {
            if (! DB::selectOne('SELECT to_regclass(?) AS t', ["public.{$t}"])->t) {
                continue;
            }
            TenantRls::protect($t);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($this->tables as $t) {
            if (! DB::selectOne('SELECT to_regclass(?) AS t', ["public.{$t}"])->t) {
                continue;
            }
            DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$t}");
            DB::statement("ALTER TABLE {$t} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$t} DISABLE ROW LEVEL SECURITY");
        }
    }
};
