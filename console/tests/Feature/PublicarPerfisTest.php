<?php

namespace Tests\Feature;

use App\Jobs\PublishDraftJob;
use App\Models\Draft;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\PublishService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🎯 Destino da publicação: perfil explícito nunca cai no padrão, a chave de "já publicado" é o id
 * do perfil (renomear não duplica), a tela recebe as entregas por perfil + rede e `platforms: []`
 * é erro. O Zernio é falso: cada perfil tem a sua conta de Instagram e o teste anota quem recebeu.
 */
class PublicarPerfisTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    private Profile $a;

    private Profile $b;

    /** @var array<int,string> contas que receberam createPost, na ordem */
    private array $enviados = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'client']);
        $this->a = Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Perfil A', 'zernio_profile_id' => 'zA', 'is_default' => true]);
        $this->b = Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Perfil B', 'zernio_profile_id' => 'zB', 'is_default' => false]);

        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturnUsing(fn (?string $perfil) => [['platform' => 'instagram', '_id' => 'ig-'.$perfil]]);
        $zernio->shouldReceive('createPost')->andReturnUsing(function (string $plat, string $conta) {
            $this->enviados[] = $conta;

            return ['ok' => true, 'id' => 'post-'.count($this->enviados), 'url' => null];
        });
        $this->app->instance(ZernioService::class, $zernio);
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

    /** Roda o worker do último envio, como a fila faria. */
    private function rodaOJob(Draft $d): Draft
    {
        (new PublishDraftJob($d->id))->handle(app(PublishService::class));

        return $d->fresh();
    }

    private function enviar(Draft $d, array $extra = [])
    {
        return $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $d->id] + $extra);
    }

    // ── 4. platforms: [] ─────────────────────────────────────────────────────────────────────

    public function test_lista_vazia_de_redes_e_erro_no_envio_imediato_e_no_agendamento(): void
    {
        $d = $this->rascunho();

        $this->enviar($d, ['platforms' => []])->assertStatus(422)->assertJson(['ok' => false]);
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => now()->addHour()->toIso8601String(), 'platforms' => [],
        ])->assertStatus(422)->assertJson(['ok' => false]);

        $this->assertNull($d->fresh()->publish); // nada foi gravado
        Queue::assertNothingPushed();
    }

    public function test_redes_omitidas_continuam_valendo_todas_as_redes_com_texto(): void
    {
        $d = $this->rascunho();

        $this->enviar($d)->assertOk()->assertJson(['platforms' => ['instagram', 'linkedin']]);
        $this->assertSame(['instagram', 'linkedin'], $d->fresh()->publish['platforms']);
    }

    public function test_lote_com_redes_vazias_pula_a_peca_com_o_motivo(): void
    {
        $d = $this->rascunho(['media' => [['kind' => 'video', 'url' => 'https://s3.exemplo/v.mp4']]]);
        $r = $this->actingAs($this->cliente)->postJson('/api/studio/schedule-batch', ['draftIds' => [$d->id], 'platforms' => []])->assertOk();

        $this->assertCount(0, $r->json('agendados'));
        $this->assertStringContainsString('vazia', $r->json('pulados.0.motivo'));
    }

    // ── 1. perfil explícito não vira o padrão ────────────────────────────────────────────────

    public function test_id_de_perfil_sem_correspondencia_e_erro_e_nada_e_agendado(): void
    {
        $d = $this->rascunho();
        $agendar = fn (array $profiles) => $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => now()->addHour()->toIso8601String(), 'platforms' => ['instagram'], 'profiles' => $profiles,
        ]);

        $agendar([99999])->assertStatus(422); // só inválido: antes virava lista vazia = perfil padrão
        $agendar([$this->a->id, 99999])->assertStatus(422); // um válido e um inválido: tudo ou nada
        $agendar([])->assertStatus(422); // escolha vazia não é "omitido"
        $agendar(['abc'])->assertStatus(422);
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [99999]])->assertStatus(422);

        $this->assertNull($d->fresh()->publish);
        $this->assertNull($d->fresh()->scheduled_at);
    }

    public function test_perfil_de_outra_marca_nao_vale(): void
    {
        $outra = Tenant::factory()->create();
        $alheio = Profile::create(['tenant_id' => $outra->id, 'name' => 'Alheio', 'zernio_profile_id' => 'zX', 'is_default' => true]);
        TenantScope::flushActiveTenantCache();
        $d = $this->rascunho();

        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$alheio->id]])->assertStatus(422);
    }

    public function test_perfis_omitidos_publicam_no_padrao(): void
    {
        $d = $this->rascunho();
        $this->enviar($d, ['platforms' => ['instagram']])->assertOk();
        $this->rodaOJob($d);

        $this->assertSame(['ig-zA'], $this->enviados);
    }

    public function test_perfil_excluido_antes_do_disparo_falha_e_nao_publica_em_outro(): void
    {
        $d = $this->rascunho();
        $this->actingAs($this->cliente)->postJson('/api/studio/schedule', [
            'draftId' => $d->id, 'scheduledAt' => now()->addHour()->toIso8601String(), 'platforms' => ['instagram'], 'profiles' => [$this->b->id],
        ])->assertOk();
        $this->assertSame(['Perfil B'], array_values($d->fresh()->publish['profile_names']));

        // O cliente exclui o perfil B; o horário chega.
        Profile::withoutGlobalScopes()->where('id', $this->b->id)->delete();
        Draft::withoutGlobalScopes()->where('id', $d->id)->update(['scheduled_at' => now()->subMinute()]);
        $this->artisan('reachyn:publish-due')->assertSuccessful();
        Queue::assertPushed(PublishDraftJob::class);
        $d = $this->rodaOJob($d);

        $this->assertSame([], $this->enviados, 'nenhum perfil pode receber o post no lugar do removido');
        $this->assertSame('done', $d->publish['state']);
        $r = $d->publish['results'][0];
        $this->assertFalse($r['ok']);
        $this->assertTrue($r['perfil_removido']);
        $this->assertSame($this->b->id, $r['profile_id']);
        $this->assertStringContainsString('Perfil B', $r['detail']);
        $this->assertSame('falhou', $d->status);
    }

    public function test_perfil_removido_nao_impede_os_que_ainda_existem(): void
    {
        $d = $this->rascunho();
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->a->id, $this->b->id]])->assertOk();
        Profile::withoutGlobalScopes()->where('id', $this->b->id)->delete();
        $d = $this->rodaOJob($d);

        $this->assertSame(['ig-zA'], $this->enviados); // A existe e foi escolhido
        $this->assertSame([true, false], array_column($d->publish['results'], 'ok'));
        $this->assertSame('parcial', $d->status);
    }

    // ── 2 e 3. chave por id, renomear, entregas por perfil + rede ───────────────────────────

    public function test_publicar_em_a_renomear_a_e_selecionar_a_e_b_so_b_recebe(): void
    {
        $d = $this->rascunho();

        // 1) publica só no A
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->a->id]])->assertOk();
        $d = $this->rodaOJob($d);
        $this->assertSame(['ig-zA'], $this->enviados);
        $this->assertArrayHasKey('id:'.$this->a->id.'|instagram', $d->publish['done']);

        // 2) renomeia o A
        Profile::withoutGlobalScopes()->where('id', $this->a->id)->update(['name' => 'Perfil A renomeado']);

        // 3) a tela recebe as entregas por perfil + rede: A entregue, B não
        $entregas = $this->actingAs($this->cliente)->getJson('/api/studio/draft?id='.$d->id)->assertOk()->json('draft.published_deliveries');
        $this->assertSame([['profile_id' => $this->a->id, 'profile' => 'Perfil A', 'platform' => 'instagram']], $entregas);

        // 4) seleciona A e B (sem autorizar repetição): só o B recebe
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->a->id, $this->b->id]])->assertOk();
        $d = $this->rodaOJob($d);
        $this->assertSame(['ig-zA', 'ig-zB'], $this->enviados);
        $skipped = collect($d->publish['results'])->keyBy('profile_id');
        $this->assertTrue($skipped[$this->a->id]['skipped']);
        $this->assertArrayNotHasKey('skipped', $skipped[$this->b->id]);

        // 5) nova tentativa depois de renomear de novo: ninguém recebe duas vezes
        Profile::withoutGlobalScopes()->where('id', $this->b->id)->update(['name' => 'Outro nome']);
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->a->id, $this->b->id]])->assertOk();
        $this->rodaOJob($d);
        $this->assertSame(['ig-zA', 'ig-zB'], $this->enviados);
    }

    public function test_autorizar_repeticao_vale_so_para_os_destinos_listados(): void
    {
        $d = $this->rascunho();
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->a->id]])->assertOk();
        $this->rodaOJob($d);

        // Autoriza repetir só no B (que nem recebeu ainda): o A, que já recebeu, segue protegido.
        $this->enviar($d, [
            'platforms' => ['instagram'], 'profiles' => [$this->a->id, $this->b->id],
            'republish_destinos' => [['profile_id' => $this->b->id, 'platform' => 'instagram']],
        ])->assertOk();
        $this->rodaOJob($d);
        $this->assertSame(['ig-zA', 'ig-zB'], $this->enviados);

        // Autoriza repetir no A: o A repete e o B (já entregue, não listado) não.
        $this->enviar($d, [
            'platforms' => ['instagram'], 'profiles' => [$this->a->id, $this->b->id],
            'republish_destinos' => [['profile_id' => $this->a->id, 'platform' => 'instagram']],
        ])->assertOk();
        $this->rodaOJob($d);
        $this->assertSame(['ig-zA', 'ig-zB', 'ig-zA'], $this->enviados);
    }

    public function test_republish_booleano_antigo_continua_valendo_para_todos(): void
    {
        $d = $this->rascunho();
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->a->id]])->assertOk();
        $this->rodaOJob($d);
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->a->id], 'republish' => true])->assertOk();
        $this->rodaOJob($d);

        $this->assertSame(['ig-zA', 'ig-zA'], $this->enviados);
    }

    public function test_registro_antigo_por_nome_continua_reconhecido(): void
    {
        $d = $this->rascunho(['publish' => ['done' => ['Perfil A|instagram' => ['id' => 'velho', 'url' => null, 'at' => now()->toIso8601String()]]]]);

        // A tela enxerga a entrega antiga como sendo do perfil que hoje tem esse nome.
        $this->assertSame([['profile_id' => $this->a->id, 'profile' => 'Perfil A', 'platform' => 'instagram']], PublishService::entregas($d));

        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->a->id, $this->b->id]])->assertOk();
        $this->rodaOJob($d);
        $this->assertSame(['ig-zB'], $this->enviados); // o A não repete
    }

    public function test_entregas_voltam_tambem_no_status_da_publicacao(): void
    {
        $d = $this->rascunho();
        $this->enviar($d, ['platforms' => ['instagram'], 'profiles' => [$this->b->id]])->assertOk();
        $this->rodaOJob($d);

        $this->actingAs($this->cliente)->getJson('/api/studio/publish-status?draftId='.$d->id)->assertOk()
            ->assertJsonPath('published_deliveries.0.profile_id', $this->b->id)
            ->assertJsonPath('published_deliveries.0.platform', 'instagram');
    }

    // ── 5. o lote não sobrescreve peça que mudou depois da releitura ─────────────────────────

    public function test_lote_nao_sobrescreve_peca_agendada_entre_a_releitura_e_a_gravacao(): void
    {
        $d = $this->rascunho(['media' => [['kind' => 'video', 'url' => 'https://s3.exemplo/v.mp4']], 'texts' => ['youtube' => 'texto']]);
        $reservado = now()->addDays(3)->startOfHour();

        // Depois de o lote reler as peças (já pronta) e antes do UPDATE dele, outro caminho agenda a mesma peça.
        $feito = false;
        DB::listen(function ($q) use (&$feito, $d, $reservado): void {
            if ($feito || ! str_contains($q->sql, '"scheduled_at" is not null')) {
                return;
            }
            $feito = true;
            DB::table('drafts')->where('id', $d->id)->update([
                'publish' => json_encode(['state' => 'scheduled', 'platforms' => ['youtube'], 'scheduled_at' => $reservado->toIso8601String()]),
                'scheduled_at' => $reservado,
            ]);
        });

        $r = $this->actingAs($this->cliente)->postJson('/api/studio/schedule-batch', ['draftIds' => [$d->id], 'timezone' => 'America/Sao_Paulo'])->assertOk();

        $this->assertTrue($feito);
        $this->assertCount(0, $r->json('agendados'));
        $this->assertStringContainsString('mudou', $r->json('pulados.0.motivo'));
        $this->assertSame($reservado->timestamp, $d->fresh()->scheduled_at->timestamp); // o horário do outro caminho vale
    }
}
