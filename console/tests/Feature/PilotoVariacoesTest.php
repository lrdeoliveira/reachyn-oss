<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Piloto;
use App\Models\PilotoRodada;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\Piloto\PilotoMotor;
use App\Support\Piloto\Estados;
use App\Support\Piloto\PadraoDaSemana;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Variações da semana do piloto (até 4): rodízio por semana do calendário em São Paulo, peça nova
 * com a variação da data em que vai ao ar, peça aprovada intocada e piloto novo sem dias marcados.
 */
class PilotoVariacoesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $dono;

    private Profile $perfil;

    private Profile $perfil2;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x', 'piloto.ativo' => true]);
        $org = Organization::factory()->paying('studio', 100000)->create();
        $this->tenant = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $this->dono = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $org->id, 'role' => 'operator']);
        $this->perfil = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal', 'zernio_profile_id' => 'zp1', 'is_default' => true]);
        $this->perfil2 = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal 2', 'zernio_profile_id' => 'zp2']);
        Queue::fake();
        Http::fake([
            'engine.test/v1/topics/suggest' => Http::response(['topics' => ['como a inteligência artificial aprende', 'o que é computação quântica']]),
            'engine.test/v1/topics/trend' => fn ($req) => Http::response(['trend' => array_map(fn ($t) => ['topic' => $t, 'medido' => false, 'medido_videos' => false], $req['topics'])]),
            '*' => Http::response(['ok' => true]),
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private const VOX = 'formato-vox';

    /** Uma semana com os dias dados (todos no Vox). */
    private function semana(array $dias, array $extra = []): array
    {
        return array_fill_keys($dias, ['estilo' => self::VOX] + $extra);
    }

    /** @param  list<array<int,array<string,mixed>>>  $semanas */
    private function piloto(array $semanas, string $inicio = '2026-12-14', array $extra = []): Piloto
    {
        return Piloto::create(array_merge([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->dono->id, 'nome' => 'Canal', 'assunto' => 'tecnologia', 'ativo' => false,
            'videos_por_semana' => max(array_map('count', $semanas)), 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id, $this->perfil2->id],
            'config' => ['cenas' => 2, 'duracao' => '5', 'redes' => ['9:16' => ['youtube']], 'semanas' => $semanas, 'semana' => $semanas[0], 'semanas_inicio' => $inicio],
        ], $extra));
    }

    private function corpo(array $semanas, array $extra = []): array
    {
        return array_merge(['nome' => 'Canal', 'assunto' => 'tecnologia', 'videos_por_semana' => 1, 'formatos' => ['9:16'],
            'profile_ids' => [$this->perfil->id, $this->perfil2->id], 'config' => ['semanas' => $semanas]], $extra);
    }

    private function sp(string $quando): CarbonImmutable
    {
        return CarbonImmutable::parse($quando, 'America/Sao_Paulo');
    }

    // ───────────────────────── rodízio ─────────────────────────

    public function test_com_uma_variacao_nada_muda_em_nenhuma_data(): void
    {
        foreach (['2026-12-14 00:00', '2027-03-03 12:00', '2020-01-01 00:00'] as $q) {
            $this->assertSame(0, PadraoDaSemana::indiceDaData(1, '2026-12-14', $this->sp($q)));
        }
    }

    public function test_rodizio_com_duas_variacoes_troca_na_segunda_em_sao_paulo(): void
    {
        $i = fn (string $q) => PadraoDaSemana::indiceDaData(2, '2026-12-14', $this->sp($q));
        $this->assertSame(0, $i('2026-12-14 00:00')); // segunda da âncora
        $this->assertSame(0, $i('2026-12-20 23:59')); // domingo ainda é a mesma semana
        $this->assertSame(1, $i('2026-12-21 00:00')); // segunda seguinte troca
        $this->assertSame(1, $i('2026-12-27 23:59'));
        $this->assertSame(0, $i('2026-12-28 00:00')); // e volta
        $this->assertSame(1, $i('2026-12-13 12:00')); // semana ANTERIOR à âncora (módulo positivo)
    }

    public function test_rodizio_com_quatro_variacoes_roda_a_b_c_d(): void
    {
        $semanas = array_map(fn ($k) => PadraoDaSemana::indiceDaData(4, '2026-12-14', $this->sp("2026-12-14 12:00 +{$k} weeks")), range(0, 9));
        $this->assertSame([0, 1, 2, 3, 0, 1, 2, 3, 0, 1], $semanas);
        $this->assertSame(['A', 'B', 'C', 'D'], array_map([PadraoDaSemana::class, 'letra'], [0, 1, 2, 3]));
    }

    public function test_a_troca_de_semana_segue_o_fuso_de_sao_paulo_e_nao_o_utc(): void
    {
        $utc = fn (string $q) => PadraoDaSemana::indiceDaData(2, '2026-12-14', CarbonImmutable::parse($q, 'UTC'));
        $this->assertSame(0, $utc('2026-12-21 02:59:59')); // ainda domingo 23:59 em São Paulo
        $this->assertSame(1, $utc('2026-12-21 03:00:00')); // segunda 00:00 em São Paulo
    }

    public function test_da_semana_devolve_o_padrao_vigente_na_data(): void
    {
        $p = $this->piloto([$this->semana([1]), $this->semana([3, 5], ['assunto' => 'culinária'])]);
        $this->assertSame([1], array_keys(PadraoDaSemana::daSemana($p, $this->sp('2026-12-16 10:00'))));
        $this->assertSame([3, 5], array_keys(PadraoDaSemana::daSemana($p, $this->sp('2026-12-22 10:00'))));
        $this->travelTo($this->sp('2026-12-23 09:00'));
        $this->assertSame('culinária', PadraoDaSemana::daSemana($p)[3]['assunto']); // sem data = hoje
    }

    public function test_piloto_antigo_so_com_semana_e_uma_variacao(): void
    {
        $p = Piloto::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->dono->id, 'nome' => 'Antigo', 'assunto' => 'x', 'ativo' => false, 'videos_por_semana' => 2,
            'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id], 'config' => ['semana' => [2 => ['estilo' => self::VOX], 5 => ['estilo' => self::VOX]]],
        ]);
        $cfg = $p->cfg();
        $this->assertCount(1, $cfg['semanas']);
        $this->assertSame([2, 5], array_keys($cfg['semanas'][0]));
        $this->assertSame($cfg['semana'], $cfg['semanas'][0]);
        $this->assertSame([2, 5], array_keys(PadraoDaSemana::daSemana($p, $this->sp('2027-06-01 10:00'))));
        $this->assertSame([], $p->estilosFaltando());
        // A tela recebe a mesma coisa nos dois formatos.
        $tela = $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->json('pilotos.0.config');
        $this->assertSame([2, 5], array_map('intval', array_keys($tela['semanas'][0])));
        $this->assertCount(1, $tela['semanas']);
    }

    // ───────────────────────── salvar ─────────────────────────

    public function test_servidor_recusa_mais_de_quatro_variacoes_com_422(): void
    {
        $v = $this->semana([1]);
        $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([$v, $v, $v, $v, $v]))
            ->assertStatus(422)->assertJsonValidationErrors(['config.semanas']);
        $this->assertSame(0, Piloto::count());
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([$v, $v, $v, $v]))->assertOk();
        $this->assertCount(4, $res->json('piloto.config.semanas'));
    }

    public function test_salvar_espelha_a_primeira_variacao_e_deriva_videos_por_semana_e_ancora(): void
    {
        $this->travelTo($this->sp('2026-12-16 10:00')); // quarta
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([$this->semana([1]), $this->semana([2, 4, 6])]))->assertOk();
        $p = Piloto::findOrFail($res->json('piloto.id'));
        $this->assertSame(array_keys($p->config['semanas'][0]), array_keys($p->config['semana'])); // `semana` espelha a variação 1
        $this->assertSame('2026-12-14', $p->config['semanas_inicio']); // a segunda da semana em que foi salvo
        $this->assertSame(3, $p->videos_por_semana); // o MAIOR número de dias entre as variações
        $this->assertSame(3, $res->json('piloto.videos_por_semana'));

        // Salvar de novo com a mesma quantidade em outra semana mantém a âncora; mudar a quantidade a reinicia.
        $this->travelTo($this->sp('2026-12-30 10:00'));
        $corpo = $this->corpo([$this->semana([1]), $this->semana([2])]) + ['id' => $p->id];
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo)->assertOk();
        $this->assertSame('2026-12-14', $p->refresh()->config['semanas_inicio']);
        $corpo['config']['semanas'][] = $this->semana([3]);
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo)->assertOk();
        $this->assertSame('2026-12-28', $p->refresh()->config['semanas_inicio']);
        $this->assertSame(1, $p->videos_por_semana);
        // A âncora é do servidor: o que o cliente manda não vale.
        $corpo['config']['semanas_inicio'] = '2020-01-06';
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo)->assertOk();
        $this->assertSame('2026-12-28', $p->refresh()->config['semanas_inicio']);
    }

    public function test_cliente_antigo_que_manda_so_semana_vira_uma_variacao(): void
    {
        $p = $this->piloto([$this->semana([1]), $this->semana([3])]);
        $this->actingAs($this->dono)->postJson('/api/piloto', ['id' => $p->id, 'nome' => 'Canal', 'assunto' => 'tecnologia', 'videos_por_semana' => 1, 'formatos' => ['9:16'],
            'profile_ids' => [$this->perfil->id], 'config' => ['semana' => [5 => ['estilo' => self::VOX]]]])->assertOk();
        $this->assertSame([5], array_keys($p->refresh()->cfg()['semana']));
        $this->assertCount(1, $p->cfg()['semanas']);
    }

    public function test_cada_variacao_precisa_de_ao_menos_um_dia(): void
    {
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([$this->semana([1]), []]))->assertStatus(422);
        $this->assertSame('Marque ao menos um dia na Semana B.', $res->json('error'));
        $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([]))->assertStatus(422);
        $this->assertSame(0, Piloto::count());
    }

    public function test_piloto_novo_nasce_sem_dias_e_o_servidor_nao_inventa_dias(): void
    {
        // Sem `semana` nem `semanas`: recusado, nada é criado com a cadência padrão.
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', ['nome' => 'Canal', 'assunto' => 'tecnologia', 'videos_por_semana' => 3,
            'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id]])->assertStatus(422);
        $this->assertSame('Marque ao menos um dia da semana.', $res->json('error'));
        $this->assertSame(0, Piloto::count());

        // Piloto que existe sem padrão salvo: a tela recebe a semana vazia, sem os dias da cadência antiga.
        $q = Piloto::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->dono->id, 'nome' => 'Sem padrão', 'assunto' => 'x', 'ativo' => false,
            'videos_por_semana' => 3, 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id], 'config' => []]);
        $cfg = $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->json('pilotos.0.config');
        $this->assertSame([], $cfg['semana']);
        $this->assertSame([[]], $cfg['semanas']);
        // E salvar sem marcar dia continua recusado.
        $this->actingAs($this->dono)->postJson('/api/piloto', ['id' => $q->id, 'nome' => 'Sem padrão', 'assunto' => 'x', 'videos_por_semana' => 3,
            'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id]])->assertStatus(422);
    }

    public function test_ligar_exige_estilo_em_todas_as_variacoes_e_diz_qual(): void
    {
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([$this->semana([1]), [3 => ['estilo' => ''], 5 => ['estilo' => self::VOX]]]))->assertOk();
        $id = (int) $res->json('piloto.id');
        $res->assertJsonPath('piloto.estilos_faltando', ['Quarta (Semana B)']);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$id}/ligar", ['ligado' => true])->assertStatus(422)
            ->assertJsonPath('error', 'Escolha e salve o estilo de quarta (Semana B) antes de ligar o piloto.');
        // Só a variação A com estilo não basta; com todas, liga.
        $corpo = $this->corpo([$this->semana([1]), $this->semana([3, 5])]) + ['id' => $id];
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo)->assertOk()->assertJsonPath('piloto.estilos_faltando', []);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$id}/ligar", ['ligado' => true])->assertOk()->assertJsonPath('piloto.ativo', true);
        // Com uma só variação a mensagem continua a de sempre (sem "Semana").
        $q = $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([[2 => ['estilo' => '']]]))->assertOk();
        $this->assertSame(['Terça'], $q->json('piloto.estilos_faltando'));
    }

    // ───────────────────────── peça nova ─────────────────────────

    private function pecaNova(Piloto $p): PilotoRodada
    {
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::TEMA, 'dados' => []]);
        app(PilotoMotor::class)->avancar($p, $this->dono, $r);

        return $r->refresh();
    }

    public function test_peca_nova_nasce_com_a_variacao_da_semana_em_que_vai_ao_ar(): void
    {
        // A: só segunda · B: só quarta. Semana de 2026-12-14 = A, semana de 2026-12-21 = B.
        $p = $this->piloto([$this->semana([1], ['assunto' => 'astronomia']), $this->semana([3], ['assunto' => 'culinária'])]);

        // Segunda 08:00: o horário do canal (12:00) ainda cabe com a antecedência, então vai ao ar hoje, na Semana A.
        $this->travelTo($this->sp('2026-12-14 08:00'));
        $a = $this->pecaNova($p);
        $this->assertSame(1, $a->dados['dia']);
        $this->assertSame(['indice' => 0, 'letra' => 'A'], $a->dados['variacao']);
        $this->assertSame('2026-12-14', $a->dados['data_prevista']);
        $this->assertSame('astronomia', $a->dados['assunto_usado']);

        // Segunda 11:00: o horário de hoje já não tem antecedência; o próximo dia da semana A seria a próxima
        // segunda (Semana B, que só tem quarta), então a peça vai para a quarta da Semana B.
        $this->travelTo($this->sp('2026-12-14 11:00'));
        $b = $this->pecaNova($this->piloto([$this->semana([1], ['assunto' => 'astronomia']), $this->semana([3], ['assunto' => 'culinária'])]));
        $this->assertSame(3, $b->dados['dia']);
        $this->assertSame(['indice' => 1, 'letra' => 'B'], $b->dados['variacao']);
        $this->assertSame('2026-12-23', $b->dados['data_prevista']);
        $this->assertSame('culinária', $b->dados['assunto_usado']); // o padrão do dia é o da variação B
    }

    public function test_uma_data_so_serve_a_uma_peca_e_a_seguinte_pega_a_proxima_semana(): void
    {
        $p = $this->piloto([$this->semana([1]), $this->semana([3])]);
        $this->travelTo($this->sp('2026-12-14 08:00'));
        $primeira = $this->pecaNova($p);
        $segunda = $this->pecaNova($p);
        $this->assertSame('2026-12-14', $primeira->dados['data_prevista']);
        $this->assertSame('2026-12-23', $segunda->dados['data_prevista']); // a segunda de hoje já tem peça
        $this->assertSame('B', $segunda->dados['variacao']['letra']);
    }

    public function test_com_uma_variacao_a_peca_segue_a_regra_de_sempre_e_grava_a_variacao_a(): void
    {
        $p = $this->piloto([$this->semana([1, 3, 5])]);
        $this->travelTo($this->sp('2026-12-14 08:00')); // segunda
        $r = $this->pecaNova($p);
        $this->assertSame(['indice' => 0, 'letra' => 'A'], $r->dados['variacao']);
        $this->assertSame(PadraoDaSemana::diaDaVez($p->cfg()['semana'], [], 1), $r->dados['dia']);
    }

    // ───────────────────────── peça aprovada ─────────────────────────

    public function test_peca_aprovada_nao_muda_quando_as_variacoes_mudam_e_entra_nas_afetadas(): void
    {
        $p = $this->piloto([$this->semana([1], ['perfis' => [$this->perfil->id]]), $this->semana([3])]);
        $dadosAprovados = ['dia' => 1, 'variacao' => ['indice' => 0, 'letra' => 'A'], 'estilo' => self::VOX,
            'aprovado' => ['perfis' => [$this->perfil->id], 'redes' => ['9:16' => ['youtube']], 'formatos' => ['9:16'], 'dia' => 1, 'em' => now()->utc()->toIso8601String()]];
        $x = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'Tema aprovado', 'dados' => $dadosAprovados]);

        // A variação A passa a publicar só no perfil 2 e a B ganha outro dia.
        $corpo = $this->corpo([$this->semana([1], ['perfis' => [$this->perfil2->id]]), $this->semana([3, 5])], ['id' => $p->id]);
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', $corpo)->assertOk();

        $x->refresh();
        $this->assertSame($dadosAprovados['aprovado']['perfis'], $x->dados['aprovado']['perfis']);
        $this->assertSame([$this->perfil->id], PilotoMotor::perfisDaPeca($p->refresh(), (array) $x->dados)); // segue no que foi aprovado
        $this->assertSame(['indice' => 0, 'letra' => 'A'], $x->dados['variacao']);
        $afetada = collect($res->json('afetadas'))->firstWhere('id', $x->id);
        $this->assertNotNull($afetada);
        $this->assertContains('perfis', $afetada['mudou']);
        $this->assertSame([$this->perfil2->id], array_column($afetada['perfis_novos'], 'id')); // o que a variação A da peça daria
        $this->assertSame([1], array_column($afetada['dias_disponiveis'], 'dia')); // os dias são os da variação dela

        // Remover a variação B também não mexe na peça (que é da A).
        $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([$this->semana([1], ['perfis' => [$this->perfil2->id]])], ['id' => $p->id]))->assertOk();
        $this->assertSame($dadosAprovados['aprovado']['perfis'], $x->refresh()->dados['aprovado']['perfis']);

        // Aplicar nas aprovadas é o único caminho para ela adotar a configuração nova.
        $v = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true])->json('versao');
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aplicar-em-aprovadas", ['confirmar' => true, 'versao' => $v])->assertOk()->assertJsonPath('aplicadas', 1);
        $this->assertSame([$this->perfil2->id], $x->refresh()->dados['aprovado']['perfis']);
    }

    public function test_versao_da_lista_de_afetadas_muda_com_qualquer_variacao(): void
    {
        $p = $this->piloto([$this->semana([1]), $this->semana([3], ['perfis' => [$this->perfil->id]])]);
        $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'T', 'dados' => ['dia' => 1, 'variacao' => ['indice' => 0, 'letra' => 'A'],
            'aprovado' => ['perfis' => [$this->perfil->id, $this->perfil2->id], 'redes' => ['9:16' => ['youtube']], 'formatos' => ['9:16'], 'dia' => 1, 'em' => now()->toIso8601String()]]]);
        $v1 = $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([$this->semana([1]), $this->semana([3], ['perfis' => [$this->perfil->id]])], ['id' => $p->id]))->json('versao');
        // Só a variação B muda (a peça é da A): a versão tem de mudar mesmo assim.
        $v2 = $this->actingAs($this->dono)->postJson('/api/piloto', $this->corpo([$this->semana([1]), $this->semana([3], ['perfis' => [$this->perfil2->id]])], ['id' => $p->id]))->json('versao');
        $this->assertNotSame($v1, $v2);
    }
}
