<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Organization;
use App\Models\Piloto;
use App\Models\PilotoRodada;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\Piloto\PilotoMotor;
use App\Services\ZernioService;
use App\Support\Piloto\Estados;
use App\Support\Piloto\OrcamentoDoPiloto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Revisão 9: C1 (referência por destino), C2 (formato acrescentado depois da aprovação) e C3 (dia que saiu da semana). */
class PilotoDestinosRevisao9Test extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $dono;

    private Profile $a;

    private Profile $b;

    private Profile $c;

    protected function setUp(): void
    {
        parent::setUp();
        config(['piloto.ativo' => true, 'services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x', 'filesystems.disks.media.url' => 'https://s3.exemplo.test/public']);
        Queue::fake();
        Http::fake(['*' => Http::response(['ok' => true])]);
        $org = Organization::factory()->paying('studio', 100000)->create();
        $this->tenant = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $this->dono = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $org->id, 'role' => 'operator']);
        $this->a = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal A', 'zernio_profile_id' => 'za', 'is_default' => true]);
        $this->b = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal B', 'zernio_profile_id' => 'zb', 'is_default' => false]);
        $this->c = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal C', 'zernio_profile_id' => 'zc', 'is_default' => false]);
    }

    private function piloto(array $extra = []): Piloto
    {
        return Piloto::create(array_merge([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->dono->id, 'nome' => 'Tec', 'assunto' => 'tecnologia', 'ativo' => false,
            'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$this->a->id, $this->b->id, $this->c->id],
            'config' => ['redes' => ['9:16' => ['instagram'], '16:9' => ['youtube']], 'semana' => [1 => [], 3 => []]],
        ], $extra));
    }

    // ───────────────────────── C1 ─────────────────────────

    /** Perfil A só tem YouTube conectado; B e C têm as duas redes. */
    private function zernio(): void
    {
        $z = \Mockery::mock(ZernioService::class);
        $z->shouldReceive('listAccounts')->andReturnUsing(fn ($zid) => $zid === 'za' ? [['platform' => 'youtube', '_id' => 'y']] : [['platform' => 'instagram', '_id' => 'i'], ['platform' => 'youtube', '_id' => 'y']]);
        $this->app->instance(ZernioService::class, $z);
    }

    /** @return array{0:PilotoRodada,1:Draft} peça com Instagram e YouTube falhos, os dois no perfil A */
    private function falhaNoPerfilA(): array
    {
        $this->zernio();
        $p = $this->piloto();
        $d = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['youtube' => 'T', 'instagram' => 'L'],
            'media' => [['id' => 'v', 'kind' => 'video', 'url' => 'https://s3.exemplo.test/public/v.mp4']],
            'publish' => ['state' => 'failed', 'error' => 'x', 'platforms' => ['instagram', 'youtube'], 'profile_ids' => [$this->a->id],
                'pares' => [['profile_id' => $this->a->id, 'platform' => 'instagram'], ['profile_id' => $this->a->id, 'platform' => 'youtube']]]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGENDADA, 'tema' => 't',
            'dados' => ['pecas' => ['9:16' => ['draft_id' => $d->id, 'fase' => 'pronta', 'situacao' => PilotoMotor::SIT_FALHOU]]]]);

        return [$r, $d];
    }

    /** @return array<string,string> rede => referência do destino */
    private function refs(PilotoRodada $r): array
    {
        $res = $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16'])
            ->assertStatus(422)->assertJsonPath('precisa_confirmar', true);
        // Só o Instagram pede decisão; a lista completa traz os dois pares com a referência de cada um.
        $this->assertSame(['instagram'], array_column($res->json('destinos_confirmar'), 'platform'));
        $this->assertSame(['instagram', 'youtube'], array_column($res->json('destinos'), 'platform'));

        return array_column($res->json('destinos'), 'ref', 'platform');
    }

    private function paresEnviados(Draft $d): array
    {
        return array_map(fn ($p) => [$p['profile_id'], $p['platform']], $d->fresh()->publish['pares'] ?? []);
    }

    public function test_trocar_so_o_instagram_nao_leva_o_youtube_do_mesmo_perfil(): void
    {
        [$r, $d] = $this->falhaNoPerfilA();
        $refs = $this->refs($r);
        $this->assertNotSame($refs['instagram'], $refs['youtube'], 'duas redes do mesmo perfil, duas referências');

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16', 'trocar' => [$refs['instagram'] => $this->b->id]])->assertOk();
        $this->assertEqualsCanonicalizing([[$this->b->id, 'instagram'], [$this->a->id, 'youtube']], $this->paresEnviados($d));
    }

    public function test_instagram_para_um_perfil_e_youtube_para_outro(): void
    {
        [$r, $d] = $this->falhaNoPerfilA();
        $refs = $this->refs($r);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16',
            'trocar' => [$refs['instagram'] => $this->b->id, $refs['youtube'] => $this->c->id]])->assertOk();
        $this->assertEqualsCanonicalizing([[$this->b->id, 'instagram'], [$this->c->id, 'youtube']], $this->paresEnviados($d));
    }

    public function test_cancelar_nao_gera_tentativa_e_confirmar_envia_exatamente_os_pares_exibidos(): void
    {
        [$r, $d] = $this->falhaNoPerfilA();
        $antes = $d->fresh()->publish;
        $refs = $this->refs($r); // abrir o diálogo e cancelar = só o 422 acima
        $this->assertSame($antes, $d->fresh()->publish, 'cancelar não cria tentativa');
        Queue::assertNothingPushed();

        // O diálogo exibe: Instagram → B (escolhido) e YouTube → A (fica). Confirmar envia exatamente isso.
        $exibidos = [[$this->b->id, 'instagram'], [$this->a->id, 'youtube']];
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16', 'trocar' => [$refs['instagram'] => $this->b->id]])
            ->assertOk()->assertJsonCount(2, 'destinos');
        $this->assertEqualsCanonicalizing($exibidos, $this->paresEnviados($d));
    }

    public function test_referencia_de_outra_tentativa_ou_inventada_nao_envia_nada(): void
    {
        [$r, $d] = $this->falhaNoPerfilA();
        $refs = $this->refs($r);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16', 'trocar' => ['7' => $this->b->id]])
            ->assertStatus(422)->assertJsonPath('desatualizada', true);

        // A tentativa mudou (nova falha, outros pares): a referência antiga deixa de valer.
        $d->update(['publish' => ['state' => 'failed', 'error' => 'outro', 'platforms' => ['instagram'], 'pares' => [['profile_id' => $this->a->id, 'platform' => 'instagram']], 'attempt_id' => 'nova']]);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16', 'trocar' => [$refs['instagram'] => $this->b->id]])
            ->assertStatus(422)->assertJsonPath('desatualizada', true);
        $this->assertSame('failed', $d->fresh()->publish['state']);
    }

    // ───────────────────────── C2 ─────────────────────────

    /** Peça aprovada com 9:16 + Instagram, e o piloto passa a ter também 16:9 + YouTube. */
    private function pecaAprovadaDepoisDeAcrescentarFormato(string $estado = Estados::PRODUCAO): array
    {
        $p = $this->piloto();
        $dados = PilotoMotor::comAprovacao($p, ['dia' => 1, 'pecas' => ['9:16' => ['fase' => 'pronta']]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => $estado, 'tema' => 't', 'dados' => $dados,
            'roteiro' => [['caption' => 'a', 'script' => 'Frase.'], ['caption' => 'b', 'script' => 'Outra.']]]);
        $p->update(['formatos' => ['9:16', '16:9']]);

        return [$p->fresh(), $r->fresh()];
    }

    public function test_formato_acrescentado_depois_da_aprovacao_nao_produz_nem_resolve_rede(): void
    {
        [$p, $r] = $this->pecaAprovadaDepoisDeAcrescentarFormato();
        $dados = (array) $r->dados;

        $this->assertSame(['9:16'], PilotoMotor::formatosDaPeca($p, $dados));
        $this->assertSame([], PilotoMotor::redesDoFormato($p, $dados, '16:9'), 'YouTube não aprovado não é destino elegível');
        $this->assertSame(['instagram'], PilotoMotor::redesDoFormato($p, $dados, '9:16'));
        $this->assertNull(OrcamentoDoPiloto::formatoDaVez(PilotoMotor::pilotoDaPeca($p, $dados), $r), 'a produção não pede o 16:9');

        // Peça ainda não aprovada herda a configuração de agora, com os dois formatos.
        $this->assertSame(['9:16', '16:9'], PilotoMotor::formatosDaPeca($p, ['dia' => 1]));

        // Próxima etapa: com o 9:16 pronto a peça vai à vitrine, sem tocar no 16:9.
        $this->app->make(PilotoMotor::class)->avancar($p, $this->dono, $r);
        $r->refresh();
        $this->assertSame(Estados::VITRINE, $r->estado, (string) $r->erro);
        $this->assertArrayNotHasKey('16:9', (array) $r->dados['pecas']);
        $this->assertFalse($p->isDirty(), 'o piloto não foi alterado pela cópia da peça');
    }

    public function test_aplicar_separa_a_producao_do_formato_novo_da_distribuicao(): void
    {
        [$p, $r] = $this->pecaAprovadaDepoisDeAcrescentarFormato();

        $lista = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", [])->assertStatus(422)->assertJsonPath('precisa_confirmar', true);
        $item = $lista->json('afetadas.0');
        $this->assertSame($r->id, $item['id']);
        $this->assertContains('formatos', $item['mudou']);
        $this->assertSame('16:9', $item['formatos_novos'][0]['formato']);
        $this->assertSame(['youtube'], $item['formatos_novos'][0]['redes']);
        $this->assertArrayHasKey('custo_adicional', $item['formatos_novos'][0], 'o custo adicional previsto vem na lista');
        $versao = $lista->json('versao');

        // Só liberar a produção: o 16:9 pode ser renderizado, mas sem nenhuma rede.
        $res = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['produzir_formatos' => true, 'versao' => $versao])->assertOk();
        $aprovado = $r->fresh()->dados['aprovado'];
        $this->assertSame(['9:16', '16:9'], $aprovado['formatos']);
        $this->assertSame([], $aprovado['redes']['16:9'], 'renderizar não distribui');
        $this->assertSame([], PilotoMotor::redesDoFormato($p->fresh(), (array) $r->fresh()->dados, '16:9'));
        $this->assertSame('16:9', OrcamentoDoPiloto::formatoDaVez(PilotoMotor::pilotoDaPeca($p->fresh(), (array) $r->fresh()->dados), $r->fresh()));
        // A rede nova segue pendente de confirmação.
        $this->assertContains('redes', $res->json('afetadas.0.mudou'));

        // Confirmando a distribuição, o YouTube entra.
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $res->json('versao')])->assertOk();
        $this->assertSame(['youtube'], PilotoMotor::redesDoFormato($p->fresh(), (array) $r->fresh()->dados, '16:9'));
    }

    public function test_confirmar_a_distribuicao_nao_libera_o_formato_novo(): void
    {
        [$p, $r] = $this->pecaAprovadaDepoisDeAcrescentarFormato();
        $versao = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", [])->json('versao');
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $versao])->assertOk();
        $this->assertSame(['9:16'], $r->fresh()->dados['aprovado']['formatos']);
        $this->assertSame([], PilotoMotor::redesDoFormato($p->fresh(), (array) $r->fresh()->dados, '16:9'));
    }

    public function test_formato_novo_nao_vale_para_peca_que_ja_passou_da_producao(): void
    {
        [$p] = $this->pecaAprovadaDepoisDeAcrescentarFormato(Estados::ESTOQUE);
        $res = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", [])->assertStatus(422);
        $this->assertSame([], $res->json('afetadas'), 'nada a oferecer: a peça só mantém o que foi aprovado');
    }

    // ───────────────────────── C3 ─────────────────────────

    /** Peça aprovada na segunda (dia 1); a semana passa a ter só a quarta (dia 3). */
    private function pecaComDiaRemovido(): array
    {
        $p = $this->piloto();
        $dados = PilotoMotor::comAprovacao($p, ['dia' => 1, 'pecas' => ['9:16' => ['fase' => 'pronta']]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ESTOQUE, 'tema' => 't', 'dados' => $dados]);
        $p->update(['config' => ['redes' => ['9:16' => ['instagram']], 'semana' => [3 => []]]]);

        return [$p->fresh(), $r];
    }

    private function lista(Piloto $p): array
    {
        return $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", [])->assertStatus(422)->json();
    }

    public function test_dia_removido_exige_novo_dia_ou_manter_explicito(): void
    {
        [$p, $r] = $this->pecaComDiaRemovido();
        $lista = $this->lista($p);
        $item = $lista['afetadas'][0];
        $this->assertTrue($item['dia_saiu']);
        $this->assertSame('Segunda', $item['antes']['dia']);
        $this->assertNull($item['depois']['dia'], 'o "depois" depende da escolha');
        $this->assertSame([3], array_column($item['dias_disponiveis'], 'dia'));

        // Sem escolher: 422 e a peça continua com a data.
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $lista['versao']])
            ->assertStatus(422)->assertJsonPath('precisa_dia', true)->assertJsonPath('rodadas_sem_dia', [$r->id]);
        $this->assertSame(1, $r->fresh()->dados['aprovado']['dia']);
        // Dia que não está na semana também não vale.
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $lista['versao'], 'dias' => [$r->id => 5]])->assertStatus(422);

        // Escolhendo a quarta, a peça passa para ela.
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $lista['versao'], 'dias' => [$r->id => 3]])->assertOk();
        $this->assertSame(3, $r->fresh()->dados['aprovado']['dia']);
    }

    public function test_manter_a_data_e_decisao_explicita(): void
    {
        [$p, $r] = $this->pecaComDiaRemovido();
        $versao = $this->lista($p)['versao'];
        $res = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $versao, 'dias' => [$r->id => 'manter']])->assertOk();
        $this->assertSame(1, $r->fresh()->dados['aprovado']['dia']);
        $this->assertSame(1, $res->json('aplicadas'));
    }

    public function test_confirmacao_desatualizada_de_outra_aba_recebe_409_e_nao_muda_nada(): void
    {
        [$p, $r] = $this->pecaComDiaRemovido();
        $versao = $this->lista($p)['versao'];

        // Outra aba salva um novo calendário (sexta entra) depois que esta lista foi aberta.
        $p->update(['config' => ['redes' => ['9:16' => ['instagram']], 'semana' => [3 => [], 5 => []]]]);

        $res = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $versao, 'dias' => [$r->id => 3]])
            ->assertStatus(409)->assertJsonPath('desatualizada', true);
        $this->assertNotSame($versao, $res->json('versao'));
        $this->assertSame([3, 5], array_column($res->json('afetadas.0.dias_disponiveis'), 'dia'), 'a lista nova vem na resposta');
        $this->assertSame(1, $r->fresh()->dados['aprovado']['dia']);

        // Sem versão: também não aplica.
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'dias' => [$r->id => 3]])->assertStatus(422);
        $this->assertSame(1, $r->fresh()->dados['aprovado']['dia']);
    }

    public function test_a_resposta_devolve_as_pecas_que_restaram(): void
    {
        [$p, $r1] = $this->pecaComDiaRemovido();
        $dados2 = PilotoMotor::comAprovacao($this->piloto(['config' => ['redes' => ['9:16' => ['instagram']], 'semana' => [2 => []]]]), ['dia' => 2, 'pecas' => ['9:16' => ['fase' => 'pronta']]]);
        $r2 = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ESTOQUE, 'tema' => 'outra', 'dados' => $dados2]);
        $lista = $this->lista($p);
        $this->assertEqualsCanonicalizing([$r1->id, $r2->id], array_column($lista['afetadas'], 'id'));

        $res = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $lista['versao'], 'rodadas' => [$r1->id], 'dias' => [$r1->id => 3]])->assertOk();
        $this->assertSame(1, $res->json('aplicadas'));
        $this->assertSame([$r2->id], array_column($res->json('afetadas'), 'id'), 'a que ficou segue na lista, com a versão nova');
        $this->assertNotSame($lista['versao'], $res->json('versao'));
    }
}
