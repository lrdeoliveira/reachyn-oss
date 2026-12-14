<?php

namespace Tests\Feature;

use App\Models\Element;
use App\Models\Tenant;
use App\Scopes\TenantScope;
use App\Support\SinalDeUso;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revisão 7, seção 6: projects, scenes, shots, elements, asset_versions e sinais_de_uso passaram a
 * ter a policy `tenant_isolation`. O SQLite da suíte não tem RLS, então aqui o banco é de verdade.
 *
 * O CI conecta como superusuário (que ignora RLS), por isso o teste assume um role comum
 * (`SET ROLE`) — o mesmo que o `reachyn_app` de produção. A marca vem de `app.current_tenant`,
 * como no SetCurrentTenant. Roda só no banco descartável do CI com PostgreSQL.
 */
class RlsEscaletaPostgresTest extends TestCase
{
    private const TABELAS = ['projects', 'scenes', 'shots', 'elements', 'asset_versions', 'sinais_de_uso'];

    private const ROLE = 'reachyn_rls_teste';

    private Tenant $marcaA;

    private Tenant $marcaB;

    /** @var array<string, array{a:int,b:int}> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || getenv('REACHYN_PG_DESCARTAVEL') !== '1') {
            $this->markTestSkipped('Só no PostgreSQL descartável do CI (CI com PostgreSQL).');
        }
        TenantScope::flushActiveTenantCache();
        $this->marcaA = Tenant::factory()->create();
        $this->marcaB = Tenant::factory()->create();

        if (! DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [self::ROLE])) {
            DB::statement('CREATE ROLE '.self::ROLE.' NOSUPERUSER NOBYPASSRLS NOLOGIN');
        }
        $lista = implode(', ', self::TABELAS);
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON '.$lista.', tenants TO '.self::ROLE);
        DB::statement('GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO '.self::ROLE);

        // Dados criados como dono (sem RLS): uma linha por marca em cada tabela.
        foreach (['a' => $this->marcaA, 'b' => $this->marcaB] as $k => $t) {
            $proj = DB::table('projects')->insertGetId(['tenant_id' => $t->id, 'name' => "proj-$k", 'created_at' => now(), 'updated_at' => now()]);
            $cena = DB::table('scenes')->insertGetId(['tenant_id' => $t->id, 'project_id' => $proj, 'created_at' => now(), 'updated_at' => now()]);
            $this->ids['projects'][$k] = $proj;
            $this->ids['scenes'][$k] = $cena;
            $this->ids['shots'][$k] = DB::table('shots')->insertGetId(['tenant_id' => $t->id, 'scene_id' => $cena, 'created_at' => now(), 'updated_at' => now()]);
            $this->ids['elements'][$k] = DB::table('elements')->insertGetId(['tenant_id' => $t->id, 'name' => "el-$k", 'created_at' => now(), 'updated_at' => now()]);
            $this->ids['asset_versions'][$k] = DB::table('asset_versions')->insertGetId([
                'tenant_id' => $t->id, 'owner_type' => 'element', 'owner_id' => $this->ids['elements'][$k],
                'campo' => 'image_url', 'url' => "https://x/$k.png", 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->ids['sinais_de_uso'][$k] = DB::table('sinais_de_uso')->insertGetId(['tenant_id' => $t->id, 'evento' => 'texto_gerado', 'created_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'pgsql' && getenv('REACHYN_PG_DESCARTAVEL') === '1') {
            DB::statement('RESET ROLE');
            DB::statement("SELECT set_config('app.current_tenant', '', false)");
            // As filhas caem em cascata com a marca.
            DB::table('tenants')->whereIn('id', [$this->marcaA->id, $this->marcaB->id])->delete();
        }
        parent::tearDown();
    }

    /** Passa a agir como a aplicação: role comum + marca na conexão ('' = job/CLI/operador). */
    private function comoApp(string $marca): void
    {
        DB::statement('SET ROLE '.self::ROLE);
        DB::statement("SELECT set_config('app.current_tenant', ?, false)", [$marca]);
    }

    public function test_as_seis_tabelas_tem_rls_forcado_e_a_policy(): void
    {
        foreach (self::TABELAS as $t) {
            $r = DB::selectOne(
                "SELECT c.relrowsecurity AS rls, c.relforcerowsecurity AS forca,
                        (SELECT count(*) FROM pg_policies p WHERE p.tablename = c.relname AND p.policyname = 'tenant_isolation') AS pol
                 FROM pg_class c WHERE c.relname = ?",
                [$t]
            );
            $this->assertTrue($r->rls, "$t sem RLS");
            $this->assertTrue($r->forca, "$t sem FORCE");
            $this->assertSame(1, (int) $r->pol, "$t sem policy tenant_isolation");
        }
    }

    public function test_marca_a_nao_le_nem_altera_nem_apaga_linha_da_marca_b_em_cada_tabela(): void
    {
        $this->comoApp((string) $this->marcaA->id);

        foreach (self::TABELAS as $t) {
            $a = $this->ids[$t]['a'];
            $b = $this->ids[$t]['b'];

            $this->assertSame([$a], DB::table($t)->whereIn('id', [$a, $b])->pluck('id')->map(fn ($i) => (int) $i)->all(), "$t: leitura");
            $this->assertNull(DB::table($t)->where('id', $b)->first(), "$t: B visível por id");

            $col = match ($t) {
                'projects' => ['name' => 'invadido'],
                'elements' => ['name' => 'invadido'],
                'asset_versions' => ['url' => 'https://x/invadido.png'],
                'sinais_de_uso' => ['evento' => 'publicado'],
                default => ['updated_at' => now()],
            };
            $this->assertSame(0, DB::table($t)->where('id', $b)->update($col), "$t: update em B");
            $this->assertSame(0, DB::table($t)->where('id', $b)->delete(), "$t: delete em B");
            $this->assertSame(1, DB::table($t)->where('id', $a)->update($col), "$t: update na própria");
        }

        // E nada mudou em B (conferido como dono).
        DB::statement('RESET ROLE');
        $this->assertSame('proj-b', DB::table('projects')->where('id', $this->ids['projects']['b'])->value('name'));
        $this->assertSame('el-b', DB::table('elements')->where('id', $this->ids['elements']['b'])->value('name'));
    }

    public function test_marca_a_nao_grava_linha_com_tenant_da_marca_b(): void
    {
        $this->comoApp((string) $this->marcaA->id);

        foreach (self::TABELAS as $t) {
            try {
                DB::transaction(fn () => match ($t) {
                    'projects' => DB::table('projects')->insert(['tenant_id' => $this->marcaB->id, 'name' => 'x', 'created_at' => now(), 'updated_at' => now()]),
                    'scenes' => DB::table('scenes')->insert(['tenant_id' => $this->marcaB->id, 'project_id' => $this->ids['projects']['b'], 'created_at' => now(), 'updated_at' => now()]),
                    'shots' => DB::table('shots')->insert(['tenant_id' => $this->marcaB->id, 'scene_id' => $this->ids['scenes']['b'], 'created_at' => now(), 'updated_at' => now()]),
                    'elements' => DB::table('elements')->insert(['tenant_id' => $this->marcaB->id, 'name' => 'x', 'created_at' => now(), 'updated_at' => now()]),
                    'asset_versions' => DB::table('asset_versions')->insert(['tenant_id' => $this->marcaB->id, 'owner_type' => 'element', 'owner_id' => 1, 'campo' => 'image_url', 'url' => 'u', 'created_at' => now(), 'updated_at' => now()]),
                    'sinais_de_uso' => DB::table('sinais_de_uso')->insert(['tenant_id' => $this->marcaB->id, 'evento' => 'texto_gerado', 'created_at' => now()]),
                });
                $this->fail("$t: o banco aceitou gravar na marca B com a marca A ativa");
            } catch (QueryException $e) {
                $this->assertStringContainsString('row-level security', strtolower($e->getMessage()), $t);
            }
        }
    }

    public function test_job_comando_e_operador_com_setting_vazio_continuam_vendo_tudo(): void
    {
        $this->comoApp('');

        foreach (self::TABELAS as $t) {
            $this->assertSame(2, DB::table($t)->whereIn('id', [$this->ids[$t]['a'], $this->ids[$t]['b']])->count(), $t);
        }
        // O que GenerateElementJob faz: Element::find(id) sem usuário autenticado.
        $this->assertSame('el-b', Element::find($this->ids['elements']['b'])?->name);
        // ...e gravar de volta.
        $this->assertTrue(Element::find($this->ids['elements']['b'])->update(['status' => 'base']));
    }

    public function test_fluxo_do_proprio_tenant_com_setting_da_marca_continua_funcionando(): void
    {
        $this->comoApp((string) $this->marcaA->id);

        // Model (global scope sem usuário = sem filtro; quem filtra aqui é o banco).
        $e = Element::find($this->ids['elements']['a']);
        $this->assertSame('el-a', $e->name);
        $this->assertNull(Element::find($this->ids['elements']['b']));

        // GuardaVersoes: trocar a imagem do próprio elemento grava a versão antiga (asset_versions).
        $e->update(['image_url' => 'https://x/1.png']);
        $e->update(['image_url' => 'https://x/2.png']);
        $this->assertSame(1, DB::table('asset_versions')->where('tenant_id', $this->marcaA->id)->where('url', 'https://x/1.png')->count());

        // Sinal de uso da própria marca entra.
        SinalDeUso::registrar($this->marcaA->id, null, 'publicado', ['rede' => 'x']);
        $this->assertSame(1, DB::table('sinais_de_uso')->where('tenant_id', $this->marcaA->id)->where('evento', 'publicado')->count());
    }

    public function test_sinal_recusado_pelo_banco_nao_aborta_a_transacao_de_quem_chamou(): void
    {
        $this->comoApp((string) $this->marcaA->id);

        DB::transaction(function () {
            // Marca da peça diferente da ativa: o banco recusa, o registro é descartado em silêncio...
            SinalDeUso::registrar($this->marcaB->id, null, 'publicado');
            // ...e a transação segue utilizável.
            $this->assertSame(1, DB::table('projects')->where('id', $this->ids['projects']['a'])->count());
        });
        DB::statement('RESET ROLE');
        $this->assertSame(0, DB::table('sinais_de_uso')->where('tenant_id', $this->marcaB->id)->where('evento', 'publicado')->count());
    }
}
