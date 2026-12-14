<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\GenerateController;
use App\Http\Controllers\Api\PilotoController;
use App\Jobs\GenerateCenaQuadroJob;
use App\Jobs\GenerateVideoJob;
use App\Jobs\GenerateVoxSceneJob;
use App\Jobs\PublishDraftJob;
use App\Mail\DailyNotice;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Piloto;
use App\Models\PilotoRodada;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\Piloto\PilotoMotor;
use App\Services\PublishService;
use App\Services\ZernioService;
use App\Support\CanalDoPerfil;
use App\Support\CancelaGeracao;
use App\Support\Piloto\Agenda;
use App\Support\Piloto\Aprendizados;
use App\Support\Piloto\Estados;
use App\Support\Piloto\EstiloDaPeca;
use App\Support\Piloto\PadraoDaSemana;
use App\Support\Piloto\RegrasDoCanal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🤖 Piloto automático (Fase 1): do tema à publicação pelas MESMAS rotas da tela, parando nos
 * dois portões. As gerações são simuladas: a fila é falsa e o teste grava no rascunho o que os
 * jobs gravariam.
 */
class PilotoAutomaticoTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://s3.exemplo.test/public';

    private User $dono;

    private Tenant $tenant;

    private Profile $perfil;

    private bool $temasForaDoAr = false;

    private bool $pesquisaForaDoAr = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'filesystems.disks.media.url' => self::BASE, 'services.engine.url' => 'http://engine.test',
            'services.engine.admin_token' => 'x', 'piloto.ativo' => true,
        ]);
        $org = Organization::factory()->paying('studio', 100000)->create();
        $this->tenant = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $this->dono = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $org->id, 'role' => 'operator']);
        $this->perfil = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal', 'zernio_profile_id' => 'zp1', 'is_default' => true]);
        foreach ([['vid-teste', 'video', 'image_to_video', []], ['img-teste', 'image', 'text_to_image', ['refs' => true, 'refs_max' => 3]]] as [$slug, $kind, $sub, $caps]) {
            GenModel::updateOrCreate(['slug' => $slug], [
                'display_name' => $slug, 'kind' => $kind, 'provider' => 'cli-bridge', 'provider_model_id' => $slug,
                'subtype' => $sub, 'cost_credits' => 10, 'is_active' => true, 'min_plan' => null, 'capabilities' => $caps,
            ]);
        }
        Queue::fake();
        Http::fake([
            'engine.test/v1/topics/suggest' => fn () => $this->temasForaDoAr
                ? Http::response(['error' => 'fora do ar'], 500)
                : Http::response(['topics' => ['como a inteligência artificial aprende', 'o que é computação quântica']]),
            'engine.test/v1/beats' => Http::response(['beats' => [
                ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall'],
                ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall'],
            ]]),
            'engine.test/v1/topics/trend' => fn ($req) => Http::response(['trend' => array_map(fn ($t) => [
                'topic' => $t, 'medido' => true, 'recentes' => str_contains($t, 'aprende') ? 12 : 1,
                'amostra' => [['title' => 'Notícia sobre '.$t, 'url' => 'https://noticia.test/x']],
                'medido_videos' => true,
                'videos' => str_contains($t, 'aprende') ? [['title' => 'Vídeo que estourou', 'channel' => 'Canal X', 'url' => 'https://www.youtube.com/watch?v=abc', 'views' => 90000, 'inscritos' => 10000, 'multiplicador' => 9.0]] : [],
            ], $req['topics'])]),
            'engine.test/v1/research' => fn () => $this->pesquisaForaDoAr
                ? Http::response(['error' => 'fora'], 500)
                : Http::response(['answer' => 'resposta', 'results' => [['title' => 'Fonte A', 'url' => 'https://exemplo.test/a', 'content' => 'texto da fonte']]]),
            'engine.test/v1/summarize' => Http::response(['summary' => 'Resumo da pesquisa.', 'brief' => 'Material cru das fontes.']),
            'engine.test/v1/text' => Http::response(['post' => 'Texto do post.', 'rank_summary' => 0.9, 'grounding' => 0.9, 'flags' => []]),
            '*' => Http::response(['ok' => true]),
        ]);
    }

    private function piloto(array $extra = []): Piloto
    {
        return Piloto::create(array_merge([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->dono->id, 'nome' => 'Tecnologia', 'assunto' => 'tecnologia',
            'ativo' => true, 'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id],
            'config' => ['cenas' => 2, 'duracao' => '5', 'estilo' => 'cinematografico', 'modelo' => 'vid-teste', 'redes' => ['9:16' => ['youtube']],
                'publico' => 'programadores iniciantes', 'tom' => 'direto', 'evitar' => ['política'],
                // Estilo do dia escolhido e salvo: sem isso o piloto não abre peça nova.
                'semana' => [Agenda::dias(1)[0] => ['estilo' => EstiloDaPeca::VOX]]],
        ], $extra));
    }

    private function tique(): void
    {
        $this->artisan('reachyn:piloto-tique')->assertSuccessful();
    }

    private function rodada(Piloto $p): PilotoRodada
    {
        return $p->rodadas()->orderBy('id')->firstOrFail();
    }

    /** O que os jobs de cena fariam: clipe pronto em cada beat, marca de "gerando" removida. */
    private function cenasProntas(int $draftId, array $so = []): void
    {
        $d = Draft::findOrFail($draftId);
        $story = $d->story;
        $media = $d->media ?? [];
        foreach ($story['vox']['beats'] as $i => $b) {
            unset($story['vox']['beats'][$i]['pendente']);
            if ($so !== [] && ! in_array($i, $so, true)) {
                continue;
            }
            $story['vox']['beats'][$i]['frame_url'] = self::BASE."/q{$i}.png";
            $story['vox']['beats'][$i]['frame_ok'] = true;
            $story['vox']['beats'][$i]['clip_url'] = self::BASE."/c{$i}.mp4";
            $media[] = ['id' => "c{$i}", 'kind' => 'video', 'url' => self::BASE."/c{$i}.mp4", 'scene' => $i + 1];
        }
        $d->update(['story' => $story, 'media' => $media]);
    }

    private function filmePronto(int $draftId): void
    {
        $d = Draft::findOrFail($draftId);
        $d->update(['media' => array_merge($d->media ?? [], [['id' => 'f', 'kind' => 'video', 'url' => self::BASE.'/filme.mp4', 'style' => 'vox']])]);
    }

    public function test_percurso_completo_para_nos_dois_portoes_e_agenda(): void
    {
        $p = $this->piloto();

        $this->tique(); // abre a peça
        $this->tique(); // tema
        $r = $this->rodada($p);
        $this->assertSame(Estados::FONTES, $r->estado);
        $this->assertSame('como a inteligência artificial aprende', $r->tema);
        $this->assertSame(5, $r->dados['tema_nota']['buscas']); // apareceu nas 5 formas de busca
        $this->assertSame(12, $r->dados['tema_nota']['recentes']); // notícias do último mês
        $this->assertSame(9.0, (float) $r->dados['tema_nota']['multiplicador']); // vídeo 9 vezes maior que o canal
        $this->assertSame('Canal X', $r->dados['videos'][0]['canal']);
        $this->assertStringContainsString('Notícia sobre', $r->dados['noticias'][0]['titulo']);

        $this->tique(); // fontes: pesquisa pela rota da tela
        $r->refresh();
        $this->assertSame(Estados::ROTEIRO, $r->estado);
        $pesquisaId = (int) $r->dados['pesquisa_draft_id'];
        $this->assertSame('Fonte A', $r->dados['fontes'][0]['titulo']);

        $this->tique(); // roteiro → portão 1
        $r->refresh();
        $this->assertSame(Estados::AGUARDANDO_ROTEIRO, $r->estado);
        $this->assertCount(2, $r->roteiro);
        // O roteiro foi pedido com o material da pesquisa e com as regras do canal.
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/beats')
            && $req['material'] === 'Material cru das fontes.'
            && str_contains((string) $req['extra_rules'], 'Use só fatos')
            && str_contains((string) $req['extra_rules'], 'programadores iniciantes'));

        // Portão 1: sem o sim, nada anda (nem em vários tiques) e nenhum rascunho nasce.
        $this->tique();
        $this->tique();
        $this->assertSame(Estados::AGUARDANDO_ROTEIRO, $r->refresh()->estado);
        $this->assertSame(1, Draft::count()); // só o rascunho da pesquisa

        $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()->assertJsonPath('itens.0.id', $r->id);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-roteiro", [
            'beats' => [['caption' => 'a', 'script' => 'Frase editada.'], ['caption' => 'b', 'script' => 'Segunda frase.']],
        ])->assertOk()->assertJsonPath('rodada.estado', Estados::PRODUCAO);
        auth()->forgetGuards();

        $this->tique(); // storyboard
        $r->refresh();
        $draftId = (int) $r->dados['pecas']['9:16']['draft_id'];
        $this->assertSame($pesquisaId, $draftId); // a peça é o próprio rascunho pesquisado
        $d = Draft::findOrFail($draftId);
        $this->assertSame('Frase editada.', $d->story['vox']['beats'][0]['script']);
        $this->assertSame('a red door in a wall', $d->story['vox']['beats'][0]['image_prompt']); // arte preservada na edição
        $this->assertSame('9:16', $d->story['vox']['aspect']);

        $this->tique(); // pede as cenas
        $this->assertSame('cenas', $r->refresh()->dados['pecas']['9:16']['fase']);
        $this->tique(); // ainda gerando: fica
        $this->assertSame('cenas', $r->refresh()->dados['pecas']['9:16']['fase']);

        $this->cenasProntas($draftId);
        $this->tique(); // cenas ok → montar
        $this->tique(); // pede a montagem
        $this->assertSame('montando', $r->refresh()->dados['pecas']['9:16']['fase']);
        $this->filmePronto($draftId);
        $this->tique(); // filme → textos
        $this->tique(); // textos → pronta → vitrine
        $r->refresh();
        $this->assertSame(Estados::VITRINE, $r->estado);
        $this->assertSame('Texto do post.', Draft::find($draftId)->texts['youtube']);

        $this->tique(); // vitrine → portão 2
        $r->refresh();
        $this->assertSame(Estados::AGUARDANDO_PACOTE, $r->estado);
        $this->assertNotEmpty($r->dados['pecas']['9:16']['pacote']['titulos']);

        // Portão 2: sem o sim, nada é agendado.
        $this->tique();
        $this->assertNull(Draft::find($draftId)->scheduled_at);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", [
            'pacotes' => ['9:16' => ['titulo_escolhido' => 'Título do dono', 'descricao' => 'Descrição do dono']],
            'versao' => PilotoController::versaoDoPacote($r->refresh()),
        ])->assertOk()->assertJsonPath('rodada.estado', Estados::ESTOQUE);
        auth()->forgetGuards();

        $this->tique(); // estoque → agendada
        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado);
        $d = Draft::find($draftId);
        $this->assertSame('scheduled', $d->publish['state']);
        $this->assertSame(['youtube'], $d->publish['platforms']);
        $this->assertSame('Título do dono', $d->publish['youtube_title']);
        $this->assertSame([(string) $this->perfil->id], $d->publish['profile_ids']);
        $this->assertNotNull($d->scheduled_at);
        $this->assertTrue($d->scheduled_at->isFuture());
        $this->assertStringContainsString('Descrição do dono', $d->texts['youtube']);

        // Publicou (o que o PublishDraftJob grava) → publicada.
        $d->update(['publish' => ['state' => 'done', 'results' => [['platform' => 'youtube', 'ok' => true]]]]);
        $this->tique();
        $this->assertSame(Estados::PUBLICADA, $r->refresh()->estado);

        // Melhoria 1: a linha do tempo conta o percurso inteiro, com as decisões do dono.
        $h = $r->historico;
        $this->assertSame('Peça aberta', $h[0]['texto']);
        $decisoes = array_column(array_filter($h, fn ($e) => $e['tipo'] === 'decisao'), 'texto');
        $this->assertContains('Vídeo aprovado para publicar', $decisoes);
        $this->assertNotEmpty(array_filter($decisoes, fn ($t) => str_starts_with($t, 'Roteiro aprovado')));
        $para = array_column(array_filter($h, fn ($e) => $e['tipo'] === 'estado'), 'para');
        foreach ([Estados::FONTES, Estados::ROTEIRO, Estados::AGENDADA, Estados::PUBLICADA] as $etapa) {
            $this->assertContains($etapa, $para, "etapa {$etapa} na linha do tempo");
        }
    }

    public function test_falha_repetida_para_a_peca_e_so_volta_com_clique(): void
    {
        $p = $this->piloto();
        $this->temasForaDoAr = true;

        $this->tique(); // abre
        $this->tique(); // 1ª falha
        $r = $this->rodada($p);
        $this->assertSame(Estados::TEMA, $r->estado);
        $this->assertSame(1, $r->tentativas);
        $this->tique(); // 2ª falha → para
        $r->refresh();
        $this->assertSame(Estados::FALHOU, $r->estado);
        $this->assertStringContainsString('temas', (string) $r->erro);

        // Parada: mais tiques não mexem nela (e a cadência abre outra, que é peça nova).
        $this->tique();
        $this->assertSame(Estados::FALHOU, $r->refresh()->estado);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/tentar-de-novo")->assertOk();
        $r->refresh();
        $this->assertSame(Estados::TEMA, $r->estado);
        $this->assertSame(0, $r->tentativas);
    }

    public function test_cena_que_nao_gera_e_pedida_de_novo_uma_vez(): void
    {
        $p = $this->piloto();
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'tema x', 'roteiro' => [
            ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall'],
            ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall'],
        ]]);
        $this->tique(); // storyboard
        $this->tique(); // pede cenas
        $draftId = (int) $r->refresh()->dados['pecas']['9:16']['draft_id'];

        $this->cenasProntas($draftId, [0]); // a cena 2 falhou (marca removida, sem clipe)
        $this->tique();
        $r->refresh();
        $this->assertSame(Estados::PRODUCAO, $r->estado);
        $this->assertSame(1, $r->tentativas);
        $this->assertSame('pedir_cenas', $r->dados['pecas']['9:16']['fase']);
        $this->assertStringContainsString('(2)', (string) $r->erro);

        $this->tique(); // pede de novo só o que falta
        $this->cenasProntas($draftId, [0]);
        $this->tique(); // falhou de novo → para
        $this->assertSame(Estados::FALHOU, $r->refresh()->estado);
    }

    public function test_teto_semanal_segura_os_passos_que_gastam(): void
    {
        $p = $this->piloto(['teto_semanal' => 50]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ROTEIRO, 'tema' => 'tema x', 'gasto' => 60]);
        // O gasto já feito é um lançamento explícito (o legado da coluna vira linha pela migration de dados).
        DB::table('piloto_gastos')->insert(['tenant_id' => $this->tenant->id, 'piloto_id' => $p->id, 'rodada_id' => $r->id,
            'etapa' => 'legado', 'valor' => 60, 'teorico' => false, 'ocorrido_em' => now()]);
        $this->tique();
        $this->assertSame(Estados::ROTEIRO, $r->refresh()->estado);
        $this->assertStringContainsString('Teto', (string) $p->refresh()->aviso);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/v1/beats'));
    }

    public function test_dois_formatos_viram_duas_pecas_no_mesmo_dia(): void
    {
        $p = $this->piloto(['formatos' => ['9:16', '16:9'], 'config' => [
            'cenas' => 2, 'duracao' => '5', 'estilo' => 'cinematografico', 'modelo' => 'vid-teste',
            'redes' => ['9:16' => ['youtube'], '16:9' => ['youtube']],
        ]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'tema x', 'roteiro' => [
            ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall'],
            ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall'],
        ]]);
        foreach (['9:16', '16:9'] as $f) {
            $this->tique(); // storyboard
            $this->tique(); // pede cenas
            $id = (int) $r->refresh()->dados['pecas'][$f]['draft_id'];
            $this->assertSame($f, Draft::find($id)->story['vox']['aspect']);
            $this->cenasProntas($id);
            $this->tique(); // → montar
            $this->tique(); // pede montagem
            $this->filmePronto($id);
            $this->tique(); // → textos
            $this->tique(); // → pronta
        }
        $r->refresh();
        $this->assertSame(Estados::VITRINE, $r->estado);
        $this->tique();
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", ['versao' => PilotoController::versaoDoPacote($r->refresh())])->assertOk();
        auth()->forgetGuards();
        $this->tique();
        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado);
        $a = Draft::find($r->dados['pecas']['9:16']['draft_id'])->scheduled_at;
        $b = Draft::find($r->dados['pecas']['16:9']['draft_id'])->scheduled_at;
        $this->assertSame($a->copy()->timezone('America/Sao_Paulo')->toDateString(), $b->copy()->timezone('America/Sao_Paulo')->toDateString());
        $this->assertTrue($b->gt($a));
    }

    public function test_so_operador_usa_e_desligado_no_servidor_nao_anda(): void
    {
        $cliente = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $this->tenant->organization_id, 'role' => 'client']);
        $this->actingAs($cliente)->getJson('/api/piloto')->assertForbidden();
        $this->actingAs($cliente)->postJson('/api/piloto', ['nome' => 'x', 'assunto' => 'tecnologia', 'videos_por_semana' => 3, 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id]])->assertForbidden();
        auth()->forgetGuards();

        // Dono que deixou de ser operador: o piloto se desliga no próximo tique.
        $p = $this->piloto(['user_id' => $cliente->id]);
        $this->tique();
        $this->assertFalse($p->refresh()->ativo);
        $this->assertSame(0, $p->rodadas()->count());

        // PILOTO_ATIVO=false: o comando sai sem tocar em nada.
        $q = $this->piloto();
        config(['piloto.ativo' => false]);
        $this->tique();
        $this->assertSame(0, $q->rodadas()->count());
    }

    public function test_piloto_ligado_sem_estilo_salvo_nao_abre_peca_nova(): void
    {
        // Ligado antes da regra: o padrão da semana nunca foi salvo.
        $p = $this->piloto(['config' => ['cenas' => 2, 'duracao' => '5', 'modelo' => 'vid-teste', 'redes' => ['9:16' => ['youtube']]]]);
        $this->tique();
        $this->assertSame(0, $p->rodadas()->count());
        $this->assertSame('Escolha e salve o estilo de cada dia do padrão da semana antes de ligar o piloto.', $p->refresh()->aviso);

        // Estilo salvo: no próximo tique o aviso some e a peça nasce.
        $p->update(['config' => $p->config + ['semana' => [Agenda::dias(1)[0] => ['estilo' => EstiloDaPeca::VOX]]]]);
        $this->tique();
        $this->assertSame(1, $p->rodadas()->count());
        $this->assertNull($p->refresh()->aviso);
    }

    public function test_nome_e_assunto_podem_ficar_em_branco(): void
    {
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', [
            'nome' => '', 'assunto' => '', 'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id], 'config' => ['semana' => [3 => ['estilo' => '']]],
        ])->assertOk();
        $res->assertJsonPath('piloto.nome', '')->assertJsonPath('piloto.assunto', '');
        // Apagar o que estava salvo também vale: nada volta preenchido sozinho.
        $id = (int) $res->json('piloto.id');
        $this->actingAs($this->dono)->postJson('/api/piloto', ['id' => $id, 'nome' => 'Canal', 'assunto' => 'tecnologia', 'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id], 'config' => ['semana' => [3 => ['estilo' => '']]]])->assertOk();
        $this->actingAs($this->dono)->postJson('/api/piloto', ['id' => $id, 'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id]])->assertOk()
            ->assertJsonPath('piloto.nome', '')->assertJsonPath('piloto.assunto', '');
    }

    public function test_tela_cria_piloto_desligado_e_liga(): void
    {
        $outro = Profile::create(['tenant_id' => Tenant::factory()->create()->id, 'name' => 'Alheio', 'zernio_profile_id' => 'zz']);
        $corpoNovo = [
            'nome' => 'Tecnologia', 'assunto' => 'tecnologia', 'videos_por_semana' => 3,
            'formatos' => ['9:16', '16:9'], 'profile_ids' => [$this->perfil->id, $outro->id], 'teto_semanal' => 2000,
        ];
        // Piloto novo nasce sem dia: salvar sem marcar nenhum é recusado, o servidor não inventa dias.
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpoNovo)->assertStatus(422)->assertJsonPath('error', 'Marque ao menos um dia da semana.');
        $this->assertSame(0, Piloto::count());
        $res = $this->actingAs($this->dono)->postJson('/api/piloto', $corpoNovo + ['config' => ['semana' => [1 => ['estilo' => ''], 3 => ['estilo' => '']]]])->assertOk();
        $res->assertJsonPath('piloto.ativo', false)->assertJsonPath('piloto.profile_ids', [$this->perfil->id]); // perfil alheio fica de fora
        $id = (int) $res->json('piloto.id');
        // Ligar exige o estilo de cada dia escolhido e SALVO (regra de 2026-12-13).
        $res->assertJsonPath('piloto.estilos_faltando', ['Segunda', 'Quarta']);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$id}/ligar", ['ligado' => true])->assertStatus(422)
            ->assertJsonPath('error', 'Escolha e salve o estilo de segunda, quarta antes de ligar o piloto.');
        $base = ['id' => $id, 'nome' => 'Tecnologia', 'assunto' => 'tecnologia', 'videos_por_semana' => 2, 'formatos' => ['9:16', '16:9'], 'profile_ids' => [$this->perfil->id], 'teto_semanal' => 2000];
        $this->actingAs($this->dono)->postJson('/api/piloto', $base + ['config' => ['semana' => [1 => ['estilo' => EstiloDaPeca::VOX], 3 => ['estilo' => '']]]])->assertOk()
            ->assertJsonPath('piloto.estilos_faltando', ['Quarta']);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$id}/ligar", ['ligado' => true])->assertStatus(422)
            ->assertJsonPath('error', 'Escolha e salve o estilo de quarta antes de ligar o piloto.');
        $this->assertFalse(Piloto::find($id)->ativo);
        $this->actingAs($this->dono)->postJson('/api/piloto', $base + ['videos_por_semana' => 3, 'config' => ['semana' => [1 => ['estilo' => EstiloDaPeca::VOX], 3 => ['estilo' => EstiloDaPeca::VOX], 5 => ['estilo' => EstiloDaPeca::VOX]]]])->assertOk()
            ->assertJsonPath('piloto.estilos_faltando', []);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$id}/ligar", ['ligado' => true])->assertOk()->assertJsonPath('piloto.ativo', true);
        // Desligar não depende de estilo.
        $this->actingAs($this->dono)->postJson("/api/piloto/{$id}/ligar", ['ligado' => false])->assertOk()->assertJsonPath('piloto.ativo', false);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$id}/ligar", ['ligado' => true])->assertOk();
        $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()
            ->assertJsonPath('pilotos.0.estoque_baixo', true)->assertJsonPath('ligado_no_servidor', true);
        Cache::flush();
    }

    public function test_idioma_narrador_e_letras_da_legenda_sao_por_dia(): void
    {
        $p = $this->piloto();
        $p->update(['config' => ['voz' => 'voz-geral', 'semana' => [
            '1' => ['estilo' => 'formato-vox', 'legendas' => true, 'musica' => true],
            '3' => ['estilo' => 'formato-vox', 'legendas' => true, 'musica' => true, 'idioma' => 'en-US', 'voz' => 'voz-em-ingles',
                'legenda' => ['pos' => 'top', 'size' => 999, 'color' => 'vermelho', 'accentColor' => '#00FF00', 'font' => 'comic', 'bg' => true]],
            '5' => ['estilo' => 'formato-vox', 'idioma' => 'klingon'],
        ]]]);
        $cfg = $p->refresh()->cfg();

        // Segunda: nada escolhido = português, narrador geral do piloto, legenda no padrão.
        $seg = PadraoDaSemana::daPeca($cfg, ['dia' => 1]);
        $this->assertSame(['pt-BR', 'voz-geral'], [$seg['idioma'], $seg['voz']]);

        // Quarta: inglês, narrador próprio, letras limpas (valor fora da faixa ou da lista cai no padrão).
        $qua = PadraoDaSemana::daPeca($cfg, ['dia' => 3]);
        $this->assertSame(['en-US', 'voz-em-ingles'], [$qua['idioma'], $qua['voz']]);
        $this->assertSame('top', $qua['legenda']['subtitlePos']);
        $this->assertSame(56, $qua['legenda']['subtitleSize']);
        $this->assertSame('#FFFFFF', $qua['legenda']['subtitleColor']);
        $this->assertSame('#00FF00', $qua['legenda']['subtitleAccentColor']);
        $this->assertSame('sans', $qua['legenda']['subtitleFont']);
        $this->assertTrue($qua['legenda']['subtitleBg']);

        // Trilha: o dia sem a sua usa a geral do piloto; o dia com a sua não olha a geral.
        $p->update(['config' => ['musica_estilo' => 'geral calma', 'musica_volume' => 30, 'semana' => [
            '1' => ['estilo' => 'formato-vox'],
            '3' => ['estilo' => 'formato-vox', 'trilha' => ['fonte' => 'ia', 'modelo' => 'mus-x', 'estilo' => 'piano', 'volume' => 80]],
            '5' => ['estilo' => 'formato-vox', 'trilha' => ['fonte' => 'faixa', 'url' => '']],
        ]]]);
        $cfg = $p->refresh()->cfg();
        $this->assertSame(['ia', '', 'geral calma', 30], array_values(array_intersect_key(PadraoDaSemana::daPeca($cfg, ['dia' => 1])['trilha'], array_flip(['fonte', 'modelo', 'estilo', 'volume']))));
        $this->assertSame(['fonte' => 'ia', 'modelo' => 'mus-x', 'estilo' => 'piano', 'url' => '', 'volume' => 80], PadraoDaSemana::daPeca($cfg, ['dia' => 3])['trilha']);
        $this->assertSame('ia', PadraoDaSemana::daPeca($cfg, ['dia' => 5])['trilha']['fonte']); // faixa sem arquivo volta para a IA

        // Idioma desconhecido cai no português.
        $this->assertSame('pt-BR', PadraoDaSemana::daPeca($cfg, ['dia' => 5])['idioma']);
    }

    public function test_ia_da_trilha_escolhida_gera_a_faixa_antes_e_ela_entra_na_montagem(): void
    {
        GenModel::updateOrCreate(['slug' => 'mus-teste'], [
            'display_name' => 'Música de teste', 'kind' => 'audio', 'provider' => 'google', 'provider_model_id' => 'musica-x',
            'subtype' => 'music', 'cost_credits' => 1, 'is_active' => true, 'min_plan' => null, 'capabilities' => [],
        ]);
        $p = $this->piloto(['config' => [
            'cenas' => 2, 'duracao' => '5', 'estilo' => 'cinematografico', 'modelo' => 'vid-teste', 'redes' => ['9:16' => ['youtube']],
            'musica_modelo' => 'mus-teste', 'musica_estilo' => 'piano calmo',
        ]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'tema x', 'roteiro' => [
            ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall'],
            ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall'],
        ]]);
        $this->tique(); // storyboard
        $this->tique(); // pede cenas
        $id = (int) $r->refresh()->dados['pecas']['9:16']['draft_id'];
        $this->cenasProntas($id);
        $this->tique(); // → montar

        $this->tique(); // pede a trilha à IA escolhida; ainda não monta
        $peca = $r->refresh()->dados['pecas']['9:16'];
        $this->assertSame('montar', $peca['fase']);
        $this->assertNotEmpty($peca['trilha_pedida_em']);
        Queue::assertPushed(GenerateVideoJob::class, fn ($j) => $j->endpoint === '/v1/music'
            && $j->payload['prompt'] === 'piano calmo' && $j->payload['model'] === 'musica-x' && $j->payload['instrumental'] === true
            && $j->payload['_max_seconds'] === 15); // 2 cenas de 5 s cabem na faixa de 15 s

        $this->tique(); // faixa ainda não chegou: espera
        $this->assertSame('montar', $r->refresh()->dados['pecas']['9:16']['fase']);
        Queue::assertNotPushed(GenerateVideoJob::class, fn ($j) => $j->endpoint === '/v1/voxassemble');

        $d = Draft::findOrFail($id);
        $op = '';
        Queue::assertPushed(GenerateVideoJob::class, function ($j) use (&$op) {
            $j->endpoint === '/v1/music' && $op = $j->opId;

            return $j->endpoint === '/v1/music';
        });
        $this->assertSame($op, $r->refresh()->dados['pecas']['9:16']['trilha_op']); // id da encomenda gravado
        // Faixa inserida à mão enquanto espera NÃO é a encomendada: segue esperando.
        $d->update(['media' => array_merge($d->media ?? [], [['id' => 'manual', 'kind' => 'audio', 'url' => self::BASE.'/manual.mp3', 'style' => 'music']])]);
        $this->tique();
        $this->assertArrayNotHasKey('trilha_url', $r->refresh()->dados['pecas']['9:16']);
        $d->refresh()->update(['media' => array_merge($d->media ?? [], [['id' => 'm', 'kind' => 'audio', 'url' => self::BASE.'/trilha.mp3', 'style' => 'music', 'op' => $op]])]);
        $this->tique(); // faixa chegou
        $this->assertSame(self::BASE.'/trilha.mp3', $r->refresh()->dados['pecas']['9:16']['trilha_url']);
        $this->tique(); // monta com a faixa pronta
        $this->assertSame('montando', $r->refresh()->dados['pecas']['9:16']['fase']);
        Queue::assertPushed(GenerateVideoJob::class, fn ($j) => $j->endpoint === '/v1/voxassemble'
            && ($j->payload['musicUrl'] ?? '') === self::BASE.'/trilha.mp3' && $j->payload['musicPrompt'] === '');

        // Amostra de estilo: a 1ª escuta pede a faixa (15 s) e avisa que está gerando; com a faixa
        // na galeria, devolve o endereço sem gerar de novo. Estilo ou IA fora da lista: recusado.
        $this->actingAs($this->dono)->getJson('/api/piloto/trilhas')->assertOk()->assertJsonPath('estilos.0.chave', 'documental');
        $this->actingAs($this->dono)->postJson('/api/piloto/trilha-amostra', ['estilo' => 'piano', 'modelo' => 'mus-teste'])
            ->assertOk()->assertJsonPath('pendente', true);
        $amostra = Draft::where('keyword', 'like', 'amostra de trilha · Piano minimalista%')->firstOrFail();
        Queue::assertPushed(GenerateVideoJob::class, fn ($j) => $j->draftId === $amostra->id && $j->payload['_max_seconds'] === 15);
        $this->actingAs($this->dono)->postJson('/api/piloto/trilha-amostra', ['estilo' => 'piano', 'modelo' => 'mus-teste'])->assertJsonPath('pendente', true);
        $this->assertSame(1, Draft::where('keyword', 'like', 'amostra de trilha%')->count()); // não pediu duas vezes
        $amostra->update(['media' => [['id' => 'a', 'kind' => 'audio', 'url' => self::BASE.'/amostra.mp3']]]);
        $this->actingAs($this->dono)->postJson('/api/piloto/trilha-amostra', ['estilo' => 'piano', 'modelo' => 'mus-teste'])
            ->assertOk()->assertJsonPath('url', self::BASE.'/amostra.mp3');
        $this->actingAs($this->dono)->postJson('/api/piloto/trilha-amostra', ['estilo' => 'forró pesado', 'modelo' => 'mus-teste'])->assertStatus(422);
        $this->actingAs($this->dono)->postJson('/api/piloto/trilha-amostra', ['estilo' => 'piano', 'modelo' => 'vid-teste'])->assertStatus(422);

        // IA que não é de música (ou não existe) é recusada ao salvar.
        $this->actingAs($this->dono)->postJson('/api/piloto', [
            'id' => $p->id, 'nome' => $p->nome, 'assunto' => $p->assunto, 'videos_por_semana' => 1,
            'formatos' => ['9:16'], 'profile_ids' => (array) $p->profile_ids, 'config' => ['musica_modelo' => 'vid-teste'],
        ])->assertStatus(422);
    }

    public function test_rodada_legada_sem_id_da_trilha_segue_pela_faixa_nova(): void
    {
        $p = $this->piloto(['config' => [
            'cenas' => 2, 'duracao' => '5', 'estilo' => 'cinematografico', 'modelo' => 'vid-teste', 'redes' => ['9:16' => ['youtube']],
            'musica_modelo' => 'mus-teste', 'musica_estilo' => 'piano calmo',
        ]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'tema x', 'roteiro' => [
            ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall'],
            ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall'],
        ]]);
        $this->tique();
        $this->tique();
        $id = (int) $r->refresh()->dados['pecas']['9:16']['draft_id'];
        $this->cenasProntas($id);
        $this->tique(); // → montar
        // Rodada que pediu a trilha ANTES do id da encomenda existir: sem trilha_op, com trilha_antes.
        $dados = $r->refresh()->dados;
        $dados['pecas']['9:16'] += ['trilha_pedida_em' => time(), 'trilha_antes' => []];
        $r->update(['dados' => $dados]);
        $d = Draft::findOrFail($id);
        $d->update(['media' => array_merge($d->media ?? [], [['id' => 'm', 'kind' => 'audio', 'url' => self::BASE.'/antiga.mp3', 'style' => 'music']])]);
        $this->tique();
        $this->assertSame(self::BASE.'/antiga.mp3', $r->refresh()->dados['pecas']['9:16']['trilha_url']);
    }

    public function test_trilha_do_piloto_por_ia_ou_faixa_pronta_do_acervo(): void
    {
        $p = $this->piloto();
        $this->assertSame('ia', $p->cfg()['musica_fonte']); // padrão: gerada pela IA
        $base = ['id' => $p->id, 'nome' => $p->nome, 'assunto' => $p->assunto, 'videos_por_semana' => 3,
            'formatos' => ['9:16'], 'profile_ids' => (array) $p->profile_ids];

        // Estilo da trilha por IA.
        $this->actingAs($this->dono)->postJson('/api/piloto', $base + ['config' => ['musica_fonte' => 'ia', 'musica_estilo' => '  piano minimalista  ']])->assertOk();
        $this->assertSame('piano minimalista', $p->refresh()->cfg()['musica_estilo']);

        // Faixa pronta: endereço de fora e arquivo que não é áudio são recusados ao salvar.
        $this->actingAs($this->dono)->postJson('/api/piloto', $base + ['config' => ['musica_fonte' => 'faixa', 'musica_url' => 'https://exemplo.com/trilha.mp3']])->assertStatus(422);
        $this->actingAs($this->dono)->postJson('/api/piloto', $base + ['config' => ['musica_fonte' => 'faixa', 'musica_url' => '']])->assertStatus(422);

        // Faixa sem arquivo salvo (config antiga ou editada à mão) volta para a IA.
        $p->update(['config' => ['musica_fonte' => 'faixa', 'musica_url' => '']]);
        $this->assertSame('ia', $p->refresh()->cfg()['musica_fonte']);
    }

    public function test_padrao_da_semana_define_dia_estilo_legenda_e_trilha(): void
    {
        // Sem padrão salvo, a cadência antiga vira o padrão (3 por semana = segunda, quarta e sexta).
        $p = $this->piloto();
        $this->assertSame(Agenda::dias((int) $p->videos_por_semana), array_keys($p->cfg()['semana']));
        $this->assertSame([1, 3, 5], array_keys(PadraoDaSemana::normalizar(null, 3, ['formato-vox'], true, true)));
        $this->assertSame('pequena', $p->cfg()['legenda_tamanho']);

        // Salvar o padrão: os dias marcados viram a cadência; estilo desconhecido cai no Vox.
        $this->actingAs($this->dono)->postJson('/api/piloto', [
            'id' => $p->id, 'nome' => $p->nome, 'assunto' => $p->assunto, 'videos_por_semana' => 7,
            'formatos' => ['9:16'], 'profile_ids' => (array) $p->profile_ids,
            'config' => ['legenda_tamanho' => 'media', 'semana' => [
                '1' => ['estilo' => 'formato-vox', 'legendas' => true, 'musica' => true],
                '3' => ['estilo' => 'nao-existe', 'legendas' => false, 'musica' => false, 'narracao' => false],
                '9' => ['estilo' => 'formato-vox'],
            ]],
        ])->assertOk()->assertJsonPath('piloto.videos_por_semana', 2);
        $cfg = $p->refresh()->cfg();
        $this->assertSame([1, 3], array_keys($cfg['semana']));
        $this->assertSame(['estilo' => 'formato-vox', 'legendas' => false, 'musica' => false, 'narracao' => false, 'idioma' => 'pt-BR', 'voz' => '', 'voz_modelo' => '', 'legenda' => [], 'trilha' => [], 'assunto' => '', 'publico' => '', 'tom' => '', 'perfis' => []], $cfg['semana'][3]);
        $this->assertTrue($cfg['semana'][1]['narracao']); // dia sem a chave = narração ligada

        // A peça segue o padrão do dia dela; peça sem dia (antiga) segue o geral.
        $doDia = PadraoDaSemana::daPeca($cfg, ['dia' => 3]);
        $this->assertSame([3, false, false, false, 'pt-BR', 15], [$doDia['dia'], $doDia['legendas'], $doDia['musica'], $doDia['narracao'], $doDia['idioma'], $doDia['tamanho']]);
        $this->assertSame(['subtitleSize' => 15], $doDia['legenda']); // sem letras do dia: só o tamanho geral
        $geral = PadraoDaSemana::daPeca($cfg, []);
        $this->assertSame([null, true, true, true], [$geral['dia'], $geral['legendas'], $geral['musica'], $geral['narracao']]);

        // Dia da vez: o dia com menos peças em andamento; no empate, o próximo depois de hoje.
        $this->assertSame(3, PadraoDaSemana::diaDaVez($cfg['semana'], [], 1));
        $this->assertSame(1, PadraoDaSemana::diaDaVez($cfg['semana'], [], 3));
        $this->assertSame(1, PadraoDaSemana::diaDaVez($cfg['semana'], [3], 1));

        // A agenda só oferece o dia da semana da peça.
        $agora = CarbonImmutable::parse('2026-12-14 09:00', 'America/Sao_Paulo'); // segunda
        $this->assertSame('2026-12-16 12:00', Agenda::proximaVagaNosDias([3], '12:00', $agora)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-21 12:00', Agenda::proximaVagaNosDias([1], '12:00', $agora->setTime(11, 0))->format('Y-m-d H:i'));

        $this->actingAs($this->dono)->postJson('/api/piloto', [
            'id' => $p->id, 'nome' => $p->nome, 'assunto' => $p->assunto, 'videos_por_semana' => 1,
            'formatos' => ['9:16'], 'profile_ids' => (array) $p->profile_ids, 'config' => ['semana' => ['9' => ['estilo' => 'formato-vox']]],
        ])->assertStatus(422);
    }

    /** Piloto com o padrão de dois dias (segunda e quarta), cada um com o seu assunto/público/tom. */
    private function pilotoComDias(array $semana): Piloto
    {
        return $this->piloto(['videos_por_semana' => count($semana), 'config' => [
            'cenas' => 2, 'duracao' => '5', 'modelo' => 'vid-teste', 'redes' => ['9:16' => ['youtube']],
            'publico' => 'programadores iniciantes', 'tom' => 'direto', 'semana' => $semana,
        ]]);
    }

    public function test_dia_e_escolhido_antes_do_tema_e_o_assunto_do_dia_vai_na_busca(): void
    {
        $p = $this->pilotoComDias([
            1 => ['estilo' => EstiloDaPeca::VOX, 'assunto' => 'astronomia'],
            3 => ['estilo' => EstiloDaPeca::VOX, 'assunto' => 'culinária'],
        ]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::TEMA, 'dados' => ['dia' => 3]]);
        $this->tique();
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/topics/suggest') && str_contains((string) $req['seed'], 'culinária'));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/v1/topics/suggest') && str_contains((string) $req['seed'], 'astronomia'));
        $r->refresh();
        $this->assertSame(3, $r->dados['dia']);
        $this->assertSame('culinária', $r->dados['assunto_usado']);

        // Sem dia na peça: o dia é decidido ANTES de buscar (e o assunto buscado é o dele).
        $outra = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::TEMA]);
        app(PilotoMotor::class)->avancar($p, $this->dono, $outra);
        $outra->refresh();
        $dia = $outra->dados['dia'];
        $this->assertContains($dia, [1, 3]);
        $this->assertSame($dia === 1 ? 'astronomia' : 'culinária', $outra->dados['assunto_usado']);
    }

    public function test_dia_sem_assunto_usa_o_geral_e_publico_tom_do_dia_chegam_ao_roteiro(): void
    {
        $p = $this->pilotoComDias([
            1 => ['estilo' => EstiloDaPeca::VOX],
            3 => ['estilo' => EstiloDaPeca::VOX, 'publico' => 'donas de casa', 'tom' => 'acolhedor'],
        ]);
        $cfg = $p->cfg();
        $vazio = PadraoDaSemana::daPeca($cfg, ['dia' => 1]);
        $this->assertSame(['tecnologia', 'programadores iniciantes', 'direto'], [$vazio['assunto'], $vazio['publico'], $vazio['tom']]);
        $dia = PadraoDaSemana::daPeca($cfg, ['dia' => 3]);
        $this->assertSame(['tecnologia', 'donas de casa', 'acolhedor'], [$dia['assunto'], $dia['publico'], $dia['tom']]);
        $this->assertSame('tecnologia', PadraoDaSemana::daPeca($cfg, [])['assunto']); // peça sem dia: o geral

        // Roteiro do dia 3: as regras do canal levam o público e o tom DESTE dia.
        $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ROTEIRO, 'tema' => 'receita de bolo',
            'dados' => ['dia' => 3, 'estilo' => EstiloDaPeca::VOX, 'sem_fontes' => true]]);
        $this->tique();
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/beats')
            && str_contains((string) $req['extra_rules'], 'donas de casa')
            && str_contains((string) $req['extra_rules'], 'acolhedor')
            && ! str_contains((string) $req['extra_rules'], 'programadores iniciantes'));
    }

    public function test_mensagem_de_tema_esgotado_cita_o_assunto_do_dia(): void
    {
        $p = $this->pilotoComDias([1 => ['estilo' => EstiloDaPeca::VOX, 'assunto' => 'astronomia']]);
        foreach (['como a inteligência artificial aprende', 'o que é computação quântica'] as $t) {
            $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::RECUSADA, 'tema' => $t]);
        }
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::TEMA, 'dados' => ['dia' => 1]]);
        app(PilotoMotor::class)->avancar($p, $this->dono, $r);
        $this->assertStringContainsString('Nenhum tema novo para "astronomia"', (string) $r->refresh()->erro);
        $this->assertStringContainsString('Troque o assunto de segunda', (string) $r->erro);
    }

    /** Cria a peça no dia dado, no passo do tema, e roda um tique. */
    private function temaDoDia(Piloto $p, int $dia = 1): PilotoRodada
    {
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::TEMA, 'dados' => ['dia' => $dia]]);
        $this->tique();

        return $r->refresh();
    }

    private function sementesDoSuggest(): array
    {
        return Http::recorded(fn ($req) => str_contains($req->url(), '/v1/topics/suggest'))->map(fn ($par) => (string) $par[0]['seed'])->values()->all();
    }

    public function test_assunto_geral_vazio_salva_e_dia_vazio_usa_o_geral(): void
    {
        $p = $this->piloto();
        $corpo = ['id' => $p->id, 'nome' => $p->nome, 'assunto' => '', 'videos_por_semana' => 1, 'formatos' => ['9:16'],
            'profile_ids' => (array) $p->profile_ids, 'config' => ['semana' => ['1' => ['estilo' => 'formato-vox', 'assunto' => '']]]];
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo)->assertOk();
        $this->assertSame('', trim((string) $p->refresh()->assunto));
        $this->actingAs($this->dono)->postJson('/api/piloto', ['assunto' => '  ab '] + $corpo)->assertStatus(422); // preenchido, mínimo de 3 letras

        $q = $this->piloto(['assunto' => 'culinária']);
        $this->assertSame('culinária', PadraoDaSemana::daPeca($q->cfg(), ['dia' => 1])['assunto']);
        $r = $this->temaDoDia($q);
        $this->assertSame('culinária', $r->dados['assunto_usado']);
        $this->assertFalse($r->dados['assunto_automatico']);
    }

    public function test_tudo_vazio_usa_o_automatico_com_semente_da_marca(): void
    {
        $this->tenant->forceFill(['brand_voice' => 'Canal de finanças pessoais para iniciantes. Tom leve.'])->save();
        $p = $this->piloto(['assunto' => '']);
        $r = $this->temaDoDia($p);
        $this->assertSame('automático: Canal de finanças pessoais para iniciantes', $r->dados['assunto_usado']);
        $this->assertTrue($r->dados['assunto_automatico']);
        $this->assertSame(['Canal de finanças pessoais para iniciantes'], $this->sementesDoSuggest());

        // Com temas já feitos pela marca, eles viram a semente (antes da descrição).
        Draft::create(['tenant_id' => $this->tenant->id, 'keyword' => 'como investir em renda fixa', 'story' => ['x' => 1]]);
        $r2 = $this->temaDoDia($p);
        $this->assertSame('automático: como investir em renda fixa', $r2->dados['assunto_usado']);
    }

    public function test_sem_semente_a_peca_para_com_mensagem_clara(): void
    {
        $this->tenant->forceFill(['brand_voice' => null])->save();
        $p = $this->piloto(['assunto' => '']);
        $r = $this->temaDoDia($p);
        $this->assertStringContainsString('Escreva um assunto geral ou do dia: a marca ainda não tem nicho cadastrado para o automático', (string) $r->erro);
        $this->assertSame([], $this->sementesDoSuggest());
    }

    public function test_dia_igual_ao_geral_e_normalizado_para_vazio(): void
    {
        $p = $this->piloto();
        $this->actingAs($this->dono)->postJson('/api/piloto', [
            'id' => $p->id, 'nome' => $p->nome, 'assunto' => 'Tecnologia', 'videos_por_semana' => 1, 'formatos' => ['9:16'],
            'profile_ids' => (array) $p->profile_ids,
            'config' => ['semana' => ['1' => ['estilo' => 'formato-vox', 'assunto' => ' tecnologia ', 'publico' => 'programadores iniciantes', 'tom' => 'outro']]],
        ])->assertOk();
        $d = $p->refresh()->cfg()['semana'][1];
        $this->assertSame(['', '', 'outro'], [$d['assunto'], $d['publico'], $d['tom']]);

        // Piloto salvo antes com o valor repetido: a tela já o recebe em branco.
        $p->update(['config' => array_merge((array) $p->config, ['semana' => [1 => ['estilo' => 'formato-vox', 'assunto' => 'tecnologia']]])]);
        $this->assertSame('', $p->refresh()->cfgParaTela()['semana'][1]['assunto']);
    }

    private function doisPerfis(): Profile
    {
        return Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Segundo canal', 'zernio_profile_id' => 'zp2']);
    }

    private function pecaNoEstoque(Piloto $p, int $dia): PilotoRodada
    {
        $url = self::BASE.'/filme-'.$dia.'.mp4';
        $d = Draft::create(['tenant_id' => $this->tenant->id, 'keyword' => 'peça '.$dia, 'texts' => ['youtube' => 'Texto'], 'media' => [['id' => 'f1', 'kind' => 'video', 'url' => $url]]]);

        return $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ESTOQUE, 'tema' => 'peça '.$dia,
            'dados' => ['dia' => $dia, 'pecas' => ['9:16' => ['draft_id' => $d->id, 'fase' => 'pronta', 'filme_url' => $url]]]]);
    }

    public function test_perfis_do_dia_restringem_o_agendamento_e_vazio_usa_todos(): void
    {
        $dois = $this->doisPerfis();
        $p = $this->piloto(['profile_ids' => [$this->perfil->id, $dois->id], 'videos_por_semana' => 2, 'config' => [
            'cenas' => 2, 'duracao' => '5', 'modelo' => 'vid-teste', 'redes' => ['9:16' => ['youtube']],
            'semana' => [1 => ['estilo' => EstiloDaPeca::VOX, 'perfis' => [$dois->id]], 3 => ['estilo' => EstiloDaPeca::VOX]],
        ]]);
        $this->assertSame([$dois->id], PilotoMotor::perfisDaPeca($p, ['dia' => 1]));
        $this->assertSame([$this->perfil->id, $dois->id], PilotoMotor::perfisDaPeca($p, ['dia' => 3]));

        $a = $this->pecaNoEstoque($p, 1);
        $b = $this->pecaNoEstoque($p, 3);
        $this->tique();
        $this->assertSame(Estados::AGENDADA, $a->refresh()->estado, (string) $a->erro);
        $this->assertSame(Estados::AGENDADA, $b->refresh()->estado, (string) $b->erro);
        $this->assertSame([(string) $dois->id], Draft::find($a->dados['pecas']['9:16']['draft_id'])->publish['profile_ids']);
        $this->assertSame([(string) $this->perfil->id, (string) $dois->id], Draft::find($b->dados['pecas']['9:16']['draft_id'])->publish['profile_ids']);

        // A lista de peças mostra o destino.
        $lista = $this->actingAs($this->dono)->getJson('/api/piloto')->json('pilotos.0.rodadas');
        $porId = collect($lista)->keyBy('id');
        $this->assertSame([['id' => $dois->id, 'nome' => 'Segundo canal']], $porId[$a->id]['destino']['perfis']);
        $this->assertSame(['youtube'], $porId[$a->id]['destino']['redes'][0]['redes']);
        $this->assertCount(2, $porId[$b->id]['destino']['perfis']);
    }

    public function test_perfil_do_dia_fora_do_geral_ou_de_outra_marca_e_422(): void
    {
        $p = $this->piloto();
        $livre = $this->doisPerfis(); // da marca, mas fora dos perfis do piloto
        $alheio = Profile::create(['tenant_id' => Tenant::factory()->create()->id, 'name' => 'Alheio', 'zernio_profile_id' => 'zz']);
        $corpo = fn (array $perfis) => ['id' => $p->id, 'nome' => $p->nome, 'assunto' => 'tecnologia', 'videos_por_semana' => 1, 'formatos' => ['9:16'],
            'profile_ids' => (array) $p->profile_ids, 'config' => ['semana' => ['1' => ['estilo' => 'formato-vox', 'perfis' => $perfis]]]];
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo([$livre->id]))->assertStatus(422)->assertJsonPath('ok', false);
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo([$alheio->id]))->assertStatus(422);
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo([$this->perfil->id]))->assertOk();
        // Igual ao geral = herda (vazio).
        $this->assertSame([], $p->refresh()->cfg()['semana'][1]['perfis']);
    }

    public function test_salvar_valida_e_normaliza_assunto_publico_e_tom_do_dia(): void
    {
        $p = $this->piloto();
        $corpo = fn (array $dia) => [
            'id' => $p->id, 'nome' => $p->nome, 'assunto' => $p->assunto, 'videos_por_semana' => 1,
            'formatos' => ['9:16'], 'profile_ids' => (array) $p->profile_ids,
            'config' => ['semana' => ['1' => ['estilo' => 'formato-vox'] + $dia]],
        ];
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo(['assunto' => str_repeat('a', 201)]))->assertStatus(422);
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo(['publico' => str_repeat('a', 201)]))->assertStatus(422);
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo(['tom' => str_repeat('a', 201)]))->assertStatus(422);
        $this->actingAs($this->dono)->postJson('/api/piloto', $corpo(['assunto' => '  astronomia  ', 'publico' => 'curiosos', 'tom' => '']))->assertOk();
        $d = $p->refresh()->cfg()['semana'][1];
        $this->assertSame(['astronomia', 'curiosos', ''], [$d['assunto'], $d['publico'], $d['tom']]);
        $this->assertSame('astronomia', $this->actingAs($this->dono)->getJson('/api/piloto')->json('pilotos.0.config.semana.1.assunto'));
    }

    /** @return array<string,PilotoRodada> uma peça de cada estado relevante para o "Limpar peças" */
    private function pecasParaLimpar(Piloto $p): array
    {
        $out = [];
        foreach (['recusada' => Estados::RECUSADA, 'publicada' => Estados::PUBLICADA, 'falhou' => Estados::FALHOU,
            'roteiro' => Estados::AGUARDANDO_ROTEIRO, 'producao' => Estados::PRODUCAO, 'agendada' => Estados::AGENDADA] as $k => $estado) {
            $out[$k] = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => $estado, 'tema' => "tema {$k}", 'gasto' => 7,
                'dados' => ['dia' => 1, 'pecas' => ['9:16' => ['fase' => 'cenas', 'draft_id' => 500 + count($out)]]]]);
        }

        return $out;
    }

    public function test_limpar_arquiva_so_as_encerradas_e_o_historico_registra(): void
    {
        $p = $this->piloto(['ativo' => false]);
        $x = $this->pecasParaLimpar($p);
        $res = $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/limpar")->assertOk()
            ->assertJsonPath('arquivadas', 3)->assertJsonPath('canceladas', 0);
        foreach (['recusada', 'publicada', 'falhou'] as $k) {
            $this->assertNotNull($x[$k]->refresh()->arquivada_em, $k);
            $this->assertSame('Arquivada (limpa pelo operador)', collect($x[$k]->historico)->last()['texto']);
        }
        foreach (['roteiro', 'producao', 'agendada'] as $k) {
            $this->assertNull($x[$k]->refresh()->arquivada_em, $k);
        }
        // A lista e os contadores deixam as arquivadas de fora; as vivas continuam lá.
        $ids = array_column($res->json('piloto.rodadas'), 'id');
        $this->assertEqualsCanonicalizing([$x['roteiro']->id, $x['producao']->id, $x['agendada']->id], $ids);
        $this->assertSame(1, $res->json('piloto.esperando'));
        $this->assertSame(['encerradas' => 0, 'em_andamento' => 2], $res->json('piloto.para_limpar'));
        // A rodada segue no banco: o gasto da semana continua contando.
        $this->assertSame(7, (int) PilotoRodada::find($x['recusada']->id)->gasto);
        $this->assertSame([$x['roteiro']->id], array_column($this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->json('itens'), 'id'));
    }

    public function test_limpar_com_em_andamento_cancela_as_nao_agendadas_e_nunca_toca_as_agendadas(): void
    {
        $p = $this->piloto(['ativo' => false]);
        $x = $this->pecasParaLimpar($p);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/limpar", ['incluir_em_andamento' => true])->assertOk()
            ->assertJsonPath('arquivadas', 3)->assertJsonPath('canceladas', 2);
        foreach (['roteiro', 'producao'] as $k) {
            $x[$k]->refresh();
            $this->assertSame(Estados::RECUSADA, $x[$k]->estado, $k);
            $this->assertNotNull($x[$k]->arquivada_em, $k);
            $this->assertContains('Cancelada e arquivada (limpa pelo operador)', array_column($x[$k]->historico, 'texto'));
        }
        // Peça com geração em curso: o cancelamento chega ao rascunho dela.
        $this->assertTrue(CancelaGeracao::cancelada($this->tenant->id, (int) $x['producao']->dados['pecas']['9:16']['draft_id'], microtime(true) - 5));
        $ag = $x['agendada']->refresh();
        $this->assertSame([Estados::AGENDADA, null], [$ag->estado, $ag->arquivada_em]);

        // O motor não gasta mais nada numa peça cancelada ou arquivada, mesmo com a cópia velha na memória.
        $velha = PilotoRodada::find($x['producao']->id);
        $velha->estado = Estados::TEMA;
        $antes = Http::recorded()->count();
        app(PilotoMotor::class)->avancar($p, $this->dono, $velha);
        $this->assertSame($antes, Http::recorded()->count());
        $this->assertSame(Estados::RECUSADA, $x['producao']->refresh()->estado);
    }

    public function test_peca_arquivada_continua_contando_como_tema_feito(): void
    {
        $p = $this->piloto();
        $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::RECUSADA, 'tema' => 'como a inteligência artificial aprende', 'arquivada_em' => now()]);
        $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PUBLICADA, 'tema' => 'o que é computação quântica', 'arquivada_em' => now()]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::TEMA, 'dados' => ['dia' => Agenda::dias(1)[0]]]);
        app(PilotoMotor::class)->avancar($p, $this->dono, $r);
        $this->assertStringContainsString('Nenhum tema novo', (string) $r->refresh()->erro);
    }

    public function test_limpar_nao_afeta_outra_marca_e_exige_operador(): void
    {
        $p = $this->piloto(['ativo' => false]);
        $x = $this->pecasParaLimpar($p);

        $orgB = Organization::factory()->paying('studio', 100000)->create();
        $tenantB = Tenant::factory()->create(['organization_id' => $orgB->id]);
        TenantScope::flushActiveTenantCache();
        $donoB = User::factory()->create(['tenant_id' => $tenantB->id, 'organization_id' => $orgB->id, 'role' => 'operator']);
        $perfilB = Profile::create(['tenant_id' => $tenantB->id, 'name' => 'B', 'zernio_profile_id' => 'zb', 'is_default' => true]);
        $pB = Piloto::create(['tenant_id' => $tenantB->id, 'user_id' => $donoB->id, 'nome' => 'B', 'assunto' => 'outro', 'ativo' => false,
            'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$perfilB->id]]);
        $rB = $pB->rodadas()->create(['tenant_id' => $tenantB->id, 'estado' => Estados::RECUSADA, 'tema' => 'tema b']);

        // O dono da outra marca não alcança o piloto desta (404) e a sua própria limpeza não toca a nossa.
        $this->actingAs($donoB)->postJson("/api/piloto/{$p->id}/limpar", ['incluir_em_andamento' => true])->assertStatus(404);
        $this->assertNull($x['recusada']->refresh()->arquivada_em);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/limpar", ['incluir_em_andamento' => true])->assertOk();
        $this->assertNull($rB->refresh()->arquivada_em);

        $comum = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $this->dono->organization_id, 'role' => 'client']);
        $this->actingAs($comum)->postJson("/api/piloto/{$p->id}/limpar")->assertStatus(403);
    }

    public function test_cancelar_fecha_a_peca_para_a_geracao_e_o_passo_em_curso_nao_ressuscita(): void
    {
        $p = $this->piloto();
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'tema x',
            'dados' => ['pecas' => ['9:16' => ['fase' => 'cenas', 'draft_id' => 77]]], 'roteiro' => [['script' => 'a'], ['script' => 'b']]]);
        $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->assertJsonPath('pilotos.0.rodadas.0.pode_cancelar', true);

        // O passo estava rodando com a peça em memória quando o dono cancelou.
        $emMemoria = PilotoRodada::find($r->id);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/cancelar")->assertOk();
        $this->assertSame(Estados::RECUSADA, $r->refresh()->estado);
        $this->assertTrue(CancelaGeracao::cancelada($this->tenant->id, 77, microtime(true) - 5));
        $emMemoria->estado = Estados::TEMA; // um estado com passo, só para o motor rodar e tentar salvar
        app(PilotoMotor::class)->avancar($p, $this->dono, $emMemoria);
        $this->assertSame(Estados::RECUSADA, $r->refresh()->estado);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/cancelar")->assertStatus(409);
        $ag = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGENDADA, 'tema' => 'tema y']);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$ag->id}/cancelar")->assertStatus(409)->assertJsonPath('error', 'Esta peça já está agendada. Cancele a publicação na Agenda.');
        $this->actingAs($this->dono)->postJson('/api/piloto/rodadas/999999/cancelar')->assertStatus(404);
    }

    /** O corpo exato que a tela manda ao salvar (capturado em produção em 2026-12-13). */
    public function test_salvar_pela_tela_grava_o_estilo_de_cada_dia(): void
    {
        $p = $this->piloto(['config' => ['publico' => null, 'tom' => null, 'evitar' => [], 'pesquisar' => true]]);
        $trilha = ['fonte' => 'ia', 'modelo' => '', 'estilo' => '', 'url' => '', 'volume' => 50];
        $dia = fn (string $estilo) => ['estilo' => $estilo, 'legendas' => true, 'musica' => true, 'narracao' => true, 'idioma' => 'pt-BR', 'voz' => '', 'voz_modelo' => '', 'legenda' => [], 'trilha' => $trilha];
        $this->actingAs($this->dono)->postJson('/api/piloto', [
            'id' => $p->id, 'nome' => 'Tecnologia e IA', 'assunto' => 'inteligência artificial', 'videos_por_semana' => 3,
            'formatos' => ['9:16', '16:9'], 'profile_ids' => [$this->perfil->id], 'teto_semanal' => 0,
            'config' => ['publico' => '', 'tom' => '', 'pesquisar' => true, 'voz' => '', 'legenda_tamanho' => 'pequena',
                'semana' => ['1' => $dia('cinema-naturalista'), '3' => $dia('formato-vox'), '5' => $dia('formato-vox')],
                'estilos' => ['cinema-naturalista', 'formato-vox'], 'evitar' => []],
        ])->assertOk()->assertJson(['ok' => true]);
        $cfg = $p->refresh()->cfg();
        $this->assertSame('cinema-naturalista', $cfg['semana'][1]['estilo']);
        $this->assertSame('cinema-naturalista', PadraoDaSemana::daPeca($cfg, ['dia' => 1])['estilo'] ?? $cfg['semana'][1]['estilo']);
    }

    public function test_filme_apagado_da_galeria_trava_a_aprovacao_ate_ser_restaurado(): void
    {
        $p = $this->piloto();
        $url = 'https://s3.example.com/public/reachyn/videos/filme-pronto.mp4';
        $d = Draft::create(['tenant_id' => $this->tenant->id, 'keyword' => 'peça', 'media' => [['id' => 'f1', 'kind' => 'video', 'url' => $url]]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_PACOTE, 'tema' => 'tema x',
            'dados' => ['pecas' => ['9:16' => ['fase' => 'pronta', 'draft_id' => $d->id, 'filme_url' => $url, 'pacote' => ['titulos' => ['a'], 'titulo_escolhido' => 'a']]]]]);
        $this->assertSame([], PilotoMotor::filmesSumidos($r));

        $api = $this->actingAs($this->dono);
        $lixo = $api->deleteJson('/api/media/item', ['draft_id' => $d->id, 'id' => 'f1'])->assertOk()->json('lixeira_id');
        $this->assertSame(['9:16'], PilotoMotor::filmesSumidos($r->refresh()));
        $api->getJson('/api/piloto/aprovar')->assertOk()->assertJsonPath('itens.0.pecas.0.filme_sumiu', true);
        $api->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", ['versao' => PilotoController::versaoDoPacote($r->refresh())])->assertStatus(409);
        $this->assertSame(Estados::AGUARDANDO_PACOTE, $r->refresh()->estado);

        $api->postJson('/api/media/lixeira/restaurar', ['id' => $lixo])->assertOk();
        $this->assertSame([], PilotoMotor::filmesSumidos($r->refresh()));
        $api->getJson('/api/piloto/aprovar')->assertOk()->assertJsonPath('itens.0.pecas.0.filme_sumiu', false);
    }

    public function test_salvar_o_padrao_alinha_o_estilo_das_pecas_que_nao_entraram_em_producao(): void
    {
        $p = $this->piloto();
        $beats = [['caption' => 'a', 'script' => 'Primeira.', 'image_prompt' => 'Paper cutout collage: a door'], ['caption' => 'b', 'script' => 'Segunda.', 'image_prompt' => 'x']];
        $nova = fn (string $estado, int $dia) => $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => $estado, 'tema' => 't', 'dados' => ['dia' => $dia, 'estilo' => 'formato-vox'], 'roteiro' => $beats]);
        $esperando = $nova(Estados::AGUARDANDO_ROTEIRO, 1);
        $outroDia = $nova(Estados::AGUARDANDO_ROTEIRO, 3);
        $produzindo = $nova(Estados::PRODUCAO, 1);
        $dia = fn (string $estilo) => ['estilo' => $estilo, 'legendas' => true, 'musica' => true, 'narracao' => true, 'idioma' => 'pt-BR'];

        $this->actingAs($this->dono)->postJson('/api/piloto', [
            'id' => $p->id, 'nome' => 'Tecnologia', 'assunto' => 'tecnologia', 'videos_por_semana' => 2, 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id],
            'config' => ['semana' => ['1' => $dia('cinema-naturalista'), '3' => $dia('formato-vox')]],
        ])->assertOk();

        // Segunda virou realismo: a peça que esperava o sim volta a ser roteirizada no estilo novo.
        $this->assertSame('cinema-naturalista', $esperando->refresh()->dados['estilo']);
        $this->assertSame(Estados::ROTEIRO, $esperando->estado);
        $this->assertSame([], $esperando->roteiro);
        // Quarta segue Vox: nada muda. Peça já em produção não é mexida.
        $this->assertSame(Estados::AGUARDANDO_ROTEIRO, $outroDia->refresh()->estado);
        $this->assertSame($beats, $outroDia->roteiro);
        $this->assertSame('formato-vox', $produzindo->refresh()->dados['estilo']);
        $this->assertSame(Estados::PRODUCAO, $produzindo->estado);
    }

    public function test_cena_do_roteiro_troca_de_orientacao_no_outro_formato(): void
    {
        $beats = [['script' => 'a', 'image_prompt' => 'Paper cutout collage, vertical portrait 9:16: a door', 'image_prompt_b' => 'x, vertical PORTRAIT 9:16: y'], 'lixo'];
        $h = PilotoMotor::beatsNoFormato($beats, '16:9');
        $this->assertSame('Paper cutout collage, horizontal landscape 16:9: a door', $h[0]['image_prompt']);
        $this->assertSame('x, horizontal landscape 16:9: y', $h[0]['image_prompt_b']);
        $this->assertSame('lixo', $h[1]);
        $this->assertSame($beats, PilotoMotor::beatsNoFormato($beats, '9:16'));
        $this->assertSame('a, vertical portrait 9:16', PilotoMotor::beatsNoFormato([['image_prompt' => 'a, horizontal LANDSCAPE 16:9']], '9:16')[0]['image_prompt']);
    }

    public function test_estilo_trocado_no_portao_vai_para_o_storyboard(): void
    {
        $p = $this->piloto();
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_ROTEIRO, 'tema' => 'tema x', 'dados' => ['estilo' => 'formato-vox'], 'roteiro' => [
            ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall'],
            ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall'],
        ]]);
        $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()->assertJsonPath('itens.0.estilo.id', 'formato-vox');
        // Vox → outro estilo: o roteiro do Vox descreve colagem de papel e não serve. A peça volta a
        // ser roteirizada no estilo novo (sem o preset do Vox) e passa de novo pelo portão.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-roteiro", ['estilo' => 'formato-quadro-branco'])
            ->assertOk()->assertJson(['reescrever' => true]);
        $this->assertSame('formato-quadro-branco', $r->refresh()->dados['estilo']);
        $this->assertSame(Estados::ROTEIRO, $r->estado);
        $this->assertSame([], $r->roteiro);
        $this->tique(); // roteiro de novo
        $this->assertSame(Estados::AGUARDANDO_ROTEIRO, $r->refresh()->estado);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/beats') && ! isset($req['preset']));
        // Mesmo estilo (ou outro que também não é Vox): segue direto para a produção.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-roteiro", ['estilo' => 'formato-quadro-branco'])
            ->assertOk()->assertJsonMissing(['reescrever' => true]);
        $this->tique(); // storyboard no estilo novo
        $r->refresh();
        $d = Draft::findOrFail((int) $r->dados['pecas']['9:16']['draft_id']);
        $this->assertSame('formato-quadro-branco', $d->story['vox']['estilo_id']);
        $this->assertNotSame('vox', $d->story['vox']['style']);
        $this->assertSame('vid-teste', $d->story['vox']['model']); // fora do Vox o motor da peça vai junto
        $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()
            ->assertJsonPath('pilotos.0.rodadas.0.estilo.id', 'formato-quadro-branco')
            ->assertJsonPath('pilotos.0.rodadas.0.andamento', 'Vertical: preparando as cenas');
    }

    public function test_pesquisa_fora_do_ar_nao_trava_a_peca_segue_sem_fontes(): void
    {
        $p = $this->piloto();
        $this->pesquisaForaDoAr = true;
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::FONTES, 'tema' => 'tema x']);
        $this->tique(); // 1ª falha: tenta de novo
        $this->assertSame(Estados::FONTES, $r->refresh()->estado);
        $this->tique(); // 2ª falha: segue sem fontes
        $r->refresh();
        $this->assertSame(Estados::ROTEIRO, $r->estado);
        $this->assertTrue($r->dados['sem_fontes']);
        $this->tique(); // roteiro sem material, com a regra de não citar fato
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/beats') && ! isset($req['material'])
            && str_contains((string) $req['extra_rules'], 'Sem material de pesquisa'));
        $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()->assertJsonPath('itens.0.sem_fontes', true);
    }

    public function test_formato_extra_recebe_copia_da_pesquisa(): void
    {
        $p = $this->piloto(['formatos' => ['9:16', '16:9']]);
        $pesq = Draft::create(['tenant_id' => $this->tenant->id, 'keyword' => 'tema x', 'research' => ['brief' => 'material', 'results' => [['title' => 'F']]]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'tema x', 'dados' => ['pesquisa_draft_id' => $pesq->id], 'roteiro' => [
            ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall'],
            ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall'],
        ]]);
        $this->tique();
        $r->refresh();
        $this->assertSame($pesq->id, (int) $r->dados['pecas']['9:16']['draft_id']);
        $dados = $r->dados;
        $dados['pecas']['9:16']['fase'] = 'pronta';
        $r->update(['dados' => $dados]);
        $this->tique(); // storyboard do 16:9: rascunho novo, com cópia do material
        $outro = (int) $r->refresh()->dados['pecas']['16:9']['draft_id'];
        $this->assertNotSame($pesq->id, $outro);
        $this->assertSame('material', Draft::find($outro)->research['brief']);
    }

    public function test_rede_desconhecida_na_configuracao_e_ignorada(): void
    {
        $p = $this->piloto(['config' => ['redes' => ['9:16' => ['youtube', 'rede-inventada'], '16:9' => ['nada-disso']]]]);
        $this->assertSame(['youtube'], $p->cfg()['redes']['9:16']);
        $this->assertSame(['youtube'], $p->cfg()['redes']['16:9']); // tudo inválido → padrão do formato
    }

    /** Peça parada no portão do roteiro, com o roteiro de duas cenas do motor falso. */
    private function rodadaNoPortao(Piloto $p, array $dados = []): PilotoRodada
    {
        return $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_ROTEIRO, 'tema' => 'tema x', 'dados' => $dados + ['estilo' => 'formato-quadro-branco'], 'roteiro' => [
            ['caption' => 'a', 'script' => 'Primeira frase.', 'image_prompt' => 'a red door in a wall'],
            ['caption' => 'b', 'script' => 'Segunda frase.', 'image_prompt' => 'a blue door in a wall'],
        ]]);
    }

    public function test_recusa_com_motivo_vira_nota_e_so_a_regra_ligada_vai_no_roteiro(): void
    {
        $p = $this->piloto();
        $r = $this->rodadaNoPortao($p);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/recusar", ['motivo' => 'Nada de abrir com pergunta retórica'])->assertOk();
        $this->assertSame(Estados::RECUSADA, $r->refresh()->estado);
        $notas = Aprendizados::daMarca($this->tenant->id);
        $this->assertCount(1, $notas);
        $this->assertSame('roteiro_recusado', $notas[0]['origem']);
        $this->assertFalse($notas[0]['regra']);
        $this->assertSame('tema x', $notas[0]['tema']);

        // Nota sem virar regra não vai no pedido de roteiro.
        $this->assertStringNotContainsString('pergunta retórica', RegrasDoCanal::roteiro('tecnologia', $p->cfg(), true));

        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aprendizados", ['acao' => 'regra', 'id' => $notas[0]['id'], 'regra' => true])
            ->assertOk()->assertJsonPath('aprendizados.0.regra', true);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aprendizados", ['acao' => 'criar', 'texto' => 'Fale sempre na segunda pessoa'])->assertOk();
        auth()->forgetGuards();
        $regras = RegrasDoCanal::roteiro('tecnologia', $p->refresh()->cfg(), true);
        $this->assertStringContainsString('Regras que o dono do canal definiu', $regras);
        $this->assertStringContainsString('- Nada de abrir com pergunta retórica', $regras);
        $this->assertStringContainsString('- Fale sempre na segunda pessoa', $regras);
        // O ofício da casa continua no pedido.
        $this->assertStringContainsString('Use só fatos', $regras);

        // A próxima peça pede o roteiro com as regras.
        $nova = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ROTEIRO, 'tema' => 'tema y', 'dados' => ['sem_fontes' => true]]);
        $this->tique();
        $this->assertSame(Estados::AGUARDANDO_ROTEIRO, $nova->refresh()->estado);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/beats') && str_contains((string) $req['extra_rules'], 'Fale sempre na segunda pessoa'));

        // Desligar, editar e apagar.
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aprendizados", ['acao' => 'editar', 'id' => $notas[0]['id'], 'texto' => 'Nunca abra com pergunta'])->assertOk();
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aprendizados", ['acao' => 'regra', 'id' => $notas[0]['id'], 'regra' => false])->assertOk();
        $this->assertSame(['Fale sempre na segunda pessoa'], $p->refresh()->cfg()['regras']);
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aprendizados", ['acao' => 'apagar', 'id' => $notas[0]['id']])->assertOk();
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/aprendizados", ['acao' => 'apagar', 'id' => 'naoexiste'])->assertStatus(422);
        $this->assertCount(1, Aprendizados::daMarca($this->tenant->id));
    }

    public function test_recusa_sem_motivo_nao_anota_e_fala_reescrita_vira_nota(): void
    {
        $p = $this->piloto();
        $r = $this->rodadaNoPortao($p);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/recusar")->assertOk();
        $this->assertSame([], Aprendizados::daMarca($this->tenant->id));

        $r2 = $this->rodadaNoPortao($p);
        // Só pontuação final mudou na segunda: não conta como reescrita.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r2->id}/aprovar-roteiro", [
            'beats' => [['caption' => 'a', 'script' => 'Comece pelo número que assusta.'], ['caption' => 'b', 'script' => 'Segunda frase']],
        ])->assertOk();
        $notas = Aprendizados::daMarca($this->tenant->id);
        $this->assertCount(1, $notas);
        $this->assertSame('roteiro_editado', $notas[0]['origem']);
        $this->assertStringContainsString('uma fala', $notas[0]['texto']);
        $this->assertStringContainsString('cena 1', $notas[0]['texto']);
        $this->assertStringNotContainsString('cena 2', $notas[0]['texto']);
    }

    public function test_salvar_pela_tela_preserva_o_que_o_piloto_aprendeu(): void
    {
        $p = $this->piloto();
        Aprendizados::anotar($this->tenant->id, 'manual', 'Uma regra antiga');
        $this->actingAs($this->dono)->postJson('/api/piloto', [
            'id' => $p->id, 'nome' => 'Tecnologia', 'assunto' => 'tecnologia', 'videos_por_semana' => 1, 'formatos' => ['9:16'],
            'profile_ids' => [$this->perfil->id],
            // Tentativa de sobrescrever pela rota do formulário: ignorada.
            'config' => ['conferir_quadros' => true, 'estilo_do_canal' => true, 'aprendizados' => [['id' => 'x1', 'texto' => 'injetada', 'regra' => true]]],
        ])->assertOk()->assertJsonPath('piloto.aprendizados.0.texto', 'Uma regra antiga')
            ->assertJsonPath('piloto.config.conferir_quadros', true)
            ->assertJsonPath('piloto.config.estilo_do_canal', true)
            ->assertJsonPath('piloto.estilo_do_canal.tem', false);
        $this->assertCount(1, Aprendizados::daMarca($this->tenant->id));
    }

    public function test_conferir_quadros_para_no_portao_e_so_depois_paga_os_clipes(): void
    {
        $p = $this->piloto(['config' => array_merge($this->piloto()->config, ['conferir_quadros' => true])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $r = $this->rodadaNoPortao($p);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-roteiro")->assertOk();
        auth()->forgetGuards();

        $this->tique(); // storyboard
        $this->assertSame('quadros', $r->refresh()->dados['pecas']['9:16']['fase']);
        $draftId = (int) $r->dados['pecas']['9:16']['draft_id'];
        $this->tique(); // pede os quadros
        Queue::assertPushed(GenerateCenaQuadroJob::class, 2);
        Queue::assertNotPushed(GenerateVoxSceneJob::class);
        $this->tique(); // ainda gerando: não pede de novo
        Queue::assertPushed(GenerateCenaQuadroJob::class, 2);

        // O que o job do quadro grava: imagem pronta, sem aprovação, sem marca de "gerando".
        $d = Draft::findOrFail($draftId);
        $story = $d->story;
        foreach ($story['vox']['beats'] as $i => $b) {
            unset($story['vox']['beats'][$i]['pendente']);
            $story['vox']['beats'][$i]['frame_url'] = self::BASE."/q{$i}.png";
            $story['vox']['beats'][$i]['frame_ok'] = false;
        }
        $d->update(['story' => $story]);

        $this->tique(); // quadros prontos → conferir
        $this->tique(); // todos os formatos em conferir → portão
        $this->assertSame(Estados::AGUARDANDO_QUADROS, $r->refresh()->estado);
        $this->tique();
        $this->assertSame(Estados::AGUARDANDO_QUADROS, $r->refresh()->estado);
        Queue::assertNotPushed(GenerateVoxSceneJob::class);

        $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()
            ->assertJsonPath('itens.0.estado', Estados::AGUARDANDO_QUADROS)
            ->assertJsonPath('itens.0.pecas.0.quadros.1.frame_url', self::BASE.'/q1.png')
            ->assertJsonPath('itens.0.pecas.0.quadros.0.fala', 'Primeira frase.');
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-quadros")->assertOk()
            ->assertJsonPath('rodada.estado', Estados::PRODUCAO);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-quadros")->assertStatus(409);
        auth()->forgetGuards();
        // A rota só decide; quem marca os quadros é o motor (nada fica meio gravado se um formato falhar).
        $this->assertSame('aprovar_quadros', $r->refresh()->dados['pecas']['9:16']['fase']);
        $this->assertFalse((bool) (Draft::findOrFail($draftId)->story['vox']['beats'][1]['frame_ok'] ?? false));
        $this->tique(); // marca os quadros como aprovados
        $this->assertTrue((bool) Draft::findOrFail($draftId)->story['vox']['beats'][1]['frame_ok']);
        Queue::assertNotPushed(GenerateVoxSceneJob::class);

        $this->tique(); // pede só os clipes: os quadros já existem e estão aprovados
        $this->assertSame('cenas', $r->refresh()->dados['pecas']['9:16']['fase']);
        Queue::assertPushed(GenerateVoxSceneJob::class, 2);
        Queue::assertPushed(GenerateCenaQuadroJob::class, 2);
    }

    /** Rascunho com N cenas de quadro pronto (sem clipe). */
    private function rascunhoComQuadros(int $n = 2, string $sufixo = ''): Draft
    {
        $beats = [];
        for ($i = 0; $i < $n; $i++) {
            $beats[] = ['caption' => "c{$i}", 'script' => "Fala {$i}.", 'image_prompt' => "porta {$i}", 'frame_url' => self::BASE."/q{$i}{$sufixo}.png"];
        }

        return Draft::factory()->create(['tenant_id' => $this->tenant->id, 'story' => ['vox' => ['beats' => $beats]]]);
    }

    /** Revisão 2026-12-13, achado 1: aprova-se a imagem que o dono viu, nunca a que entrou depois. */
    public function test_quadro_trocado_depois_da_aprovacao_volta_ao_portao(): void
    {
        $p = $this->piloto(['config' => array_merge($this->piloto()->config, ['conferir_quadros' => true])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $d = $this->rascunhoComQuadros();
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_QUADROS, 'tema' => 'tema v',
            'dados' => ['pecas' => ['9:16' => ['draft_id' => $d->id, 'fase' => 'conferir']]]]);
        $vistos = [['draft_id' => $d->id, 'index' => 0, 'frame_url' => self::BASE.'/q0.png', 'frame_fim_url' => ''],
            ['draft_id' => $d->id, 'index' => 1, 'frame_url' => self::BASE.'/OUTRA.png', 'frame_fim_url' => '']];

        // A tela mostrava outra imagem: recusa e nada muda.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-quadros", ['vistos' => $vistos])->assertStatus(409);
        $this->assertSame(Estados::AGUARDANDO_QUADROS, $r->refresh()->estado);

        $vistos[1]['frame_url'] = self::BASE.'/q1.png';
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-quadros", ['vistos' => $vistos])->assertOk();
        auth()->forgetGuards();

        // Entre o sim e o motor, a cena 2 é refeita.
        $story = $d->refresh()->story;
        $story['vox']['beats'][1]['frame_url'] = self::BASE.'/q1-refeito.png';
        $d->update(['story' => $story]);
        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::AGUARDANDO_QUADROS, $r->estado);
        $this->assertSame('conferir', $r->dados['pecas']['9:16']['fase']);
        $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()->assertJsonPath('itens.0.erro', PilotoMotor::AVISO_QUADRO_MUDOU);
        auth()->forgetGuards();
        $this->assertFalse((bool) ($d->refresh()->story['vox']['beats'][1]['frame_ok'] ?? false), 'a imagem nova não pode sair aprovada');
        Queue::assertNotPushed(GenerateVoxSceneJob::class);
    }

    /** Revisão 2026-12-13, achado 2: um formato pronto não faz o outro pular a conferência. */
    public function test_formato_pronto_nao_faz_o_outro_pular_o_portao_dos_quadros(): void
    {
        $p = $this->piloto(['formatos' => ['9:16', '16:9'], 'config' => array_merge($this->piloto()->config, ['conferir_quadros' => true])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $pronto = $this->rascunhoComQuadros();
        $horizontal = $this->rascunhoComQuadros(2, '-h');
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::PRODUCAO, 'tema' => 'tema f',
            'dados' => ['pecas' => ['9:16' => ['draft_id' => $pronto->id, 'fase' => 'pronta'], '16:9' => ['draft_id' => $horizontal->id, 'fase' => 'conferir']]]]);

        $this->tique();
        $this->assertSame(Estados::AGUARDANDO_QUADROS, $r->refresh()->estado);

        $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()
            ->assertJsonCount(0, 'itens.0.pecas.0.quadros')->assertJsonCount(2, 'itens.0.pecas.1.quadros');
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-quadros")->assertOk();
        $r->refresh();
        $this->assertSame('pronta', $r->dados['pecas']['9:16']['fase'], 'o formato pronto não volta a produzir');
        $this->assertSame('aprovar_quadros', $r->dados['pecas']['16:9']['fase']);
    }

    /** Revisão 2026-12-13, achado 3: com um horário só no canal, os formatos não saem juntos. */
    public function test_dois_formatos_com_um_horario_no_canal_saem_em_horarios_diferentes(): void
    {
        $this->perfil->update(['canal' => ['horarios' => ['12:00']]]);
        $p = $this->piloto(['formatos' => ['9:16', '16:9'], 'config' => array_merge($this->piloto()->config, ['redes' => ['9:16' => ['youtube'], '16:9' => ['youtube']]])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $pecas = [];
        foreach (['9:16', '16:9'] as $f) {
            $filme = self::BASE."/filme-{$f}.mp4";
            $d = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['youtube' => 'Texto.'], 'media' => [['id' => 'm'.$f, 'kind' => 'video', 'url' => $filme]]]);
            $pecas[$f] = ['draft_id' => $d->id, 'fase' => 'pronta', 'filme_url' => $filme];
        }
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ESTOQUE, 'tema' => 'tema h', 'dados' => ['pecas' => $pecas]]);

        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado, (string) $r->erro);
        $a = CarbonImmutable::parse($r->dados['pecas']['9:16']['agendada_para']);
        $b = CarbonImmutable::parse($r->dados['pecas']['16:9']['agendada_para']);
        $this->assertGreaterThanOrEqual(180, $a->diffInMinutes($b, true));
    }

    /** Revisão 2026-12-13 (2ª rodada): horário único às 23h não joga o 2º formato para outro dia. */
    public function test_dois_formatos_com_horario_tarde_ficam_no_mesmo_dia_permitido(): void
    {
        $this->perfil->update(['canal' => ['horarios' => ['23:00']]]);
        $p = $this->piloto(['formatos' => ['9:16', '16:9'], 'config' => array_merge($this->piloto()->config, ['redes' => ['9:16' => ['youtube'], '16:9' => ['youtube']]])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $pecas = [];
        foreach (['9:16', '16:9'] as $f) {
            $filme = self::BASE."/filme-{$f}.mp4";
            $d = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['youtube' => 'Texto.'], 'media' => [['id' => 'm'.$f, 'kind' => 'video', 'url' => $filme]]]);
            $pecas[$f] = ['draft_id' => $d->id, 'fase' => 'pronta', 'filme_url' => $filme];
        }
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ESTOQUE, 'tema' => 'tema t', 'dados' => ['pecas' => $pecas]]);

        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado, (string) $r->erro);
        $tz = 'America/Sao_Paulo';
        $a = CarbonImmutable::parse($r->dados['pecas']['9:16']['agendada_para'])->setTimezone($tz);
        $b = CarbonImmutable::parse($r->dados['pecas']['16:9']['agendada_para'])->setTimezone($tz);
        $this->assertSame($a->format('Y-m-d'), $b->format('Y-m-d'), 'os dois formatos saem no mesmo dia');
        $this->assertContains($b->dayOfWeekIso, array_keys($p->cfg()['semana']), 'o dia é um dos dias do padrão');
        $this->assertGreaterThanOrEqual(180, $a->diffInMinutes($b, true));
    }

    /** Rodada com dois formatos que o próprio piloto levou até AGENDADA (pelas rotas da tela). */
    private function rodadaAgendada(): PilotoRodada
    {
        $this->perfil->update(['canal' => ['horarios' => ['12:00', '19:00']]]);
        $p = $this->piloto(['formatos' => ['9:16', '16:9'], 'config' => array_merge($this->piloto()->config, ['redes' => ['9:16' => ['youtube'], '16:9' => ['youtube']]])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $pecas = [];
        foreach (['9:16', '16:9'] as $f) {
            $filme = self::BASE."/filme-{$f}.mp4";
            $d = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'texts' => ['youtube' => 'Texto.'], 'media' => [['id' => 'm'.$f, 'kind' => 'video', 'url' => $filme]]]);
            $pecas[$f] = ['draft_id' => $d->id, 'fase' => 'pronta', 'filme_url' => $filme];
        }
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::ESTOQUE, 'tema' => 'tema ag', 'dados' => ['pecas' => $pecas]]);
        $this->tique();
        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado, (string) $r->erro);

        return $r;
    }

    /** Revisão 2026-12-13 (3ª rodada): "23:00-03:00" era gravado como 23:00 UTC (3 h antes). */
    public function test_agendamento_com_fuso_grava_o_instante_certo(): void
    {
        $r = $this->rodadaAgendada();
        $id = (int) $r->dados['pecas']['9:16']['draft_id'];
        $local = CarbonImmutable::now('America/Sao_Paulo')->addDays(3)->setTime(23, 0);
        $this->actingAs($this->dono)->postJson('/api/studio/schedule', ['draftId' => $id, 'scheduledAt' => $local->toIso8601String(), 'platforms' => ['youtube']])->assertOk();

        $gravado = Draft::withoutGlobalScopes()->find($id)->scheduled_at;
        $this->assertTrue($gravado->equalTo($local), "gravado {$gravado->toIso8601String()} ≠ pedido {$local->toIso8601String()}");
        // E a rodada passa a ter o horário novo (remarcação sincronizada na hora).
        $r->refresh();
        $this->assertTrue(CarbonImmutable::parse($r->dados['pecas']['9:16']['agendada_para'])->equalTo($local));
    }

    /** Revisão 2026-12-13 (3ª rodada): cancelar na Agenda deixava a rodada agendada para sempre. */
    public function test_cancelar_todos_os_formatos_na_agenda_libera_o_piloto(): void
    {
        $r = $this->rodadaAgendada();
        foreach ($r->dados['pecas'] as $peca) {
            $this->actingAs($this->dono)->postJson('/api/studio/unschedule', ['draftId' => $peca['draft_id']])->assertOk();
        }
        $r->refresh();
        $this->assertSame(Estados::RECUSADA, $r->estado);
        $this->assertSame(PilotoMotor::AVISO_AGENDA_CANCELADA, $r->erro);
        $this->assertNotContains($r->estado, Estados::VIVOS, 'não conta mais na cadência');
    }

    public function test_cancelar_um_formato_e_publicar_o_outro_fecha_a_rodada(): void
    {
        $r = $this->rodadaAgendada();
        $this->actingAs($this->dono)->postJson('/api/studio/unschedule', ['draftId' => $r->dados['pecas']['16:9']['draft_id']])->assertOk();
        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado, 'o outro formato ainda vai ao ar');
        $this->assertTrue($r->dados['pecas']['16:9']['agenda_cancelada']);

        Draft::withoutGlobalScopes()->where('id', $r->dados['pecas']['9:16']['draft_id'])
            ->update(['publish' => json_encode(['state' => 'done', 'results' => ['youtube' => ['ok' => true]]]), 'scheduled_at' => null]);
        $this->tique();
        $this->assertSame(Estados::PUBLICADA, $r->fresh()->estado);
    }

    private function publicarDireto(int $draftId, array $results): void
    {
        Draft::withoutGlobalScopes()->where('id', $draftId)
            ->update(['publish' => json_encode(['state' => 'done', 'results' => $results]), 'scheduled_at' => null]);
    }

    /** Revisão 2026-12-13 (4ª rodada), achado 02: cancelado e depois publicado contava duas vezes. */
    public function test_cancelar_e_publicar_na_hora_um_formato_nao_fecha_a_rodada_com_o_outro_agendado(): void
    {
        $r = $this->rodadaAgendada();
        $h = (int) $r->dados['pecas']['16:9']['draft_id'];
        $this->actingAs($this->dono)->postJson('/api/studio/unschedule', ['draftId' => $h])->assertOk();
        $this->assertTrue($r->fresh()->dados['pecas']['16:9']['agenda_cancelada']);

        // Publica o horizontal na hora (pelo Estúdio) e ele conclui.
        Draft::withoutGlobalScopes()->where('id', $h)->update(['publish' => json_encode(['state' => 'running'])]);
        PilotoMotor::aoMudarAgenda($this->tenant->id, $h);
        $this->publicarDireto($h, [['platform' => 'youtube', 'ok' => true]]);
        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado, 'o vertical continua agendado');
        $this->assertSame(PilotoMotor::SIT_PUBLICADA, $r->dados['pecas']['16:9']['situacao']);
        $this->assertArrayNotHasKey('agenda_cancelada', $r->dados['pecas']['16:9'], 'voltou à publicação: perde a marca');
        $this->assertSame(PilotoMotor::SIT_AGENDADA, $r->dados['pecas']['9:16']['situacao']);
    }

    /** Achado 03: com um formato já publicado, a rodada segue o horário do que ainda vai ao ar. */
    public function test_remarcar_so_um_formato_move_a_rodada_e_o_estoque_para_o_horario_pendente(): void
    {
        $r = $this->rodadaAgendada();
        $this->publicarDireto((int) $r->dados['pecas']['9:16']['draft_id'], [['platform' => 'youtube', 'ok' => true]]);
        $novo = CarbonImmutable::now('UTC')->addDays(10)->setTime(22, 0);
        Draft::withoutGlobalScopes()->where('id', $r->dados['pecas']['16:9']['draft_id'])->update(['scheduled_at' => $novo]);
        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado);
        $this->assertTrue($r->agendada_para->equalTo($novo), "rodada em {$r->agendada_para} ≠ pendente {$novo}");
        $pend = PilotoMotor::horariosPendentes($r);
        $this->assertCount(1, $pend, 'o formato publicado não ocupa vaga');
        $this->assertTrue($pend[0]->equalTo($novo));
        $estoque = app(PilotoMotor::class)->diasDeEstoque($r->piloto);
        $this->assertEqualsWithDelta(now()->diffInHours($novo) / 24, $estoque, 0.2);
    }

    /** Achado 04: uma rede falhou = publicada em parte, com as redes que faltaram. */
    public function test_publicacao_parcial_aparece_como_parcial_com_as_redes_que_falharam(): void
    {
        $r = $this->rodadaAgendada();
        $this->publicarDireto((int) $r->dados['pecas']['9:16']['draft_id'], [['platform' => 'youtube', 'ok' => true], ['platform' => 'instagram', 'ok' => false]]);
        $this->publicarDireto((int) $r->dados['pecas']['16:9']['draft_id'], [['platform' => 'youtube', 'ok' => true]]);
        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::PUBLICADA, $r->estado);
        $this->assertSame('parcial', $r->dados['publicacao']);
        $this->assertSame(['9:16 · instagram'], $r->dados['redes_falhas']);
        // O tique pode já ter aberto a rodada seguinte: procura esta pelo id.
        $j = $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->json();
        $daqui = collect($j['pilotos'][0]['rodadas'])->firstWhere('id', $r->id);
        $this->assertSame('parcial', $daqui['publicacao']);
        $this->assertSame(['9:16 · instagram'], $daqui['redes_falhas']);
    }

    /** Melhoria 1: a peça guarda a linha do tempo de etapas, decisões do dono e Agenda. */
    public function test_historico_registra_etapas_e_agenda(): void
    {
        $r = $this->rodadaAgendada();
        $v = (int) $r->dados['pecas']['9:16']['draft_id'];
        Draft::withoutGlobalScopes()->where('id', $v)->update(['publish' => json_encode(['state' => 'failed', 'error' => 'token expirado']), 'scheduled_at' => null]);
        $this->tique();

        $h = $this->actingAs($this->dono)->getJson("/api/piloto/rodadas/{$r->id}/historico")->assertOk()->json('historico');
        $this->assertSame('Peça aberta', $h[0]['texto'] ?? null, 'começa na abertura');
        $this->assertContains(Estados::AGENDADA, array_column($h, 'para'));
        $falha = array_values(array_filter($h, fn ($e) => ($e['tipo'] ?? '') === 'agenda' && ($e['formato'] ?? '') === '9:16' && ($e['para'] ?? '') === PilotoMotor::SIT_FALHOU));
        $this->assertCount(1, $falha);
        $this->assertStringContainsString('token expirado', $falha[0]['texto']);
        foreach ($h as $e) {
            $this->assertNotEmpty($e['em']);
        }

        // Outra marca não lê.
        $alheio = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => 'admin']);
        $this->actingAs($alheio)->getJson("/api/piloto/rodadas/{$r->id}/historico")->assertNotFound();
    }

    /** Melhoria 4: o portão do roteiro mostra a previsão de créditos, com card de motion grátis. */
    public function test_tamanho_do_filme_decide_o_numero_de_cenas(): void
    {
        $p = $this->piloto();
        $this->assertSame(0, $p->cfg()['filme']);
        $this->assertSame(2, $p->cfg()['cenas']); // sem tamanho: vale o número de cenas salvo

        $p->update(['config' => ['filme' => 30, 'duracao' => '5', 'cenas' => 2] + $p->config]);
        $this->assertSame(6, $p->fresh()->cfg()['cenas']); // 30 s ÷ 5 s
        $p->update(['config' => ['filme' => 90, 'duracao' => '6'] + $p->config]);
        $this->assertSame(12, $p->fresh()->cfg()['cenas']); // 15 pedidas; o limite do roteiro é 12
        $p->update(['config' => ['filme' => 37] + $p->config]);
        $this->assertSame(0, $p->fresh()->cfg()['filme']); // fora da lista = manual

        $base = ['id' => $p->id, 'nome' => 'Tecnologia', 'assunto' => 'tecnologia', 'videos_por_semana' => 1, 'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id]];
        $this->actingAs($this->dono)->postJson('/api/piloto', $base + ['config' => ['filme' => 37]])->assertUnprocessable();
        $this->actingAs($this->dono)->postJson('/api/piloto', $base + ['config' => ['filme' => 45, 'duracao' => '5', 'semana' => [1 => ['estilo' => EstiloDaPeca::VOX]]]])->assertOk()
            ->assertJsonPath('piloto.config.filme', 45)->assertJsonPath('piloto.config.cenas', 9);
    }

    public function test_previsao_de_creditos_no_portao_do_roteiro(): void
    {
        $p = $this->piloto(['formatos' => ['9:16', '16:9']]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_ROTEIRO, 'tema' => 't',
            'dados' => ['estilo' => 'cinema-naturalista', 'dia' => Agenda::dias(1)[0]], 'roteiro' => [
                ['caption' => 'a', 'script' => 'Um.', 'image_prompt' => 'porta'],
                ['caption' => 'b', 'script' => 'Dois.', 'image_prompt' => 'janela', 'image_prompt_fim' => 'janela aberta'],
                ['caption' => 'c', 'script' => 'Três.', 'motion_dsl' => 'metricas: +120% Alcance'],
            ]]);
        $item = collect($this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()->json('itens'))->firstWhere('id', $r->id);
        $prev = $item['previsao'];
        // Por formato: 2 clipes × 10 (vid-teste) + 3 quadros (a cena com quadro final pede 2) no motor
        // de imagem padrão + card de motion 0.
        $img = (int) GenerateController::maisBaratoComRefs('image', false)->cost_credits;
        $porFormato = 2 * 10 + 3 * $img;
        $this->assertSame(['cenas' => 3, 'cards' => 1, 'clipes' => 2, 'quadros' => 3, 'trilha' => 0, 'total' => $porFormato, 'custo_quadros' => 3 * $img, 'custo_clipes' => 20], $prev['por_formato']['9:16']);
        $this->assertSame(2 * $porFormato, $prev['total'], 'dois formatos');
        $this->assertFalse($prev['incompleta']);

        // Depois de produzir, a previsão sai (vale o gasto real).
        $r->update(['estado' => Estados::AGENDADA]);
        $this->assertNull(collect($this->actingAs($this->dono)->getJson('/api/piloto')->json('pilotos.0.rodadas'))->firstWhere('id', $r->id)['previsao'] ?? null);
    }

    /** Melhoria 5: peça que passa a esperar o sim avisa por e-mail uma vez por etapa, sem spam. */
    public function test_peca_esperando_o_sim_avisa_por_email_uma_vez(): void
    {
        Mail::fake();
        $p = $this->piloto();
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_ROTEIRO, 'tema' => 'IA na escola']);
        $motor = app(PilotoMotor::class);

        $this->assertSame(1, $motor->avisarQuemEspera($p));
        Mail::assertQueued(DailyNotice::class, fn ($m) => $m->hasTo($this->dono->email)
            && str_contains($m->body, 'roteiro: IA na escola') && str_contains($m->url, '/piloto?aba=aprovar'));

        // Mesma peça na mesma etapa: não avisa de novo.
        $this->assertSame(0, $motor->avisarQuemEspera($p));
        Mail::assertQueuedCount(1);

        // Dono que desligou o aviso não recebe; sem ninguém para receber, a peça fica pendente.
        $this->dono->forceFill(['notify_prefs' => ['piloto_aprovar' => false]])->save();
        $r->update(['estado' => Estados::AGUARDANDO_PACOTE]);
        Cache::forget('notify:piloto_aprovar:tenant:'.$this->tenant->id);
        $this->assertSame(0, $motor->avisarQuemEspera($p->fresh())); // cada tique lê o piloto de novo
        Mail::assertQueuedCount(1);
    }

    /** Revisão 6, achado 01: o aviso vai só para operadores; cliente comum da marca não recebe o tema. */
    public function test_aviso_de_aprovacao_nao_vai_para_cliente_comum(): void
    {
        Mail::fake();
        $cliente = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $this->tenant->organization_id, 'role' => 'client']);
        $p = $this->piloto();
        $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_ROTEIRO, 'tema' => 'Tema sigiloso']);

        $this->assertSame(1, app(PilotoMotor::class)->avisarQuemEspera($p));
        Mail::assertQueued(DailyNotice::class, fn ($m) => $m->hasTo($this->dono->email));
        Mail::assertNotQueued(DailyNotice::class, fn ($m) => $m->hasTo($cliente->email));
    }

    /** Revisão 6, achado 02: peça que chega na janela de 30 min sai no próximo e-mail, não some. */
    public function test_peca_que_chega_na_janela_sai_no_proximo_email(): void
    {
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'UTC'));
        $p = $this->piloto();
        $motor = app(PilotoMotor::class);
        $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_ROTEIRO, 'tema' => 'Primeira']);
        $this->assertSame(1, $motor->avisarQuemEspera($p));

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:05:00', 'UTC'));
        $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_QUADROS, 'tema' => 'Segunda']);
        $this->assertSame(0, $motor->avisarQuemEspera($p->fresh()), 'janela aberta: fica pendente');
        Mail::assertQueuedCount(1);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:41:00', 'UTC'));
        $this->assertSame(1, $motor->avisarQuemEspera($p->fresh()));
        Mail::assertQueuedCount(2);
        Mail::assertQueued(DailyNotice::class, fn ($m) => str_contains($m->body, 'quadros: Segunda') && ! str_contains($m->body, 'roteiro: Primeira'));
    }

    /** Revisão 6, achado 04: gravar uma cópia velha da rodada não apaga a decisão registrada no meio. */
    public function test_gravacao_com_copia_velha_nao_apaga_evento_do_historico(): void
    {
        $p = $this->piloto();
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_ROTEIRO, 'tema' => 'T']);
        $velha = PilotoRodada::withoutGlobalScopes()->find($r->id); // o motor carrega a rodada

        PilotoRodada::registrar($r->id, ['tipo' => 'decisao', 'texto' => 'Roteiro aprovado', 'quem' => 'Dono']);

        $velha->gasto = 10; // o motor grava o gasto a partir da cópia carregada antes
        $velha->anotar(['tipo' => 'agenda', 'texto' => 'Remarcado']);
        $velha->save();

        $tipos = array_column((array) PilotoRodada::withoutGlobalScopes()->find($r->id)->historico, 'tipo');
        $this->assertSame(['estado', 'decisao', 'agenda', 'gasto'], $tipos);
        $this->assertSame($tipos, array_column((array) $velha->historico, 'tipo'), 'a cópia em memória fica igual ao banco');
    }

    public function test_historico_guarda_no_maximo_os_ultimos_eventos(): void
    {
        $h = null;
        for ($i = 0; $i < PilotoRodada::HISTORICO_MAX + 15; $i++) {
            $h = PilotoRodada::comEvento($h, ['tipo' => 'erro', 'texto' => "e{$i}"]);
        }
        $this->assertCount(PilotoRodada::HISTORICO_MAX, $h);
        $this->assertSame('e'.(PilotoRodada::HISTORICO_MAX + 14), end($h)['texto']);
    }

    /** Revisão 5, achado 02: a falha de um formato não para a rodada nem tira o outro do estoque. */
    public function test_falha_de_um_formato_nao_tira_o_outro_do_estoque(): void
    {
        $r = $this->rodadaAgendada();
        $v = (int) $r->dados['pecas']['9:16']['draft_id'];
        $h = (int) $r->dados['pecas']['16:9']['draft_id'];
        $futuro = CarbonImmutable::now('UTC')->addDays(4)->setTime(21, 0);
        Draft::withoutGlobalScopes()->where('id', $h)->update(['scheduled_at' => $futuro]);
        Draft::withoutGlobalScopes()->where('id', $v)->update(['publish' => json_encode(['state' => 'failed', 'error' => 'token expirado']), 'scheduled_at' => null]);
        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::AGENDADA, $r->estado, 'o horizontal ainda vai ao ar');
        $this->assertSame(PilotoMotor::SIT_FALHOU, $r->dados['pecas']['9:16']['situacao']);
        $this->assertSame(PilotoMotor::SIT_AGENDADA, $r->dados['pecas']['16:9']['situacao']);
        $this->assertEqualsWithDelta(now()->diffInHours($futuro) / 24, app(PilotoMotor::class)->diasDeEstoque($r->piloto), 0.2);

        // Recupera só o vertical: reagenda e ele vai ao ar; o horizontal também → completa.
        $this->actingAs($this->dono)->postJson('/api/studio/schedule', ['draftId' => $v, 'scheduledAt' => now()->addDays(5)->toIso8601String(), 'platforms' => ['youtube']])->assertOk();
        $this->assertSame(PilotoMotor::SIT_AGENDADA, $r->fresh()->dados['pecas']['9:16']['situacao']);
        $this->publicarDireto($v, [['platform' => 'youtube', 'ok' => true]]);
        $this->publicarDireto($h, [['platform' => 'youtube', 'ok' => true]]);
        $this->tique();
        $r->refresh();
        $this->assertSame(Estados::PUBLICADA, $r->estado);
        $this->assertSame('completa', $r->dados['publicacao']);
    }

    /** Achado 02: formato que falhou de vez com o outro no ar = publicada em parte, não falhou. */
    public function test_um_formato_falhou_e_o_outro_foi_ao_ar_fecha_como_parcial(): void
    {
        $r = $this->rodadaAgendada();
        Draft::withoutGlobalScopes()->where('id', $r->dados['pecas']['9:16']['draft_id'])->update(['publish' => json_encode(['state' => 'failed', 'error' => 'x']), 'scheduled_at' => null]);
        $this->publicarDireto((int) $r->dados['pecas']['16:9']['draft_id'], [['platform' => 'youtube', 'ok' => true]]);
        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::PUBLICADA, $r->estado);
        $this->assertSame('parcial', $r->dados['publicacao']);
        $this->assertSame(['9:16 · nenhuma rede'], $r->dados['redes_falhas']);
    }

    /** Achado 02: todos os formatos falharam = FALHOU com o motivo; reenviar pelo Estúdio volta a acompanhar. */
    public function test_todos_falharam_para_e_reenvio_pelo_estudio_retoma(): void
    {
        $r = $this->rodadaAgendada();
        foreach ($r->dados['pecas'] as $peca) {
            Draft::withoutGlobalScopes()->where('id', $peca['draft_id'])->update(['publish' => json_encode(['state' => 'failed', 'error' => 'token expirado']), 'scheduled_at' => null]);
        }
        $this->tique();
        $r->refresh();
        $this->assertSame(Estados::FALHOU, $r->estado);
        $this->assertStringContainsString('token expirado', (string) $r->erro);

        foreach ($r->dados['pecas'] as $peca) {
            $this->publicarDireto((int) $peca['draft_id'], [['platform' => 'youtube', 'ok' => true]]);
            PilotoMotor::aoMudarAgenda($this->tenant->id, (int) $peca['draft_id']);
        }
        $r->refresh();
        $this->assertSame(Estados::PUBLICADA, $r->estado);
        $this->assertSame('completa', $r->dados['publicacao']);
        $this->assertNull($r->erro);
    }

    /** Seção 7, item 3: tentar de novo só a rede que falhou, direto do piloto. */
    public function test_tenta_de_novo_so_a_rede_que_falhou_no_formato(): void
    {
        $r = $this->rodadaAgendada();
        $v = (int) $r->dados['pecas']['9:16']['draft_id'];
        Draft::withoutGlobalScopes()->where('id', $v)->update(['texts' => json_encode(['youtube' => 'Texto.', 'instagram' => 'Legenda.'])]);
        $pid = $this->perfil->id;
        $this->zernioComContas([$this->perfil->zernio_profile_id => ['instagram' => 'c-ig', 'youtube' => 'c-yt']]);
        $this->publicarDireto($v, [['platform' => 'youtube', 'ok' => true, 'profile_id' => $pid], ['platform' => 'instagram', 'ok' => false, 'detail' => 'token expirado', 'profile_id' => $pid]]);
        $this->publicarDireto((int) $r->dados['pecas']['16:9']['draft_id'], [['platform' => 'youtube', 'ok' => true]]);
        $this->tique();
        $this->assertSame('parcial', $r->fresh()->dados['publicacao']);

        // A tela mostra o motivo de cada rede que não foi ao ar.
        $daLista = collect($this->actingAs($this->dono)->getJson('/api/piloto')->json('pilotos.0.rodadas'))->firstWhere('id', $r->id);
        $this->assertSame(['instagram' => 'token expirado'], collect($daLista['pecas'])->firstWhere('formato', '9:16')['falhas']);

        // Formato sem falha, ou rede que não falhou: nada a refazer.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '16:9'])->assertStatus(409);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16', 'redes' => ['youtube']])->assertStatus(409);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16'])
            ->assertOk()->assertJsonPath('redes', ['instagram'])->assertJsonPath('rodada.estado', Estados::AGENDADA);
        $d = Draft::find($v);
        $this->assertSame('running', $d->publish['state']);
        $this->assertSame(['instagram'], $d->publish['platforms']); // o YouTube, que já estava no ar, não vai de novo
        $this->assertSame('Nova tentativa no 9:16: Instagram', collect($r->fresh()->historico)->last()['texto']);
    }

    /**
     * Zernio simulado: `$contas` = zernio_profile_id ⇒ [rede ⇒ id da conta]. Devolve a lista das
     * contas que receberam `createPost` (por referência), para provar quem recebeu e quem não.
     *
     * @param  array<string,array<string,string>>  $contas
     * @return \stdClass objeto com `lista` (contas que receberam `createPost`)
     */
    private function zernioComContas(array $contas): \stdClass
    {
        $enviadas = new \stdClass;
        $enviadas->lista = [];
        $z = \Mockery::mock(ZernioService::class);
        $z->shouldReceive('listAccounts')->andReturnUsing(fn (?string $zid) => array_map(
            fn ($rede, $id) => ['platform' => $rede, '_id' => $id], array_keys($contas[(string) $zid] ?? []), array_values($contas[(string) $zid] ?? [])
        ));
        $z->shouldReceive('createPost')->andReturnUsing(function (string $rede, string $conta) use ($enviadas) {
            $enviadas->lista[] = $conta;

            return ['ok' => true, 'id' => 'post-'.$conta, 'url' => 'https://rede/p'];
        });
        $this->app->instance(ZernioService::class, $z);

        return $enviadas;
    }

    /** Cenário A1: Instagram do perfil A no ar, o do perfil B recusado. */
    private function parcialEmDoisPerfis(bool $inverter = false): array
    {
        $b = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal B', 'zernio_profile_id' => 'zp2', 'is_default' => false]);
        $r = $this->rodadaAgendada();
        $v = (int) $r->dados['pecas']['9:16']['draft_id'];
        Draft::withoutGlobalScopes()->where('id', $v)->update(['texts' => json_encode(['youtube' => 'Texto.', 'instagram' => 'Legenda.'])]);
        $resultados = [
            ['platform' => 'instagram', 'ok' => true, 'id' => 'post-a', 'profile_id' => $this->perfil->id, 'profile' => 'Canal'],
            ['platform' => 'instagram', 'ok' => false, 'detail' => 'falha B', 'profile_id' => $b->id, 'profile' => 'Canal B'],
        ];
        $this->publicarDireto($v, $inverter ? array_reverse($resultados) : $resultados);
        $this->publicarDireto((int) $r->dados['pecas']['16:9']['draft_id'], [['platform' => 'youtube', 'ok' => true]]);
        $this->tique();

        return [$r, $v, $b];
    }

    /** Revisão 7, A1: Instagram de A no ar + Instagram de B recusado = a falha de B aparece, em qualquer ordem. */
    public function test_falha_e_identificada_por_perfil_e_rede_em_qualquer_ordem(): void
    {
        foreach ([false, true] as $inverter) {
            [$r, $v, $b] = $this->parcialEmDoisPerfis($inverter);
            $d = Draft::withoutGlobalScopes()->find($v);
            $falhos = PilotoMotor::destinosFalhos($d);
            $this->assertCount(1, $falhos);
            $this->assertSame([$b->id, 'instagram', 'falha B'], [$falhos[0]['profile_id'], $falhos[0]['platform'], $falhos[0]['detail']]);
            $this->assertSame(['instagram' => 'falha B'], PilotoMotor::falhasDoRascunho($d));

            // A tela recebe o destino que falhou, com o nome do perfil.
            $lista = collect($this->actingAs($this->dono)->getJson('/api/piloto')->json('pilotos.0.rodadas'))->firstWhere('id', $r->id);
            $peca = collect($lista['pecas'])->firstWhere('formato', '9:16');
            $this->assertSame(['Canal B'], array_column($peca['falhas_destinos'], 'profile'));
            Piloto::query()->delete();
            Draft::withoutGlobalScopes()->delete();
            Profile::where('id', $b->id)->delete();
            PilotoRodada::query()->delete();
            $this->perfil->refresh();
        }
    }

    /** Revisão 7, A1: o reenvio vai só ao perfil que falhou: A não recebe duplicata. */
    public function test_reenvio_vai_so_para_o_perfil_que_falhou(): void
    {
        [$r, $v, $b] = $this->parcialEmDoisPerfis();
        $enviadas = $this->zernioComContas(['zp1' => ['instagram' => 'ig-a'], 'zp2' => ['instagram' => 'ig-b']]);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16'])
            ->assertOk()->assertJsonPath('redes', ['instagram'])->assertJsonPath('destinos.0.profile', 'Canal B');
        $d = Draft::withoutGlobalScopes()->find($v);
        $this->assertSame([(string) $b->id], array_map('strval', $d->publish['profile_ids']));
        $this->assertSame(['id:'.$b->id.'|instagram'], $d->publish['destinos']);

        // O envio de fato (o job): só a conta de B recebe a chamada; A, que já estava no ar, não.
        app(PublishService::class)->publishDraft($d);
        $this->assertSame(['ig-b'], $enviadas->lista);
    }

    /** Revisão 7, A1: perfil trocado na configuração depois da aprovação NÃO recebe o reenvio. */
    public function test_perfil_trocado_na_configuracao_nao_recebe_o_reenvio(): void
    {
        [$r, $v, $b] = $this->parcialEmDoisPerfis();
        $c = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal C', 'zernio_profile_id' => 'zp3', 'is_default' => false]);
        $r->piloto->update(['profile_ids' => [$this->perfil->id, $c->id]]); // B saiu da configuração, C entrou
        $enviadas = $this->zernioComContas(['zp1' => ['instagram' => 'ig-a'], 'zp2' => ['instagram' => 'ig-b'], 'zp3' => ['instagram' => 'ig-c']]);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16'])->assertOk();
        $d = Draft::withoutGlobalScopes()->find($v);
        $this->assertSame([(string) $b->id], array_map('strval', $d->publish['profile_ids']), 'só o B aprovado; C não entra');
        app(PublishService::class)->publishDraft($d);
        $this->assertSame(['ig-b'], $enviadas->lista);
    }

    /** Revisão 7, A1: perfil de destino apagado ou conta desconectada = 422 claro e nada enviado; confirmar outro destino libera. */
    public function test_destino_apagado_ou_desconectado_pede_reconexao_ou_confirmacao(): void
    {
        [$r, $v, $b] = $this->parcialEmDoisPerfis();
        $c = Profile::create(['tenant_id' => $this->tenant->id, 'name' => 'Canal C', 'zernio_profile_id' => 'zp3', 'is_default' => false]);

        // B desconectou o Instagram.
        $this->zernioComContas(['zp1' => ['instagram' => 'ig-a'], 'zp2' => [], 'zp3' => ['instagram' => 'ig-c']]);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16'])
            ->assertStatus(422)->assertJsonPath('precisa_confirmar', true)
            ->assertJsonFragment(['error' => 'Conta desconectada: Instagram do perfil «Canal B». Reconecte em Conexões antes de tentar de novo, ou confirme outro perfil de destino. Nada foi enviado.']);
        $this->assertSame('done', Draft::withoutGlobalScopes()->find($v)->publish['state'], 'nada foi enviado');

        // B apagado.
        $b->delete();
        $ref = $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16'])
            ->assertStatus(422)->assertJsonPath('precisa_confirmar', true)->json('destinos_confirmar.0.ref');
        $this->assertSame('done', Draft::withoutGlobalScopes()->find($v)->publish['state']);

        // O cliente confirma C no lugar de B: só então C recebe.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/republicar", ['formato' => '9:16', 'trocar' => [$ref => $c->id]])
            ->assertOk();
        $this->assertSame([(string) $c->id], array_map('strval', Draft::withoutGlobalScopes()->find($v)->publish['profile_ids']));
    }

    /** Revisão 7, A1: o envio que quebrou (job `failed`) guarda perfis e redes: o destino continua recuperável. */
    public function test_job_quebrado_guarda_os_destinos_para_recuperar(): void
    {
        $r = $this->rodadaAgendada();
        $v = (int) $r->dados['pecas']['9:16']['draft_id'];
        Draft::withoutGlobalScopes()->where('id', $v)->update(['publish' => json_encode(['state' => 'running', 'platforms' => ['youtube'], 'profile_ids' => [(string) $this->perfil->id], 'profile_names' => [(string) $this->perfil->id => 'Canal']])]);
        (new PublishDraftJob($v))->failed(new \RuntimeException('token expirado'));

        $falhos = PilotoMotor::destinosFalhos(Draft::withoutGlobalScopes()->find($v));
        $this->assertSame([[$this->perfil->id, 'youtube', 'token expirado']], array_map(fn ($t) => [$t['profile_id'], $t['platform'], $t['detail']], $falhos));
    }

    /** Revisão 5, achado 03: parcial recuperada depois no Estúdio vira completa. */
    public function test_parcial_recuperada_no_estudio_vira_completa(): void
    {
        $r = $this->rodadaAgendada();
        $v = (int) $r->dados['pecas']['9:16']['draft_id'];
        $this->publicarDireto($v, [['platform' => 'youtube', 'ok' => true], ['platform' => 'instagram', 'ok' => false]]);
        $this->publicarDireto((int) $r->dados['pecas']['16:9']['draft_id'], [['platform' => 'youtube', 'ok' => true]]);
        $this->tique();
        $this->assertSame('parcial', $r->fresh()->dados['publicacao']);

        // Reenvia o Instagram pelo Estúdio: a rodada volta a acompanhar enquanto envia...
        // (o mesmo que o submit faz: marca 'running' e avisa a Agenda)
        Draft::withoutGlobalScopes()->where('id', $v)->update(['publish' => json_encode(['state' => 'running'])]);
        PilotoMotor::aoMudarAgenda($this->tenant->id, $v);
        $this->assertSame(Estados::AGENDADA, $r->fresh()->estado);
        // ...e fecha completa quando o envio conclui.
        $this->publicarDireto($v, [['platform' => 'youtube', 'ok' => true], ['platform' => 'instagram', 'ok' => true]]);
        $this->tique();
        $r->refresh();
        $this->assertSame(Estados::PUBLICADA, $r->estado);
        $this->assertSame('completa', $r->dados['publicacao']);
        $this->assertSame([], $r->dados['redes_falhas']);
    }

    /** Revisão 5, achado 04: dia sem estilo salvo vai para a tela VAZIO (não Vox) e salvar sem escolher não libera ligar. */
    public function test_dia_sem_estilo_salvo_vai_vazio_para_a_tela(): void
    {
        $p = $this->piloto(['ativo' => false, 'videos_por_semana' => 2, 'config' => ['semana' => [1 => ['estilo' => EstiloDaPeca::VOX], 3 => ['idioma' => 'pt-BR']]]]);
        $j = $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()->json('pilotos.0');
        $this->assertSame(EstiloDaPeca::VOX, $j['config']['semana'][1]['estilo']);
        $this->assertSame('', $j['config']['semana'][3]['estilo'], 'sem estilo salvo: a tela não recebe Vox preenchido');
        $this->assertSame(['Quarta'], $j['estilos_faltando']);

        // A tela devolve o que recebeu (estilo vazio) ao salvar outra coisa: continua sem poder ligar.
        $this->actingAs($this->dono)->postJson('/api/piloto', ['id' => $p->id, 'nome' => 'x', 'assunto' => 'tecnologia nova', 'videos_por_semana' => 2,
            'formatos' => ['9:16'], 'profile_ids' => [$this->perfil->id], 'config' => ['semana' => $j['config']['semana']]])->assertOk();
        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/ligar", ['ligado' => true])->assertStatus(422);

        // Padrão nunca salvo: a tela recebe a semana SEM dia nenhum (o servidor não inventa dias).
        $q = $this->piloto(['ativo' => false, 'config' => []]);
        $cfgTela = collect($this->actingAs($this->dono)->getJson('/api/piloto')->json('pilotos'))->firstWhere('id', $q->id)['config'];
        $this->assertSame([], $cfgTela['semana']);
        $this->assertSame([[]], $cfgTela['semanas']);
    }

    /** Achado 05: cancelada não mostra horário ativo; o antigo fica só no histórico. */
    public function test_rodada_cancelada_na_agenda_nao_fica_com_horario_ativo(): void
    {
        $r = $this->rodadaAgendada();
        $antes = $r->agendada_para;
        foreach ($r->dados['pecas'] as $peca) {
            $this->actingAs($this->dono)->postJson('/api/studio/unschedule', ['draftId' => $peca['draft_id']])->assertOk();
        }
        $r->refresh();
        $this->assertSame(Estados::RECUSADA, $r->estado);
        $this->assertNull($r->agendada_para);
        // O histórico guarda o último horário ativo (o do formato cancelado por último).
        $this->assertNotEmpty($r->dados['agendada_antes']);
        $this->assertTrue(CarbonImmutable::parse($r->dados['agendada_antes'])->greaterThanOrEqualTo($antes));
        $this->assertArrayNotHasKey('agendada_para', $r->dados['pecas']['9:16']);
    }

    /** Achado 07: a Central mostra peça esperando aprovação dos quadros. */
    public function test_central_mostra_pecas_esperando_aprovacao_de_quadros(): void
    {
        $p = $this->piloto();
        $q = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_QUADROS, 'tema' => 'quadros', 'dados' => []]);
        $this->actingAs($this->dono)->getJson('/api/piloto/central')->assertOk()
            ->assertJsonPath('rodadas.0.id', $q->id)
            ->assertJsonPath('rodadas.0.estado', Estados::AGUARDANDO_QUADROS)
            ->assertJsonFragment(['esperam' => Estados::ESPERAM]);
    }

    public function test_tique_sincroniza_remarcacao_feita_direto_no_rascunho(): void
    {
        $r = $this->rodadaAgendada();
        $novo = CarbonImmutable::now('UTC')->addDays(9)->setTime(15, 30);
        Draft::withoutGlobalScopes()->where('id', $r->dados['pecas']['16:9']['draft_id'])->update(['scheduled_at' => $novo]);
        $this->tique();
        $r->refresh();
        $this->assertTrue(CarbonImmutable::parse($r->dados['pecas']['16:9']['agendada_para'])->equalTo($novo));
    }

    public function test_aprovar_quadros_com_um_formato_quebrado_nao_grava_nada(): void
    {
        $p = $this->piloto(['formatos' => ['9:16', '16:9']]);
        $vox = ['beats' => [['caption' => 'a', 'script' => 'Fala.', 'image_prompt' => 'porta', 'frame_url' => self::BASE.'/q0.png']]];
        $bom = Draft::factory()->create(['tenant_id' => $this->tenant->id, 'story' => ['vox' => $vox]]);
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_QUADROS, 'tema' => 'tema q', 'dados' => ['pecas' => [
            '9:16' => ['draft_id' => $bom->id, 'fase' => 'conferir'],
            '16:9' => ['draft_id' => 999999, 'fase' => 'conferir'],
        ]]]);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-quadros")->assertStatus(409);

        $r->refresh();
        $this->assertSame(Estados::AGUARDANDO_QUADROS, $r->estado);
        $this->assertSame('conferir', $r->dados['pecas']['9:16']['fase']);
        $this->assertFalse((bool) ($bom->refresh()->story['vox']['beats'][0]['frame_ok'] ?? false));
    }

    public function test_quadros_recusados_viram_nota_e_opcao_desligada_no_meio_segue_sem_parar(): void
    {
        $p = $this->piloto(['config' => array_merge($this->piloto()->config, ['conferir_quadros' => true])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $r = $p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => Estados::AGUARDANDO_QUADROS, 'tema' => 'tema z', 'dados' => ['pecas' => []]]);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/recusar", ['motivo' => 'Personagem mudou de rosto'])->assertOk();
        $this->assertSame('quadros_recusados', Aprendizados::daMarca($this->tenant->id)[0]['origem']);

        // Opção desligada com a peça gerando os quadros: os que existem valem como aprovados.
        $r2 = $this->rodadaNoPortao($p);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r2->id}/aprovar-roteiro")->assertOk();
        auth()->forgetGuards();
        $this->tique(); // storyboard → quadros
        $this->assertSame('quadros', $r2->refresh()->dados['pecas']['9:16']['fase']);
        $draftId = (int) $r2->dados['pecas']['9:16']['draft_id'];
        $d = Draft::findOrFail($draftId);
        $story = $d->story;
        $story['vox']['beats'][0]['frame_url'] = self::BASE.'/q0.png';
        $d->update(['story' => $story]);
        $p->update(['config' => array_merge($p->config, ['conferir_quadros' => false])]);
        $this->tique();
        $this->assertSame('pedir_cenas', $r2->refresh()->dados['pecas']['9:16']['fase']);
        $this->assertTrue((bool) Draft::findOrFail($draftId)->story['vox']['beats'][0]['frame_ok']);
    }

    public function test_estilo_extraido_do_canal_entra_nas_cenas_fora_do_vox(): void
    {
        $this->perfil->update(['canal' => ['style_spec' => [
            'diretriz_imagem' => 'grainy 35mm film, warm amber light', 'diretriz_video' => 'slow dolly in',
            'paleta' => ['bg' => '#101010', 'primary' => '#202020', 'accent' => '#E24A31', 'text' => '#FFFFFF'],
        ]]]);
        $p = $this->piloto(['config' => array_merge($this->piloto()->config, ['estilo_do_canal' => true])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $this->actingAs($this->dono)->getJson('/api/piloto')->assertOk()
            ->assertJsonPath('pilotos.0.estilo_do_canal.tem', true)
            ->assertJsonPath('pilotos.0.estilo_do_canal.resumo', 'grainy 35mm film, warm amber light');
        $r = $this->rodadaNoPortao($p);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-roteiro")->assertOk();
        auth()->forgetGuards();
        $this->tique(); // storyboard
        $d = Draft::findOrFail((int) $r->refresh()->dados['pecas']['9:16']['draft_id']);
        $prompt = $d->story['vox']['beats'][0]['image_prompt'];
        $this->assertStringStartsWith('a red door in a wall', $prompt);
        $this->assertStringContainsString('Visual style: grainy 35mm film, warm amber light', $prompt);
        $this->assertStringContainsString('#E24A31', $prompt);

        // No Vox o estilo do canal não entra.
        $r2 = $this->rodadaNoPortao($p, ['estilo' => 'formato-vox']);
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r2->id}/aprovar-roteiro")->assertOk();
        auth()->forgetGuards();
        $r->update(['estado' => Estados::RECUSADA]);
        $this->tique();
        $d2 = Draft::findOrFail((int) $r2->refresh()->dados['pecas']['9:16']['draft_id']);
        $this->assertStringNotContainsString('Visual style', json_encode($d2->story['vox']['beats']));
    }

    public function test_estilo_do_canal_nao_corta_o_proprio_bloco_quando_a_cena_e_longa(): void
    {
        $bloco = 'Visual style: x.';
        $saida = CanalDoPerfil::beatsComEstilo([['image_prompt' => str_repeat('a', 1300)], ['image_prompt' => 'curta '.$bloco], 'texto'], $bloco);
        $this->assertSame(1200, mb_strlen($saida[0]['image_prompt']));
        $this->assertStringEndsWith($bloco, $saida[0]['image_prompt']);
        $this->assertSame('curta '.$bloco, $saida[1]['image_prompt']); // não repete
        $this->assertSame('texto', $saida[2]);
        $this->assertSame([['image_prompt' => 'y']], CanalDoPerfil::beatsComEstilo([['image_prompt' => 'y']], '  '));
    }

    // ───────────── Revisão 8, B3: formato agendado não sobrevive ao cancelamento ─────────────

    /** @return array{0:PilotoRodada,1:array<string,Draft>} rodada com dois rascunhos prontos */
    private function rodadaComDoisFormatos(string $estado, bool $textoNoSegundo = true): array
    {
        $this->perfil->update(['canal' => ['horarios' => ['12:00', '19:00']]]);
        $p = $this->piloto(['formatos' => ['9:16', '16:9'], 'config' => array_merge($this->piloto()->config, ['redes' => ['9:16' => ['youtube'], '16:9' => ['youtube']]])]);
        Piloto::where('id', '!=', $p->id)->delete();
        $pecas = [];
        $drafts = [];
        foreach (['9:16', '16:9'] as $f) {
            $filme = self::BASE."/filme-{$f}.mp4";
            $d = Draft::factory()->create(['tenant_id' => $this->tenant->id,
                'texts' => $f === '16:9' && ! $textoNoSegundo ? [] : ['youtube' => 'Texto.'], 'media' => [['id' => 'm'.$f, 'kind' => 'video', 'url' => $filme]]]);
            $drafts[$f] = $d;
            $pecas[$f] = ['draft_id' => $d->id, 'fase' => 'pronta', 'filme_url' => $filme, 'pacote' => ['titulos' => ['T '.$f], 'titulo_escolhido' => 'T '.$f]];
        }

        return [$p->rodadas()->create(['tenant_id' => $this->tenant->id, 'estado' => $estado, 'tema' => 'tema dois', 'dados' => ['pecas' => $pecas]]), $drafts];
    }

    private function marcarAgendado(Draft $d, string $quando = '+2 days'): void
    {
        $d->update(['publish' => ['state' => 'scheduled', 'platforms' => ['youtube']], 'scheduled_at' => now()->modify($quando)]);
    }

    public function test_agendamento_com_9_16_ok_e_16_9_falhando_desfaz_o_9_16(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::ESTOQUE, textoNoSegundo: false);

        $this->tique();

        $r->refresh();
        $this->assertSame(Estados::ESTOQUE, $r->estado);
        $this->assertStringContainsString('Agenda 16:9', (string) $r->erro);
        $this->assertNull($d['9:16']->refresh()->publish, 'o 9:16 não fica marcado quando o 16:9 falha');
        $this->assertNull($d['9:16']->scheduled_at);
        $this->assertArrayNotHasKey('agendada_para', $r->dados['pecas']['9:16']);
        $this->assertArrayNotHasKey('situacao', $r->dados['pecas']['9:16']);
        $this->artisan('reachyn:publish-due', ['--dry-run' => true])->doesntExpectOutputToContain('rascunho '.$d['9:16']->id)->assertSuccessful();
    }

    public function test_cancelar_com_formato_agendado_sem_confirmar_lista_e_nao_cancela(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::ESTOQUE);
        $this->marcarAgendado($d['9:16']);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/cancelar")
            ->assertStatus(409)->assertJsonPath('precisa_confirmar', true)
            ->assertJsonPath('agendados.0.formato', '9:16')->assertJsonPath('agendados.0.draft_id', $d['9:16']->id)
            ->assertJsonCount(1, 'agendados');

        $this->assertSame(Estados::ESTOQUE, $r->refresh()->estado);
        $this->assertSame('scheduled', $d['9:16']->refresh()->publish['state']);
        $this->assertNotNull($d['9:16']->scheduled_at);
    }

    public function test_cancelar_confirmando_desmarca_os_agendamentos_e_nada_publica(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::ESTOQUE);
        // Os dois com horário já vencido: o PublishDue publicaria os dois se sobrasse algum.
        foreach ($d as $x) {
            $this->marcarAgendado($x, '-1 minute');
        }

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/cancelar", ['cancelar_agendamentos' => true])
            ->assertOk()->assertJsonCount(2, 'agendamentos_cancelados');

        $this->assertSame(Estados::RECUSADA, $r->refresh()->estado);
        foreach ($d as $x) {
            $this->assertNull($x->refresh()->publish);
            $this->assertNull($x->scheduled_at);
        }
        $this->artisan('reachyn:publish-due')->assertSuccessful();
        Queue::assertNotPushed(PublishDraftJob::class);
    }

    public function test_cancelar_confirmando_guarda_a_memoria_do_que_ja_foi_ao_ar(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::ESTOQUE);
        $feito = [['key' => 'k', 'platform' => 'youtube', 'id' => 'yt1', 'profile_id' => 1, 'profile' => 'P']];
        $d['9:16']->update(['publish' => ['state' => 'scheduled', 'platforms' => ['youtube'], 'done' => $feito], 'scheduled_at' => now()->addDay()]);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/cancelar", ['cancelar_agendamentos' => true])->assertOk();

        $this->assertSame(['done' => $feito], $d['9:16']->refresh()->publish);
    }

    public function test_recusar_no_portao_tambem_nao_esconde_formato_agendado(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::AGUARDANDO_PACOTE);
        $this->marcarAgendado($d['16:9']);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/recusar", ['motivo' => 'x'])
            ->assertStatus(409)->assertJsonPath('agendados.0.formato', '16:9');
        $this->assertSame(Estados::AGUARDANDO_PACOTE, $r->refresh()->estado);
        $this->assertSame('scheduled', $d['16:9']->refresh()->publish['state']);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/recusar", ['cancelar_agendamentos' => true])->assertOk();
        $this->assertSame(Estados::RECUSADA, $r->refresh()->estado);
        $this->assertNull($d['16:9']->refresh()->publish);
    }

    public function test_limpar_nao_esconde_peca_com_formato_agendado(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::FALHOU);
        $this->marcarAgendado($d['16:9']);
        $p = $r->piloto;

        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/limpar")->assertOk()
            ->assertJsonPath('arquivadas', 0)->assertJsonPath('com_agendamento.0.id', $r->id)
            ->assertJsonPath('com_agendamento.0.agendados.0.formato', '16:9');
        $this->assertNull($r->refresh()->arquivada_em);
        $this->assertSame('scheduled', $d['16:9']->refresh()->publish['state']);

        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/limpar", ['cancelar_agendamentos' => true])->assertOk()
            ->assertJsonPath('arquivadas', 1)->assertJsonPath('agendamentos_cancelados', 1);
        $this->assertNotNull($r->refresh()->arquivada_em);
        $this->assertNull($d['16:9']->refresh()->publish);
    }

    public function test_limpar_com_em_andamento_tambem_confere_o_agendamento(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::ESTOQUE);
        $this->marcarAgendado($d['9:16']);
        $p = $r->piloto;

        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/limpar", ['incluir_em_andamento' => true])->assertOk()
            ->assertJsonPath('canceladas', 0)->assertJsonPath('com_agendamento.0.id', $r->id);
        $this->assertSame(Estados::ESTOQUE, $r->refresh()->estado);

        $this->actingAs($this->dono)->postJson("/api/piloto/{$p->id}/limpar", ['incluir_em_andamento' => true, 'cancelar_agendamentos' => true])->assertOk()
            ->assertJsonPath('canceladas', 1);
        $this->assertSame(Estados::RECUSADA, $r->refresh()->estado);
        $this->assertNull($d['9:16']->refresh()->publish);
    }

    // ───────────── Revisão 8, B4: decisão e pacotes numa transação só ─────────────

    public function test_erro_no_segundo_formato_nao_grava_nenhum_pacote(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::AGUARDANDO_PACOTE);
        $dados = $r->dados;
        $dados['pecas']['16:9']['draft_id'] = 999999; // rascunho some
        $dados['pecas']['16:9']['filme_url'] = ''; // (sem filme conferido, para chegar à validação do pacote)
        $r->update(['dados' => $dados]);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", [
            'pacotes' => ['9:16' => ['titulo_escolhido' => 'Novo 9:16', 'descricao' => 'D']],
            'versao' => PilotoController::versaoDoPacote($r->refresh()),
        ])->assertStatus(422);

        $this->assertSame(Estados::AGUARDANDO_PACOTE, $r->refresh()->estado);
        $this->assertNull($d['9:16']->refresh()->pacote);
        $this->assertSame('Texto.', $d['9:16']->texts['youtube']);
        $this->assertSame('T 9:16', $r->dados['pecas']['9:16']['pacote']['titulo_escolhido']);
    }

    public function test_falha_ao_gravar_o_segundo_formato_desfaz_o_primeiro(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::AGUARDANDO_PACOTE);
        $segundo = $d['16:9']->id;
        Draft::updating(function (Draft $x) use ($segundo) {
            if ($x->id === $segundo) {
                throw new \RuntimeException('banco caiu no 2º formato');
            }
        });

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", [
            'pacotes' => ['9:16' => ['titulo_escolhido' => 'Novo 9:16', 'descricao' => 'D1'], '16:9' => ['titulo_escolhido' => 'Novo 16:9', 'descricao' => 'D2']],
            'versao' => PilotoController::versaoDoPacote($r->refresh()),
        ])->assertStatus(422)->assertJsonPath('error', fn ($e) => str_starts_with($e, 'Pacote 16:9'));

        $this->assertSame(Estados::AGUARDANDO_PACOTE, $r->refresh()->estado);
        $this->assertNull($d['9:16']->refresh()->pacote, 'o 9:16 volta ao que era');
        $this->assertSame('Texto.', $d['9:16']->texts['youtube']);
        $this->assertSame('T 9:16', $r->dados['pecas']['9:16']['pacote']['titulo_escolhido']);
    }

    public function test_aprovar_pacote_sem_versao_responde_422_com_a_versao_atual_e_o_material(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::AGUARDANDO_PACOTE);
        $versao = PilotoController::versaoDoPacote($r->refresh());

        $res = $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", [
            'pacotes' => ['9:16' => ['titulo_escolhido' => 'Sem versão', 'descricao' => 'D']],
        ])->assertStatus(422)->assertJsonPath('precisa_versao', true)->assertJsonPath('versao_pacote', $versao)
            ->assertJsonStructure(['material_pacote' => ['filmes', 'perfis', 'redes']]);
        $this->assertSame(PilotoController::materialDoPacote($r->refresh()), $res->json('material_pacote'));

        // Nada foi gravado: a rodada segue esperando e nenhum texto mudou.
        $this->assertSame(Estados::AGUARDANDO_PACOTE, $r->refresh()->estado);
        $this->assertNull($d['9:16']->refresh()->pacote);
        // Versão vazia ou só espaços também não vale.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", ['versao' => ''])->assertStatus(422)->assertJsonPath('precisa_versao', true);
        // Com a versão atual, aprova.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", ['versao' => $versao])->assertOk();
    }

    public function test_duas_aprovacoes_divergentes_so_a_vencedora_fica_visivel(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::AGUARDANDO_PACOTE);
        $versao = $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()->json('itens.0.versao_pacote');
        $this->assertNotEmpty($versao);

        $a = ['pacotes' => ['9:16' => ['titulo_escolhido' => 'Vencedora 9:16', 'descricao' => 'DA'], '16:9' => ['titulo_escolhido' => 'Vencedora 16:9', 'descricao' => 'DA2']], 'versao' => $versao];
        $b = ['pacotes' => ['9:16' => ['titulo_escolhido' => 'Perdedora 9:16', 'descricao' => 'DB'], '16:9' => ['titulo_escolhido' => 'Perdedora 16:9', 'descricao' => 'DB2']], 'versao' => $versao];
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", $a)->assertOk();
        // A outra aba ainda tinha o estado e a versão antigos.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", $b)->assertStatus(409);

        $r->refresh();
        $this->assertSame(Estados::ESTOQUE, $r->estado);
        foreach (['9:16', '16:9'] as $f) {
            $this->assertSame('Vencedora '.$f, $d[$f]->refresh()->pacote['titulo_escolhido']);
            $this->assertSame('Vencedora '.$f, $r->dados['pecas'][$f]['pacote']['titulo_escolhido']);
        }
        $this->assertStringContainsString('DA', $d['9:16']->texts['youtube']);
        $this->assertStringNotContainsString('DB', $d['9:16']->texts['youtube']);
        // E o que a Agenda usa: o título da rodada.
        $this->tique();
        $this->assertSame('Vencedora 9:16', $d['9:16']->refresh()->publish['youtube_title']);
        $this->assertSame('Vencedora 16:9', $d['16:9']->refresh()->publish['youtube_title']);
    }

    public function test_versao_antiga_do_pacote_e_recusada_sem_gravar(): void
    {
        [$r, $d] = $this->rodadaComDoisFormatos(Estados::AGUARDANDO_PACOTE);
        $versao = $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->json('itens.0.versao_pacote');
        $dados = $r->dados;
        $dados['pecas']['9:16']['pacote']['titulo_escolhido'] = 'Outra aba mudou';
        $r->update(['dados' => $dados]);

        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", ['versao' => $versao,
            'pacotes' => ['9:16' => ['titulo_escolhido' => 'Minha', 'descricao' => 'D']]])->assertStatus(409);

        $this->assertSame(Estados::AGUARDANDO_PACOTE, $r->refresh()->estado);
        $this->assertNull($d['9:16']->refresh()->pacote);
    }
    // ───────────── Revisão 9, C4: a versão cobre filme e destinos ─────────────

    public function test_versao_do_pacote_muda_com_o_filme(): void
    {
        [$r] = $this->rodadaComDoisFormatos(Estados::AGUARDANDO_PACOTE);
        $v1 = $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()->json('itens.0.versao_pacote');
        $dados = $r->dados;
        $dados['pecas']['9:16']['filme_url'] = self::BASE.'/filme-novo.mp4';
        $r->update(['dados' => $dados]);

        $res = $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk();
        $this->assertNotSame($v1, $res->json('itens.0.versao_pacote'));
        $res->assertJsonPath('itens.0.material_pacote.filmes.9:16', self::BASE.'/filme-novo.mp4');
    }

    public function test_versao_do_pacote_muda_com_o_perfil_aprovado_e_as_redes(): void
    {
        [$r] = $this->rodadaComDoisFormatos(Estados::AGUARDANDO_PACOTE);
        $dados = $r->dados;
        $dados['aprovado'] = ['perfis' => [$this->perfil->id], 'redes' => ['9:16' => ['youtube'], '16:9' => ['youtube']], 'formatos' => ['9:16', '16:9'], 'dia' => 0];
        $r->update(['dados' => $dados]);
        $v1 = $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->assertOk()->json('itens.0.versao_pacote');

        $dados['aprovado']['redes']['9:16'] = ['youtube', 'tiktok'];
        $r->update(['dados' => $dados]);
        $v2 = $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->json('itens.0.versao_pacote');
        $this->assertNotSame($v1, $v2);

        $dados['aprovado']['perfis'] = [999999];
        $r->update(['dados' => $dados]);
        $v3 = $this->actingAs($this->dono)->getJson('/api/piloto/aprovar')->json('itens.0.versao_pacote');
        $this->assertNotSame($v2, $v3);

        // A versão do filme trocado vale como recusa de uma aprovação com a versão antiga.
        $this->actingAs($this->dono)->postJson("/api/piloto/rodadas/{$r->id}/aprovar-pacote", ['versao' => $v1])->assertStatus(409);
        $this->assertSame(Estados::AGUARDANDO_PACOTE, $r->refresh()->estado);
    }
}
