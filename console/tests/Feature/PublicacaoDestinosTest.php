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

/** Revisão 7, A2: o histórico guarda um resultado por perfil + rede e a republicação nunca cai no perfil padrão. */
class PublicacaoDestinosTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    private Profile $a;

    private Profile $b;

    private \stdClass $enviadas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->marca->id, 'organization_id' => $this->marca->organization_id, 'role' => 'client']);
        $this->a = Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Canal A', 'zernio_profile_id' => 'zA', 'is_default' => true]);
        $this->b = Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Canal B', 'zernio_profile_id' => 'zB', 'is_default' => false]);
        $this->enviadas = new \stdClass;
        $this->enviadas->lista = [];
        $contas = ['zA' => 'ig-a', 'zB' => 'ig-b'];
        $z = \Mockery::mock(ZernioService::class);
        $z->shouldReceive('listAccounts')->andReturnUsing(fn (?string $zid) => isset($contas[(string) $zid]) ? [['platform' => 'instagram', '_id' => $contas[$zid]]] : []);
        $z->shouldReceive('createPost')->andReturnUsing(function (string $rede, string $conta) {
            $this->enviadas->lista[] = $conta;

            return ['ok' => true, 'id' => 'p-'.$conta, 'url' => 'https://rede/p'];
        });
        $this->app->instance(ZernioService::class, $z);
    }

    /** @param array<int,array<string,mixed>> $resultados */
    private function registro(array $resultados): Publication
    {
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id, 'texts' => ['instagram' => 'texto']]);

        return Publication::record($this->marca->id, 'draft', $d->id, 'k', 'texto', [], $resultados);
    }

    private function res(Profile $p, bool $ok): array
    {
        return ['platform' => 'instagram', 'ok' => $ok, 'text' => 'texto', 'profile_id' => $p->id, 'profile' => $p->name, 'detail' => $ok ? null : 'falha '.$p->name];
    }

    public function test_dois_instagram_nao_se_sobrescrevem_em_qualquer_ordem(): void
    {
        foreach ([[true, false], [false, true]] as [$okA, $okB]) {
            $pub = $this->registro([$this->res($this->a, $okA), $this->res($this->b, $okB)]);
            $this->assertCount(2, $pub->networks);
            $porPerfil = collect($pub->networks)->keyBy('profile_id');
            $this->assertSame($okA, $porPerfil[$this->a->id]['ok']);
            $this->assertSame($okB, $porPerfil[$this->b->id]['ok']);
            $this->assertSame('parcial', $pub->status);
        }
        // Novo resultado de B não toca em A.
        $pub = $this->registro([$this->res($this->a, true), $this->res($this->b, false)]);
        $pub = Publication::record($this->marca->id, $pub->source_type, $pub->source_id, 'k', 'texto', [], [$this->res($this->b, true)]);
        $this->assertCount(2, $pub->networks);
        $this->assertSame('publicado', $pub->status);
    }

    public function test_post_feito_so_em_b_com_a_padrao_nao_chama_a(): void
    {
        $pub = $this->registro([$this->res($this->b, false)]);

        $this->actingAs($this->cliente)->postJson("/api/publications/{$pub->id}/retry")
            ->assertOk()->assertJsonPath('reposted_ok', 1);
        $this->assertSame(['ig-b'], $this->enviadas->lista, 'A recebe zero chamadas');
        $rede = $pub->fresh()->networks[0];
        $this->assertSame($this->b->id, $rede['profile_id']);
        $this->assertTrue($rede['ok']);
        // O rascunho marca a entrega em B, não no padrão.
        $feitos = PublishService::feitos(Draft::find((int) $pub->source_id));
        $this->assertSame(['id:'.$this->b->id.'|instagram'], array_keys($feitos));

        $this->actingAs($this->cliente)->postJson("/api/publications/{$pub->id}/republish")->assertOk();
        $this->assertSame(['ig-b', 'ig-b'], $this->enviadas->lista);
    }

    public function test_historico_antigo_sem_perfil_exige_escolha_explicita(): void
    {
        $pub = $this->registro([['platform' => 'instagram', 'ok' => false, 'text' => 'texto', 'detail' => 'x']]);

        $this->actingAs($this->cliente)->getJson("/api/publications/{$pub->id}")->assertOk()
            ->assertJsonPath('item.precisa_escolher_perfil', true)->assertJsonCount(2, 'item.perfis');

        $this->actingAs($this->cliente)->postJson("/api/publications/{$pub->id}/retry")
            ->assertStatus(422)->assertJsonPath('precisa_perfil', true);
        $this->assertCount(0, $this->enviadas->lista);

        $this->actingAs($this->cliente)->postJson("/api/publications/{$pub->id}/retry", ['profile_id' => $this->b->id])->assertOk();
        $this->assertSame(['ig-b'], $this->enviadas->lista);
        $redes = $pub->fresh()->networks;
        $this->assertCount(1, $redes, 'a entrada antiga vira a do perfil escolhido, sem duplicar');
        $this->assertSame($this->b->id, $redes[0]['profile_id']);
    }

    public function test_perfil_apagado_pede_outro_destino_e_nao_envia(): void
    {
        $pub = $this->registro([$this->res($this->b, false)]);
        $this->b->delete();

        $this->actingAs($this->cliente)->postJson("/api/publications/{$pub->id}/retry")
            ->assertStatus(422)->assertJsonPath('precisa_perfil', true);
        $this->assertCount(0, $this->enviadas->lista);
    }

    public function test_marca_com_um_perfil_so_nao_pergunta(): void
    {
        $this->b->delete();
        $pub = $this->registro([['platform' => 'instagram', 'ok' => false, 'text' => 'texto']]);
        $this->actingAs($this->cliente)->postJson("/api/publications/{$pub->id}/retry")->assertOk();
        $this->assertSame(['ig-a'], $this->enviadas->lista);
    }
}
