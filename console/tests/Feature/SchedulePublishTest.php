<?php

namespace Tests\Feature;

use App\Jobs\PublishDraftJob;
use App\Models\Draft;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🗓️ Publicação AGENDADA — /api/studio/schedule + worker reachyn:publish-due.
 *
 * O agendamento reusa o `publish` do submit (state='scheduled') justamente pra herdar o
 * anti-duplo-publish (AUD-004). O teste que mais importa aqui é o do claim: duas rodadas do
 * worker se cruzando NÃO podem publicar o mesmo rascunho duas vezes.
 */
class SchedulePublishTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => 'client',
        ]);
    }

    private function rascunho(array $attrs = []): Draft
    {
        return Draft::factory()->create(array_merge([
            'tenant_id' => $this->marca->id,
            'texts' => ['instagram' => 'legenda pronta', 'linkedin' => 'outra legenda'],
            // O Instagram exige mídia (ValidaPublicacao).
            'media' => [['kind' => 'image', 'url' => 'https://s3.exemplo/arte.jpg']],
        ], $attrs));
    }

    public function test_agenda_e_nao_publica_agora(): void
    {
        Queue::fake();
        $d = $this->rascunho();
        $quando = now()->addHours(3);

        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id,
            'scheduledAt' => $quando->toIso8601String(),
            'platforms' => ['instagram'],
        ])->assertOk()->assertJson(['ok' => true, 'state' => 'scheduled', 'platforms' => ['instagram']]);

        $d->refresh();
        $this->assertSame('scheduled', $d->publish['state']);
        $this->assertSame(['instagram'], $d->publish['platforms']);
        $this->assertNotNull($d->scheduled_at);
        Queue::assertNothingPushed(); // agendar não dispara
    }

    public function test_recusa_data_no_passado_e_alem_de_um_ano(): void
    {
        $d = $this->rascunho();
        foreach ([now()->subDay(), now()->addYears(2)] as $quando) {
            $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
                'draftId' => $d->id, 'scheduledAt' => $quando->toIso8601String(),
            ])->assertStatus(422);
        }
        // data ilegível também
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => 'amanhã de tarde',
        ])->assertStatus(422);
    }

    public function test_nao_agenda_sem_texto(): void
    {
        $d = $this->rascunho(['texts' => []]);
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => now()->addHour()->toIso8601String(),
        ])->assertStatus(400);
    }

    public function test_nao_reagenda_publicacao_em_andamento(): void
    {
        $d = $this->rascunho(['publish' => ['state' => 'running']]);
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => now()->addHour()->toIso8601String(),
        ])->assertStatus(409);
    }

    public function test_cancela_agendamento(): void
    {
        $d = $this->rascunho(['publish' => ['state' => 'scheduled'], 'scheduled_at' => now()->addHour()]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/unschedule', ['draftId' => $d->id])
            ->assertOk();

        $d->refresh();
        $this->assertNull($d->publish);
        $this->assertNull($d->scheduled_at);
    }

    public function test_nao_cancela_o_que_ja_esta_publicando(): void
    {
        // Deixar cancelar aqui daria a impressão falsa de ter impedido a publicação — o job já saiu.
        $d = $this->rascunho(['publish' => ['state' => 'running'], 'scheduled_at' => null]);
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/unschedule', ['draftId' => $d->id])
            ->assertStatus(409);
    }

    public function test_worker_dispara_o_vencido_e_ignora_o_futuro(): void
    {
        Queue::fake();
        $vencido = $this->rascunho(['publish' => ['state' => 'scheduled', 'platforms' => ['instagram']], 'scheduled_at' => now()->subMinutes(2)]);
        $futuro = $this->rascunho(['publish' => ['state' => 'scheduled', 'platforms' => ['instagram']], 'scheduled_at' => now()->addHour()]);

        $this->artisan('reachyn:publish-due')->assertSuccessful();

        Queue::assertPushed(PublishDraftJob::class, 1);
        $vencido->refresh();
        $this->assertSame('running', $vencido->publish['state']);
        $this->assertNull($vencido->scheduled_at); // consumido
        $futuro->refresh();
        $this->assertSame('scheduled', $futuro->publish['state']);
    }

    public function test_duas_rodadas_do_worker_nao_publicam_duas_vezes(): void
    {
        // O claim condicional é o que segura isto. Sem ele, uma rodada lenta cruzando com a
        // seguinte publicaria o mesmo rascunho de novo — e publicação não tem desfazer.
        Queue::fake();
        $this->rascunho(['publish' => ['state' => 'scheduled', 'platforms' => ['instagram']], 'scheduled_at' => now()->subMinute()]);

        $this->artisan('reachyn:publish-due')->assertSuccessful();
        $this->artisan('reachyn:publish-due')->assertSuccessful();

        Queue::assertPushed(PublishDraftJob::class, 1);
    }

    /** Agenda pela rota, como a tela faz, e devolve o rascunho com o horário já vencido ou não. */
    private function agendado(array $redes, \DateTimeInterface $quando): Draft
    {
        $d = $this->rascunho();
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => now()->addHour()->toIso8601String(), 'platforms' => $redes,
        ])->assertOk();
        Draft::withoutGlobalScopes()->where('id', $d->id)->update(['scheduled_at' => $quando]);

        return $d->fresh();
    }

    /** Roda `$mexer` logo depois que o worker lê a lista de vencidos: é o reagendamento no meio do caminho. */
    private function entreALeituraEOEnvio(callable $mexer): void
    {
        $feito = false;
        DB::listen(function ($q) use (&$feito, $mexer): void {
            if (! $feito && str_contains($q->sql, 'order by') && str_contains($q->sql, 'scheduled_at')) {
                $feito = true;
                $mexer();
            }
        });
    }

    public function test_reagendado_para_depois_durante_a_varredura_nao_sai_no_horario_antigo(): void
    {
        Queue::fake();
        $d = $this->agendado(['instagram'], now()->subMinute());
        $novo = now()->addDays(2);
        $this->entreALeituraEOEnvio(fn () => $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => $novo->toIso8601String(), 'platforms' => ['linkedin'],
        ])->assertOk());

        $this->artisan('reachyn:publish-due')->assertSuccessful();

        Queue::assertNothingPushed();
        $d->refresh();
        $this->assertSame('scheduled', $d->publish['state']);
        $this->assertSame(['linkedin'], $d->publish['platforms']);
        $this->assertSame($novo->timestamp, $d->scheduled_at->timestamp);
    }

    public function test_troca_de_redes_sem_mudar_o_horario_publica_as_redes_novas(): void
    {
        Queue::fake();
        $d = $this->agendado(['instagram'], now()->subMinute());
        $this->entreALeituraEOEnvio(function () use ($d): void {
            $p = $d->fresh()->publish;
            $p['platforms'] = ['linkedin'];
            Draft::withoutGlobalScopes()->where('id', $d->id)->update(['publish' => json_encode($p)]);
        });

        $this->artisan('reachyn:publish-due')->assertSuccessful();

        Queue::assertPushed(PublishDraftJob::class, 1);
        $d->refresh();
        $this->assertSame('running', $d->publish['state']);
        $this->assertSame(['linkedin'], $d->publish['platforms']);
    }

    public function test_fila_fora_do_ar_nao_deixa_rascunho_publicando_sem_job(): void
    {
        $d = $this->agendado(['instagram'], now()->subMinute());
        $horario = $d->scheduled_at->timestamp;
        Bus::shouldReceive('dispatch')->andThrow(new \RuntimeException('fila indisponível'));

        // Agendado: a varredura falha, mas o rascunho segue agendado no mesmo horário e volta na próxima.
        try {
            $this->artisan('reachyn:publish-due')->run();
            $this->fail('a varredura deveria ter falhado com a fila fora do ar');
        } catch (\RuntimeException $e) {
            $this->assertSame('fila indisponível', $e->getMessage());
        }
        $d->refresh();
        $this->assertSame('scheduled', $d->publish['state']);
        $this->assertSame($horario, $d->scheduled_at->timestamp);

        // Imediato: o envio falha e o rascunho NÃO fica "publicando"; o envio seguinte não leva 409.
        $outro = $this->rascunho();
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $outro->id, 'platforms' => ['instagram']])->assertStatus(500);
        $this->assertNotSame('running', $outro->fresh()->publish['state'] ?? null);

        // Fila de volta: os dois saem.
        Bus::fake();
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $outro->id, 'platforms' => ['instagram']])->assertOk();
        $this->artisan('reachyn:publish-due')->assertSuccessful();
        Bus::assertDispatchedTimes(PublishDraftJob::class, 2);
    }

    public function test_publicar_agora_limpa_o_horario_do_agendamento(): void
    {
        Queue::fake();
        $d = $this->agendado(['instagram'], now()->addHours(5));
        $this->assertNotNull($d->scheduled_at);

        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $d->id, 'platforms' => ['instagram']])->assertOk();

        // Reabrir o rascunho não pode mostrar o horário antigo.
        $d->refresh();
        $this->assertSame('running', $d->publish['state']);
        $this->assertNull($d->scheduled_at);
        $this->assertArrayNotHasKey('scheduled_at', $d->publish);
        Queue::assertPushed(PublishDraftJob::class, 1);
    }

    public function test_dry_run_nao_dispara_nada(): void
    {
        Queue::fake();
        $d = $this->rascunho(['publish' => ['state' => 'scheduled', 'platforms' => ['instagram']], 'scheduled_at' => now()->subMinute()]);

        $this->artisan('reachyn:publish-due --dry-run')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame('scheduled', $d->refresh()->publish['state']);
    }

    /** Revisão de 2026-12-13: o reenvio da MESMA tentativa (resposta perdida) não publica de novo. */
    public function test_reenvio_com_o_mesmo_id_de_tentativa_nao_publica_duas_vezes(): void
    {
        Bus::fake();
        $d = $this->rascunho();
        $corpo = ['draftId' => $d->id, 'platforms' => ['instagram'], 'attempt_id' => 'tent-0001-abcd'];
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', $corpo)->assertOk()->assertJsonMissing(['repetida' => true]);
        $this->assertSame('tent-0001-abcd', $d->fresh()->publish['attempt_id'] ?? null);

        // A tela perdeu a resposta e reenvia o mesmo id: devolve o estado, sem novo job.
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', $corpo)->assertOk()->assertJsonPath('repetida', true)->assertJsonPath('state', 'running');
        Bus::assertDispatchedTimes(PublishDraftJob::class, 1);

        // Id malformado é recusado antes de tudo.
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $d->id, 'platforms' => ['instagram'], 'attempt_id' => '../x'])->assertStatus(422);
    }

    /**
     * Revisão 5 (2026-12-13): falha → agendar para outro dia → o reenvio ANTIGO com o mesmo id
     * chega. Antes o id vivia só em drafts.publish (que o agendamento sobrescreve): o servidor
     * aceitava, apagava o agendamento e disparava um segundo job.
     */
    public function test_reenvio_antigo_nao_apaga_agendamento_novo(): void
    {
        Bus::fake();
        $d = $this->rascunho();
        $corpo = ['draftId' => $d->id, 'platforms' => ['instagram'], 'attempt_id' => 'tent-velha-0001'];
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', $corpo)->assertOk();
        // A tentativa falha (o job grava 'failed').
        $d->refresh()->update(['publish' => array_merge($d->publish, ['state' => 'failed', 'error' => 'rede fora do ar'])]);

        $quando = now()->addDays(2)->startOfHour();
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => $quando->toIso8601String(), 'platforms' => ['instagram'],
        ])->assertOk();
        $this->assertSame('scheduled', $d->refresh()->publish['state']);

        // O reenvio antigo chega agora.
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', $corpo)->assertOk()
            ->assertJsonPath('repetida', true)->assertJsonPath('state', 'scheduled');
        Bus::assertDispatchedTimes(PublishDraftJob::class, 1);
        $d->refresh();
        $this->assertSame('scheduled', $d->publish['state']);
        $this->assertSame($quando->timestamp, $d->scheduled_at->timestamp);

        // Um clique NOVO (outro id) publica normalmente.
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['attempt_id' => 'tent-nova-0002'] + $corpo)->assertOk()->assertJsonMissing(['repetida' => true]);
        Bus::assertDispatchedTimes(PublishDraftJob::class, 2);
    }

    /** O id que perdeu a corrida para um envio em andamento não fica gravado: a mesma tentativa ainda pode valer. */
    public function test_tentativa_que_perde_para_envio_em_andamento_nao_fica_gravada(): void
    {
        Bus::fake();
        $d = $this->rascunho();
        $d->update(['publish' => ['state' => 'running', 'platforms' => ['instagram']]]);
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $d->id, 'platforms' => ['instagram'], 'attempt_id' => 'tent-espera-01'])->assertStatus(409);
        $this->assertSame(0, DB::table('tentativas_de_envio')->where('attempt_id', 'tent-espera-01')->count());
        Bus::assertNotDispatched(PublishDraftJob::class);
    }
}
