<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PilotoController;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Piloto;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Support\Piloto\Estados;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revisão 8, B4: `aprovar-pacote` trava a rodada de verdade no PostgreSQL. Outra conexão (a outra
 * aba, já decidindo) segura a linha: a aprovação espera, e quando a outra confirma, perde sem
 * alterar nenhum texto. Roda só no banco descartável do CI com PostgreSQL.
 */
class PilotoAprovacaoPostgresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || getenv('REACHYN_PG_DESCARTAVEL') !== '1') {
            $this->markTestSkipped('Só no PostgreSQL descartável do CI (CI com PostgreSQL).');
        }
    }

    public function test_aprovacao_espera_a_outra_aba_e_perdendo_nao_grava_texto_nenhum(): void
    {
        $org = Organization::factory()->paying('studio', 100000)->create();
        $marca = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $dono = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $org->id, 'role' => 'operator']);
        $perfil = Profile::create(['tenant_id' => $marca->id, 'name' => 'Canal', 'zernio_profile_id' => 'zp1', 'is_default' => true]);
        $p = Piloto::create(['tenant_id' => $marca->id, 'user_id' => $dono->id, 'nome' => 'T', 'assunto' => 't', 'ativo' => false,
            'videos_por_semana' => 1, 'formatos' => ['9:16', '16:9'], 'profile_ids' => [$perfil->id]]);
        $pecas = [];
        $drafts = [];
        foreach (['9:16', '16:9'] as $f) {
            $d = Draft::factory()->create(['tenant_id' => $marca->id, 'texts' => ['youtube' => 'Texto.']]);
            $drafts[$f] = $d;
            $pecas[$f] = ['draft_id' => $d->id, 'fase' => 'pronta', 'pacote' => ['titulos' => ['T'], 'titulo_escolhido' => 'T']];
        }
        $r = $p->rodadas()->create(['tenant_id' => $marca->id, 'estado' => Estados::AGUARDANDO_PACOTE, 'tema' => 'x', 'dados' => ['pecas' => $pecas]]);
        $corpo = ['pacotes' => ['9:16' => ['titulo_escolhido' => 'Perdedora', 'descricao' => 'DB'], '16:9' => ['titulo_escolhido' => 'Perdedora', 'descricao' => 'DB']], 'versao' => PilotoController::versaoDoPacote($r->refresh())];

        config(['database.connections.outra' => config('database.connections.pgsql')]);
        $outra = DB::connection('outra');
        $outra->beginTransaction();
        $outra->select('SELECT id FROM piloto_rodadas WHERE id = ? FOR UPDATE', [$r->id]);

        // Enquanto a outra aba segura a rodada, a aprovação não passa: espera e estoura o tempo.
        DB::statement("SET lock_timeout = '300ms'");
        try {
            $this->withoutExceptionHandling()->actingAs($dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", $corpo);
            $this->fail('a aprovação gravou sem esperar a trava da rodada');
        } catch (QueryException $e) {
            $this->assertStringContainsString('lock', strtolower($e->getMessage()));
        }
        DB::statement('SET lock_timeout = 0');

        // A outra aba decide e confirma; a nossa chega depois e perde, sem mexer em texto nenhum.
        $outra->table('piloto_rodadas')->where('id', $r->id)->update(['estado' => Estados::ESTOQUE]);
        $outra->commit();
        $this->actingAs($dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", $corpo)->assertStatus(409);

        foreach ($drafts as $d) {
            $d = Draft::withoutGlobalScopes()->find($d->id);
            $this->assertNull($d->pacote);
            $this->assertSame('Texto.', $d->texts['youtube']);
        }
    }
}
