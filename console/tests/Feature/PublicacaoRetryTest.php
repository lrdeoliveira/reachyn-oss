<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Profile;
use App\Models\Publication;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\PublishService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 🔁 "Tentar de novo" em Publicações: a rede que vai ao ar fica anotada no rascunho de origem. */
class PublicacaoRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_retry_marca_a_rede_no_rascunho_e_o_estudio_nao_repete(): void
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $cliente = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);
        $perfil = Profile::create(['tenant_id' => $marca->id, 'name' => 'Principal', 'zernio_profile_id' => 'z1', 'is_default' => true]);
        $enviadas = [];
        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'linkedin', '_id' => 'c-li']]);
        $zernio->shouldReceive('createPost')->andReturnUsing(function (string $plat) use (&$enviadas) {
            $enviadas[] = $plat;

            return ['ok' => true, 'id' => 'p-'.$plat, 'url' => 'https://rede/p'];
        });
        $this->app->instance(ZernioService::class, $zernio);

        $d = Draft::factory()->create(['tenant_id' => $marca->id, 'texts' => ['linkedin' => 'texto']]);
        $pub = Publication::record($marca->id, 'draft', $d->id, 'k', 'texto', [], [['platform' => 'linkedin', 'ok' => false, 'text' => 'texto', 'detail' => 'token expirado']]);

        $this->actingAs($cliente)->postJson("/api/publications/{$pub->id}/retry")->assertOk()->assertJsonPath('reposted_ok', 1);
        $this->assertSame(['linkedin'], $enviadas);
        $this->assertSame(['linkedin'], array_column(PublishService::feitos($d->fresh()), 'platform'));

        // O envio seguinte pelo Estúdio reconhece que o LinkedIn já está no ar e não posta de novo.
        $res = app(PublishService::class)->publishDraft($d->fresh());
        $this->assertSame(['linkedin'], $enviadas);
        $this->assertTrue($res[0]['skipped'] ?? false);
        $this->assertSame($perfil->id, $res[0]['profile_id'] ?? null);
    }
}
