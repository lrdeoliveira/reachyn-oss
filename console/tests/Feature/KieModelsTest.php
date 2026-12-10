<?php

namespace Tests\Feature;

use App\Http\Resources\GenModelResource;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Services\GenerationKeys;
use App\Support\GenPayload;
use Database\Seeders\CurrentModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class KieModelsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        $this->operador = User::factory()->create([
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => 'operator',
        ]);
    }

    public function test_migracao_e_seeder_cadastram_modelos_kie_com_nomes_claros(): void
    {
        $this->seed(CurrentModelsSeeder::class);

        // Kling 3.0 Pro (Vídeo)
        $kling = GenModel::where('slug', 'vid-kie-kling-3-pro')->first();
        $this->assertNotNull($kling);
        $this->assertSame('kie', $kling->provider);
        $this->assertSame('Kling 3.0 Pro (Cinema · Multi-Shots & 1080p)', $kling->display_name);
        $this->assertSame(90, $kling->cost_credits);
        // Inativo desde a migração 2026_12_05_160000 (agregador sem chave); segue no catálogo.
        $this->assertFalse($kling->is_active);
        $this->assertTrue($kling->isClipCapable());
        $this->assertTrue($kling->isTailCapable());

        // Seedance 1.5 Pro (Vídeo Custo-Benefício)
        $seedancePro = GenModel::where('slug', 'vid-kie-seedance-pro')->first();
        $this->assertNotNull($seedancePro);
        $this->assertSame('kie', $seedancePro->provider);
        $this->assertSame('Seedance 1.5 Pro (Equilibrado · Custo-Benefício)', $seedancePro->display_name);
        $this->assertSame(18, $seedancePro->cost_credits);
        $this->assertTrue($seedancePro->isClipCapable());

        // OmniHuman 1.5 (Lip Sync)
        $omni = GenModel::where('slug', 'vid-kie-omnihuman')->first();
        $this->assertNotNull($omni);
        $this->assertSame('kie', $omni->provider);
        $this->assertSame('OmniHuman 1.5 (Apresentador · Lip Sync KIE)', $omni->display_name);
        $this->assertSame(135, $omni->cost_credits);

        // Ideogram 2.0 (Imagem)
        $ideogram = GenModel::where('slug', 'img-kie-ideogram-2')->first();
        $this->assertNotNull($ideogram);
        $this->assertSame('kie', $ideogram->provider);
        $this->assertSame('Ideogram 2.0 (Design Gráfico & Tipografia)', $ideogram->display_name);
        $this->assertSame(7, $ideogram->cost_credits);

        // Topaz 4K HDR (Edição)
        $topaz = GenModel::where('slug', 'edit-kie-upscale')->first();
        $this->assertNotNull($topaz);
        $this->assertSame('kie', $topaz->provider);
        $this->assertSame('Topaz 4K HDR (Restauração e Super-Resolução)', $topaz->display_name);
        $this->assertSame(20, $topaz->cost_credits);
    }

    public function test_gen_model_resource_inclui_origem_kie_para_operador(): void
    {
        $this->seed(CurrentModelsSeeder::class);
        $model = GenModel::where('slug', 'vid-kie-kling-3-pro')->firstOrFail();

        $req = Request::create('/api/gen-models', 'GET');
        $req->setUserResolver(fn () => $this->operador);

        $res = (new GenModelResource($model))->toArray($req);

        $this->assertSame('API KIE', $res['origem']);
        $this->assertSame('kling/v3-turbo-text-to-video', $res['real_name']);
        $this->assertSame('nuvem', $res['runs_on']);
        $this->assertArrayNotHasKey('upstream', $res['capabilities'] ?? []);
        $this->assertArrayNotHasKey('kie', $res['capabilities'] ?? []);
    }

    public function test_generation_keys_contem_provedor_kie(): void
    {
        $providers = collect(GenerationKeys::PROVIDERS)->keyBy('key');
        $this->assertTrue($providers->has('kie'));
        $this->assertSame('KIE.ai', $providers['kie']['label']);
        $this->assertTrue(in_array('kie', GenerationKeys::GEN_PROVIDERS['video'], true));
        $this->assertTrue(in_array('kie', GenerationKeys::GEN_PROVIDERS['image'], true));
    }

    public function test_gen_payload_propaga_spec_kie_corretamente(): void
    {
        $spec = [
            'aspect_field' => 'aspect_ratio',
            'refs_field' => 'image_urls',
            'duration_field' => 'duration',
        ];
        $model = new GenModel([
            'slug' => 'vid-kie-kling-3-pro',
            'provider' => 'kie',
            'provider_model_id' => 'kling/v3-turbo-text-to-video',
            'capabilities' => ['kie' => $spec],
        ]);

        $line = GenPayload::videoGenLine($model);

        $this->assertSame('kie', $line['video']['provider']);
        $this->assertSame('kling/v3-turbo-text-to-video', $line['video']['primary']);
        $this->assertEquals($spec, (array) $line['video']['kie']);

        $imgPayload = GenPayload::imagePayloadBase($model);
        $this->assertSame('kie', $imgPayload['provider']);
        $this->assertEquals($spec, (array) $imgPayload['kie']);
    }
}
