<?php

namespace Tests\Feature;

use App\Jobs\GenerateCenaQuadroJob;
use App\Jobs\GenerateVoxSceneJob;
use App\Models\CreditTransaction;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Piloto;
use App\Models\PilotoRodada;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\CreditWallet;
use App\Services\Piloto\PilotoMotor;
use App\Services\UsageService;
use App\Support\DebitosDoContexto;
use App\Support\Piloto\Agenda;
use App\Support\Piloto\Estados;
use App\Support\Piloto\EstiloDaPeca;
use App\Support\Piloto\OrcamentoDoPiloto;
use App\Support\Piloto\PrevisaoDeCusto;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Revisão 7: orçamento semanal do piloto (A3) e consultas do resumo (A8).
 */
class PilotoOrcamentoTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Tenant $tenant;

    private User $dono;

    private Profile $perfil;

    protected function setUp(): void
    {
        parent::setUp();
        config(['piloto.ativo' => true, 'services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
        Queue::fake();
        Http::fake();
        $this->org = Organization::factory()->paying('studio', 100000)->create();
        [$this->tenant, $this->dono, $this->perfil] = $this->marca($this->org);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array{0:Tenant,1:User,2:Profile} */
    private function marca(Organization $org): array
    {
        $t = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $u = User::factory()->create(['tenant_id' => $t->id, 'organization_id' => $org->id, 'role' => 'operator']);
        $pf = Profile::create(['tenant_id' => $t->id, 'name' => 'Canal', 'zernio_profile_id' => 'zp'.$t->id, 'is_default' => true]);

        return [$t, $u, $pf];
    }

    private function piloto(Tenant $t, User $u, Profile $pf, array $extra = []): Piloto
    {
        return Piloto::create(array_merge([
            'tenant_id' => $t->id, 'user_id' => $u->id, 'nome' => 'Tec', 'assunto' => 'tecnologia', 'ativo' => true,
            'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$pf->id], 'teto_semanal' => 100,
            'config' => ['cenas' => 2, 'duracao' => '5', 'modelo' => 'vid-vox', 'semana' => [Agenda::dias(1)[0] => ['estilo' => EstiloDaPeca::VOX]]],
        ], $extra));
    }

    private function rodada(Piloto $p, string $estado, array $extra = []): PilotoRodada
    {
        return $p->rodadas()->create(array_merge(['tenant_id' => $p->tenant_id, 'estado' => $estado, 'tema' => 'tema'], $extra));
    }

    /** Lançamento no extrato da marca, como o UsageService faria. */
    private function lancar(Tenant $t, int $delta, string $tipo = 'debit_generation', array $meta = [], ?string $quando = null, string $geracao = 'video', ?int $desfaz = null): int
    {
        if ($desfaz !== null) {
            $meta['estorna_debito'] = (string) $desfaz;
        }

        return (int) DB::table('credit_transactions')->insertGetId([
            'organization_id' => $t->organization_id, 'tenant_id' => $t->id, 'delta' => $delta, 'balance_after' => 0,
            'type' => $tipo, 'reference_type' => $delta > 0 ? 'generation_refund' : 'generation', 'reference_id' => $geracao,
            'meta' => json_encode($meta), 'created_at' => $quando ?? now(),
        ]);
    }

    /** Gasta `$n` créditos como se uma etapa da peça tivesse rodado. */
    private function gastar(Piloto $p, PilotoRodada $r, int $n, string $etapa = 'producao'): int
    {
        $marca = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        $debito = $this->lancar($p->tenant, -$n, 'debit_generation', ['piloto_rodada' => $r->id]);
        OrcamentoDoPiloto::fechar($p, $r, $etapa, '9:16', $marca);

        return $debito;
    }

    public function test_noventa_e_cinco_mais_vinte_nao_dispara_a_etapa(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['config' => ['cenas' => 2, 'duracao' => '5', 'modelo' => 'vid-vox', 'conferir_quadros' => true, 'semana' => [Agenda::dias(1)[0] => ['estilo' => EstiloDaPeca::VOX]]]]);
        $d = Draft::create(['tenant_id' => $this->tenant->id, 'title' => 'x']);
        $r = $this->rodada($p, Estados::PRODUCAO, ['dados' => ['pecas' => ['9:16' => ['fase' => 'pedir_cenas', 'draft_id' => $d->id]]]]);
        $this->gastar($p, $r, 95);
        $this->assertSame(95, OrcamentoDoPiloto::gastoDaSemana($p));
        // A etapa precisa de mais do que os 5 créditos que sobram (mesmo com a previsão incompleta, 95 < 100 só passa se couber).
        $previsto = OrcamentoDoPiloto::previsaoDaEtapa($p, $r->refresh());
        $this->assertGreaterThan(5, $previsto, 'o teste precisa de uma etapa que custa mais do que sobra');

        $motivo = OrcamentoDoPiloto::confere($p, $r);
        $this->assertStringContainsString('faltam 5 de 100', (string) $motivo);

        $this->artisan('reachyn:piloto-tique')->assertSuccessful();
        $r->refresh();
        $this->assertSame('pedir_cenas', $r->dados['pecas']['9:16']['fase']);
        $this->assertSame(0, (int) $r->tentativas);
        $this->assertStringContainsString('faltam 5', (string) $r->dados['pausa']['motivo']);
        $this->assertStringContainsString('faltam 5', (string) $p->refresh()->aviso);
        Http::assertNothingSent();
    }

    public function test_etapa_que_cabe_no_teto_e_liberada_e_limpa_a_pausa(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 1000]);
        $d = Draft::create(['tenant_id' => $this->tenant->id, 'title' => 'x']);
        $r = $this->rodada($p, Estados::PRODUCAO, ['dados' => ['pausa' => ['motivo' => 'velho'], 'pecas' => ['9:16' => ['fase' => 'pedir_cenas', 'draft_id' => $d->id]]]]);
        $this->gastar($p, $r, 100);
        $this->assertNull(OrcamentoDoPiloto::confere($p, $r));
        $p->update(['teto_semanal' => 100]); // gasto == teto: não começa nada
        $this->assertStringContainsString('atingido', (string) OrcamentoDoPiloto::confere($p->refresh(), $r));
    }

    public function test_virada_da_semana_conta_pela_data_da_operacao_no_fuso_do_piloto(): void
    {
        config(['piloto.fuso' => 'America/Sao_Paulo']);
        CarbonImmutable::setTestNow('2026-12-16 15:00:00 UTC'); // quarta
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        // Peça aberta no domingo (semana passada), produzida só nesta semana.
        $r = $this->rodada($p, Estados::PRODUCAO);
        DB::table('piloto_rodadas')->where('id', $r->id)->update(['created_at' => '2026-12-13 12:00:00']);
        $m = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        $this->lancar($this->tenant, -30, 'debit_generation', ['piloto_rodada' => $r->id], '2026-12-14 04:00:00'); // segunda 01:00 em Brasília: semana nova
        $this->lancar($this->tenant, -50, 'debit_generation', ['piloto_rodada' => $r->id], '2026-12-14 01:00:00'); // domingo 22:00 em Brasília: semana passada
        OrcamentoDoPiloto::registrar($p, $r, 'producao', '9:16', $m);
        $this->assertSame(30, OrcamentoDoPiloto::gastoDaSemana($p));
    }

    public function test_estorno_tardio_reduz_o_gasto_da_semana_e_da_peca(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $this->gastar($p, $r, 40);
        $d20 = $this->gastar($p, $r, 20);
        $this->assertSame(60, OrcamentoDoPiloto::gastoDaSemana($p));
        // O job de cena falhou depois e devolveu os 20 (citando o débito).
        $this->lancar($this->tenant, 20, 'refund_generation', [], null, 'video', $d20);
        $this->assertSame(20, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(40, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertSame(40, (int) $r->fresh()->gasto);
        $this->assertSame(0, OrcamentoDoPiloto::conciliarEstornos($p), 'o mesmo estorno não conta duas vezes');
        // Estorno sem vínculo (mesmo valor e tipo de um gasto!) não entra.
        $this->lancar($this->tenant, 20, 'refund_generation');
        $this->assertSame(0, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(40, OrcamentoDoPiloto::gastoDaSemana($p));
    }

    public function test_conta_isenta_ve_o_consumo_teorico(): void
    {
        $org = Organization::factory()->create(['billing_status' => 'exempt', 'credit_balance' => 5000]);
        [$t, $u, $pf] = $this->marca($org);
        $p = $this->piloto($t, $u, $pf);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $marca = OrcamentoDoPiloto::marca($t->id);
        $wallet = app(CreditWallet::class);
        $debito = CreditWallet::comMeta(['piloto_rodada' => $r->id], fn () => $wallet->debit($org->fresh(), 35, 'debit_generation', ['tenant_id' => $t->id, 'reference_type' => 'generation', 'reference_id' => 'video']));
        $this->assertSame(5000, (int) $org->fresh()->credit_balance, 'isenta: o saldo não muda');
        $this->assertSame(35, OrcamentoDoPiloto::registrar($p, $r, 'producao', '9:16', $marca));
        $this->assertSame(35, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertTrue((bool) DB::table('piloto_gastos')->where('piloto_id', $p->id)->value('teorico'));
        // O estorno da isenta (também só registrado) desfaz o consumo teórico.
        $wallet->refund($org->fresh(), 35, ['tenant_id' => $t->id, 'reference_type' => 'generation_refund', 'reference_id' => 'video', 'meta' => ['estorna_debito' => (string) $debito->id]]);
        OrcamentoDoPiloto::conciliarEstornos($p);
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaSemana($p));
    }

    public function test_duas_marcas_da_mesma_organizacao_nao_somam_o_gasto_uma_da_outra(): void
    {
        [$t2, $u2, $pf2] = $this->marca($this->org);
        $a = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $b = $this->piloto($t2, $u2, $pf2);
        $ra = $this->rodada($a, Estados::PRODUCAO);
        $rb = $this->rodada($b, Estados::PRODUCAO);
        $marcaA = OrcamentoDoPiloto::marca($this->tenant->id);
        $marcaB = OrcamentoDoPiloto::marca($t2->id);
        $this->lancar($this->tenant, -60, 'debit_generation', ['piloto_rodada' => $ra->id]);
        $this->lancar($t2, -25, 'debit_generation', ['piloto_rodada' => $rb->id]);
        $this->assertSame(60, OrcamentoDoPiloto::registrar($a, $ra, 'producao', null, $marcaA));
        $this->assertSame(25, OrcamentoDoPiloto::registrar($b, $rb, 'producao', null, $marcaB));
        $this->assertSame(60, OrcamentoDoPiloto::gastoDaSemana($a));
        $this->assertSame(25, OrcamentoDoPiloto::gastoDaSemana($b));
    }

    public function test_gasto_fica_registrado_por_operacao_com_rodada_formato_e_etapa(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $this->gastar($p, $r, 12, 'producao');
        $linha = DB::table('piloto_gastos')->where('piloto_id', $p->id)->first();
        $this->assertSame([(int) $r->id, '9:16', 'producao', 12], [(int) $linha->rodada_id, $linha->formato, $linha->etapa, (int) $linha->valor]);
        $this->assertNotNull($linha->credit_transaction_id);
        // Registrar duas vezes o mesmo lançamento não duplica.
        OrcamentoDoPiloto::registrar($p, $r, 'producao', '9:16', 0);
        $this->assertSame(1, DB::table('piloto_gastos')->where('piloto_id', $p->id)->count());
    }

    public function test_gasto_anterior_a_tabela_so_vale_como_linha_legado(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 50]);
        $r = $this->rodada($p, Estados::ROTEIRO, ['gasto' => 60]);
        // Sem inferência: a coluna sozinha não é gasto. O que vale é o lançamento explícito.
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->rodarMigrationDeLegado();
        $this->assertSame(60, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertSame(60, OrcamentoDoPiloto::gastoDaRodada($r->id));
        $this->assertSame(1, DB::table('piloto_gastos')->where('etapa', 'legado')->count());
        $this->rodarMigrationDeLegado(); // idempotente
        $this->assertSame(1, DB::table('piloto_gastos')->where('etapa', 'legado')->count());
        $this->assertSame(60, OrcamentoDoPiloto::gastoDaSemana($p));
    }

    public function test_migration_de_legado_completa_so_a_diferenca_e_nao_mexe_em_linhas(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $this->gastar($p, $r, 30);
        DB::table('piloto_rodadas')->where('id', $r->id)->update(['gasto' => 80]); // 50 vieram antes da tabela
        $antes = DB::table('piloto_gastos')->orderBy('id')->get()->all();
        $this->rodarMigrationDeLegado();
        $this->assertSame(80, OrcamentoDoPiloto::gastoDaRodada($r->id));
        $this->assertSame(50, (int) DB::table('piloto_gastos')->where('etapa', 'legado')->value('valor'));
        $this->assertEquals($antes[0], DB::table('piloto_gastos')->orderBy('id')->first(), 'linhas existentes ficam intactas');
        // Rodada sem diferença (gasto == soma): nada entra.
        $r2 = $this->rodada($p, Estados::PRODUCAO);
        $this->gastar($p, $r2, 10);
        $this->rodarMigrationDeLegado();
        $this->assertSame(1, DB::table('piloto_gastos')->where('etapa', 'legado')->count());
    }

    private function rodarMigrationDeLegado(): void
    {
        (require base_path('database/migrations/2026_12_14_100000_lancar_gasto_legado_do_piloto.php'))->up();
    }

    public function test_reserva_conta_no_teto_e_e_liberada_ao_fim_da_etapa(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $id = OrcamentoDoPiloto::reservar($p, $r, '9:16', 30);
        $this->assertNotNull($id);
        $this->assertSame(30, OrcamentoDoPiloto::reservadoAgora($p));
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaSemana($p), 'reserva não é gasto');
        OrcamentoDoPiloto::liberar($r->id);
        $this->assertSame(0, OrcamentoDoPiloto::reservadoAgora($p));
        OrcamentoDoPiloto::liberar($r->id); // idempotente
        $this->assertSame(1, DB::table('piloto_gastos')->where('etapa', 'liberacao')->count());
    }

    public function test_duas_etapas_concorrentes_nao_passam_do_teto_juntas(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $a = $this->rodada($p, Estados::PRODUCAO);
        $b = $this->rodada($p, Estados::PRODUCAO);
        $this->gastar($p, $a, 60);
        // Outro processo (trava expirada) já reservou 30 para a peça A: sobram 10.
        OrcamentoDoPiloto::reservar($p, $a, '9:16', 30);
        $this->assertSame(90, OrcamentoDoPiloto::gastoDaSemana($p) + OrcamentoDoPiloto::reservadoAgora($p));
        // Sem a reserva, 60 + 20 caberia em 100; com ela (60 + 30 + 20) não cabe.
        $d = Draft::create(['tenant_id' => $this->tenant->id, 'title' => 'x']);
        $b->update(['dados' => ['pecas' => ['9:16' => ['fase' => 'pedir_cenas', 'draft_id' => $d->id]]]]);
        $previsto = OrcamentoDoPiloto::previsaoDaEtapa($p, $b->refresh());
        $this->assertGreaterThan(10, $previsto);
        $this->assertStringContainsString('contando o que está reservado', (string) OrcamentoDoPiloto::confere($p, $b));
        OrcamentoDoPiloto::liberar($a->id);
        $livre = 100 - 60;
        $this->assertSame($previsto <= $livre, OrcamentoDoPiloto::confere($p, $b) === null);
    }

    public function test_reserva_e_liberada_quando_a_etapa_falha(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 1000, 'config' => ['cenas' => 2, 'duracao' => '5', 'modelo' => 'vid-vox', 'conferir_quadros' => true, 'semana' => [Agenda::dias(1)[0] => ['estilo' => EstiloDaPeca::VOX]]]]);
        $d = Draft::create(['tenant_id' => $this->tenant->id, 'title' => 'x']);
        $r = $this->rodada($p, Estados::PRODUCAO, ['dados' => ['pecas' => ['9:16' => ['fase' => 'pedir_cenas', 'draft_id' => $d->id]]]]);
        Http::fake(['*' => Http::response(['error' => 'x'], 500)]);
        app(PilotoMotor::class)->avancar($p, $this->dono, $r);
        $this->assertSame(0, OrcamentoDoPiloto::reservadoAgora($p));
        $this->assertGreaterThan(0, DB::table('piloto_gastos')->where('etapa', 'reserva')->count(), 'a etapa chegou a reservar');
        $this->assertSame(DB::table('piloto_gastos')->where('etapa', 'reserva')->count(), DB::table('piloto_gastos')->where('etapa', 'liberacao')->count());
    }

    public function test_reserva_orfa_expira_sozinha(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        OrcamentoDoPiloto::reservar($p, $r, '9:16', 40);
        $this->assertSame(40, OrcamentoDoPiloto::reservadoAgora($p));
        CarbonImmutable::setTestNow(now()->addMinutes(44));
        $this->assertSame(40, OrcamentoDoPiloto::reservadoAgora($p));
        CarbonImmutable::setTestNow(now()->addMinutes(2));
        $this->assertSame(0, OrcamentoDoPiloto::reservadoAgora($p));
    }

    public function test_gasto_manual_simultaneo_da_mesma_marca_nao_conta_para_o_piloto(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $marca = OrcamentoDoPiloto::marca($this->tenant->id);
        $this->lancar($this->tenant, -25, 'debit_generation', ['piloto_rodada' => $r->id]); // da etapa
        $this->lancar($this->tenant, -80, 'debit_generation'); // alguém gerou à mão no mesmo instante
        $this->assertSame(25, OrcamentoDoPiloto::registrar($p, $r, 'producao', '9:16', $marca));
        $this->assertSame(25, OrcamentoDoPiloto::gastoDaSemana($p));
    }

    public function test_carimbo_da_carteira_so_vale_dentro_da_etapa(): void
    {
        $wallet = app(CreditWallet::class);
        $dentro = CreditWallet::comMeta(['piloto_rodada' => 9], fn () => $wallet->debit($this->org->fresh(), 3, 'debit_generation', ['tenant_id' => $this->tenant->id]));
        $fora = $wallet->debit($this->org->fresh(), 3, 'debit_generation', ['tenant_id' => $this->tenant->id]);
        $meta = fn ($t) => (array) json_decode((string) DB::table('credit_transactions')->where('id', $t->id)->value('meta'), true);
        $this->assertSame(9, $meta($dentro)['piloto_rodada']);
        $this->assertArrayNotHasKey('piloto_rodada', $meta($fora));
    }

    public function test_estorno_parcial_liga_ao_gasto_da_mesma_geracao_e_reduz_so_o_valor_estornado(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $d = $this->gastar($p, $r, 40);
        $this->lancar($this->tenant, 15, 'refund_generation', [], null, 'video', $d); // devolve só parte (3 de 8 cenas, por ex.)
        $this->assertSame(15, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(25, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertSame(25, (int) $r->fresh()->gasto);
        $this->lancar($this->tenant, 25, 'refund_generation', [], null, 'video', $d); // o resto
        $this->assertSame(25, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->lancar($this->tenant, 5, 'refund_generation', [], null, 'video', $d); // já devolveu tudo: estorno a mais não conta
        $this->assertSame(0, OrcamentoDoPiloto::conciliarEstornos($p));
    }

    public function test_peca_arquivada_ou_cancelada_libera_a_reserva(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        OrcamentoDoPiloto::reservar($p, $r, '9:16', 30);
        $r->update(['arquivada_em' => now(), 'estado' => Estados::RECUSADA]);
        app(PilotoMotor::class)->avancar($p, $this->dono, $r);
        $this->assertSame(0, OrcamentoDoPiloto::reservadoAgora($p));
    }

    public function test_resumo_mostra_o_reservado_agora(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        OrcamentoDoPiloto::reservar($p, $r, '9:16', 12);
        $res = $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->json();
        $item = collect($res['pilotos'] ?? $res['data'] ?? [])->firstWhere('id', $p->id);
        $this->assertSame(12, $item['reservado_agora'] ?? null);
    }

    public function test_dois_ciclos_simultaneos_na_mesma_marca_nao_passam_juntos(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::TEMA);
        $outro = Cache::lock('piloto:orcamento:'.$this->tenant->id, 60);
        $this->assertTrue($outro->get());
        app(PilotoMotor::class)->avancar($p, $this->dono, $r);
        Http::assertNothingSent();
        $this->assertSame(Estados::TEMA, $r->fresh()->estado);
        $outro->release();
    }

    public function test_resumo_conta_pendencias_fora_das_trinta_ultimas(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $this->rodada($p, Estados::AGUARDANDO_ROTEIRO, ['tema' => 'antiga']); // a mais velha
        for ($i = 0; $i < 31; $i++) {
            $this->rodada($p, Estados::PUBLICADA);
        }
        $this->rodada($p, Estados::AGUARDANDO_PACOTE);
        $resposta = $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk();
        $fila = $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk();
        $this->assertCount(2, $fila->json('itens'));
        $this->assertSame(2, $resposta->json('pilotos.0.esperando'));
        $this->assertCount(30, $resposta->json('pilotos.0.rodadas'));
    }

    public function test_resumo_nao_faz_uma_consulta_por_formato_com_falha(): void
    {
        $consultas = function (int $rodadas): int {
            DB::table('piloto_rodadas')->delete();
            $p = Piloto::firstOrFail();
            for ($i = 0; $i < $rodadas; $i++) {
                $pecas = [];
                foreach (['9:16', '16:9'] as $f) {
                    $d = Draft::create(['tenant_id' => $this->tenant->id, 'title' => 'x']);
                    $pecas[$f] = ['fase' => 'pronta', 'draft_id' => $d->id, 'situacao' => PilotoMotor::SIT_FALHOU];
                }
                $this->rodada($p, Estados::AGENDADA, ['dados' => ['pecas' => $pecas]]);
            }
            $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk(); // aquece caches de 1ª chamada
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->assertJsonCount($rodadas, 'pilotos.0.rodadas');

            return $n;
        };
        $this->piloto($this->tenant, $this->dono, $this->perfil, ['formatos' => ['9:16', '16:9']]);
        $poucas = $consultas(2);
        $muitas = $consultas(12);
        $this->assertSame($poucas, $muitas, "consultas cresceram com as peças: {$poucas} → {$muitas}");
    }

    // ───────────────────────── revisão 8 · B5 (estorno ligado ao débito) ─────────────────────────

    /** O cenário da revisão: rodada com 100 em vídeo; entrega manual debita 30 e devolve 30. */
    public function test_estorno_manual_nao_reduz_o_gasto_da_rodada_do_piloto(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $this->gastar($p, $r, 100);
        $manual = $this->lancar($this->tenant, -30); // sem carimbo: ação manual da mesma marca
        $this->lancar($this->tenant, 30, 'refund_generation', [], null, 'video', $manual);
        $this->assertSame(0, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(100, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertSame(100, OrcamentoDoPiloto::gastoDaRodada($r->id));
        $this->assertSame(100, (int) $r->fresh()->gasto);
    }

    public function test_duas_execucoes_de_mesmo_preco_com_entrega_manual_no_meio(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $a = $this->rodada($p, Estados::PRODUCAO);
        $b = $this->rodada($p, Estados::PRODUCAO);
        $da = $this->gastar($p, $a, 50);
        $manual = $this->lancar($this->tenant, -50);
        $db = $this->gastar($p, $b, 50);
        // O estorno MANUAL chega primeiro e o da rodada B depois: cada um desfaz o seu débito.
        $this->lancar($this->tenant, 50, 'refund_generation', [], null, 'video', $manual);
        $this->lancar($this->tenant, 50, 'refund_generation', [], null, 'video', $db);
        $this->assertSame(50, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(50, OrcamentoDoPiloto::gastoDaRodada($a->id), 'A não foi tocada');
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaRodada($b->id));
        $this->assertSame(50, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertNotSame($da, $db);
    }

    public function test_estorno_duplicado_conta_uma_vez_e_sem_vinculo_fica_para_revisao(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $d = $this->gastar($p, $r, 30);
        $this->lancar($this->tenant, 30, 'refund_generation', [], null, 'video', $d);
        $this->lancar($this->tenant, 30, 'refund_generation', [], null, 'video', $d); // o job rodou duas vezes
        $this->assertSame(30, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertSame(0, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(1, DB::table('piloto_gastos')->where('etapa', 'estorno')->count());

        $this->lancar($this->tenant, 12, 'refund_generation'); // sem referência
        $this->assertSame(0, OrcamentoDoPiloto::conciliarEstornos($p));
        $this->assertSame(['quantidade' => 1, 'creditos' => 12], OrcamentoDoPiloto::estornosSemVinculo($p));
        $painel = $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->json('pilotos.0');
        $this->assertSame(['quantidade' => 1, 'creditos' => 12], $painel['estornos_sem_vinculo']);
    }

    public function test_estorno_cita_o_debito_pelo_contexto_da_requisicao_e_do_job(): void
    {
        $usage = app(UsageService::class);
        $ctx = app(DebitosDoContexto::class);
        $tenant = $this->tenant->fresh();
        $piloto = CreditWallet::comMeta(['piloto_rodada' => 7], fn () => $ctx->escopo(function () use ($usage, $tenant, $ctx) {
            $usage->tryConsume($tenant, 'video', 1, 40);

            return $ctx->ids();
        }));
        $this->assertCount(1, $piloto);
        $manual = $ctx->escopo(function () use ($usage, $tenant, $ctx) {
            $usage->tryConsume($tenant, 'video', 1, 40); // mesmo preço, mesma marca, outra operação

            return $ctx->ids();
        });
        $this->assertCount(1, $manual);
        $citado = fn () => (string) (CreditTransaction::query()->where('type', 'refund_generation')->latest('id')->first()->meta['estorna_debito'] ?? '');

        // O job do Piloto estorna com o contexto que o despachou; o manual, com o dele.
        $ctx->iniciarJob('a', $manual);
        $usage->refund($tenant, 'video', 1, 40);
        $ctx->encerrarJob('a');
        $this->assertSame((string) $manual[0], $citado());
        $usage->refund($tenant, 'video', 1, 40); // sem contexto nenhum: sem vínculo
        $this->assertSame('', $citado());
        $ctx->iniciarJob('b', $piloto);
        $usage->refund($tenant, 'video', 1, 40);
        $usage->refund($tenant, 'video', 1, 40); // duplicado: o débito já foi devolvido, não cita de novo
        $ctx->encerrarJob('b');
        $this->assertSame('', $citado());
        $this->assertSame(1, CreditTransaction::query()->where('meta->estorna_debito', (string) $piloto[0])->count());
    }

    public function test_payload_do_job_leva_os_debitos_e_o_worker_os_restaura(): void
    {
        $tenant = $this->tenant->fresh();
        $ctx = app(DebitosDoContexto::class);
        $ctx->escopo(function () use ($tenant, $ctx) {
            app(UsageService::class)->tryConsume($tenant, 'image', 1, 9);
            $debito = $ctx->ids()[0];
            $fila = new SyncQueue;
            $fila->setContainer(app());
            $fila->setConnectionName('sync');
            JobDeEstornoDeTeste::$tenantId = (int) $tenant->id;
            $fila->push(new JobDeEstornoDeTeste);
            $estorno = CreditTransaction::query()->where('type', 'refund_generation')->latest('id')->firstOrFail();
            $this->assertSame((string) $debito, $estorno->meta['estorna_debito'] ?? null);
            $this->assertSame([$debito], $ctx->ids(), 'terminado o job, o contexto volta ao que era');
        });
    }

    // ───────────────────────── revisão 8 · B6 (gasto derivado dos lançamentos) ─────────────────────────

    public function test_debito_e_estorno_na_mesma_etapa_somam_zero_na_rodada_na_semana_e_no_painel(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $marca = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        $d = $this->lancar($this->tenant, -30, 'debit_generation', ['piloto_rodada' => $r->id]);
        $this->lancar($this->tenant, 30, 'refund_generation', ['piloto_rodada' => $r->id], null, 'video', $d);
        $this->assertSame(30, OrcamentoDoPiloto::fechar($p, $r, 'producao', '9:16', $marca), 'débito bruto da etapa');
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaRodada($r->id));
        $this->assertSame(0, (int) $r->fresh()->gasto);
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaSemana($p));
        $painel = $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->json('pilotos.0');
        $this->assertSame(0, $painel['gasto_semana']);
    }

    #[DataProvider('ordens')]
    public function test_trinta_menos_dez_da_vinte_em_qualquer_ordem_de_chegada(string $ordem): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $marca = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        $d = $this->lancar($this->tenant, -30, 'debit_generation', ['piloto_rodada' => $r->id]);
        if ($ordem === 'junto') {
            $this->lancar($this->tenant, 10, 'refund_generation', [], null, 'video', $d);
            OrcamentoDoPiloto::fechar($p, $r, 'producao', '9:16', $marca);
        } else { // o estorno chega depois que a etapa fechou
            OrcamentoDoPiloto::fechar($p, $r, 'producao', '9:16', $marca);
            $this->assertSame(30, OrcamentoDoPiloto::gastoDaRodada($r->id));
            $this->lancar($this->tenant, 10, 'refund_generation', [], null, 'video', $d);
            OrcamentoDoPiloto::conciliarEstornos($p);
        }
        $this->assertSame(20, OrcamentoDoPiloto::gastoDaRodada($r->id));
        $this->assertSame(20, (int) $r->fresh()->gasto);
        $this->assertSame(20, OrcamentoDoPiloto::gastoDaSemana($p));
    }

    /** @return array<string,array{0:string}> */
    public static function ordens(): array
    {
        return ['junto' => ['junto'], 'depois' => ['depois']];
    }

    public function test_estorno_de_hoje_para_debito_da_semana_passada_nao_reduz_a_semana_atual(): void
    {
        CarbonImmutable::setTestNow('2026-12-16 15:00:00 UTC'); // quarta
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $m = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        $antigo = $this->lancar($this->tenant, -40, 'debit_generation', ['piloto_rodada' => $r->id], '2026-12-10 12:00:00');
        $this->lancar($this->tenant, -25, 'debit_generation', ['piloto_rodada' => $r->id], '2026-12-15 12:00:00');
        OrcamentoDoPiloto::fechar($p, $r, 'producao', '9:16', $m);
        $this->lancar($this->tenant, 40, 'refund_generation', [], '2026-12-16 12:00:00', 'video', $antigo);
        OrcamentoDoPiloto::conciliarEstornos($p);
        $this->assertSame(25, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertSame(25, OrcamentoDoPiloto::gastoDaRodada($r->id));
    }

    // ───────────────────────── revisão 8 · B7 (consulta nunca bloqueada pelo teto) ─────────────────────────

    public function test_etapa_com_previsao_zero_nunca_e_bloqueada_pelo_teto(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 30]);
        $r = $this->rodada($p, Estados::PRODUCAO, ['dados' => ['pecas' => ['9:16' => ['fase' => 'pronta']]]]);
        $this->gastar($p, $r, 30);
        $this->assertSame(0, OrcamentoDoPiloto::previsaoDaEtapa($p, $r->refresh()));
        $this->assertNull(OrcamentoDoPiloto::confere($p, $r));
        $this->assertTrue(OrcamentoDoPiloto::atingido($p), 'o teto segue atingido para abrir peça nova');
    }

    private function pecaComTrilha(array $peca = [], int $teto = 100): array
    {
        GenModel::updateOrCreate(['slug' => 'mus-teste'], [
            'display_name' => 'Música de teste', 'kind' => 'audio', 'provider' => 'google', 'provider_model_id' => 'musica-x',
            'subtype' => 'music', 'cost_credits' => 10, 'is_active' => true, 'min_plan' => null, 'capabilities' => [],
        ]);
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => $teto, 'config' => [
            'cenas' => 2, 'duracao' => '5', 'modelo' => 'vid-vox', 'musica_modelo' => 'mus-teste', 'musica_estilo' => 'piano',
            'semana' => [Agenda::dias(1)[0] => ['estilo' => EstiloDaPeca::VOX]],
        ]]);
        $r = $this->rodada($p, Estados::PRODUCAO, ['dados' => ['dia' => Agenda::dias(1)[0], 'pecas' => ['9:16' => ['fase' => 'montar'] + $peca]]]);

        return [$p, $r];
    }

    public function test_trilha_85_mais_10_pede_uma_vez_e_a_espera_nao_prevê_de_novo(): void
    {
        [$p, $r] = $this->pecaComTrilha();
        $this->gastar($p, $r, 85);
        $previsto = 0;
        $this->assertSame(10, OrcamentoDoPiloto::previsaoDaEtapa($p, $r->refresh()));
        $this->assertNull(OrcamentoDoPiloto::confere($p, $r, $previsto));
        $this->assertSame(10, $previsto);
        // A faixa foi pedida (débito de 10, gasto 95): o ciclo de espera e o de leitura não custam nada.
        $this->gastar($p, $r, 10);
        $r->update(['dados' => ['dia' => Agenda::dias(1)[0], 'pecas' => ['9:16' => ['fase' => 'montar', 'trilha_pedida_em' => time()]]]]);
        $this->assertSame(0, OrcamentoDoPiloto::previsaoDaEtapa($p, $r->refresh()));
        $this->assertNull(OrcamentoDoPiloto::confere($p, $r, $previsto));
        $this->assertSame(0, $previsto);
        $this->assertSame(95, OrcamentoDoPiloto::gastoDaSemana($p));
    }

    public function test_faixa_que_consome_o_saldo_exato_passa_e_a_leitura_seguinte_nao_pausa(): void
    {
        [$p, $r] = $this->pecaComTrilha([], 100);
        $this->gastar($p, $r, 90);
        $this->assertNull(OrcamentoDoPiloto::confere($p, $r)); // 90 + 10 == 100 cabe
        $this->gastar($p, $r, 10); // a faixa foi paga: teto cheio
        $this->assertTrue(OrcamentoDoPiloto::atingido($p));
        foreach ([['trilha_pedida_em' => time()], ['trilha_pedida_em' => time(), 'trilha_url' => 'https://x/y.mp3'], ['trilha_desistiu' => true]] as $peca) {
            $r->update(['dados' => ['dia' => Agenda::dias(1)[0], 'pecas' => ['9:16' => ['fase' => 'montar'] + $peca]]]);
            $this->assertNull(OrcamentoDoPiloto::confere($p, $r->refresh()), json_encode($peca));
        }
    }

    public function test_nova_tentativa_de_cenas_preve_so_o_clipe_que_falta(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 100]);
        $beat = fn (array $x = []) => $x + ['caption' => 'c', 'script' => 'Fala.', 'image_prompt' => 'porta'];
        $d = Draft::create(['tenant_id' => $this->tenant->id, 'title' => 'x', 'story' => ['vox' => ['style' => 'vox', 'beats' => [
            $beat(['clip_url' => 'https://x/1.mp4']), $beat(['clip_url' => 'https://x/2.mp4']), $beat(),
        ]]]]);
        $r = $this->rodada($p, Estados::PRODUCAO, ['dados' => ['pecas' => ['9:16' => ['fase' => 'pedir_cenas', 'draft_id' => $d->id]]]]);
        $clipe = PrevisaoDeCusto::precosUnitarios($p, $r->refresh())['clipe'];
        $this->assertGreaterThan(0, $clipe);
        $this->assertSame($clipe, OrcamentoDoPiloto::previsaoDaEtapa($p, $r), 'só o clipe que falta');
        // Cena em geração (já paga) e card animado também ficam de fora.
        $story = $d->story;
        $story['vox']['beats'][2]['pendente'] = ['em' => time()];
        $d->update(['story' => $story]);
        $this->assertSame(0, OrcamentoDoPiloto::previsaoDaEtapa($p, $r->refresh()));
    }

    // ───────────────────────── revisão 9 · C6 (vínculo individual do estorno) ─────────────────────────

    /**
     * Dois débitos de vídeo (100 e 30) da mesma etapa, no mesmo contexto, fechados na rodada.
     *
     * @return array{0:Piloto,1:PilotoRodada,2:int,3:int}
     */
    private function doisDebitosNoLote(): array
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 1000]);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $usage = app(UsageService::class);
        $tenant = $this->tenant->fresh();
        $marca = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        $ids = CreditWallet::comMeta(['piloto_rodada' => (int) $r->id, 'piloto_etapa' => 'producao'], function () use ($usage, $tenant) {
            $usage->tryConsume($tenant, 'video', 1, 100);
            $a = $usage->ultimoDebito();
            $usage->tryConsume($tenant, 'video', 1, 30);

            return [$a, $usage->ultimoDebito()];
        });
        OrcamentoDoPiloto::fechar($p, $r, 'producao', '9:16', $marca);

        return [$p, $r, (int) $ids[0], (int) $ids[1]];
    }

    private function restante(int $debitoId): int
    {
        $g = DB::table('piloto_gastos')->where('credit_transaction_id', $debitoId)->first();

        return (int) $g->valor + (int) DB::table('piloto_gastos')->where('etapa', 'estorno')->where('estorna_id', $g->id)->sum('valor');
    }

    public function test_devolucao_parcial_vai_para_o_debito_certo_mesmo_com_saldo_igual_no_outro(): void
    {
        [$p, $r, $tres, $seis] = $this->doisDebitosNoLote();
        $usage = app(UsageService::class);
        $this->assertSame(130, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
        // Contexto com os dois débitos, como no lote: sem o id explícito o seletor não saberia qual.
        app(DebitosDoContexto::class)->iniciarJob('lote', [$tres, $seis]);
        $usage->refund($this->tenant->fresh(), 'video', 1, 30, $tres);
        $usage->refund($this->tenant->fresh(), 'video', 1, 30, $seis);
        app(DebitosDoContexto::class)->encerrarJob('lote');
        OrcamentoDoPiloto::conciliarEstornos($p);
        $this->assertSame(70, $this->restante($tres));
        $this->assertSame(0, $this->restante($seis));
        $this->assertSame(70, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
    }

    public function test_mesma_devolucao_em_ordem_invertida(): void
    {
        [$p, $r, $tres, $seis] = $this->doisDebitosNoLote();
        $usage = app(UsageService::class);
        $usage->refund($this->tenant->fresh(), 'video', 1, 30, $seis);
        OrcamentoDoPiloto::conciliarEstornos($p);
        $this->assertSame(100, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
        $usage->refund($this->tenant->fresh(), 'video', 1, 30, $tres);
        OrcamentoDoPiloto::conciliarEstornos($p);
        $this->assertSame(70, $this->restante($tres));
        $this->assertSame(0, $this->restante($seis));
    }

    public function test_sem_id_explicito_e_com_dois_candidatos_o_estorno_fica_sem_vinculo(): void
    {
        [$p, $r, $tres, $seis] = $this->doisDebitosNoLote();
        $ctx = app(DebitosDoContexto::class);
        $this->assertNull($ctx->debitoDesfeitoPor((int) $this->tenant->id, 'video', 30), 'nenhum contexto = sem candidato');
        $ctx->iniciarJob('lote', [$tres, $seis]);
        $this->assertNull($ctx->debitoDesfeitoPor((int) $this->tenant->id, 'video', 30), 'dois candidatos = ambíguo');
        $this->assertSame($tres, $ctx->debitoDesfeitoPor((int) $this->tenant->id, 'video', 100), 'só o de 100 comporta 100');
        $ctx->encerrarJob('lote');
        $ctx->iniciarJob('so-um', [$seis]);
        $this->assertSame($seis, $ctx->debitoDesfeitoPor((int) $this->tenant->id, 'video', 30), 'um único candidato é inequívoco');
        $ctx->encerrarJob('so-um');
    }

    public function test_duas_cenas_de_mesmo_preco_cada_job_estorna_o_proprio_debito(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 1000]);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $usage = app(UsageService::class);
        $tenant = $this->tenant->fresh();
        $marca = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        [$a, $b] = CreditWallet::comMeta(['piloto_rodada' => (int) $r->id, 'piloto_etapa' => 'producao'], function () use ($usage, $tenant) {
            $usage->tryConsume($tenant, 'video', 1, 40);
            $a = $usage->ultimoDebito();
            $usage->tryConsume($tenant, 'video', 1, 40);

            return [$a, $usage->ultimoDebito()];
        });
        OrcamentoDoPiloto::fechar($p, $r, 'producao', '9:16', $marca);
        // A cena B falha primeiro; os dois jobs herdaram o contexto inteiro do despacho.
        app(DebitosDoContexto::class)->iniciarJob('x', [$a, $b]);
        (new GenerateVoxSceneJob(0, (int) $tenant->id, 1, [], 'video', 1, 40, '/v1/video', 'vox', $b))->failed(new \RuntimeException('x'));
        app(DebitosDoContexto::class)->encerrarJob('x');
        OrcamentoDoPiloto::conciliarEstornos($p);
        $this->assertSame(40, $this->restante($a));
        $this->assertSame(0, $this->restante($b));
        $this->assertSame(40, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
    }

    public function test_job_do_quadro_estorna_imagem_e_clipe_reservado_pelos_ids_proprios(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 1000]);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $usage = app(UsageService::class);
        $tenant = $this->tenant->fresh();
        $marca = OrcamentoDoPiloto::marca((int) $p->tenant_id);
        $deb = CreditWallet::comMeta(['piloto_rodada' => (int) $r->id, 'piloto_etapa' => 'producao'], function () use ($usage, $tenant) {
            $out = [];
            foreach ([['image', 20], ['video', 40], ['image', 20], ['video', 40]] as [$k, $c]) {
                $usage->tryConsume($tenant, $k, 1, $c);
                $out[] = $usage->ultimoDebito();
            }

            return $out;
        });
        OrcamentoDoPiloto::fechar($p, $r, 'producao', '9:16', $marca);
        // Cena 0 (cabeça) e cena 1 (na fila da cadeia) falham juntas: cada uma devolve só o que é dela.
        $fila = [['index' => 1, 'imagens' => 1, 'costCredits' => 20, 'debitoQuadro' => $deb[2], 'animar' => ['cost' => 40, 'debito' => $deb[3]]]];
        (new GenerateCenaQuadroJob(0, (int) $tenant->id, 0, '/v1/image', [], null, 20, ['cost' => 40, 'debito' => $deb[1]], null, null, 1, $fila, false, $deb[0]))
            ->failed(new \RuntimeException('x'));
        OrcamentoDoPiloto::conciliarEstornos($p);
        foreach ($deb as $id) {
            $this->assertSame(0, $this->restante($id), 'cada débito devolvido por inteiro, uma vez');
        }
        $this->assertSame(0, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
        $this->assertSame(0, OrcamentoDoPiloto::estornosSemVinculo($p)['quantidade']);
    }

    public function test_entrega_manual_simultanea_nao_mexe_no_gasto_do_piloto(): void
    {
        [$p, $r, $tres, $seis] = $this->doisDebitosNoLote();
        $usage = app(UsageService::class);
        $tenant = $this->tenant->fresh();
        $usage->tryConsume($tenant, 'video', 1, 30); // manual, mesma marca, mesmo preço do 6, sem carimbo
        $manual = $usage->ultimoDebito();
        app(DebitosDoContexto::class)->iniciarJob('m', [$tres, $seis, $manual]);
        $usage->refund($tenant, 'video', 1, 30, $manual);
        $usage->refund($tenant, 'video', 1, 30, $tres);
        app(DebitosDoContexto::class)->encerrarJob('m');
        OrcamentoDoPiloto::conciliarEstornos($p);
        $this->assertSame(70, $this->restante($tres));
        $this->assertSame(30, $this->restante($seis), 'o estorno manual não abateu o débito do 6');
        $this->assertSame(100, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
    }

    public function test_id_explicito_de_outra_marca_ou_tipo_nao_vira_vinculo(): void
    {
        [, , $tres] = $this->doisDebitosNoLote();
        $ctx = app(DebitosDoContexto::class);
        $this->assertSame($tres, $ctx->debitoExplicito((int) $this->tenant->id, 'video', $tres));
        $this->assertNull($ctx->debitoExplicito((int) $this->tenant->id, 'image', $tres), 'tipo diferente');
        $this->assertNull($ctx->debitoExplicito($this->tenant->id + 999, 'video', $tres), 'outra marca');
    }

    // ───────────────────────── revisão 9 · C7 (interrupção entre débito e fechamento) ─────────────────────────

    /** Rodada em produção com um débito carimbado gravado, a reserva aberta e nenhum fechamento. */
    private function etapaInterrompida(int $valor = 25): array
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 1000]);
        $d = Draft::create(['tenant_id' => $this->tenant->id, 'title' => 'x']);
        $r = $this->rodada($p, Estados::PRODUCAO, ['dados' => ['pecas' => ['9:16' => ['fase' => 'pedir_cenas', 'draft_id' => $d->id]]]]);
        OrcamentoDoPiloto::reservar($p, $r, '9:16', $valor);
        $debito = $this->lancar($this->tenant, -$valor, 'debit_generation', ['piloto_rodada' => $r->id, 'piloto_etapa' => 'producao']);
        DB::table('piloto_gastos')->where('rodada_id', $r->id)->update(['ocorrido_em' => now()->subMinutes(60)]); // reserva órfã vencida

        return [$p, $r, $debito];
    }

    public function test_debito_de_etapa_interrompida_e_apropriado_uma_vez_e_nao_repete_a_geracao(): void
    {
        [$p, $r, $debito] = $this->etapaInterrompida(25);
        $motor = app(PilotoMotor::class);
        $debitosAntes = CreditTransaction::query()->where('type', 'debit_generation')->count();
        $motor->avancar($p, $this->dono, $r->fresh());
        $motor->avancar($p, $this->dono, $r->fresh());

        $this->assertSame(1, DB::table('piloto_gastos')->where('credit_transaction_id', $debito)->count(), 'apropriação única');
        $this->assertSame(25, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
        $this->assertSame(25, OrcamentoDoPiloto::gastoDaSemana($p));
        $this->assertSame(25, (int) $r->fresh()->gasto);
        $this->assertSame($debitosAntes, CreditTransaction::query()->where('type', 'debit_generation')->count(), 'nenhum segundo débito');
        $this->assertSame(0, OrcamentoDoPiloto::reservadoAgora($p));
        Http::assertNothingSent(); // a etapa já paga não foi disparada de novo
        $r = $r->fresh();
        $this->assertSame(Estados::FALHOU, $r->estado);
        $this->assertSame(Estados::PRODUCAO, $r->dados['parou_em']);
        $this->assertSame([$debito], $r->dados['interrompida']['debitos']);
        $this->assertStringContainsString('25 créditos', (string) $r->erro);
        // O dono decide seguir: a marca sai e o motor volta ao estado em que parou.
        $this->assertTrue($motor->retomar($r));
        $this->assertArrayNotHasKey('interrompida', (array) $r->fresh()->dados);
        $this->assertSame(Estados::PRODUCAO, $r->fresh()->estado);
    }

    public function test_reconciliacao_ignora_gasto_manual_e_e_idempotente(): void
    {
        [$p, $r, $debito] = $this->etapaInterrompida(25);
        $this->lancar($this->tenant, -30, 'debit_generation'); // manual, sem carimbo
        $this->lancar($this->tenant, -11, 'debit_generation', ['piloto_rodada' => $r->id + 500]); // outra rodada
        $a = OrcamentoDoPiloto::reconciliarInterrompida($p, $r);
        $this->assertSame(['creditos' => 25, 'debitos' => [$debito], 'etapa' => 'producao', 'formato' => '9:16'], $a);
        $b = OrcamentoDoPiloto::reconciliarInterrompida($p, $r);
        $this->assertSame([], $b['debitos']);
        $this->assertSame(1, DB::table('piloto_gastos')->where('etapa', 'producao')->count());
    }

    public function test_debito_ja_fechado_nao_aciona_a_recuperacao(): void
    {
        $p = $this->piloto($this->tenant, $this->dono, $this->perfil, ['teto_semanal' => 1000]);
        $r = $this->rodada($p, Estados::PRODUCAO);
        $this->gastar($p, $r, 20);
        $this->assertSame([], OrcamentoDoPiloto::reconciliarInterrompida($p, $r)['debitos']);
        $this->assertSame(20, OrcamentoDoPiloto::gastoDaRodada((int) $r->id));
    }
}

class JobDeEstornoDeTeste implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static int $tenantId = 0;

    public function handle(UsageService $usage): void
    {
        $usage->refund(Tenant::findOrFail(self::$tenantId), 'image', 1, 9);
    }
}
