<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureSubscribed;
use App\Models\SpriteJob;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 🔒 Jobs de sprite por marca (auditoria de 2026-12-10). O motor hospedado usa uma chave só e
 * devolve os jobs de todos; o console é quem separa por marca.
 */
class SpriteJobsPorMarcaTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $papel = 'client'): User
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();

        return User::factory()->create([
            'tenant_id' => $marca->id,
            'organization_id' => $marca->organization_id,
            'role' => $papel,
        ]);
    }

    private function motor(): void
    {
        Http::fake([
            '*/v1/sprite/me' => Http::response(['total' => 999]),
            '*/v1/sprite/jobs?*' => Http::response(['jobs' => [['id' => 'job-a'], ['id' => 'job-b']]]),
            '*/v1/sprite/jobs/job-a/persist' => Http::response(['files' => []]),
            '*/v1/sprite/jobs/*' => Http::response(['job' => ['id' => 'x', 'status' => 'completed']]),
            '*/v1/sprite/jobs' => Http::response(['jobId' => 'job-novo']),
        ]);
    }

    public function test_cliente_so_lista_os_jobs_da_propria_marca(): void
    {
        $this->motor();
        $a = $this->usuario();
        $b = $this->usuario();
        SpriteJob::create(['tenant_id' => $a->tenant_id, 'job_id' => 'job-a']);
        SpriteJob::create(['tenant_id' => $b->tenant_id, 'job_id' => 'job-b']);

        $this->assertSame(['job-a'], collect($this->actingAs($a)->getJson('/api/sprite/jobs')->assertOk()->json('jobs'))->pluck('id')->all());
        TenantScope::flushActiveTenantCache();
        $this->assertSame(['job-b'], collect($this->actingAs($b)->getJson('/api/sprite/jobs')->assertOk()->json('jobs'))->pluck('id')->all());
    }

    public function test_cliente_nao_abre_nem_baixa_job_de_outra_marca(): void
    {
        $this->motor();
        $a = $this->usuario();
        $b = $this->usuario();
        SpriteJob::create(['tenant_id' => $a->tenant_id, 'job_id' => 'job-a']);

        $this->actingAs($b)->getJson('/api/sprite/jobs/job-a')->assertNotFound();
        $this->actingAs($b)->postJson('/api/sprite/jobs/job-a/persist')->assertNotFound();
        Http::assertNothingSent();

        TenantScope::flushActiveTenantCache();
        $this->actingAs($a)->getJson('/api/sprite/jobs/job-a')->assertOk();
    }

    public function test_cliente_nao_ve_o_saldo_da_conta_do_motor_e_o_operador_ve_tudo(): void
    {
        $this->motor();
        $c = $this->usuario();
        $this->actingAs($c)->getJson('/api/sprite/me')->assertOk()->assertExactJson([]);

        TenantScope::flushActiveTenantCache();
        $op = $this->usuario('operator');
        $this->actingAs($op)->getJson('/api/sprite/me')->assertOk()->assertJson(['total' => 999]);
        $this->assertCount(2, $this->actingAs($op)->getJson('/api/sprite/jobs')->assertOk()->json('jobs'));
        $this->actingAs($op)->getJson('/api/sprite/jobs/job-b')->assertOk();
    }

    public function test_criar_registra_o_dono_e_barra_referencia_a_job_alheio(): void
    {
        $this->motor();
        $this->mock(UsageService::class, function ($m): void {
            $m->shouldReceive('tryConsume')->andReturn(true);
            $m->shouldReceive('ultimoDebito')->andReturn(null);
            $m->shouldReceive('refund');
        });
        $this->withoutMiddleware(EnsureSubscribed::class);
        $a = $this->usuario();
        $b = $this->usuario();
        SpriteJob::create(['tenant_id' => $b->tenant_id, 'job_id' => 'job-b']);

        $this->actingAs($a)->postJson('/api/sprite/jobs', ['characterName' => 'heroi', 'referenceJobId' => 'job-b'])->assertNotFound();
        $this->actingAs($a)->postJson('/api/sprite/jobs', ['characterName' => 'heroi'])->assertOk();
        $this->assertDatabaseHas('sprite_jobs', ['job_id' => 'job-novo', 'tenant_id' => $a->tenant_id]);
    }

    public function test_aviso_do_fornecedor_so_chega_ao_operador(): void
    {
        Http::fake([
            '*/v1/sprite/jobs/job-a' => Http::response(['job' => ['id' => 'job-a', 'status' => 'completed'], 'notice' => 'Your skill is v1.3.2; download https://exemplo.test/x']),
        ]);
        $c = $this->usuario();
        SpriteJob::create(['tenant_id' => $c->tenant_id, 'job_id' => 'job-a']);
        $r = $this->actingAs($c)->getJson('/api/sprite/jobs/job-a')->assertOk();
        $this->assertArrayNotHasKey('notice', $r->json());
        $this->assertSame('job-a', $r->json('job.id'));

        TenantScope::flushActiveTenantCache();
        $op = $this->usuario('operator');
        $this->actingAs($op)->getJson('/api/sprite/jobs/job-a')->assertOk()->assertJsonStructure(['notice']);
    }
}
