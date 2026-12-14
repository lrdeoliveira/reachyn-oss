<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ElementController;
use App\Models\Approval;
use App\Models\AssetVersion;
use App\Models\Character;
use App\Models\Draft;
use App\Models\Element;
use App\Models\Piloto;
use App\Models\Profile;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\Pronuncia;
use App\Models\Publication;
use App\Models\Scenario;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\Piloto\EstudioInterno;
use App\Services\Piloto\PilotoMotor;
use App\Support\MarcaAtiva;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Marca ATIVA em toda requisição: a web manda `X-Tenant-Id` e o controller tem de gravar e ler NA
 * MARCA ATIVA, não na marca padrão do usuário (`users.tenant_id`). Antes, numa organização com 2
 * marcas, estando na B a leitura filtrava a B (TenantScope) mas a gravação ia para a A, e com RLS
 * o Postgres recusava. Aqui: uma org com duas marcas (A = padrão do usuário, B) e uma terceira
 * marca de OUTRA organização, que nunca pode ser alcançada pelo header.
 */
class MarcaAtivaTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    private Tenant $alheia;

    private User $cliente;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 200)]);
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create(['organization_id' => $this->a->organization_id]);
        $this->alheia = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->a->id, 'organization_id' => $this->a->organization_id, 'role' => 'client']);
        $this->operador = User::factory()->create(['tenant_id' => $this->a->id, 'organization_id' => $this->a->organization_id, 'role' => 'operator']);
    }

    /** Cliente na marca B (header). */
    private function naB(): static
    {
        return $this->flushHeaders()->actingAs($this->cliente)->withHeaders(['X-Tenant-Id' => (string) $this->b->id]);
    }

    private function naA(): static
    {
        // withHeaders é persistente no teste: sem flush a marca B vazaria para a chamada "sem header".
        return $this->flushHeaders()->actingAs($this->cliente);
    }

    public function test_helper_resolve_header_da_mesma_org_e_ignora_de_outra(): void
    {
        $req = fn (?int $id) => tap(Request::create('/x'), function ($r) use ($id) {
            $r->setUserResolver(fn () => $this->cliente);
            if ($id) {
                $r->headers->set('X-Tenant-Id', (string) $id);
            }
        });

        $this->assertSame($this->a->id, MarcaAtiva::id($req(null)));
        $this->assertSame($this->b->id, MarcaAtiva::id($req($this->b->id)));
        $this->assertSame($this->b->id, MarcaAtiva::de($req($this->b->id))->id);
        $this->assertSame($this->a->id, MarcaAtiva::id($req($this->alheia->id)), 'marca de outra org é ignorada');
        $this->assertSame($this->a->id, MarcaAtiva::id($this->cliente));

        $semMarca = User::factory()->create(['tenant_id' => null, 'organization_id' => null, 'role' => 'client']);
        $this->assertNull(MarcaAtiva::id($semMarca));
        $this->expectException(NotFoundHttpException::class);
        MarcaAtiva::obrigatoria($semMarca);
    }

    public function test_elemento_crud_na_marca_b_nunca_toca_a(): void
    {
        $id = (int) $this->naB()->postJson('/api/elements', ['name' => 'Lanterna', 'categoria' => 'prop'])->assertCreated()->json('element.id');
        $this->assertSame($this->b->id, (int) Element::withoutGlobalScopes()->find($id)->tenant_id);

        $this->naB()->getJson('/api/elements')->assertOk()->assertJsonFragment(['name' => 'Lanterna']);
        $this->naA()->getJson('/api/elements')->assertOk()->assertJsonMissing(['name' => 'Lanterna']);

        $this->naB()->patchJson("/api/elements/{$id}", ['name' => 'Lanterna 2'])->assertOk();
        $this->assertSame('Lanterna 2', Element::withoutGlobalScopes()->find($id)->name);
        $this->naA()->patchJson("/api/elements/{$id}", ['name' => 'invasão'])->assertNotFound();

        $this->naB()->deleteJson("/api/elements/{$id}")->assertOk();
        $this->assertNull(Element::withoutGlobalScopes()->find($id));
        $this->assertSame(0, Element::withoutGlobalScopes()->where('tenant_id', $this->a->id)->count());
    }

    public function test_sem_header_vale_a_marca_padrao_e_header_de_outra_org_e_ignorado(): void
    {
        $semHeader = (int) $this->naA()->postJson('/api/elements', ['name' => 'Padrão'])->assertCreated()->json('element.id');
        $this->assertSame($this->a->id, (int) Element::withoutGlobalScopes()->find($semHeader)->tenant_id);

        $alheio = (int) $this->flushHeaders()->actingAs($this->cliente)->withHeaders(['X-Tenant-Id' => (string) $this->alheia->id])
            ->postJson('/api/elements', ['name' => 'Tentativa'])->assertCreated()->json('element.id');
        $this->assertSame($this->a->id, (int) Element::withoutGlobalScopes()->find($alheio)->tenant_id, 'header de outra org cai na marca padrão');
        $this->assertSame(0, Element::withoutGlobalScopes()->where('tenant_id', $this->alheia->id)->count());
    }

    public function test_personagem_cenario_e_prompt_na_marca_b(): void
    {
        $c = (int) $this->naB()->postJson('/api/characters', ['name' => 'Mel'])->assertCreated()->json('character.id');
        $this->assertSame($this->b->id, (int) Character::withoutGlobalScopes()->find($c)->tenant_id);
        $this->naB()->getJson("/api/characters/{$c}")->assertOk();
        $this->naA()->getJson("/api/characters/{$c}")->assertNotFound();
        $this->naB()->patchJson("/api/characters/{$c}", ['name' => 'Mel B'])->assertOk();
        $this->naB()->deleteJson("/api/characters/{$c}")->assertOk();
        $this->assertNull(Character::withoutGlobalScopes()->find($c));

        $s = (int) $this->naB()->postJson('/api/scenarios', ['name' => 'Praia'])->assertCreated()->json('scenario.id');
        $this->assertSame($this->b->id, (int) Scenario::withoutGlobalScopes()->find($s)->tenant_id);
        $this->naA()->patchJson("/api/scenarios/{$s}", ['name' => 'x'])->assertNotFound();
        $this->naB()->patchJson("/api/scenarios/{$s}", ['name' => 'Praia 2'])->assertOk();
        $this->naB()->deleteJson("/api/scenarios/{$s}")->assertOk();

        $p = (int) $this->naB()->postJson('/api/prompts', ['title' => 'T', 'content' => 'conteúdo'])->assertCreated()->json('prompt.id');
        $this->assertSame($this->b->id, (int) Prompt::withoutGlobalScopes()->find($p)->tenant_id);
        $this->naB()->patchJson("/api/prompts/{$p}", ['title' => 'T2'])->assertOk();
        $this->naA()->patchJson("/api/prompts/{$p}", ['title' => 'x'])->assertNotFound();
        $this->naB()->getJson('/api/prompts')->assertOk()->assertJsonFragment(['title' => 'T2']);
        $this->naA()->getJson('/api/prompts')->assertOk()->assertJsonMissing(['title' => 'T2']);
        $this->naB()->deleteJson("/api/prompts/{$p}")->assertOk();
    }

    public function test_projeto_cena_e_plano_na_marca_b(): void
    {
        $proj = (int) $this->naB()->postJson('/api/projects', ['name' => 'Filme'])->assertCreated()->json('project.id');
        $this->assertSame($this->b->id, (int) Project::withoutGlobalScopes()->find($proj)->tenant_id);
        $this->naA()->patchJson("/api/projects/{$proj}", ['name' => 'x'])->assertNotFound();

        $cena = (int) $this->naB()->postJson('/api/scenes', ['project_id' => $proj, 'local' => 'Sala'])->assertCreated()->json('scene.id');
        $this->assertSame($this->b->id, (int) Scene::withoutGlobalScopes()->find($cena)->tenant_id);
        // Da marca A o projeto da B não existe: a cena não nasce.
        $this->naA()->postJson('/api/scenes', ['project_id' => $proj])->assertNotFound();

        $plano = (int) $this->naB()->postJson('/api/shots', ['scene_id' => $cena])->assertCreated()->json('shot.id');
        $this->assertSame($this->b->id, (int) Shot::withoutGlobalScopes()->find($plano)->tenant_id);
        $this->naB()->getJson("/api/shots/{$plano}")->assertOk();
        $this->naA()->getJson("/api/shots/{$plano}")->assertNotFound();
        $this->naB()->deleteJson("/api/shots/{$plano}")->assertOk();
        $this->naB()->deleteJson("/api/scenes/{$cena}")->assertOk();
        $this->naB()->deleteJson("/api/projects/{$proj}")->assertOk();
        $this->assertSame(0, Project::withoutGlobalScopes()->count());
    }

    public function test_rascunho_do_studio_e_versao_de_asset_na_marca_b(): void
    {
        $d = (int) $this->naB()->postJson('/api/studio/draft', ['keyword' => 'tema da B'])->assertOk()->json('draftId');
        $this->assertSame($this->b->id, (int) Draft::withoutGlobalScopes()->find($d)->tenant_id);
        $this->naB()->getJson("/api/studio/draft?id={$d}")->assertOk();
        $this->naA()->getJson("/api/studio/draft?id={$d}")->assertStatus(404);

        $el = Element::create(['tenant_id' => $this->b->id, 'name' => 'Chave', 'categoria' => 'prop']);
        AssetVersion::create(['tenant_id' => $this->b->id, 'owner_type' => 'element', 'owner_id' => $el->id, 'campo' => 'image_url', 'url' => 'https://x/1.png']);
        $this->naB()->getJson("/api/asset-versions?tipo=element&id={$el->id}")->assertOk()->assertJsonCount(1);
        $this->naA()->getJson("/api/asset-versions?tipo=element&id={$el->id}")->assertNotFound();
    }

    public function test_pronuncia_e_conexoes_so_da_marca_ativa(): void
    {
        $id = (int) $this->naB()->postJson('/api/pronuncias', ['palavra' => 'Reachyn', 'fala' => 'rítchin'])->assertCreated()->json('pronuncia.id');
        $this->assertSame($this->b->id, (int) Pronuncia::withoutGlobalScopes()->find($id)->tenant_id);
        $this->naA()->patchJson("/api/pronuncias/{$id}", ['fala' => 'x'])->assertNotFound();
        $this->naB()->deleteJson("/api/pronuncias/{$id}")->assertOk();

        Profile::create(['tenant_id' => $this->a->id, 'name' => 'Perfil da A', 'zernio_profile_id' => 'zA', 'is_default' => true]);
        Profile::create(['tenant_id' => $this->b->id, 'name' => 'Perfil da B', 'zernio_profile_id' => 'zB', 'is_default' => true]);
        $nomes = fn ($res) => collect($res->json('profiles'))->pluck('name')->all();
        $this->assertSame(['Perfil da B'], $nomes($this->naB()->getJson('/api/connections')->assertOk()));
        $this->assertSame(['Perfil da A'], $nomes($this->naA()->getJson('/api/connections')->assertOk()));
    }

    public function test_piloto_nasce_na_marca_ativa_e_so_aceita_perfis_dela(): void
    {
        $pa = Profile::create(['tenant_id' => $this->a->id, 'name' => 'A', 'zernio_profile_id' => 'zA', 'is_default' => true]);
        $pb = Profile::create(['tenant_id' => $this->b->id, 'name' => 'B', 'zernio_profile_id' => 'zB', 'is_default' => true]);
        $base = ['nome' => 'Piloto', 'assunto' => 'tecnologia', 'videos_por_semana' => 3, 'formatos' => ['9:16'], 'config' => ['semana' => [1 => ['estilo' => ''], 3 => ['estilo' => ''], 5 => ['estilo' => '']]]];
        $naB = fn () => $this->flushHeaders()->actingAs($this->operador)->withHeaders(['X-Tenant-Id' => (string) $this->b->id]);

        $naB()->postJson('/api/piloto', $base + ['profile_ids' => [$pa->id]])->assertStatus(422); // perfil da A não vale na B
        $id = (int) $naB()->postJson('/api/piloto', $base + ['profile_ids' => [$pb->id]])->assertOk()->json('piloto.id');
        $this->assertSame($this->b->id, (int) Piloto::withoutGlobalScopes()->find($id)->tenant_id);
        $naB()->getJson('/api/piloto')->assertOk()->assertJsonCount(1, 'pilotos');
        $this->flushHeaders()->actingAs($this->operador)->getJson('/api/piloto')->assertOk()->assertJsonCount(0, 'pilotos');
    }

    public function test_publicacao_e_aprovacao_so_da_marca_ativa(): void
    {
        $pubB = Publication::create(['tenant_id' => $this->b->id, 'source_type' => 'draft', 'source_id' => 1, 'keyword' => 'da B', 'status' => 'publicado', 'published_at' => now()]);
        $pubA = Publication::create(['tenant_id' => $this->a->id, 'source_type' => 'draft', 'source_id' => 2, 'keyword' => 'da A', 'status' => 'publicado', 'published_at' => now()]);
        $res = $this->naB()->getJson('/api/publications')->assertOk();
        $this->assertSame(['da B'], collect($res->json('items') ?? $res->json('data') ?? [])->pluck('keyword')->all());
        $this->naB()->getJson("/api/publications/{$pubA->id}")->assertStatus(404);
        $this->naA()->deleteJson("/api/publications/{$pubB->id}")->assertStatus(404);
        $this->naB()->deleteJson("/api/publications/{$pubB->id}")->assertOk();

        $ap = (int) $this->naB()->postJson('/api/approvals', ['keyword' => 'aprovar na B'])->assertCreated()->json('id');
        $this->assertSame($this->b->id, (int) Approval::withoutGlobalScopes()->find($ap)->tenant_id);
        $this->naA()->postJson("/api/approvals/{$ap}/reject")->assertStatus(404);
        $this->naB()->postJson("/api/approvals/{$ap}/reject")->assertOk();
    }

    public function test_estudio_interno_chama_o_controller_na_marca_do_pedido_e_nao_na_padrao_do_usuario(): void
    {
        $estudio = app(EstudioInterno::class);

        $res = $estudio->naMarca($this->b->id)->chamar($this->operador, ElementController::class, 'store', ['name' => 'Do piloto']);
        $this->assertTrue($res['ok'], $res['erro']);
        $this->assertSame($this->b->id, (int) Element::withoutGlobalScopes()->where('name', 'Do piloto')->value('tenant_id'));

        // Sem marca explícita: a padrão do usuário (comportamento anterior).
        $estudio->chamar($this->operador, ElementController::class, 'store', ['name' => 'Padrão']);
        $this->assertSame($this->a->id, (int) Element::withoutGlobalScopes()->where('name', 'Padrão')->value('tenant_id'));

        // Marca de OUTRA organização é ignorada (cai na padrão do usuário).
        $estudio->naMarca($this->alheia->id)->chamar($this->operador, ElementController::class, 'store', ['name' => 'Alheia']);
        $this->assertSame($this->a->id, (int) Element::withoutGlobalScopes()->where('name', 'Alheia')->value('tenant_id'));
    }

    public function test_dono_do_piloto_pode_operar_marca_da_mesma_org_mas_nao_de_outra(): void
    {
        $motor = app(PilotoMotor::class);
        $pode = new \ReflectionMethod($motor, 'donoPodeNaMarca');
        $piloto = fn (Tenant $t) => new Piloto(['tenant_id' => $t->id]);

        $this->assertTrue($pode->invoke($motor, $this->operador, $piloto($this->a)));
        $this->assertTrue($pode->invoke($motor, $this->operador, $piloto($this->b)), 'outra marca da mesma org');
        $this->assertFalse($pode->invoke($motor, $this->operador, $piloto($this->alheia)), 'marca de outra org');
    }
}
