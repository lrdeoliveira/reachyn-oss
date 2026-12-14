<?php

namespace Tests\Feature;

use App\Jobs\PublishDraftJob;
use App\Models\Draft;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\PublishService;
use App\Services\ZernioService;
use App\Support\Esteira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🧭 ESTEIRA + publicação que não mente e não repete.
 *
 * Três coisas travadas aqui, todas falhas que passavam em silêncio:
 *  1. a etapa do rascunho é derivada do que ele tem (e a lista só mostra a marca logada);
 *  2. o status depois de publicar é o desfecho REAL — antes era 'publicado' com tudo falhando;
 *  3. publicar de novo não repete o post nas redes que já deram certo.
 */
class EsteiraTest extends TestCase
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
        return Draft::factory()->create(array_merge(['tenant_id' => $this->marca->id], $attrs));
    }

    /** Vídeo final: o que as redes de vídeo exigem para publicar (ValidaPublicacao). */
    private function videoFinal(): array
    {
        return [['kind' => 'video', 'url' => 'https://s3.exemplo/filme.mp4']];
    }

    /** @return array<int,array<string,mixed>> */
    private function midiaFinal(): array
    {
        return [['kind' => 'image', 'url' => 'https://s3.exemplo/foto.jpg', 'platforms' => []]];
    }

    // ── 1. etapa derivada ────────────────────────────────────────────────────────────────────

    public function test_etapa_acompanha_o_que_o_rascunho_tem(): void
    {
        $this->assertSame(Esteira::IDEIA, Esteira::etapa($this->rascunho()));
        $this->assertSame(Esteira::PESQUISADO, Esteira::etapa($this->rascunho(['research' => ['summary' => 'resumo']])));
        $this->assertSame(Esteira::PRODUCAO, Esteira::etapa($this->rascunho(['texts' => ['instagram' => 'legenda']])));
        $this->assertSame(Esteira::PRODUCAO, Esteira::etapa($this->rascunho(['media' => $this->midiaFinal()])));
        $this->assertSame(Esteira::PRONTO, Esteira::etapa($this->rascunho([
            'texts' => ['instagram' => 'legenda'], 'media' => $this->midiaFinal(),
        ])));
    }

    public function test_clipe_de_cena_e_audio_nao_contam_como_midia_da_peca(): void
    {
        $d = $this->rascunho(['texts' => ['instagram' => 'legenda'], 'media' => [
            ['kind' => 'video', 'url' => 'https://s3.exemplo/cena1.mp4', 'scene' => 1],
            ['kind' => 'audio', 'url' => 'https://s3.exemplo/voz.mp3'],
        ]]);
        $this->assertSame(Esteira::PRODUCAO, Esteira::etapa($d));
        $this->assertSame('/midia', Esteira::linha($d)['proximo']['href']);
    }

    public function test_texto_so_do_blog_nao_conta_porque_blog_nao_e_mais_rede(): void
    {
        $this->assertSame(Esteira::IDEIA, Esteira::etapa($this->rascunho(['texts' => ['blog' => 'artigo', 'instagram' => '  ']])));
    }

    public function test_estado_da_publicacao_vence_o_conteudo(): void
    {
        $base = ['texts' => ['instagram' => 'legenda'], 'media' => $this->midiaFinal()];
        $this->assertSame(Esteira::AGENDADO, Esteira::etapa($this->rascunho($base + ['publish' => ['state' => 'scheduled']])));
        $this->assertSame(Esteira::PUBLICANDO, Esteira::etapa($this->rascunho($base + ['publish' => ['state' => 'running']])));
        $this->assertSame(Esteira::FALHOU, Esteira::etapa($this->rascunho($base + ['publish' => ['state' => 'failed']])));
    }

    public function test_rascunho_antigo_marcado_publicado_com_tudo_falhando_aparece_como_falha(): void
    {
        // O job antigo gravava status='publicado' em qualquer desfecho. Os resultados é que mandam.
        $d = $this->rascunho(['status' => 'publicado', 'publish' => ['state' => 'done', 'results' => [
            ['platform' => 'instagram', 'ok' => false, 'detail' => 'conta não conectada'],
        ]]]);
        $this->assertSame(Esteira::FALHOU, Esteira::etapa($d));
    }

    public function test_desfecho_segue_a_mesma_regua_do_arquivo_de_publicacoes(): void
    {
        $ok = ['platform' => 'a', 'ok' => true];
        $no = ['platform' => 'b', 'ok' => false];
        $this->assertSame(Esteira::PUBLICADO, Esteira::desfecho([$ok, $ok]));
        $this->assertSame(Esteira::PARCIAL, Esteira::desfecho([$ok, $no]));
        $this->assertSame(Esteira::FALHOU, Esteira::desfecho([$no]));
        $this->assertSame(Esteira::FALHOU, Esteira::desfecho([])); // nada foi ao ar
    }

    public function test_cada_etapa_tem_rotulo_e_proximo_passo(): void
    {
        foreach (array_keys(Esteira::ETAPAS) as $etapa) {
            foreach ([true, false] as $temTexto) {
                $p = Esteira::proximo($etapa, ['pesquisa' => true, 'texto' => $temTexto, 'midia' => false, 'estudio' => false]);
                $this->assertNotSame('', $p['acao']);
                $this->assertStringStartsWith('/', $p['href']);
            }
        }
    }

    // ── a lista ──────────────────────────────────────────────────────────────────────────────

    public function test_lista_da_esteira_traz_etapas_contagem_e_so_a_marca_logada(): void
    {
        $this->rascunho(['keyword' => 'só a ideia', 'texts' => ['instagram' => '   ']]); // texto em branco: segue ideia, mas não é rascunho vazio
        $this->rascunho(['keyword' => 'pronta', 'texts' => ['instagram' => 'legenda'], 'media' => $this->midiaFinal()]);
        $outra = Tenant::factory()->create();
        Draft::factory()->create(['tenant_id' => $outra->id, 'keyword' => 'de outra marca']);
        TenantScope::flushActiveTenantCache();

        $res = $this->actingAs($this->cliente)->getJson('/api/studio/pipeline')->assertOk()->json();

        $this->assertSame(2, $res['total']);
        $this->assertFalse($res['truncado']);
        $this->assertEqualsCanonicalizing(['só a ideia', 'pronta'], array_column($res['itens'], 'keyword'));
        $porEtapa = array_column($res['etapas'], 'total', 'id');
        $this->assertSame(1, $porEtapa[Esteira::IDEIA]);
        $this->assertSame(1, $porEtapa[Esteira::PRONTO]);
        $this->assertSame(array_keys(Esteira::ETAPAS), array_column($res['etapas'], 'id')); // na ordem da esteira

        $pronta = collect($res['itens'])->firstWhere('keyword', 'pronta');
        $this->assertSame('/publicar', $pronta['proximo']['href']);
        $this->assertSame('https://s3.exemplo/foto.jpg', $pronta['capa']);
        $this->assertSame(['instagram'], $pronta['redes_com_texto']);
    }

    public function test_rascunho_so_com_o_tema_fica_fora_da_lista_ate_pedirem(): void
    {
        $this->rascunho(['keyword' => 'vazio 1']);
        $this->rascunho(['keyword' => 'vazio 2', 'texts' => [], 'media' => []]);
        $this->rascunho(['keyword' => 'pesquisado', 'research' => ['summary' => 'x']]);

        $res = $this->actingAs($this->cliente)->getJson('/api/studio/pipeline')->assertOk()->json();
        $this->assertSame(['pesquisado'], array_column($res['itens'], 'keyword'));
        $this->assertSame(2, $res['vazias']);
        $this->assertSame(1, $res['total']);
        $this->assertFalse($res['mostrando_vazias']);

        $tudo = $this->actingAs($this->cliente)->getJson('/api/studio/pipeline?vazias=1')->assertOk()->json();
        $this->assertCount(3, $tudo['itens']);
        $this->assertSame(3, $tudo['total']);
        $this->assertTrue($tudo['mostrando_vazias']);
    }

    public function test_peca_com_trabalho_de_estudio_nao_e_ideia_vazia(): void
    {
        $this->rascunho(['keyword' => 'vídeo em andamento', 'story' => ['status' => 'ready', 'scenes' => [['n' => 1]]]]);
        $this->rascunho(['keyword' => 'carrossel em andamento', 'carousel' => ['status' => 'ready']]);

        $res = $this->actingAs($this->cliente)->getJson('/api/studio/pipeline')->assertOk()->json();
        $porTema = collect($res['itens'])->keyBy('keyword');

        $this->assertSame(0, $res['vazias']);
        $this->assertSame(Esteira::PRODUCAO, $porTema['vídeo em andamento']['etapa']);
        $this->assertTrue($porTema['vídeo em andamento']['tem']['estudio']);
        $this->assertSame('/video', $porTema['vídeo em andamento']['proximo']['href']);
        $this->assertSame('/midia', $porTema['carrossel em andamento']['proximo']['href']);
        // Fora da lista (sem o indicador), a etapa sai da coluna de verdade e dá no mesmo.
        $this->assertSame(Esteira::PRODUCAO, Esteira::etapa(Draft::where('keyword', 'vídeo em andamento')->first()));
    }

    public function test_lista_avisa_quando_ha_mais_rascunhos_do_que_cabem(): void
    {
        foreach (range(1, 3) as $i) {
            $this->rascunho(['research' => ['summary' => 'x']]);
        }
        $res = $this->actingAs($this->cliente)->getJson('/api/studio/pipeline?limit=2')->assertOk()->json();
        $this->assertCount(2, $res['itens']);
        $this->assertSame(3, $res['total']);
        $this->assertTrue($res['truncado']);
    }

    public function test_nota_do_titulo_usa_a_palavra_chave_do_rascunho(): void
    {
        $d = $this->rascunho(['keyword' => 'por que o mar']);
        $res = $this->actingAs($this->cliente)->postJson('/api/studio/title-score', [
            'title' => 'Por que o mar é salgado? 3 motivos que ninguém conta', 'draftId' => $d->id,
        ])->assertOk()->json();
        $this->assertSame(100, $res['score']['pontos']);
        $this->assertSame(100, $res['max']);
    }

    // ── 2. status = desfecho real ────────────────────────────────────────────────────────────

    public function test_job_grava_o_desfecho_real_e_nao_publicado_fixo(): void
    {
        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'instagram', '_id' => 'acc1']]);
        $zernio->shouldReceive('createPost')->once()->andReturn(['ok' => false, 'detail' => 'recusado pela rede']);

        $d = $this->rascunho(['media' => $this->videoFinal(), 'texts' => ['instagram' => 'legenda'], 'publish' => ['state' => 'running', 'platforms' => ['instagram']]]);
        (new PublishDraftJob($d->id))->handle(new PublishService($zernio));

        $d->refresh();
        $this->assertSame(Esteira::FALHOU, $d->status);
        $this->assertSame('done', $d->publish['state']);
        $this->assertSame(Esteira::FALHOU, Esteira::etapa($d));
    }

    public function test_job_marca_parcial_quando_so_uma_rede_vai(): void
    {
        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'instagram', '_id' => 'acc1']]);
        $zernio->shouldReceive('createPost')->once()->andReturn(['ok' => true, 'id' => 'post1', 'url' => 'https://rede/p/1']);

        $d = $this->rascunho(['media' => $this->videoFinal(),
            'texts' => ['instagram' => 'legenda', 'linkedin' => 'outra'],
            'publish' => ['state' => 'running', 'platforms' => ['instagram', 'linkedin']],
        ]);
        (new PublishDraftJob($d->id))->handle(new PublishService($zernio));

        $d->refresh();
        $this->assertSame(Esteira::PARCIAL, $d->status);
        $this->assertSame(['instagram'], PublishService::redesFeitas($d));
    }

    // ── 3. não repete a rede que já deu certo ────────────────────────────────────────────────

    public function test_nova_tentativa_so_envia_a_rede_que_falhou(): void
    {
        Queue::fake();
        // 1ª rodada: Instagram ok, LinkedIn sem conta.
        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'instagram', '_id' => 'acc1']]);
        $zernio->shouldReceive('createPost')->once()->andReturn(['ok' => true, 'id' => 'post1', 'url' => 'https://rede/p/1']);
        $d = $this->rascunho(['media' => $this->videoFinal(),
            'texts' => ['instagram' => 'legenda', 'linkedin' => 'outra'],
            'publish' => ['state' => 'running', 'platforms' => ['instagram', 'linkedin']],
        ]);
        (new PublishDraftJob($d->id))->handle(new PublishService($zernio));

        // O cliente conecta o LinkedIn e publica de novo, com as DUAS redes marcadas.
        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $d->id])->assertOk();
        $d->refresh();
        $this->assertArrayHasKey('done', $d->publish, 'o registro do que já foi ao ar tem de atravessar o novo envio');

        $zernio2 = \Mockery::mock(ZernioService::class);
        $zernio2->shouldReceive('listAccounts')->andReturn([
            ['platform' => 'instagram', '_id' => 'acc1'], ['platform' => 'linkedin', '_id' => 'acc2'],
        ]);
        $zernio2->shouldReceive('createPost')->once()
            ->withArgs(fn ($rede) => $rede === 'linkedin')
            ->andReturn(['ok' => true, 'id' => 'post2', 'url' => null]);
        (new PublishDraftJob($d->id))->handle(new PublishService($zernio2));

        $d->refresh();
        $this->assertSame(Esteira::PUBLICADO, $d->status);
        $porRede = collect($d->publish['results'])->keyBy('platform');
        $this->assertTrue($porRede['instagram']['skipped']);
        $this->assertSame('post1', $porRede['instagram']['id']); // aponta pro post original
        $this->assertArrayNotHasKey('skipped', $porRede['linkedin']);
        $this->assertEqualsCanonicalizing(['instagram', 'linkedin'], PublishService::redesFeitas($d));
    }

    public function test_republicar_explicito_envia_de_novo(): void
    {
        Queue::fake();
        $d = $this->rascunho(['media' => $this->videoFinal(), 'texts' => ['instagram' => 'legenda'], 'publish' => [
            'state' => 'done', 'finished_at' => now()->toIso8601String(),
            'results' => [['platform' => 'instagram', 'ok' => true, 'id' => 'post1', 'profile' => $this->marca->name]],
        ]]);

        $this->actingAs($this->cliente)->postJson('/api/studio/submit', ['draftId' => $d->id, 'republish' => true])->assertOk();

        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'instagram', '_id' => 'acc1']]);
        $zernio->shouldReceive('createPost')->once()->andReturn(['ok' => true, 'id' => 'post9', 'url' => null]);
        (new PublishDraftJob($d->id))->handle(new PublishService($zernio));

        $d->refresh();
        $this->assertSame('post9', $d->publish['results'][0]['id']);
    }

    public function test_rascunho_publicado_antes_do_registro_existir_tambem_nao_repete(): void
    {
        // Sem `done`: a memória é reconstruída dos resultados da última rodada.
        $d = $this->rascunho(['texts' => ['instagram' => 'legenda'], 'publish' => [
            'state' => 'done', 'platforms' => ['instagram'],
            'results' => [['platform' => 'instagram', 'ok' => true, 'id' => 'post1', 'profile' => $this->marca->name]],
        ]]);

        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'instagram', '_id' => 'acc1']]);
        $zernio->shouldNotReceive('createPost');

        $res = (new PublishService($zernio))->publishDraft($d);
        $this->assertTrue($res[0]['skipped']);
    }

    public function test_cancelar_agendamento_nao_apaga_o_que_ja_foi_ao_ar(): void
    {
        $d = $this->rascunho(['texts' => ['instagram' => 'legenda'], 'scheduled_at' => now()->addDay(), 'publish' => [
            'state' => 'scheduled', 'platforms' => ['instagram'],
            'done' => ['perfil|instagram' => ['id' => 'post1', 'url' => null, 'at' => now()->toIso8601String()]],
        ]]);

        $this->actingAs($this->cliente)->postJson('/api/studio/unschedule', ['draftId' => $d->id])->assertOk();

        $d->refresh();
        $this->assertNull($d->scheduled_at);
        $this->assertArrayNotHasKey('state', $d->publish);
        $this->assertSame(['instagram'], PublishService::redesFeitas($d));
    }

    public function test_titulo_do_youtube_escolhido_vai_no_envio(): void
    {
        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'youtube', '_id' => 'acc1']]);
        $zernio->shouldReceive('createPost')->once()
            ->withArgs(fn ($rede, $conta, $texto, $titulo) => $titulo === 'Por que o mar é salgado?')
            ->andReturn(['ok' => true, 'id' => 'v1', 'url' => null]);

        $d = $this->rascunho(['media' => $this->videoFinal(), 'keyword' => 'mar salgado', 'texts' => ['youtube' => 'descrição'], 'publish' => [
            'platforms' => ['youtube'], 'youtube_title' => 'Por que o mar é salgado?',
        ]]);
        (new PublishService($zernio))->publishDraft($d);
    }

    // ── 4. limpar a esteira = arquivar ─────────────────────────────────────────────────────────

    public function test_limpar_arquiva_tudo_menos_agendado_e_restaurar_traz_de_volta(): void
    {
        $pronta = $this->rascunho(['keyword' => 'pronta', 'texts' => ['instagram' => 'oi'], 'media' => $this->midiaFinal()]);
        $agendada = $this->rascunho(['keyword' => 'agendada', 'publish' => ['state' => 'scheduled'], 'scheduled_at' => now()->addDay()]);
        $outra = Tenant::factory()->create();
        $alheia = Draft::factory()->create(['tenant_id' => $outra->id, 'keyword' => 'de outra marca', 'research' => ['summary' => 'x']]);
        TenantScope::flushActiveTenantCache();

        $res = $this->actingAs($this->cliente)->postJson('/api/studio/pipeline/limpar')->assertOk()->json();
        $this->assertSame(1, $res['arquivadas']);

        $lista = $this->actingAs($this->cliente)->getJson('/api/studio/pipeline')->assertOk()->json();
        $this->assertSame(['agendada'], array_column($lista['itens'], 'keyword'));
        $this->assertSame(1, $lista['arquivadas']);

        $arq = $this->actingAs($this->cliente)->getJson('/api/studio/pipeline?arquivadas=1')->assertOk()->json();
        $this->assertSame(['pronta'], array_column($arq['itens'], 'keyword'));

        // Nada apagado: o rascunho (e a mídia que a Galeria lê dele) continua lá.
        $this->assertNotNull(Draft::withoutGlobalScopes()->find($pronta->id)?->media);
        $this->assertNull(Draft::withoutGlobalScopes()->find($alheia->id)->arquivado_em);
        $this->assertNull($agendada->fresh()->arquivado_em);

        $this->actingAs($this->cliente)->postJson('/api/studio/pipeline/restaurar', ['ids' => [$pronta->id]])
            ->assertOk()->assertJson(['restauradas' => 1]);
        $this->assertNull(Draft::withoutGlobalScopes()->find($pronta->id)->arquivado_em);
    }

    /** Varredura 2026-12-13: a peça agendada entre a leitura e a gravação do "limpar" fica. */
    public function test_limpar_nao_arquiva_peca_agendada_no_meio_do_caminho(): void
    {
        $peca = $this->rascunho(['keyword' => 'quase', 'texts' => ['instagram' => 'oi'], 'media' => $this->midiaFinal()]);
        $agendou = false;
        DB::listen(function ($q) use ($peca, &$agendou) {
            // Logo depois da leitura que calcula as etapas, o agendamento entra.
            if (! $agendou && str_starts_with(strtolower($q->sql), 'select') && str_contains($q->sql, 'arquivado_em')) {
                $agendou = true;
                DB::table('drafts')->where('id', $peca->id)->update(['publish' => json_encode(['state' => 'scheduled'])]);
            }
        });

        $this->actingAs($this->cliente)->postJson('/api/studio/pipeline/limpar', ['ids' => [$peca->id]])->assertOk()->assertJson(['arquivadas' => 0]);

        $this->assertTrue($agendou);
        $this->assertNull($peca->fresh()->arquivado_em);
    }

    public function test_limpar_com_ids_so_mexe_nas_pecas_da_marca(): void
    {
        $a = $this->rascunho(['keyword' => 'a', 'research' => ['summary' => 'x']]);
        $b = $this->rascunho(['keyword' => 'b', 'research' => ['summary' => 'x']]);
        $outra = Tenant::factory()->create();
        $alheia = Draft::factory()->create(['tenant_id' => $outra->id, 'research' => ['summary' => 'x']]);
        TenantScope::flushActiveTenantCache();

        $this->actingAs($this->cliente)->postJson('/api/studio/pipeline/limpar', ['ids' => [$a->id, $alheia->id]])
            ->assertOk()->assertJson(['arquivadas' => 1]);
        $this->assertNotNull($a->fresh()->arquivado_em);
        $this->assertNull($b->fresh()->arquivado_em);
        $this->assertNull(Draft::withoutGlobalScopes()->find($alheia->id)->arquivado_em);
    }
}
