<?php

namespace Tests\Feature;

use App\Jobs\GenerateApresentadorJob;
use App\Jobs\TranslateVideoJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Pronuncia;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class HeygenStudioTest extends TestCase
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

    public function test_migration_registra_modelos_avatar_6_turbo_e_pro(): void
    {
        $turbo = GenModel::where('slug', 'vid-heygen-avatar-6-turbo')->firstOrFail();
        $pro = GenModel::where('slug', 'vid-heygen-avatar-6-pro')->firstOrFail();

        // Nome real e preço de 10 s em 1080p (migração de 2026-12-11: Avatar 6 é o principal).
        $this->assertSame('HeyGen Avatar 6 Turbo (Apresentador · até 2K)', $turbo->display_name);
        $this->assertSame('video', $turbo->kind);
        $this->assertSame('image_to_video', $turbo->subtype);
        $this->assertSame('heygen', $turbo->provider);
        $this->assertSame('heygen-avatar-6-turbo', $turbo->provider_model_id);
        $this->assertSame(100, (int) $turbo->cost_credits);
        $this->assertSame(500000, (int) $turbo->cost_basis_micro);
        $this->assertTrue((bool) $turbo->is_active);
        $this->assertSame(4, (int) $turbo->sort_order);
        $this->assertSame(['1080p', '2k'], $turbo->capabilities['resolutions']);
        $this->assertSame(['Lip Sync', 'Talking Photo', 'Avatar'], $turbo->capabilities['task_types']);
        $this->assertTrue((bool) $turbo->capabilities['refs']);
        $this->assertSame(1, (int) $turbo->capabilities['refs_max']);

        $this->assertSame('HeyGen Avatar 6 (Apresentador · 2K)', $pro->display_name);
        $this->assertSame('heygen-avatar-6', $pro->provider_model_id);
        $this->assertSame(200, (int) $pro->cost_credits);
        $this->assertSame(1000000, (int) $pro->cost_basis_micro);
        $this->assertTrue((bool) $pro->is_active);
        $this->assertSame(5, (int) $pro->sort_order);
    }

    public function test_catalogo_de_apresentadores_e_idiomas_prioritarios(): void
    {
        Cache::flush();
        Http::fake([
            '*/v1/heygen/avatars*' => Http::response([
                'avatars' => [
                    ['id' => 'av-1', 'name' => 'Clara', 'previewUrl' => 'https://s3.example.com/public/av1.jpg'],
                ],
            ]),
            '*/v1/heygen/voices*' => Http::response([
                'voices' => [
                    ['id' => 'vo-1', 'name' => 'Voz Brasil', 'language' => 'Portuguese'],
                ],
            ]),
            '*/v1/heygen/translation-languages*' => Http::response([
                'languages' => ['Thai', 'Japanese', 'Swedish', 'Portuguese', 'German', 'English', 'Italian', 'French', 'Spanish', 'Arabic'],
            ]),
        ]);

        $user = $this->criarUsuario();

        $res = $this->actingAs($user)
            ->getJson('/api/studio/apresentadores')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(1, 'avatars')
            ->assertJsonCount(1, 'voices')
            ->assertJsonCount(4, 'engines');

        $engineIds = collect($res->json('engines'))->pluck('id')->all();
        $this->assertSame(['heygen-avatar-6-turbo', 'heygen-avatar-6', 'avatar_iv', 'avatar_v'], $engineIds);

        // Nome REAL do modelo (decisão do produto, 2026-12-10/11) e preço por segundo, Avatar 6 Turbo primeiro.
        $engines = $res->json('engines');
        $this->assertSame('heygen-avatar-6-turbo', $engines[0]['id']);
        $this->assertSame('HeyGen Avatar 6 Turbo · até 2K', $engines[0]['label']);
        $this->assertEquals(['1080p' => 10, '2k' => 17.5], $engines[0]['creditsPorSegundo']);

        // Segunda chamada usa cache (não bate de novo no engine).
        $this->actingAs($user)->getJson('/api/studio/apresentadores')->assertOk();
        Http::assertSentCount(2);

        $resLang = $this->actingAs($user)
            ->getJson('/api/studio/dublagem/idiomas')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(
            ['Portuguese', 'English', 'Spanish', 'French', 'German', 'Italian', 'Japanese', 'Thai', 'Swedish', 'Arabic'],
            $resLang->json('languages'),
        );
    }

    public function test_rejeita_ssrf_com_url_externa_em_apresentador_e_dublagem(): void
    {
        Queue::fake();
        $this->mock(UsageService::class, function ($m): void {
            $m->shouldNotReceive('tryConsume');
        });

        $user = $this->criarUsuario();

        $resImg = $this->actingAs($user)->postJson('/api/studio/apresentador', [
            'mode' => 'image',
            'imageUrl' => 'http://169.254.169.254/latest/meta-data/',
            'script' => 'Olá pessoal, bem-vindos ao nosso canal.',
        ])->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertStringNotContainsStringIgnoringCase('heygen', (string) $resImg->json('error'));

        $resAudio = $this->actingAs($user)->postJson('/api/studio/apresentador', [
            'mode' => 'avatar',
            'avatarId' => 'av-1',
            'audioUrl' => 'https://evil.example.com/payload.mp3',
        ])->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertStringNotContainsStringIgnoringCase('heygen', (string) $resAudio->json('error'));

        $resVid = $this->actingAs($user)->postJson('/api/studio/dublagem', [
            'videoUrl' => 'https://external-site.example/video.mp4',
            'outputLanguage' => 'English',
        ])->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertStringNotContainsStringIgnoringCase('heygen', (string) $resVid->json('error'));

        Queue::assertNothingPushed();
    }

    public function test_debita_creditos_normaliza_pronuncia_e_enfileira_apresentador_e_dublagem(): void
    {
        Queue::fake();
        $cobrancas = [];
        $this->mock(UsageService::class, function ($m) use (&$cobrancas): void {
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('tryConsume')->andReturnUsing(function ($tenant, $kind, $weight, $cost = null) use (&$cobrancas): bool {
                $cobrancas[] = ['tenant_id' => $tenant->id, 'kind' => $kind, 'weight' => $weight, 'cost' => $cost];

                return true;
            });
        });

        $user = $this->criarUsuario();
        Pronuncia::withoutGlobalScopes()->create([
            'tenant_id' => $user->tenant_id,
            'profile_id' => null,
            'palavra' => 'Reachyn',
            'fala' => 'Rítchin',
        ]);
        $draft = Draft::withoutGlobalScopes()->create([
            'tenant_id' => $user->tenant_id,
            'keyword' => 'Rascunho teste',
        ]);

        // 1) Apresentador Avatar 6 em 2K (145 créditos: 5 s de fala)
        $resAp = $this->actingAs($user)->postJson('/api/studio/apresentador', [
            'mode' => 'image',
            'imageUrl' => 'https://s3.example.com/public/reachyn/image/rosto.png',
            'script' => 'Bem-vindo à Reachyn com 100% de foco.',
            'voiceId' => 'vo-1',
            'engine' => 'heygen-avatar-6',
            'resolution' => '2k',
            'aspect' => '9:16',
            'draftId' => $draft->id,
        ])->assertStatus(202)->assertJsonPath('ok', true)->assertJsonPath('status', 'queued');

        $jobIdAp = (string) $resAp->json('jobId');
        $this->assertNotEmpty($jobIdAp);

        Queue::assertPushed(GenerateApresentadorJob::class, function (GenerateApresentadorJob $job) use ($jobIdAp, $user, $draft): bool {
            return $job->jobId === $jobIdAp
                && $job->tenantId === $user->tenant_id
                && $job->draftId === $draft->id
                // Por segundo: a fala tem menos de 5 s → cobra o mínimo de 5 s × US$ 0,145 × 200.
                && $job->creditCost === 145
                && str_contains((string) ($job->payload['script'] ?? ''), 'Rítchin')
                && ($job->payload['resolution'] ?? '') === '2k';
        });

        // 2) Dublagem precision (70 créditos)
        $resDub = $this->actingAs($user)->postJson('/api/studio/dublagem', [
            'videoUrl' => 'https://s3.example.com/public/reachyn/video/original.mp4',
            'outputLanguage' => 'English',
            'mode' => 'precision',
            'title' => 'Lançamento EN',
            'draftId' => $draft->id,
        ])->assertStatus(202)->assertJsonPath('ok', true)->assertJsonPath('status', 'queued');

        $jobIdDub = (string) $resDub->json('jobId');
        $this->assertNotEmpty($jobIdDub);

        Queue::assertPushed(TranslateVideoJob::class, function (TranslateVideoJob $job) use ($jobIdDub, $user, $draft): bool {
            return $job->jobId === $jobIdDub
                && $job->tenantId === $user->tenant_id
                && $job->draftId === $draft->id
                && $job->creditCost === 70
                && ($job->payload['mode'] ?? '') === 'precision'
                && ($job->payload['outputLanguage'] ?? '') === 'English';
        });

        $this->assertSame([
            ['tenant_id' => $user->tenant_id, 'kind' => 'video', 'weight' => 1, 'cost' => 145],
            ['tenant_id' => $user->tenant_id, 'kind' => 'video', 'weight' => 1, 'cost' => 70],
        ], $cobrancas);
    }

    public function test_jobs_salvam_na_galeria_em_sucesso(): void
    {
        $user = $this->criarUsuario();
        $draft = Draft::withoutGlobalScopes()->create([
            'tenant_id' => $user->tenant_id,
            'keyword' => 'Galeria teste',
            'media' => [],
        ]);

        Http::fake([
            '*/v1/heygen/avatar' => Http::response(['url' => 'https://s3.example.com/public/reachyn/video/apresentador.mp4']),
            '*/v1/heygen/translate' => Http::response([
                'url' => 'https://s3.example.com/public/reachyn/video/dublado.mp4',
                'srtUrl' => 'https://s3.example.com/public/reachyn/sub/dublado.srt',
                'vttUrl' => 'https://s3.example.com/public/reachyn/sub/dublado.vtt',
            ]),
        ]);

        $usageMock = Mockery::mock(UsageService::class);
        $usageMock->shouldNotReceive('refund');

        $jobAp = new GenerateApresentadorJob('job-ap-ok', $user->tenant_id, $user->id, $draft->id, ['mode' => 'avatar', 'avatarId' => 'av-1'], 45, 'Avatar 6 Turbo · até 2K');
        $jobAp->handle($usageMock);

        $jobDub = new TranslateVideoJob('job-dub-ok', $user->tenant_id, $user->id, $draft->id, ['videoUrl' => 'https://s3.example.com/public/v.mp4', 'outputLanguage' => 'English'], 40);
        $jobDub->handle($usageMock);

        $draft->refresh();
        $this->assertCount(2, $draft->media ?? []);
        $this->assertSame('https://s3.example.com/public/reachyn/video/apresentador.mp4', $draft->media[0]['url']);
        $this->assertSame('video', $draft->media[0]['kind']);
        $this->assertSame('https://s3.example.com/public/reachyn/video/dublado.mp4', $draft->media[1]['url']);

        $this->actingAs($user)->getJson('/api/studio/apresentador/job-ap-ok')
            ->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('url', 'https://s3.example.com/public/reachyn/video/apresentador.mp4');

        $this->actingAs($user)->getJson('/api/studio/dublagem/job-dub-ok')
            ->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('url', 'https://s3.example.com/public/reachyn/video/dublado.mp4')
            ->assertJsonPath('srtUrl', 'https://s3.example.com/public/reachyn/sub/dublado.srt')
            ->assertJsonPath('vttUrl', 'https://s3.example.com/public/reachyn/sub/dublado.vtt');
    }

    public function test_jobs_estornam_creditos_em_falha_do_engine(): void
    {
        $user = $this->criarUsuario();
        $draft = Draft::withoutGlobalScopes()->create([
            'tenant_id' => $user->tenant_id,
            'keyword' => 'Falha teste',
            'media' => [],
        ]);

        Http::fake([
            '*/v1/heygen/avatar' => Http::response(['error' => 'upstream down'], 502),
            '*/v1/heygen/translate' => Http::response(['error' => 'upstream down'], 500),
        ]);

        $estornos = [];
        $usageRefund = Mockery::mock(UsageService::class);
        $usageRefund->shouldReceive('refund')->twice()->andReturnUsing(function ($tenant, $kind, $weight, $cost = null) use (&$estornos): void {
            $estornos[] = ['tenant_id' => $tenant->id, 'kind' => $kind, 'cost' => $cost];
        });

        (new GenerateApresentadorJob('job-ap-fail', $user->tenant_id, $user->id, $draft->id, ['mode' => 'avatar'], 85))->handle($usageRefund);
        (new TranslateVideoJob('job-dub-fail', $user->tenant_id, $user->id, $draft->id, ['videoUrl' => 'https://s3.example.com/public/v.mp4'], 70))->handle($usageRefund);

        $this->assertSame([
            ['tenant_id' => $user->tenant_id, 'kind' => 'video', 'cost' => 85],
            ['tenant_id' => $user->tenant_id, 'kind' => 'video', 'cost' => 70],
        ], $estornos);

        $resFailAp = $this->actingAs($user)->getJson('/api/studio/apresentador/job-ap-fail')->assertOk()->assertJsonPath('status', 'failed');
        $this->assertStringNotContainsStringIgnoringCase('heygen', (string) $resFailAp->json('error'));

        $resFailDub = $this->actingAs($user)->getJson('/api/studio/dublagem/job-dub-fail')->assertOk()->assertJsonPath('status', 'failed');
        $this->assertStringNotContainsStringIgnoringCase('heygen', (string) $resFailDub->json('error'));
    }

    public function test_isolamento_de_tenant_nos_endpoints_de_status(): void
    {
        $userA = $this->criarUsuario();
        $userB = $this->criarUsuario();

        Cache::put(GenerateApresentadorJob::cacheKey('ap-tenant-a'), [
            'tenant_id' => $userA->tenant_id,
            'user_id' => $userA->id,
            'status' => 'processing',
        ], now()->addHours(2));

        Cache::put(TranslateVideoJob::cacheKey('dub-tenant-a'), [
            'tenant_id' => $userA->tenant_id,
            'user_id' => $userA->id,
            'status' => 'processing',
        ], now()->addHours(2));

        // Tenant B recebe 404 para ambos
        TenantScope::flushActiveTenantCache();
        $this->actingAs($userB)->getJson('/api/studio/apresentador/ap-tenant-a')->assertNotFound();
        $this->actingAs($userB)->getJson('/api/studio/dublagem/dub-tenant-a')->assertNotFound();

        // Tenant A acessa normalmente
        TenantScope::flushActiveTenantCache();
        $this->actingAs($userA)->getJson('/api/studio/apresentador/ap-tenant-a')->assertOk()->assertJsonPath('status', 'processing');
        $this->actingAs($userA)->getJson('/api/studio/dublagem/dub-tenant-a')->assertOk()->assertJsonPath('status', 'processing');
    }

    public function test_rejeita_imagem_webp_em_foto_falante_com_422(): void
    {
        Queue::fake();
        $this->mock(UsageService::class, function ($m): void {
            $m->shouldNotReceive('tryConsume');
        });

        $user = $this->criarUsuario();

        foreach ([
            'https://s3.example.com/public/reachyn/image/rosto.webp',
            'https://s3.example.com/public/reachyn/image/ROSTO.WEBP?v=1',
        ] as $url) {
            $this->actingAs($user)->postJson('/api/studio/apresentador', [
                'mode' => 'image',
                'imageUrl' => $url,
                'script' => 'Olá pessoal, teste de foto falante.',
            ])
                ->assertStatus(422)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('error', 'Use imagem PNG ou JPG para foto falante — formato WebP não é suportado.');
        }

        Queue::assertNothingPushed();
    }
}
