<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\StudioController;
use App\Models\Draft;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Dois lotes simultâneos da mesma marca não podem reservar o mesmo horário para a mesma rede.
 *
 * Precisa de PostgreSQL de verdade e de DUAS conexões (a trava é consultiva, por marca), então só
 * roda no banco vazio que o CI com PostgreSQL cria e migra para cada execução; fora dele é
 * pulado. Sem RefreshDatabase: a segunda conexão precisa enxergar os dados já confirmados.
 */
class AgendaEmLoteConcorrenteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Só roda no banco que o CI com PostgreSQL cria vazio para esta execução e já
        // entrega migrado. O teste NÃO monta nem limpa banco nenhum: apontado por engano para um
        // PostgreSQL de desenvolvimento, ele é pulado.
        if (DB::getDriverName() !== 'pgsql' || getenv('REACHYN_PG_DESCARTAVEL') !== '1') {
            $this->markTestSkipped('Só no PostgreSQL descartável do CI (CI com PostgreSQL).');
        }
    }

    /** @return array{0: Tenant, 1: User, 2: \Closure(): Draft, 3: \Closure(Draft): TestResponse} */
    private function cenario(): array
    {
        Queue::fake();
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $cliente = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        Profile::create(['tenant_id' => $marca->id, 'name' => 'Canal', 'is_default' => true, 'canal' => ['horarios' => ['12:00', '19:00']]]);
        $pronta = fn () => Draft::factory()->create([
            'tenant_id' => $marca->id, 'texts' => ['youtube' => 'texto'],
            'media' => [['kind' => 'video', 'url' => 'https://s3.exemplo/v.mp4']],
        ]);
        $lote = fn (Draft $d) => $this->actingAs($cliente)->postJson('/api/studio/schedule-batch', ['draftIds' => [$d->id], 'timezone' => 'America/Sao_Paulo']);
        config(['database.connections.outra' => config('database.connections.pgsql')]);

        return [$marca, $cliente, $pronta, $lote];
    }

    public function test_mesma_peca_em_dois_lotes_o_segundo_pula_e_preserva_o_horario(): void
    {
        [$marca, , $pronta, $lote] = $this->cenario();
        $a = $pronta();
        $reservado = now()->addDays(3)->startOfHour();

        // O segundo lote lê a peça como pronta; ANTES de ele chegar à trava, o primeiro lote (outra
        // conexão) pega a trava, agenda a mesma peça e confirma.
        $feito = false;
        DB::listen(function ($q) use (&$feito, $a, $marca, $reservado): void {
            if ($feito || $q->connectionName === 'outra' || ! str_contains($q->sql, 'from "drafts"') || ! str_contains($q->sql, ' in (')) {
                return;
            }
            $feito = true;
            $outra = DB::connection('outra');
            $outra->beginTransaction();
            $outra->select('SELECT pg_advisory_xact_lock(?, ?)', [StudioController::TRAVA_DA_AGENDA, $marca->id]);
            $outra->table('drafts')->where('id', $a->id)->update([
                'publish' => json_encode(['state' => 'scheduled', 'platforms' => ['youtube'], 'scheduled_at' => $reservado->toIso8601String()]),
                'scheduled_at' => $reservado,
            ]);
            $outra->commit();
        });

        $r = $lote($a)->assertOk();

        $this->assertTrue($feito);
        $this->assertCount(0, $r->json('agendados'));
        $this->assertSame($a->id, $r->json('pulados.0.draftId'));
        $this->assertSame($reservado->timestamp, $a->fresh()->scheduled_at->timestamp); // o horário do primeiro vale
    }

    public function test_segundo_lote_espera_o_primeiro_e_nao_repete_o_horario(): void
    {
        [$marca, , $pronta, $lote] = $this->cenario();
        $a = $pronta();
        $b = $pronta();

        // Descobre qual é o primeiro horário livre (depende da hora em que o teste roda) e desfaz.
        $primeiro = $lote($a)->assertOk()->json('agendados.0.scheduled_at');
        Draft::where('id', $a->id)->update(['publish' => null, 'scheduled_at' => null]);

        // OUTRA conexão faz o papel do primeiro lote: pega a trava da marca e reserva o primeiro
        // horário para a peça B, mas ainda não confirmou.
        $outra = DB::connection('outra');
        $outra->beginTransaction();
        $outra->select('SELECT pg_advisory_xact_lock(?, ?)', [StudioController::TRAVA_DA_AGENDA, $marca->id]);
        $outra->table('drafts')->where('id', $b->id)->update([
            'publish' => json_encode(['state' => 'scheduled', 'platforms' => ['youtube'], 'scheduled_at' => $primeiro]),
            'scheduled_at' => $primeiro,
        ]);

        // O segundo lote NÃO segue adiante enquanto o primeiro não termina: fica esperando a trava.
        // (lock_timeout curto só para o teste não ficar pendurado.)
        DB::statement("SET lock_timeout = '1500ms'");
        $inicio = microtime(true);
        try {
            $this->withoutExceptionHandling();
            $lote($a);
            $this->fail('o segundo lote deveria ter esperado a trava da marca');
        } catch (QueryException $e) {
            $this->assertStringContainsString('lock timeout', $e->getMessage());
        }
        $this->assertGreaterThan(1.2, microtime(true) - $inicio);
        $this->assertNull($a->fresh()->scheduled_at); // nada foi reservado pela metade

        // O primeiro confirma; agora o segundo passa e cai no horário SEGUINTE, não no mesmo.
        $outra->commit();
        DB::statement('SET lock_timeout = 0');
        $segundo = $lote($a)->assertOk()->json('agendados.0.scheduled_at');
        $this->assertNotSame($primeiro, $segundo);
        $this->assertSame(
            2,
            Draft::where('tenant_id', $marca->id)->whereNotNull('scheduled_at')->get()->map(fn ($d) => $d->scheduled_at->timestamp)->unique()->count()
        );
    }

    public function test_agendamento_individual_espera_a_trava_da_marca_e_depois_vale(): void
    {
        [$marca, $cliente, $pronta] = $this->cenario();
        $a = $pronta();
        $agendar = fn () => $this->actingAs($cliente)->postJson('/api/studio/schedule', [
            'draftId' => $a->id, 'scheduledAt' => now()->addDays(2)->toIso8601String(), 'platforms' => ['youtube'],
        ]);

        // OUTRA conexão faz o papel de um lote em andamento: pega a trava da marca e ainda não confirmou.
        $outra = DB::connection('outra');
        $outra->beginTransaction();
        $outra->select('SELECT pg_advisory_xact_lock(?, ?)', [StudioController::TRAVA_DA_AGENDA, $marca->id]);

        // O agendamento individual NÃO grava por cima enquanto o lote não termina: fica esperando a trava.
        DB::statement("SET lock_timeout = '1500ms'");
        $inicio = microtime(true);
        try {
            $this->withoutExceptionHandling();
            $agendar();
            $this->fail('o agendamento individual deveria ter esperado a trava da marca');
        } catch (QueryException $e) {
            $this->assertStringContainsString('lock timeout', $e->getMessage());
        }
        $this->assertGreaterThan(1.2, microtime(true) - $inicio);
        $this->assertNull($a->fresh()->scheduled_at); // nada foi gravado pela metade

        // O lote confirma; agora o individual passa e o que o cliente pediu por último vale.
        $outra->commit();
        DB::statement('SET lock_timeout = 0');
        $agendar()->assertOk();
        $this->assertNotNull($a->fresh()->scheduled_at);
    }

    public function test_lote_segura_a_trava_enquanto_le_os_horarios_ocupados_e_grava(): void
    {
        [$marca, , $pronta, $lote] = $this->cenario();
        $a = $pronta();

        // No meio do lote (consulta dos horários ocupados, depois da releitura e antes do UPDATE),
        // outra conexão tenta a trava da marca — é o que o agendamento individual faz — e não pode conseguir.
        $conseguiu = null;
        DB::listen(function ($q) use (&$conseguiu, $marca): void {
            if ($conseguiu !== null || $q->connectionName === 'outra' || ! str_contains($q->sql, '"scheduled_at" is not null')) {
                return;
            }
            $outra = DB::connection('outra');
            $outra->beginTransaction();
            try {
                $outra->statement("SET LOCAL lock_timeout = '300ms'");
                $outra->select('SELECT pg_advisory_xact_lock(?, ?)', [StudioController::TRAVA_DA_AGENDA, $marca->id]);
                $conseguiu = true;
            } catch (QueryException) {
                $conseguiu = false;
            }
            $outra->rollBack();
        });

        $lote($a)->assertOk();

        $this->assertFalse($conseguiu, 'o lote deveria segurar a trava da marca durante a leitura e a gravação');
    }
}
