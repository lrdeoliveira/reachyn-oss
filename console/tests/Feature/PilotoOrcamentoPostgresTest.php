<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Piloto;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Support\Piloto\Estados;
use App\Support\Piloto\OrcamentoDoPiloto;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revisão 8 (B5/B6): o orçamento do Piloto no PostgreSQL de verdade (consulta por `meta->estorna_debito`
 * em jsonb) e com o papel da aplicação, que em `piloto_gastos` só tem SELECT e INSERT (nunca UPDATE
 * nem DELETE) e em `credit_transactions` só lê. Roda só no banco descartável de CI com PostgreSQL.
 */
class PilotoOrcamentoPostgresTest extends TestCase
{
    private const ROLE = 'reachyn_orc_teste';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || getenv('REACHYN_PG_DESCARTAVEL') !== '1') {
            $this->markTestSkipped('Só no PostgreSQL descartável do CI (CI com PostgreSQL).');
        }
        TenantScope::flushActiveTenantCache();
        if (! DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [self::ROLE])) {
            DB::statement('CREATE ROLE '.self::ROLE.' NOSUPERUSER NOBYPASSRLS NOLOGIN');
        }
        DB::statement('GRANT SELECT, INSERT ON piloto_gastos TO '.self::ROLE);
        DB::statement('GRANT SELECT, UPDATE ON piloto_rodadas TO '.self::ROLE);
        DB::statement('GRANT SELECT ON credit_transactions, pilotos, tenants TO '.self::ROLE);
        DB::statement('GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO '.self::ROLE);
        $org = Organization::factory()->paying('studio', 100000)->create();
        $this->tenant = Tenant::factory()->create(['organization_id' => $org->id]);
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'pgsql' && getenv('REACHYN_PG_DESCARTAVEL') === '1') {
            DB::statement('RESET ROLE');
            DB::statement("SELECT set_config('app.current_tenant', '', false)");
            DB::table('tenants')->where('id', $this->tenant->id)->delete();
        }
        parent::tearDown();
    }

    private function lancar(int $delta, array $meta = [], string $tipo = 'debit_generation'): int
    {
        return (int) DB::table('credit_transactions')->insertGetId([
            'organization_id' => $this->tenant->organization_id, 'tenant_id' => $this->tenant->id, 'delta' => $delta, 'balance_after' => 0,
            'type' => $tipo, 'reference_type' => 'generation', 'reference_id' => 'video', 'meta' => json_encode($meta), 'created_at' => now(),
        ]);
    }

    public function test_debito_estorno_e_gasto_liquido_com_o_papel_da_aplicacao(): void
    {
        $u = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $this->tenant->organization_id, 'role' => 'operator']);
        $p = Piloto::create(['tenant_id' => $this->tenant->id, 'user_id' => $u->id, 'nome' => 'T', 'assunto' => 'x', 'ativo' => true,
            'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [], 'teto_semanal' => 100, 'config' => []]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 't']);
        $marca = OrcamentoDoPiloto::marca((int) $this->tenant->id);
        $d = $this->lancar(-30, ['piloto_rodada' => $r->id]);
        $manual = $this->lancar(-30);
        $this->lancar(30, ['estorna_debito' => (string) $d], 'refund_generation');
        $this->lancar(30, ['estorna_debito' => (string) $manual], 'refund_generation');
        $this->lancar(7, [], 'refund_generation'); // sem referência

        DB::statement('SET ROLE '.self::ROLE);
        DB::statement("SELECT set_config('app.current_tenant', ?, false)", [(string) $this->tenant->id]);

        $this->assertSame(30, OrcamentoDoPiloto::fechar($p, $r, 'producao', '9:16', $marca));
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaRodada((int) $r->id), 'só o estorno do débito do piloto conta');
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertSame(0, (int) DB::table('piloto_rodadas')->where('id', $r->id)->value('gasto'));
        $this->assertSame(['quantidade' => 1, 'creditos' => 7], OrcamentoDoPiloto::estornosSemVinculo($p));
        $this->assertSame(0, OrcamentoDoPiloto::conciliarEstornos($p), 'idempotente');
    }

    public function test_recuperacao_de_etapa_interrompida_com_o_papel_da_aplicacao(): void
    {
        $u = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $this->tenant->organization_id, 'role' => 'operator']);
        $p = Piloto::create(['tenant_id' => $this->tenant->id, 'user_id' => $u->id, 'nome' => 'T', 'assunto' => 'x', 'ativo' => true,
            'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [], 'teto_semanal' => 100, 'config' => []]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 't']);
        $debito = $this->lancar(-40, ['piloto_rodada' => $r->id, 'piloto_etapa' => 'producao']);
        $this->lancar(-15); // manual, sem carimbo

        DB::statement('SET ROLE '.self::ROLE);
        DB::statement("SELECT set_config('app.current_tenant', ?, false)", [(string) $this->tenant->id]);

        $a = OrcamentoDoPiloto::reconciliarInterrompida($p, $r);
        $this->assertSame([$debito], $a['debitos']);
        $this->assertSame(40, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
        $this->assertSame([], OrcamentoDoPiloto::reconciliarInterrompida($p, $r)['debitos'], 'segunda vez não apropria de novo');
        $this->assertSame(40, OrcamentoDoPiloto::gastoDaSemana($p));
    }
}
