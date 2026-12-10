<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Jobs\Middleware\ParaSeCancelada;
use App\Models\Draft;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use App\Support\CancelaGeracao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** ⛔ Cancelar geração pela Central de tarefas (2026-12-10). */
class CancelarGeracaoTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $papel = 'client'): User
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();

        return User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => $papel]);
    }

    public function test_cancela_so_rascunho_da_propria_marca_e_cliente_nao_mexe_nas_maquinas(): void
    {
        Http::fake();
        $a = $this->usuario();
        $b = $this->usuario();
        $meu = Draft::create(['tenant_id' => $a->tenant_id, 'keyword' => 'x']);
        $alheio = Draft::create(['tenant_id' => $b->tenant_id, 'keyword' => 'y']);

        $this->actingAs($a)->postJson('/api/generation/cancel', ['draftIds' => [$meu->id, $alheio->id]])
            ->assertOk()->assertJson(['cancelados' => [$meu->id]]);

        $this->assertTrue(CancelaGeracao::cancelada($a->tenant_id, $meu->id, microtime(true) - 5));
        $this->assertFalse(CancelaGeracao::cancelada($b->tenant_id, $alheio->id, 0));
        Http::assertNothingSent();
    }

    public function test_operador_tambem_manda_parar_as_maquinas_locais(): void
    {
        Http::fake(['*/v1/comfy/interrupt' => Http::response(['ok' => true, 'maquinas' => ['comfy' => true]])]);
        $op = $this->usuario('operator');
        $d = Draft::create(['tenant_id' => $op->tenant_id, 'keyword' => 'x']);

        $this->actingAs($op)->postJson('/api/generation/cancel', ['draftIds' => [$d->id]])
            ->assertOk()->assertJson(['maquinas' => ['comfy' => true]]);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v1/comfy/interrupt'));
    }

    public function test_job_enviado_antes_do_cancelamento_nao_roda_e_estorna_e_o_enviado_depois_roda(): void
    {
        $u = $this->usuario();
        $d = Draft::create(['tenant_id' => $u->tenant_id, 'keyword' => 'x']);
        $job = new GenerateVideoJob($d->id, $u->tenant_id, '/v1/video', ['prompt' => 'x'], 'video', 1, 'realista');

        CancelaGeracao::marcar($u->tenant_id, $d->id);
        $this->mock(UsageService::class, fn ($m) => $m->shouldReceive('refund')->once());

        $rodou = false;
        (new ParaSeCancelada)->handle($job, function () use (&$rodou): void {
            $rodou = true;
        });
        $this->assertFalse($rodou, 'job antigo (sem carimbo) deve ser descartado');

        // Pedido novo, enviado depois do cancelamento: roda.
        $this->assertFalse(CancelaGeracao::cancelada($u->tenant_id, $d->id, microtime(true) + 1));
    }
}
