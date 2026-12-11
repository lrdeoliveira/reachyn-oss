<?php

namespace Tests\Feature;

use App\Models\Element;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * POST /api/mesh-upload: valida a assinatura "glTF" e, ao aceitar a malha, limpa o erro da rodada
 * anterior (mesh_status/mesh_msg). Achados de 2026-12-11.
 */
class MeshUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Element $elemento;

    protected function setUp(): void
    {
        parent::setUp();
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->user = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        $this->elemento = Element::create([
            'tenant_id' => $marca->id, 'name' => 'Caneca', 'mesh_status' => 'erro', 'mesh_msg' => 'falha antiga',
        ]);
        Storage::fake('media');
    }

    private function envia(string $conteudo)
    {
        return $this->actingAs($this->user)->post('/api/mesh-upload', [
            'tipo' => 'element',
            'id' => $this->elemento->id,
            'file' => UploadedFile::fake()->createWithContent('malha.glb', $conteudo),
        ], ['Accept' => 'application/json']);
    }

    public function test_arquivo_glb_sem_assinatura_gltf_e_recusado_e_nada_muda(): void
    {
        $this->envia('isto nao e um glb')->assertStatus(422);

        $this->elemento->refresh();
        $this->assertNull($this->elemento->mesh_url);
        $this->assertSame('erro', $this->elemento->mesh_status);
    }

    public function test_upload_valido_zera_o_erro_antigo(): void
    {
        $this->envia('glTF'.str_repeat("\0", 32))->assertOk();

        $this->elemento->refresh();
        $this->assertNotNull($this->elemento->mesh_url);
        $this->assertNull($this->elemento->mesh_status);
        $this->assertNull($this->elemento->mesh_msg);
    }
}
