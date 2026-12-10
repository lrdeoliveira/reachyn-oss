<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 📚 Plano Physia R1: o roteiro de vídeo recebe o material da pesquisa do rascunho. */
class RoteiroComPesquisaTest extends TestCase
{
    use RefreshDatabase;

    public function test_material_da_pesquisa_vai_ao_engine_e_fatos_sem_lastro_voltam(): void
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $cliente = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        $d = Draft::factory()->create(['tenant_id' => $marca->id, 'research' => ['summary' => 'resumo', 'brief' => 'IBGE: desemprego de 6,2%']]);

        Http::fake(['*/v1/beats' => Http::response(['beats' => [['caption' => 'c', 'script' => 's', 'image_prompt' => 'i']], 'fatos_sem_lastro' => ['37%']])]);

        $this->actingAs($cliente)->postJson('/api/studio/vox-roteiro', ['prompt' => 'desemprego', 'draftId' => $d->id])
            ->assertOk()->assertJson(['ok' => true, 'com_pesquisa' => true, 'fatos_sem_lastro' => ['37%']]);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/beats') && $req['material'] === 'IBGE: desemprego de 6,2%');
        $this->assertSame(1, DB::table('sinais_de_uso')->where('evento', 'roteiro_gerado')->count());
    }

    public function test_sem_rascunho_nao_manda_material(): void
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $cliente = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        Http::fake(['*/v1/beats' => Http::response(['beats' => [['caption' => 'c', 'script' => 's', 'image_prompt' => 'i']]])]);

        $this->actingAs($cliente)->postJson('/api/studio/vox-roteiro', ['prompt' => 'tema'])->assertOk()->assertJson(['com_pesquisa' => false]);
        Http::assertSent(fn ($req) => ! isset($req['material']));
    }

    public function test_rascunho_de_outra_marca_nao_vaza(): void
    {
        $outra = Draft::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'research' => ['brief' => 'segredo']]);
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $cliente = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        Http::fake();

        $this->actingAs($cliente)->postJson('/api/studio/vox-roteiro', ['prompt' => 'tema', 'draftId' => $outra->id])->assertNotFound();
        Http::assertNothingSent();
    }
}
