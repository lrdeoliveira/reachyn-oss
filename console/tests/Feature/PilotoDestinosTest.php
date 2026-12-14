<?php

namespace Tests\Feature;

use App\Jobs\PublishDraftJob;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Piloto;
use App\Models\Profile;
use App\Models\Publication;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\Piloto\PilotoMotor;
use App\Services\PublishService;
use App\Services\ZernioService;
use App\Support\Piloto\Estados;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

/** Revisão 8, B1 (pares exatos), B2 (destinos aprovados) e B8 (recuperação com confirmação). */
class PilotoDestinosTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $dono;

    private Profile $p1;

    private Profile $p2;

    protected function setUp(): void
    {
        parent::setUp();
        config(['piloto.ativo' => true, 'services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
        Queue::fake();
        Http::fake(['*' => Http::response(['ok' => true])]);
        $org = Organization::factory()->paying('studio', 100000)->create();
        $this->tenant = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $this->dono = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $org->id, 'role' => 'operator']);
        $this->p1 = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal 1', 'zernio_profile_id' => 'z1', 'is_default' => true]);
        $this->p2 = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal 2', 'zernio_profile_id' => 'z2', 'is_default' => false]);
    }

    private function piloto(array $extra = []): Piloto
    {
        return Piloto::create(array_merge([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->dono->id, 'nome' => 'Tec', 'assunto' => 'tecnologia', 'ativo' => false,
            'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$this->p1->id, $this->p2->id],
            'config' => ['redes' => ['9:16' => ['youtube', 'instagram']], 'semana' => [1 => ['perfis' => [$this->p2->id]], 3 => []]],
        ], $extra));
    }

    private function rascunhoComPublish(array $publish): Draft
    {
        return Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['youtube' => 'T', 'instagram' => 'L'], 'publish' => $publish]);
    }

    private function pares(Draft $d): array
    {
        return array_map(fn ($a) => [$a['profile_id'], $a['platform']], PilotoMotor::destinosFalhos($d->fresh()));
    }

    /** B1: IG do perfil 1 + YT do perfil 2, queda antes da primeira resposta = exatamente 2 destinos (não 4). */
    public function test_queda_do_job_oferece_so_os_pares_originais(): void
    {
        $d = $this->rascunhoComPublish(['state' => 'running', 'platforms' => ['instagram', 'youtube'], 'profile_ids' => [(string) $this->p1->id, (string) $this->p2->id],
            'pares' => [['profile_id' => $this->p1->id, 'platform' => 'instagram'], ['profile_id' => $this->p2->id, 'platform' => 'youtube']],
            'destinos' => ['id:'.$this->p1->id.'|instagram', 'id:'.$this->p2->id.'|youtube']]);
        (new PublishDraftJob($d->id))->failed(new \RuntimeException('caiu'));

        $p = $d->fresh()->publish;
        $this->assertCount(2, $p['pares'], 'os pares sobrevivem à falha do job');
        $this->assertSame([[$this->p1->id, 'instagram'], [$this->p2->id, 'youtube']], $this->pares($d));

        // Depois do primeiro sucesso (instagram do perfil 1 registrado em `done`): resta 1.
        $d2 = $this->rascunhoComPublish($p + ['done' => [PublishService::chaveFeito($this->p1->id, '', 'instagram') => ['id' => 'x', 'profile_id' => $this->p1->id, 'profile' => 'Canal 1', 'platform' => 'instagram']]]);
        $this->assertSame([[$this->p2->id, 'youtube']], $this->pares($d2));
    }

    /** B1: o ensaio da revisão (destinos com as chaves e nenhum `pares`) também dá 2, e falha completa idem. */
    public function test_chaves_de_destinos_e_falha_completa_sem_recombinar(): void
    {
        $d = $this->rascunhoComPublish(['state' => 'failed', 'profile_ids' => [$this->p1->id, $this->p2->id], 'platforms' => ['instagram', 'youtube'],
            'destinos' => [PublishService::chaveFeito($this->p1->id, '', 'instagram'), PublishService::chaveFeito($this->p2->id, '', 'youtube')]]);
        $this->assertSame([[$this->p1->id, 'instagram'], [$this->p2->id, 'youtube']], $this->pares($d));

        $completa = $this->rascunhoComPublish(['state' => 'done', 'pares' => [['profile_id' => $this->p1->id, 'platform' => 'instagram']], 'results' => [
            ['platform' => 'instagram', 'profile_id' => $this->p1->id, 'ok' => false, 'detail' => 'recusou'],
        ]]);
        $this->assertSame([[$this->p1->id, 'instagram']], $this->pares($completa));
    }

    /** B1: o envio grava os pares em todos os estados (enfileirado e agendado), exatos ou perfis × redes. */
    public function test_envio_grava_os_pares_originais(): void
    {
        $d = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['youtube' => 'T', 'instagram' => 'L'],
            'media' => [['id' => 'v', 'kind' => 'video', 'url' => 'https://s3.exemplo.test/public/v.mp4']]]);
        config(['filesystems.disks.media.url' => 'https://s3.exemplo.test/public']);
        $this->actingAs($this->dono)->postJson('/api/studio/submit', [
            'draftId' => $d->id, 'platforms' => ['instagram', 'youtube'], 'profiles' => [$this->p1->id, $this->p2->id],
            'destinos' => [['profile_id' => $this->p1->id, 'platform' => 'instagram'], ['profile_id' => $this->p2->id, 'platform' => 'youtube']],
        ])->assertOk();
        $this->assertSame([['profile_id' => $this->p1->id, 'platform' => 'instagram'], ['profile_id' => $this->p2->id, 'platform' => 'youtube']], $d->fresh()->publish['pares']);

        $e = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['youtube' => 'T'],
            'media' => [['id' => 'v', 'kind' => 'video', 'url' => 'https://s3.exemplo.test/public/v.mp4']]]);
        $this->actingAs($this->dono)->postJson('/api/studio/schedule', [
            'draftId' => $e->id, 'platforms' => ['youtube'], 'profiles' => [$this->p1->id, $this->p2->id], 'scheduledAt' => now()->addDay()->toIso8601String(),
        ])->assertOk();
        $this->assertCount(2, $e->fresh()->publish['pares']);
    }

    /** B1: registro antigo, sem pares, com dois perfis: pede confirmação em vez de combinar. */
    public function test_legado_com_varios_perfis_pede_confirmacao(): void
    {
        $d = $this->rascunhoComPublish(['state' => 'failed', 'profile_ids' => [$this->p1->id, $this->p2->id], 'platforms' => ['instagram', 'youtube'], 'error' => 'x']);
        $falhos = PilotoMotor::destinosFalhos($d);
        $this->assertCount(2, $falhos, 'uma entrada por rede, não 4');
        $this->assertSame([null, null], array_column($falhos, 'profile_id'));
        $this->assertTrue($falhos[0]['ambiguo']);

        // Com um perfil só, perfis × redes é a seleção: sem ambiguidade.
        $um = $this->rascunhoComPublish(['state' => 'failed', 'profile_ids' => [$this->p1->id], 'platforms' => ['instagram', 'youtube'], 'error' => 'x']);
        $this->assertSame([[$this->p1->id, 'instagram'], [$this->p1->id, 'youtube']], $this->pares($um));
    }

    private function rodadaFalha(array $publish): array
    {
        $p = $this->piloto();
        $d = $this->rascunhoComPublish($publish);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGENDADA, 'tema' => 't',
            'dados' => ['pecas' => ['9:16' => ['draft_id' => $d->id, 'fase' => 'pronta', 'situacao' => PilotoMotor::SIT_FALHOU]]]]);

        return [$r, $d];
    }

    private function zernioSemContas(): void
    {
        $z = \Mockery::mock(ZernioService::class);
        $z->shouldReceive('listAccounts')->andReturn([['platform' => 'instagram', '_id' => 'a'], ['platform' => 'youtube', '_id' => 'b']]);
        $this->app->instance(ZernioService::class, $z);
    }

    /** B8: legado sem perfil: o 422 lista os destinos com referência estável; cancelar = zero tentativas; confirmar = pares do diálogo. */
    public function test_troca_em_registro_legado_sem_id_e_cancelar_nao_cria_tentativa(): void
    {
        $this->zernioSemContas();
        [$r, $d] = $this->rodadaFalha(['state' => 'failed', 'error' => 'x', 'profile_ids' => [$this->p1->id, $this->p2->id], 'platforms' => ['instagram', 'youtube']]);
        $texts = ['youtube' => 'T', 'instagram' => 'L'];
        $d->update(['media' => [['id' => 'v', 'kind' => 'video', 'url' => 'https://s3.exemplo.test/public/v.mp4']], 'texts' => $texts]);
        config(['filesystems.disks.media.url' => 'https://s3.exemplo.test/public']);

        $res = $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16'])
            ->assertStatus(422)->assertJsonPath('precisa_confirmar', true);
        $porRede = array_column($res->json('destinos_confirmar'), 'ref', 'platform');
        $this->assertEqualsCanonicalizing(['instagram', 'youtube'], array_keys($porRede));
        $this->assertCount(2, array_unique($porRede), 'uma referência por destino');
        $this->assertCount(2, $res->json('perfis'));
        $before = $d->fresh()->publish;
        $this->assertSame('failed', $before['state'], 'cancelar o diálogo = nenhuma tentativa');

        // Confirmar com exatamente os pares do diálogo: instagram no perfil 1, youtube no perfil 2.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16',
            'trocar' => [$porRede['instagram'] => $this->p1->id, $porRede['youtube'] => $this->p2->id]])->assertOk();
        $pub = $d->fresh()->publish;
        $this->assertSame('running', $pub['state']);
        $this->assertEqualsCanonicalizing([['profile_id' => $this->p1->id, 'platform' => 'instagram'], ['profile_id' => $this->p2->id, 'platform' => 'youtube']], $pub['pares']);
    }

    /** B2: peça aprovada usa os perfis gravados mesmo que a semana mude; a não aprovada herda a atual. */
    public function test_peca_aprovada_usa_os_destinos_gravados(): void
    {
        $p = $this->piloto();
        $dados = ['dia' => 1];
        $this->assertSame([$this->p2->id], PilotoMotor::perfisDaPeca($p, $dados));
        $dados = PilotoMotor::comAprovacao($p, $dados);
        $this->assertSame(1, $dados['aprovado']['dia']);
        $this->assertSame(['youtube', 'instagram'], $dados['aprovado']['redes']['9:16']);

        $p->update(['config' => ['redes' => ['9:16' => ['youtube']], 'semana' => [3 => ['perfis' => [$this->p1->id]]]]]);
        $this->assertSame([$this->p2->id], PilotoMotor::perfisDaPeca($p->fresh(), $dados), 'a peça aprovada mantém o que foi aprovado');
        $this->assertSame([$this->p1->id], PilotoMotor::perfisDaPeca($p->fresh(), ['dia' => 3]), 'sem aprovação herda a configuração atual');
        $this->assertSame(['youtube', 'instagram'], PilotoMotor::redesDoFormato($p->fresh(), $dados, '9:16'));
    }

    /** B2: aprovar o roteiro grava; salvar o piloto lista as peças afetadas sem mudar os destinos; aplicar exige confirmação. */
    public function test_salvar_o_piloto_lista_afetadas_e_aplicar_pede_confirmacao(): void
    {
        $p = $this->piloto();
        $x = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_ROTEIRO, 'tema' => 'tema', 'dados' => ['dia' => 1],
            'roteiro' => [['caption' => 'a', 'script' => 'Frase.'], ['caption' => 'b', 'script' => 'Outra.']]]);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$x->id}/aprovar-roteiro", [])->assertOk();
        $aprovado = $x->fresh()->dados['aprovado'];
        $this->assertSame([$this->p2->id], $aprovado['perfis']);

        // Troca a semana: segunda sai, quarta com o perfil 1.
        $corpo = ['id' => $p->id, 'nome' => 'Tec', 'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$this->p1->id, $this->p2->id],
            'config' => ['redes' => ['9:16' => ['youtube', 'instagram']], 'semana' => [3 => ['perfis' => [$this->p1->id]]]]];
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', $corpo)->assertOk();
        $this->assertSame([$x->id], array_column($res->json('afetadas'), 'id'));
        $this->assertSame($aprovado['perfis'], $x->fresh()->dados['aprovado']['perfis'], 'os destinos da peça não mudaram');

        // Sem confirmar: nada muda.
        $pedido = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", [])->assertStatus(422)->assertJsonPath('precisa_confirmar', true);
        $this->assertSame([$this->p2->id], $x->fresh()->dados['aprovado']['perfis']);
        // Confirmando (com a versão da lista exibida): a peça passa para a configuração nova.
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $pedido->json('versao'), 'dias' => [$x->id => 3]])->assertOk()->assertJsonPath('aplicadas', 1);
        $this->assertSame([$this->p1->id], $x->fresh()->dados['aprovado']['perfis'], 'perfis de quarta, o dia escolhido');
        $this->assertSame(3, $x->fresh()->dados['aprovado']['dia']);
    }

    /** B2: o dia gravado manda no agendamento mesmo depois de sair da semana. */
    public function test_dia_gravado_vence_a_semana_nova_no_agendamento(): void
    {
        $this->p1->update(['canal' => ['horarios' => ['12:00']]]);
        $p = $this->piloto(['profile_ids' => [$this->p1->id], 'config' => ['redes' => ['9:16' => ['youtube']], 'semana' => [1 => []]]]);
        $d = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['youtube' => 'T'],
            'media' => [['id' => 'v', 'kind' => 'video', 'url' => 'https://s3.exemplo.test/public/f.mp4']]]);
        config(['filesystems.disks.media.url' => 'https://s3.exemplo.test/public']);
        $dados = PilotoMotor::comAprovacao($p, ['dia' => 1, 'pecas' => ['9:16' => ['draft_id' => $d->id, 'fase' => 'pronta']]]);
        $p->update(['ativo' => true, 'config' => ['redes' => ['9:16' => ['youtube']], 'semana' => [3 => []]]]); // segunda saiu, quarta entrou
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ESTOQUE, 'tema' => 't', 'dados' => $dados]);
        $this->artisan('reachyn:piloto-tique')->assertSuccessful();
        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado, (string) $r->erro);
        $this->assertSame(1, CarbonImmutable::parse($r->agendada_para)->setTimezone('America/Sao_Paulo')->dayOfWeekIso, 'segue na segunda gravada, não na quarta');
    }

    /** B2: republicar no Histórico com a conta externa trocada pede confirmação com a antiga e a nova. */
    public function test_historico_pede_confirmacao_quando_a_conta_externa_mudou(): void
    {
        $z = \Mockery::mock(ZernioService::class);
        $z->shouldReceive('listAccounts')->andReturn([['platform' => 'instagram', '_id' => 'conta-nova']]);
        $z->shouldReceive('createPost')->andReturn(['ok' => true, 'id' => 'p', 'url' => 'https://r/p']);
        $this->app->instance(ZernioService::class, $z);
        $d = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['instagram' => 'texto']]);
        $pub = Publication::record($this->tenant->id, 'draft', $d->id, 'k', 'texto', [], [
            ['platform' => 'instagram', 'ok' => true, 'id' => 'p0', 'text' => 'texto', 'profile_id' => $this->p1->id, 'profile' => 'Canal 1', 'account_id' => 'conta-velha'],
        ]);
        $this->assertSame('conta-velha', $pub->networks[0]['account_id']);

        $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/republish", ['profile_id' => $this->p1->id])
            ->assertStatus(422)->assertJsonPath('precisa_confirmar_conta', true)
            ->assertJsonPath('contas.0.conta_anterior', 'conta-velha')->assertJsonPath('contas.0.conta_nova', 'conta-nova');
        $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/republish", ['profile_id' => $this->p1->id, 'confirmar_conta' => 'conta-nova'])->assertOk();
    }

    /** @return array{0:Publication,1:MockInterface} */
    private function historicoComConta(array|\Closure $contas, string $rota = 'republish'): array
    {
        $z = \Mockery::mock(ZernioService::class);
        $z->shouldReceive('listAccounts')->andReturnUsing(is_array($contas) ? fn () => $contas : $contas);
        $this->app->instance(ZernioService::class, $z);
        $d = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['instagram' => 'texto']]);
        $pub = Publication::record($this->tenant->id, 'draft', $d->id, 'k', 'texto', [], [
            ['platform' => 'instagram', 'ok' => false, 'id' => 'p0', 'text' => 'texto', 'profile_id' => $this->p1->id, 'profile' => 'Canal 1', 'account_id' => 'conta-A'],
        ]);

        return [$pub, $z];
    }

    /** C5: troca A→B confirmada com o id exato envia; o 422 traz o nome da conta nova. */
    public function test_historico_troca_confirmada_com_o_id_exato_envia(): void
    {
        [$pub, $z] = $this->historicoComConta([['platform' => 'instagram', '_id' => 'conta-B', 'name' => 'Loja B']]);
        $z->shouldReceive('createPost')->once()->withArgs(fn ($plat, $conta) => $conta === 'conta-B')->andReturn(['ok' => true, 'id' => 'p', 'url' => 'https://r/p']);

        foreach (['retry', 'republish'] as $acao) {
            $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/{$acao}", ['profile_id' => $this->p1->id])
                ->assertStatus(422)->assertJsonPath('precisa_confirmar_conta', true)
                ->assertJsonPath('contas.0.conta_nova', 'conta-B')->assertJsonPath('contas.0.conta_nova_nome', 'Loja B');
        }
        // `true` solto não vale: precisa do id da conta.
        $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/retry", ['profile_id' => $this->p1->id, 'confirmar_conta' => true])->assertStatus(422);
        $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/retry", ['profile_id' => $this->p1->id, 'confirmar_conta' => 'conta-B'])->assertOk();
    }

    /** C5: a pessoa confirmou B, mas a conta já virou C: 422 de novo com C, nada enviado. */
    public function test_historico_confirmacao_de_conta_que_ja_virou_outra_volta_422(): void
    {
        [$pub, $z] = $this->historicoComConta([['platform' => 'instagram', '_id' => 'conta-C', 'name' => 'Loja C']]);
        $z->shouldReceive('createPost')->never();

        foreach (['retry', 'republish'] as $acao) {
            $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/{$acao}", ['profile_id' => $this->p1->id, 'confirmar_conta' => 'conta-B'])
                ->assertStatus(422)->assertJsonPath('precisa_confirmar_conta', true)->assertJsonPath('contas.0.conta_nova', 'conta-C');
        }
        $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/repost", ['profile_id' => $this->p1->id, 'platforms' => ['instagram'], 'confirmar_conta' => 'conta-B'])
            ->assertStatus(422)->assertJsonPath('contas.0.conta_nova', 'conta-C');
    }

    /** C5: consulta de contas que falha é inconclusiva: não envia (retry, republish e repost). */
    public function test_historico_consulta_de_contas_falhando_nao_envia(): void
    {
        $chamadas = 0;
        [$pub, $z] = $this->historicoComConta(function () use (&$chamadas) {
            $chamadas++;
            if ($chamadas === 1) {
                throw new \RuntimeException('zernio fora do ar');
            }

            return [['platform' => 'instagram', '_id' => 'conta-B']];
        });
        $z->shouldReceive('createPost')->never();

        foreach (['retry', 'republish'] as $acao) {
            $chamadas = 0;
            $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/{$acao}", ['profile_id' => $this->p1->id, 'confirmar_conta' => 'conta-B'])
                ->assertStatus(503)->assertJsonPath('conta_inconclusiva', true)
                ->assertJsonPath('error', fn ($e) => str_contains($e, 'Não deu para conferir a conta agora'));
        }
        $chamadas = 0;
        $this->actingAs($this->dono)->postJson("/api/publications/{$pub->id}/repost", ['profile_id' => $this->p1->id, 'platforms' => ['instagram']])
            ->assertStatus(503)->assertJsonPath('conta_inconclusiva', true);
    }
}
