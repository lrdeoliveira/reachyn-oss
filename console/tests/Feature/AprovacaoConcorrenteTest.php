<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\PublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Portão da aprovação manual (/aprovar) sob concorrência (varredura de 2026-12-13):
 * publica o texto gravado no momento da reivindicação, a edição não passa depois que a
 * publicação começou, e uma falha antes do primeiro post devolve a peça à fila.
 */
class AprovacaoConcorrenteTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'client']);
    }

    private function peca(string $texto = 'texto antigo'): Approval
    {
        return Approval::withoutGlobalScopes()->create(['tenant_id' => $this->marca->id, 'keyword' => 'tema', 'preview_text' => $texto, 'status' => 'pendente']);
    }

    public function test_publica_o_texto_gravado_na_hora_e_nao_o_lido_antes(): void
    {
        $a = $this->peca();
        // A edição entra depois de a rota ter carregado a peça e antes de publicar: o publicador
        // tem de ver o texto novo.
        $visto = null;
        $this->mock(PublishService::class, function ($m) use (&$visto) {
            $m->shouldReceive('publishApproval')->once()->andReturnUsing(function (Approval $x) use (&$visto) {
                $visto = $x->preview_text;

                return [['platform' => 'instagram', 'ok' => true]];
            });
        });
        // Logo depois que a rota lê a peça (antes da reivindicação), outra aba grava o texto novo.
        $editou = false;
        DB::listen(function ($q) use ($a, &$editou) {
            if (! $editou && str_starts_with(strtolower($q->sql), 'select') && str_contains($q->sql, 'approvals')) {
                $editou = true;
                DB::table('approvals')->where('id', $a->id)->update(['preview_text' => 'texto novo']);
            }
        });

        $this->actingAs($this->cliente)->postJson("/api/approvals/{$a->id}/approve")->assertOk();

        $this->assertSame('texto novo', $visto);
        $this->assertSame('aprovado', $a->refresh()->status);
    }

    public function test_edicao_depois_que_a_publicacao_comecou_e_recusada(): void
    {
        $a = $this->peca();
        Approval::withoutGlobalScopes()->where('id', $a->id)->update(['status' => 'publicando']);

        $this->actingAs($this->cliente)->patchJson("/api/approvals/{$a->id}", ['preview_text' => 'tarde demais'])->assertStatus(409);

        $this->assertSame('texto antigo', $a->refresh()->preview_text);
    }

    public function test_falha_antes_de_postar_devolve_a_peca_a_fila(): void
    {
        $a = $this->peca();
        $this->mock(PublishService::class, fn ($m) => $m->shouldReceive('publishApproval')->once()->andThrow(new \RuntimeException('contas fora do ar')));

        $this->actingAs($this->cliente)->postJson("/api/approvals/{$a->id}/approve")->assertStatus(502);

        $this->assertSame('pendente', $a->refresh()->status);
        // E dá para tentar de novo.
        $this->mock(PublishService::class, fn ($m) => $m->shouldReceive('publishApproval')->once()->andReturn([['platform' => 'x', 'ok' => true]]));
        $this->actingAs($this->cliente)->postJson("/api/approvals/{$a->id}/approve")->assertOk();
        $this->assertSame('aprovado', $a->refresh()->status);
    }

    public function test_segunda_aprovacao_da_mesma_peca_nao_publica_de_novo(): void
    {
        $a = $this->peca();
        $this->mock(PublishService::class, fn ($m) => $m->shouldReceive('publishApproval')->once()->andReturn([['platform' => 'x', 'ok' => true]]));

        $this->actingAs($this->cliente)->postJson("/api/approvals/{$a->id}/approve")->assertOk();
        $this->actingAs($this->cliente)->postJson("/api/approvals/{$a->id}/approve")->assertStatus(409);
    }
}
