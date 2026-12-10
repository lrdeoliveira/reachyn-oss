<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Support\Skills;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 🧠 Skills do Vídeo: regras de ofício por etapa, white-label e aplicadas só onde cabem. */
class SkillsTest extends TestCase
{
    use RefreshDatabase;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $t = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $t->id, 'organization_id' => $t->organization_id, 'role' => 'client']);
        config(['services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
    }

    public function test_endpoint_so_devolve_nome_etapa_e_tipo_sem_fonte_nem_regra(): void
    {
        $r = $this->actingAs($this->cliente)->getJson('/api/skills')->assertOk();
        $proibido = '/rfstack|budo|antares|fox-|multim[ií]dia|openai|gemini|minimax|midjourney|higgsfield/i';
        $this->assertDoesNotMatchRegularExpression($proibido, $r->getContent());
        foreach ($r->json('skills') as $s) {
            $this->assertSame(['id', 'nome', 'etapa', 'tipo'], array_keys($s));
            $this->assertContains($s['etapa'], ['roteiro', 'storyboard', 'montar', 'filme']);
        }
        $this->assertContains('quadro-aprovado-antes-de-animar', array_column($r->json('skills'), 'id'));
    }

    public function test_texto_das_regras_nao_cita_a_origem(): void
    {
        $proibido = '/rfstack|budo|antares|fox-|multim[ií]dia/i';
        foreach (['gancho-forte', 'fecho-que-conclui', 'quadro-em-prosa-limpa', 'camera-pelo-estilo'] as $id) {
            $this->assertDoesNotMatchRegularExpression($proibido, Skills::achar($id)['regra']);
        }
        $this->assertStringContainsString('2 primeiros segundos', Skills::regrasDoRoteiro());
    }

    public function test_roteiro_generico_leva_as_regras_de_oficio_e_o_vox_nao(): void
    {
        Http::fake(['*/v1/beats' => Http::response(['beats' => [['caption' => 'a', 'script' => 'x', 'image_prompt' => 'p']]], 200)]);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-roteiro', ['prompt' => 'tema', 'style' => 'cinematografico', 'script_rules' => 'termine com um número'])->assertOk();
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/beats')
            && str_contains((string) ($req->data()['extra_rules'] ?? ''), '2 primeiros segundos')
            && str_contains((string) ($req->data()['extra_rules'] ?? ''), 'termine com um número'));

        Http::fake(['*/v1/beats' => Http::response(['beats' => [['caption' => 'a', 'script' => 'x', 'image_prompt' => 'p']]], 200)]);
        $this->actingAs($this->cliente)->postJson('/api/studio/vox-roteiro', ['prompt' => 'tema', 'style' => 'vox'])->assertOk();
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/beats')
            && ($req->data()['preset'] ?? null) === 'vox' && ! isset($req->data()['extra_rules']));
    }
}
