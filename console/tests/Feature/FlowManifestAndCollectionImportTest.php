<?php

namespace Tests\Feature;

use App\Models\AnimationProject;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FlowManifestAndCollectionImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_modo_documentario_registrado_e_narrado(): void
    {
        $this->assertContains('documentario', AnimationProject::MODES);

        $project = new AnimationProject(['mode' => 'documentario']);
        $this->assertTrue($project->isNarrated());
    }

    public function test_flow_manifest_endpoint(): void
    {
        Storage::fake('media');
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $project = AnimationProject::create([
            'tenant_id' => $tenant->id,
            'title' => 'Segunda Guerra Mundial em 1 Minuto',
            'mode' => 'documentario',
            'sequence_mode' => 'solto',
            'style' => 'documentario',
            'aspect' => '16:9',
            'script' => 'Em setembro de 1939 começou a Segunda Guerra Mundial...',
            'storyboard' => [
                [
                    'action' => 'Tanques cruzando a fronteira',
                    'setting' => 'Campos nublados da Polônia',
                    'camera' => 'slow camera push in',
                    'voiceover' => 'Em setembro de 1939 a guerra começou.',
                ],
                [
                    'action' => 'Aviões voando entre nuvens',
                    'setting' => 'Céus de Londres',
                    'camera' => 'panning aerial shot',
                    'voiceover' => 'Em poucos meses a Europa estava em chamas.',
                ],
            ],
            'status' => 'storyboard',
        ]);

        $response = $this->actingAs($user)->getJson("/api/animation/{$project->id}/flow-manifest");

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('title', 'Segunda Guerra Mundial em 1 Minuto')
            ->assertJsonPath('scenesCount', 2);

        $data = $response->json();
        $this->assertStringContainsString('imagem 001', $data['blocks']['images']);
        $this->assertStringContainsString('Animate imagem 001 with Omni Flash, 10 seconds', $data['blocks']['videos']);
        $this->assertStringContainsString('Em setembro de 1939', $data['blocks']['narration_clean']);
    }

    public function test_import_collection_com_video(): void
    {
        Storage::fake('media');
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $project = AnimationProject::create([
            'tenant_id' => $tenant->id,
            'title' => 'Documentário Teste',
            'mode' => 'documentario',
            'sequence_mode' => 'solto',
            'style' => 'documentario',
            'aspect' => '16:9',
            'script' => 'Roteiro de teste para importação...',
            'storyboard' => [
                [
                    'action' => 'Cena 1',
                    'setting' => 'Local 1',
                    'voiceover' => 'Fala 1',
                ],
            ],
            'status' => 'storyboard',
        ]);

        $file = UploadedFile::fake()->create('001.mp4', 100, 'video/mp4');

        $response = $this->actingAs($user)->postJson("/api/animation/{$project->id}/import-collection", [
            'file' => $file,
        ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('imported_videos', 1);

        $project->refresh();
        $this->assertEquals('ready', $project->storyboard[0]['video_status']);
        $this->assertNotEmpty($project->storyboard[0]['video_url']);
    }
}
