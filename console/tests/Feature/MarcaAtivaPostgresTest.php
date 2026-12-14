<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\Draft;
use App\Models\Element;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Marca ATIVA com o RLS LIGADO (Postgres de verdade). O bug: o controller gravava na marca padrão do
 * usuário (`users.tenant_id`) enquanto o RLS (`app.current_tenant`) usava a marca ativa do header
 * `X-Tenant-Id` — numa organização com 2 marcas, estando na B, o banco recusava o INSERT.
 *
 * O CI conecta como superusuário (ignora RLS), então o teste assume um role comum (`SET ROLE`), como
 * o `reachyn_app` de produção, e faz as chamadas com TOKEN real (não `actingAs`): o evento
 * Authenticated, que alimenta o `app.current_tenant`, precisa disparar COM o request e o header.
 * Roda só no banco descartável do CI com PostgreSQL.
 */
class MarcaAtivaPostgresTest extends TestCase
{
    private const ROLE = 'reachyn_marca_ativa_teste';

    private Organization $org;

    private Tenant $a;

    private Tenant $b;

    private User $cliente;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || getenv('REACHYN_PG_DESCARTAVEL') !== '1') {
            $this->markTestSkipped('Só no PostgreSQL descartável do CI (CI com PostgreSQL).');
        }
        TenantScope::flushActiveTenantCache();
        $this->a = Tenant::factory()->create();
        $this->org = $this->a->organization;
        $this->b = Tenant::factory()->create(['organization_id' => $this->org->id]);
        $this->cliente = User::factory()->create(['tenant_id' => $this->a->id, 'organization_id' => $this->org->id, 'role' => 'client']);
        $this->token = $this->cliente->createToken('studio', ['studio'], now()->addMinutes(15))->plainTextToken;

        if (! DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [self::ROLE])) {
            DB::statement('CREATE ROLE '.self::ROLE.' NOSUPERUSER NOBYPASSRLS NOLOGIN');
        }
        DB::statement('GRANT ALL ON ALL TABLES IN SCHEMA public TO '.self::ROLE);
        DB::statement('GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO '.self::ROLE);
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'pgsql' && getenv('REACHYN_PG_DESCARTAVEL') === '1') {
            DB::statement('RESET ROLE');
            DB::statement("SELECT set_config('app.current_tenant', '', false)");
            $marcas = [$this->a->id, $this->b->id];
            DB::table('personal_access_tokens')->where('tokenable_id', $this->cliente->id)->delete();
            DB::table('users')->where('id', $this->cliente->id)->delete();
            // As filhas caem em cascata com a marca.
            DB::table('tenants')->whereIn('id', $marcas)->delete();
        }
        parent::tearDown();
    }

    private function comoApp(): void
    {
        DB::statement('SET ROLE '.self::ROLE);
    }

    /** Chamada como o navegador faz: token efêmero + marca ativa no header. */
    private function chamar(string $metodo, string $url, array $dados, ?Tenant $marca): TestResponse
    {
        $this->flushHeaders();
        $this->withToken($this->token);
        if ($marca) {
            $this->withHeaders(['X-Tenant-Id' => (string) $marca->id]);
        }

        return $this->{$metodo}($url, $dados);
    }

    public function test_o_rls_esta_valendo_neste_teste(): void
    {
        // Controle: sem ele, os testes abaixo passariam mesmo com o RLS desligado.
        $this->comoApp();
        DB::statement("SELECT set_config('app.current_tenant', ?, false)", [(string) $this->a->id]);
        try {
            DB::transaction(fn () => DB::table('elements')->insert(['tenant_id' => $this->b->id, 'name' => 'x', 'created_at' => now(), 'updated_at' => now()]));
            $this->fail('o RLS deixou gravar na marca B com app.current_tenant = A');
        } catch (QueryException $e) {
            $this->assertStringContainsString('row-level security', $e->getMessage());
        }
    }

    public function test_grava_elemento_personagem_e_rascunho_na_marca_ativa_b_com_rls(): void
    {
        $this->comoApp();

        $el = (int) $this->chamar('postJson', '/api/elements', ['name' => 'Lanterna'], $this->b)->assertCreated()->json('element.id');
        $ch = (int) $this->chamar('postJson', '/api/characters', ['name' => 'Mel'], $this->b)->assertCreated()->json('character.id');
        $dr = (int) $this->chamar('postJson', '/api/studio/draft', ['keyword' => 'tema da B'], $this->b)->assertOk()->json('draftId');

        // Lê de volta na B (a policy filtra pela marca ativa) e edita.
        $this->chamar('getJson', '/api/elements', [], $this->b)->assertOk()->assertJsonFragment(['name' => 'Lanterna']);
        $this->chamar('patchJson', "/api/elements/{$el}", ['name' => 'Lanterna 2'], $this->b)->assertOk();
        // Da marca A (padrão) a linha da B não existe.
        $this->chamar('patchJson', "/api/elements/{$el}", ['name' => 'invasão'], null)->assertNotFound();

        DB::statement('RESET ROLE');
        $this->assertSame($this->b->id, (int) Element::withoutGlobalScopes()->find($el)->tenant_id);
        $this->assertSame('Lanterna 2', Element::withoutGlobalScopes()->find($el)->name);
        $this->assertSame($this->b->id, (int) Character::withoutGlobalScopes()->find($ch)->tenant_id);
        $this->assertSame($this->b->id, (int) Draft::withoutGlobalScopes()->find($dr)->tenant_id);
        $this->assertSame(0, Element::withoutGlobalScopes()->where('tenant_id', $this->a->id)->count());
    }

    public function test_sem_header_continua_na_marca_padrao_com_rls(): void
    {
        $this->comoApp();
        $id = (int) $this->chamar('postJson', '/api/elements', ['name' => 'Padrão'], null)->assertCreated()->json('element.id');

        DB::statement('RESET ROLE');
        $this->assertSame($this->a->id, (int) Element::withoutGlobalScopes()->find($id)->tenant_id);
    }
}
