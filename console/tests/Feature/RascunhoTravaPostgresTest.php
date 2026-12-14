<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Tenant;
use App\Scopes\TenantScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `Draft::mudar` trava a linha de verdade no PostgreSQL (no SQLite da suíte local a trava não
 * existe). Outra conexão segura a linha: o `mudar` tem de esperar, e não gravar por cima.
 * Roda só no banco descartável do CI com PostgreSQL.
 */
class RascunhoTravaPostgresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || getenv('REACHYN_PG_DESCARTAVEL') !== '1') {
            $this->markTestSkipped('Só no PostgreSQL descartável do CI (CI com PostgreSQL).');
        }
    }

    public function test_mudar_espera_a_trava_de_outra_conexao_e_grava_sobre_o_que_ela_gravou(): void
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $d = Draft::factory()->create(['tenant_id' => $marca->id, 'media' => [['id' => 'a', 'kind' => 'image', 'url' => 'https://x/a.png']]]);
        config(['database.connections.outra' => config('database.connections.pgsql')]);
        $outra = DB::connection('outra');

        // A outra conexão (um job) pega a linha e anexa uma imagem, sem confirmar ainda.
        $outra->beginTransaction();
        $outra->select('SELECT id FROM drafts WHERE id = ? FOR UPDATE', [$d->id]);
        $outra->table('drafts')->where('id', $d->id)->update(['media' => json_encode([
            ['id' => 'a', 'kind' => 'image', 'url' => 'https://x/a.png'], ['id' => 'b', 'kind' => 'image', 'url' => 'https://x/b.png'],
        ])]);

        // Enquanto ela segura, o mudar não passa: espera e estoura o tempo.
        DB::statement("SET lock_timeout = '300ms'");
        try {
            Draft::anexarMidia($d->id, ['id' => 'c', 'kind' => 'video', 'url' => 'https://x/c.mp4']);
            $this->fail('o mudar gravou sem esperar a trava');
        } catch (QueryException $e) {
            $this->assertStringContainsString('lock', strtolower($e->getMessage()));
        }

        // Ela confirma; agora o mudar relê e grava por cima do que ela gravou.
        $outra->commit();
        DB::statement('SET lock_timeout = 0');
        Draft::anexarMidia($d->id, ['id' => 'c', 'kind' => 'video', 'url' => 'https://x/c.mp4']);

        $this->assertSame(['a', 'b', 'c'], array_column(Draft::withoutGlobalScopes()->find($d->id)->media, 'id'));
    }
}
