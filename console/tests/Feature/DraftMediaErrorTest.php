<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Models\Draft;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class DraftMediaErrorTest extends TestCase
{
    use RefreshDatabase;

    private function criarUsuario(): User
    {
        $tenant = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();

        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'organization_id' => $tenant->organization_id,
            'role' => 'client',
        ]);
    }

    public function test_generate_video_job_grava_last_media_error_no_cache_e_draft_expoe(): void
    {
        Cache::flush();
        $user = $this->criarUsuario();
        $draft = Draft::withoutGlobalScopes()->create([
            'tenant_id' => $user->tenant_id,
            'keyword' => 'Vídeo teste erro',
            'media' => [],
        ]);

        Http::fake([
            '*/v1/video' => Http::response(['error' => 'parametro invalido'], 400),
        ]);

        $usage = Mockery::mock(UsageService::class);
        $usage->shouldReceive('refund')->once();

        $job = new GenerateVideoJob(
            draftId: $draft->id,
            tenantId: $user->tenant_id,
            endpoint: '/v1/video',
            payload: ['prompt' => 'teste'],
            usageKind: 'video',
            weight: 1,
            style: 'realista',
        );
        $job->handle($usage);

        $res = $this->actingAs($user)
            ->getJson('/api/studio/draft?id='.$draft->id)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('draft.last_media_error.kind', 'video');

        $err = $res->json('draft.last_media_error');
        $this->assertIsArray($err);
        $this->assertIsInt($err['at']);
        $this->assertNotEmpty($err['message']);
    }

    public function test_generate_video_job_failed_grava_last_media_error(): void
    {
        Cache::flush();
        $user = $this->criarUsuario();
        $draft = Draft::withoutGlobalScopes()->create([
            'tenant_id' => $user->tenant_id,
            'keyword' => 'Vídeo timeout',
            'media' => [],
        ]);

        $this->mock(UsageService::class, function ($m): void {
            $m->shouldReceive('refund')->once();
        });

        $job = new GenerateVideoJob(
            draftId: $draft->id,
            tenantId: $user->tenant_id,
            endpoint: '/v1/video',
            payload: ['prompt' => 'teste'],
            usageKind: 'video',
            weight: 1,
            style: 'realista',
        );
        $job->failed(new \RuntimeException('Worker timeout'));

        $this->actingAs($user)
            ->getJson('/api/studio/draft?id='.$draft->id)
            ->assertOk()
            ->assertJsonPath('draft.last_media_error.kind', 'video')
            ->assertJsonPath('draft.last_media_error.message', 'A geração do vídeo falhou. Seus créditos foram estornados.');
    }
}
