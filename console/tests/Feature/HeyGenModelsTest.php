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

class HeyGenModelsTest extends TestCase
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

    public function test_migracao_e_seeder_cadastram_modelos_heygen(): void
    {
        $this->seed(CurrentModelsSeeder::class);

        $videoModel = GenModel::where('slug', 'vid-heygen-video')->first();
        $this->assertNotNull($videoModel);
        $this->assertSame('heygen', $videoModel->provider);
        $this->assertSame('heygen-video-1', $videoModel->provider_model_id);
        $this->assertSame(35, $videoModel->cost_credits); // 768p × 5 s (2026-12-11)
        $this->assertSame(70, $videoModel->capabilities['heygen']['qualities'][0]['p10']);
        $this->assertTrue($videoModel->is_active);
        $this->assertTrue($videoModel->isClipCapable());

        $avatarModel = GenModel::where('slug', 'vid-heygen-avatar')->first();
        $this->assertNotNull($avatarModel);
        $this->assertSame('heygen', $avatarModel->provider);
        $this->assertSame('heygen-avatar', $avatarModel->provider_model_id);
        $this->assertSame(60, $avatarModel->cost_credits);
        $this->assertFalse($avatarModel->is_active); // substituído pelo Avatar 6 (2026-12-11)
        $this->assertTrue($avatarModel->isClipCapable());
    }

    public function test_gen_model_resource_inclui_origem_heygen_para_operador(): void
    {
        $this->seed(CurrentModelsSeeder::class);
        $model = GenModel::where('slug', 'vid-heygen-video')->firstOrFail();

        $req = Request::create('/api/gen-models', 'GET');
        $req->setUserResolver(fn () => $this->operador);

        $res = (new GenModelResource($model))->toArray($req);

        $this->assertSame('API HeyGen', $res['origem']);
        $this->assertSame('heygen-video-1', $res['real_name']);
        $this->assertSame('nuvem', $res['runs_on']);
        $this->assertArrayNotHasKey('upstream', $res['capabilities'] ?? []);
    }

    public function test_generation_keys_contem_provedor_heygen(): void
    {
        $providers = collect(GenerationKeys::PROVIDERS)->keyBy('key');
        $this->assertTrue($providers->has('heygen'));
        $this->assertSame('HeyGen', $providers['heygen']['label']);
        $this->assertTrue(in_array('heygen', GenerationKeys::GEN_PROVIDERS['video'], true));
    }

    public function test_gen_payload_video_gen_line_propaga_heygen(): void
    {
        $model = new GenModel([
            'slug' => 'vid-heygen-video',
            'provider' => 'heygen',
            'provider_model_id' => 'heygen-video-1',
        ]);

        $line = GenPayload::videoGenLine($model);

        $this->assertSame('heygen', $line['video']['provider']);
        $this->assertSame('heygen-video-1', $line['video']['primary']);
    }
}
