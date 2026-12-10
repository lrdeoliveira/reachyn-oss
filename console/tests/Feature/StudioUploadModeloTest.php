<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * POST /api/studio/upload aceita o nome do modelo que gerou o arquivo (rótulo da galeria).
 * Quem usa: o comfy-galeria (script externo, fora deste repositório), que traz as saídas do ComfyUI.
 */
class StudioUploadModeloTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->user = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'operator']);
        Storage::fake('media');
    }

    private function envia(array $extra = []): array
    {
        $res = $this->actingAs($this->user)->post('/api/studio/upload', [
            'kind' => 'image',
            'file' => UploadedFile::fake()->image('saida.png', 64, 64),
        ] + $extra, ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertTrue($res['ok']);

        return $res['media'][0];
    }

    public function test_modelo_informado_vai_para_a_galeria(): void
    {
        $item = $this->envia(['model' => 'z_image_turbo_bf16 (servidor remoto)']);

        $this->assertSame('z_image_turbo_bf16 (servidor remoto)', $item['model']);
        $this->assertSame('upload', $item['origin']);
    }

    public function test_sem_modelo_segue_como_enviado(): void
    {
        $item = $this->envia();

        $this->assertArrayNotHasKey('model', $item);
        $this->assertSame('upload', $item['origin']);
    }

    public function test_modelo_e_limpo_e_cortado(): void
    {
        $item = $this->envia(['model' => "<b>x</b>\n".str_repeat('a', 200)]);

        $this->assertStringNotContainsString('<', $item['model']);
        $this->assertStringNotContainsString("\n", $item['model']);
        $this->assertSame(80, mb_strlen($item['model']));
    }
}
